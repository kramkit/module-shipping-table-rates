<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Store\Model\StoreManagerInterface;

class Workspace extends Template
{
    /**
     * Prepare the storefront scope selector and bundled CSV download.
     *
     * @param Context $context
     * @param StoreManagerInterface $storeManager
     * @param File $files
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $storeManager,
        private readonly File $files,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * List the storefront store views that can receive a rate revision.
     *
     * @return array<int, string>
     */
    public function getStoreOptions(): array
    {
        $options = [];
        foreach ($this->storeManager->getStores() as $store) {
            if ((int)$store->getId() > 0 && $store->getIsActive()) {
                $website = $this->storeManager->getWebsite($store->getWebsiteId());
                $options[(int)$store->getId()] = (string)__(
                    '%1 / %2 (%3)',
                    $website->getName(),
                    $store->getName(),
                    $store->getCode()
                );
            }
        }

        return $options;
    }

    /**
     * Select Magento's default storefront view when it is active.
     *
     * @return int
     */
    public function getDefaultStoreId(): int
    {
        return (int)$this->storeManager->getDefaultStoreView()?->getId();
    }

    /**
     * Return the KramKit rate table used in the installation guide.
     *
     * @return string
     */
    public function getSample(): string
    {
        $root = $this->files->getParentDirectory($this->files->getParentDirectory(__DIR__));
        return $this->files->fileGetContents($root . '/examples/rates.csv');
    }
}
