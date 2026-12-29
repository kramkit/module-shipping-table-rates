<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Controller\Estimate;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\ProductEstimate;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface
{
    /**
     * Initialize the product estimate action.
     *
     * @param Http $request
     * @param Validator $formKey
     * @param JsonFactory $results
     * @param ProductEstimate $estimate
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly JsonFactory $results,
        private readonly ProductEstimate $estimate,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Return only shopper-facing rates for a valid, private POST request.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        if (!$this->formKey->validate($this->request)) {
            return $result->setHttpResponseCode(403)->setData([
                'success' => false,
                'message' => (string)__('Refresh the page to get a shipping estimate.'),
            ]);
        }
        try {
            $id = $this->field('product_id');
            if (!preg_match('/^[1-9]\d{0,9}$/D', $id)) {
                throw new InvalidArgumentException();
            }
            $estimate = $this->estimate->estimate(
                (int)$id,
                $this->field('qty'),
                strtoupper($this->field('country')),
                $this->field('region'),
                $this->field('postcode'),
                $this->selection('super_attribute'),
                $this->selection('options'),
                $this->field('mode') ?: ProductEstimate::PRODUCT_ONLY
            );
            return $result->setData(['success' => true] + $estimate);
        } catch (InvalidArgumentException | LocalizedException) {
            return $result->setHttpResponseCode(400)->setData([
                'success' => false,
                'message' => (string)__('Check the selected product options, quantity and destination and try again.'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Product shipping estimate failed.', ['type' => $e::class]);
            return $result->setHttpResponseCode(503)->setData([
                'success' => false,
                'message' => (string)__('The shipping estimate is unavailable. Please try again.'),
            ]);
        }
    }

    /**
     * Read bounded form data for explicitly supported product controls.
     *
     * @param string $name
     * @return array
     */
    private function selection(string $name): array
    {
        $value = $this->request->getPostValue($name, []);
        if (!is_array($value) || count($value) > 100) {
            throw new InvalidArgumentException();
        }
        return $value;
    }

    /**
     * Read a short form field and reject nested parameters.
     *
     * @param string $name
     * @return string
     */
    private function field(string $name): string
    {
        $value = $this->request->getPostValue($name, '');
        if (!is_string($value) || mb_strlen($value) > 32) {
            throw new InvalidArgumentException();
        }
        return trim($value);
    }
}
