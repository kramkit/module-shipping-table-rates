<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Revision\RateBook;
use KramKit\ShippingTableRates\Model\Storefront\Directory;
use KramKit\ShippingTableRates\Model\Storefront\Selection;
use KramKit\ShippingTableRates\Model\Storefront\SessionCart;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class ProductEstimate
{
    public const PRODUCT_ONLY = 'product';
    public const COMBINED_CART = 'combined';

    private const PATH = 'carriers/kramkitrates/';

    /**
     * Initialize the catalog, quote and rate services.
     *
     * @param StoreManagerInterface $stores
     * @param ScopeConfigInterface $config
     * @param ProductRepositoryInterface $products
     * @param CustomerRepositoryInterface $customers
     * @param Session $customerSession
     * @param Directory $directory
     * @param Selection $selection
     * @param QuoteFactory $quotes
     * @param SessionCart $sessionCart
     * @param RateBook $rates
     * @param PriceCurrencyInterface $currency
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly ProductRepositoryInterface $products,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Session $customerSession,
        private readonly Directory $directory,
        private readonly Selection $selection,
        private readonly QuoteFactory $quotes,
        private readonly SessionCart $sessionCart,
        private readonly RateBook $rates,
        private readonly PriceCurrencyInterface $currency
    ) {
    }

    /**
     * Estimate the current product selection, optionally including the current session's cart.
     *
     * @param int $id
     * @param string $qty
     * @param string $country
     * @param string $region
     * @param string $postcode
     * @param array $attributes
     * @param array $options
     * @param string $mode
     * @return array{methods: list<array>, incomplete: bool}
     */
    public function estimate(
        int $id,
        string $qty,
        string $country,
        string $region,
        string $postcode,
        array $attributes = [],
        array $options = [],
        string $mode = self::PRODUCT_ONLY
    ): array {
        if (!in_array($mode, [self::PRODUCT_ONLY, self::COMBINED_CART], true)) {
            throw new InvalidArgumentException();
        }

        return $this->collectEstimate(
            $id,
            $qty,
            $country,
            $region,
            $postcode,
            $attributes,
            $options,
            $this->customerSession->isLoggedIn() ? (int)$this->customerSession->getCustomerId() : 0,
            $mode
        );
    }

    /**
     * Estimate a product for a customer ID resolved by the authenticated application context.
     *
     * @param int $id
     * @param string $qty
     * @param string $country
     * @param string $region
     * @param string $postcode
     * @param array $attributes
     * @param array $options
     * @param int $customerId
     * @return array{methods: list<array>, incomplete: bool}
     */
    public function estimateForCustomer(
        int $id,
        string $qty,
        string $country,
        string $region,
        string $postcode,
        array $attributes,
        array $options,
        int $customerId
    ): array {
        return $this->collectEstimate($id, $qty, $country, $region, $postcode, $attributes, $options, $customerId);
    }

    /**
     * Collect carrier rates for an in-memory Magento quote.
     *
     * @param int $id
     * @param string $qty
     * @param string $country
     * @param string $region
     * @param string $postcode
     * @param array $attributes
     * @param array $options
     * @param int $customerId
     * @param string $mode
     * @return array{methods: list<array>, incomplete: bool}
     */
    private function collectEstimate(
        int $id,
        string $qty,
        string $country,
        string $region,
        string $postcode,
        array $attributes,
        array $options,
        int $customerId,
        string $mode = self::PRODUCT_ONLY
    ): array {
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        if ($id <= 0 || $storeId <= 0 || $customerId < 0
            || !$this->config->isSetFlag(self::PATH . 'active', ScopeInterface::SCOPE_STORE, $storeId)
            || !$this->config->isSetFlag(self::PATH . 'show_estimator', ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            throw new InvalidArgumentException();
        }
        $destination = $this->directory->destination($country, $region, $postcode, $storeId);
        $product = clone $this->products->getById($id, false, $storeId);
        $product->setCustomOptions([]);
        $customer = $customerId ? $this->customers->getById($customerId) : null;
        $group = $customer ? (int)$customer->getGroupId() : GroupInterface::NOT_LOGGED_IN_ID;
        $request = $this->selection->request(
            $product,
            (int)$store->getWebsiteId(),
            $group,
            $qty,
            $attributes,
            $options
        );

        $quote = $this->quotes->create();
        $quote->setStoreId($storeId);
        $quote->setCustomerId($customer?->getId());
        $quote->setCustomerGroupId($group);
        $quote->setCustomerIsGuest($customer === null);
        $item = $quote->addProduct($product, $request);
        if (!$item instanceof Item || (float)$item->getQty() !== (float)$qty) {
            throw new InvalidArgumentException();
        }
        if ($mode === self::COMBINED_CART) {
            $quote = $this->sessionCart->withSelection($quote, $customerId);
        }
        if ($quote->getHasError()) {
            throw new InvalidArgumentException();
        }

        $address = $quote->getShippingAddress();
        $address->setCountryId($destination->country)
            ->setRegionId($destination->regionId)
            ->setRegion($destination->regionName)
            ->setRegionCode($destination->regionCode)
            ->setPostcode($destination->postcode);
        $address->setLimitCarrier(Carrier::CODE)->setCollectShippingRates(true);
        $quote->collectTotals();

        $methods = [];
        $descriptions = null;
        foreach ($address->getAllShippingRates() as $rate) {
            if ($rate->getCarrier() !== Carrier::CODE || $rate->getErrorMessage() || !$rate->getMethod()) {
                continue;
            }
            $code = (string)$rate->getMethod();
            $descriptions ??= $this->rates->descriptions($storeId);
            $amount = $this->currency->convertAndRound((float)$rate->getPrice(), $store);
            $methods[$code] = [
                'code' => $code,
                'title' => (string)$rate->getMethodTitle(),
                'description' => $descriptions[$code] ?? '',
                'price' => $this->currency->format($amount, false, PriceCurrencyInterface::DEFAULT_PRECISION, $store),
                'amount' => $amount,
                'currency' => $store->getCurrentCurrencyCode(),
            ];
        }
        ksort($methods, SORT_STRING);

        return ['methods' => array_values($methods), 'incomplete' => !$methods && $destination->isPartial()];
    }
}
