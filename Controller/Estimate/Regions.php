<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Controller\Estimate;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Storefront\Directory;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;

class Regions implements HttpGetActionInterface
{
    /**
     * Initialize the store directory and response services.
     *
     * @param Http $request
     * @param JsonFactory $results
     * @param StoreManagerInterface $stores
     * @param Directory $directory
     */
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Directory $directory
    ) {
    }

    /**
     * Return the localized region list for an allowed shipping country.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create()->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $country = $this->request->getQuery('country');
        try {
            $regions = $this->directory->regions(
                is_string($country) ? $country : '',
                (int)$this->stores->getStore()->getId()
            );
            return $result->setData(['regions' => $regions]);
        } catch (InvalidArgumentException) {
            return $result->setHttpResponseCode(400)->setData(['regions' => []]);
        }
    }
}
