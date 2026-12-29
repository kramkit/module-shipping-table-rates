<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Controller\Adminhtml\Workspace;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Import\Rejected;
use KramKit\ShippingTableRates\Model\Revision\Workspace;
use Magento\Backend\App\Action as BackendAction;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Action extends BackendAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ShippingTableRates::view';

    /**
     * @param Context $context
     * @param JsonFactory $responses
     * @param Workspace $workspace
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $responses,
        private readonly Workspace $workspace,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Apply both the base workspace permission and operation-specific permissions.
     */
    public function execute(): Json
    {
        $result = $this->responses->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $op = $this->value('operation');
            $roles = [
                'can_edit' => $this->_authorization->isAllowed('KramKit_ShippingTableRates::edit'),
                'can_review' => $this->_authorization->isAllowed('KramKit_ShippingTableRates::review'),
                'can_publish' => $this->_authorization->isAllowed('KramKit_ShippingTableRates::publish'),
            ];
            $allowed = match ($op) {
                'load', 'compare' => true,
                'convert', 'save' => $roles['can_edit'],
                'approve' => $roles['can_review'],
                'publish' => $roles['can_publish'],
                default => false,
            };
            if (!$allowed || !$this->_formKeyValidator->validate($this->getRequest())) {
                return $result->setHttpResponseCode(403)->setData([
                    'success' => false, 'message' => (string)__('This operation is not allowed.'),
                ]);
            }
            $store = $this->number('store_id');
            $this->workspace->checkStore($store);
            $author = (string)$this->_auth->getUser()->getUserName();
            $id = $this->value('revision_id') === '' ? 0 : $this->number('revision_id');
            switch ($op) {
                case 'load':
                    $payload = $roles + $this->workspace->load($store, $id);
                    break;
                case 'convert':
                    $payload = ['csv' => $this->workspace->convert(
                        $this->value('csv'),
                        $this->value('format'),
                        $this->value('method'),
                        $this->value('title')
                    )];
                    break;
                case 'save':
                    $payload = ['id' => $this->workspace->save(
                        $store,
                        $this->number('generation'),
                        $author,
                        $this->value('label'),
                        $this->value('csv'),
                        $this->value('zones'),
                        $this->value('scenarios')
                    )];
                    break;
                case 'compare':
                    $payload = $this->workspace->compare($store, $id);
                    break;
                default:
                    $this->workspace->transition($store, $id, $this->number('generation'), $author, $op === 'publish');
                    $payload = ['id' => $id];
            }
            return $result->setData(['success' => true] + $payload);
        } catch (InvalidArgumentException | LocalizedException $error) {
            return $result->setData([
                'success' => false,
                'message' => (string)__('Shipping rates. %1', $error->getMessage()),
                'errors' => $error instanceof Rejected ? $error->errors : [],
            ]);
        } catch (\Throwable $error) {
            $this->logger->error('Shipping rate workspace failed.', ['type' => $error::class]);
            return $result->setHttpResponseCode(500)->setData([
                'success' => false,
                'message' => (string)__('The operation failed. Reload the revision history before retrying.'),
            ]);
        }
    }

    /**
     * Read explicit form fields only.
     *
     * @param string $name
     * @return string
     */
    private function value(string $name): string
    {
        $value = $this->getRequest()->getPostValue($name, '');
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid workspace field.');
        }
        return $value;
    }

    /**
     * Validate identifiers and optimistic generations without coercing missing inputs.
     *
     * @param string $name
     * @return int
     */
    private function number(string $name): int
    {
        $value = $this->value($name);
        if (!preg_match('/^\d{1,10}$/D', $value)) {
            throw new InvalidArgumentException('Missing or invalid identifier.');
        }
        return (int)$value;
    }
}
