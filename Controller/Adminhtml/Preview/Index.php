<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Controller\Adminhtml\Preview;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Shipment;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

class Index extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Shipping::carriers';

    /**
     * Initialize the authorized shipping configuration preview.
     *
     * @param Action\Context $context
     * @param JsonFactory $json
     * @param Engine $engine
     */
    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly Engine $engine
    ) {
        parent::__construct($context);
    }

    /**
     * Compare two submitted tables without reading or writing merchant settings.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $group = $this->value('group');
            if (!preg_match('/^\d{1,9}$/D', $group)) {
                throw new InvalidArgumentException((string)__('Enter a numeric customer group ID.'));
            }
            $shipment = new Shipment(
                $this->value('country'),
                $this->value('region'),
                $this->value('postcode'),
                $this->value('weight'),
                $this->value('qty'),
                $this->value('subtotal'),
                (int)$group,
                $this->value('free') === '1'
            );
            $draft = $this->engine->explain($this->value('draft'), $shipment);
            try {
                $previous = $this->engine->quote($this->value('previous'), $shipment);
            } catch (InvalidArgumentException) {
                $previous = null;
            }
            return $result->setData(['success' => true, 'previous' => $previous] + $draft);
        } catch (InvalidArgumentException $e) {
            return $result->setData([
                'success' => false,
                'message' => (string)__('Check the preview. %1', $e->getMessage()),
            ]);
        }
    }

    /**
     * Constrain the scenario fields separately from the bounded CSV input.
     *
     * @param string $key
     * @return string
     */
    private function value(string $key): string
    {
        $value = $this->getRequest()->getPostValue($key, '');
        if (!is_string($value) || (!in_array($key, ['draft', 'previous'], true) && mb_strlen($value) > 32)) {
            throw new InvalidArgumentException((string)__('Invalid preview field.'));
        }
        return $value;
    }
}
