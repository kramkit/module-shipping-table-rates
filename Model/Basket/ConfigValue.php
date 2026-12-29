<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Basket;

use InvalidArgumentException;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class ConfigValue extends Value
{
    /**
     * Validate the field value before saving it at any configuration scope.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $input = $this->getValue();
        if ($input !== null && !is_scalar($input)) {
            throw new LocalizedException(__('Enter a text value for this shipping policy.'));
        }
        $value = trim((string)$input);
        try {
            $field = substr((string)$this->getPath(), strlen(Policy::PREFIX));
            new Policy([$field => $value]);
        } catch (InvalidArgumentException $exception) {
            throw new LocalizedException(__('Invalid shipping policy. %1', $exception->getMessage()), $exception);
        }
        $this->setValue($value);
        return parent::beforeSave();
    }
}
