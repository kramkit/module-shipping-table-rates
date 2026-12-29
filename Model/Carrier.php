<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Basket\Calculator;
use KramKit\ShippingTableRates\Model\Revision\RateBook;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\ResultFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Carrier extends AbstractCarrier implements CarrierInterface
{
    public const CODE = 'kramkitrates';
    /** @var string */
    protected $_code = self::CODE;
    /** @var bool */
    protected $_isFixed = true;

    /**
     * Initialize Magento result factories and the store-scoped rate book.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param ErrorFactory $rateErrorFactory
     * @param LoggerInterface $logger
     * @param ResultFactory $results
     * @param MethodFactory $methods
     * @param RateBook $rateBook
     * @param Calculator $basket
     * @param StoreManagerInterface $stores
     * @param array $data
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ErrorFactory $rateErrorFactory,
        LoggerInterface $logger,
        private readonly ResultFactory $results,
        private readonly MethodFactory $methods,
        private readonly RateBook $rateBook,
        private readonly Calculator $basket,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);
    }

    /**
     * Expose the configured service names to Magento.
     *
     * @return array
     */
    public function getAllowedMethods(): array
    {
        try {
            return $this->rateBook->methods((int)$this->stores->getStore($this->getStore())->getId());
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Price the Magento shipment without mutating the shared rate request.
     *
     * @param RateRequest $request
     * @return \Magento\Shipping\Model\Rate\Result|false
     */
    public function collectRates(RateRequest $request)
    {
        $store = (int)$this->stores->getStore($request->getStoreId() ?? $this->getStore())->getId();
        $prefix = 'carriers/' . self::CODE . '/';
        $scope = ScopeInterface::SCOPE_STORE;
        if (!$this->_scopeConfig->isSetFlag($prefix . 'active', $scope, $store) || !$request->getDestCountryId()) {
            return false;
        }
        try {
            $snapshot = $this->rateBook->snapshot($store);
            $rates = $this->basket->explain($request, $store, $snapshot)['methods'];
        } catch (InvalidArgumentException $e) {
            $this->_logger->error(
                'Invalid KramKit shipping rates or basket settings. {reason}',
                ['reason' => $e->getMessage()]
            );
            return false;
        }
        if (!$rates) {
            return false;
        }
        $title = $this->_scopeConfig->getValue($prefix . 'title', $scope, $store);
        $result = $this->results->create();
        foreach ($rates as $code => $rate) {
            $method = $this->methods->create();
            $method->setCarrier(self::CODE);
            $method->setCarrierTitle($title);
            $method->setMethod($code);
            $method->setMethodTitle($rate['title']);
            $method->setCost((float)$rate['cost']);
            $method->setPrice((float)$rate['price']);
            $result->append($method);
        }
        return $result;
    }
}
