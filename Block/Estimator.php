<?php
declare(strict_types=1);

namespace KramKit\ShippingTableRates\Block;

use Magento\Catalog\Block\Product\View;
use KramKit\ShippingTableRates\Model\Storefront\Selection;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\ScopeInterface;

class Estimator extends Template
{
    private const CONFIG_PATH = 'carriers/kramkitrates/';

    /**
     * Set up the estimator and its store directory data.
     *
     * @param Template\Context $context
     * @param ScopeConfigInterface $scopeConfig
     * @param CountryCollectionFactory $countryCollectionFactory
     * @param Selection $selection
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly CountryCollectionFactory $countryCollectionFactory,
        private readonly Selection $selection,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return the current product ID when the estimator can be displayed.
     */
    public function getEligibleProductId(): ?int
    {
        if (!$this->scopeConfig->isSetFlag(self::CONFIG_PATH . 'active', ScopeInterface::SCOPE_STORE)
            || !$this->scopeConfig->isSetFlag(self::CONFIG_PATH . 'show_estimator', ScopeInterface::SCOPE_STORE)
        ) {
            return null;
        }

        $productView = $this->getLayout()->getBlock('product.info');
        $product = $productView instanceof View ? $productView->getProduct() : null;
        if (!$product || !$this->selection->canEstimate($product)) {
            return null;
        }

        return (int) $product->getId();
    }

    /**
     * Return the current store's allowed country options.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getCountryOptions(): array
    {
        return $this->countryCollectionFactory->create()->loadByStore()->toOptionArray(false);
    }
}
