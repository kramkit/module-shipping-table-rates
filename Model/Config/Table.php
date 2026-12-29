<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Config;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Registry;

class Table extends Value
{
    /**
     * Use the same table parser as the checkout carrier.
     *
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param Engine $engine
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Engine $engine,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Validate every row before the new scoped configuration can be written.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        if (!is_string($this->getValue()) && $this->getValue() !== null) {
            throw new LocalizedException(__('Enter a shipping table in CSV format.'));
        }
        $csv = str_replace(["\r\n", "\r"], "\n", (string)$this->getValue());
        try {
            $this->engine->validate($csv);
        } catch (InvalidArgumentException $e) {
            throw new LocalizedException(__('Shipping table validation failed. %1', $e->getMessage()), $e);
        }
        $this->setValue($csv);
        return parent::beforeSave();
    }
}
