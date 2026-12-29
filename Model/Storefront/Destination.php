<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Storefront;

class Destination
{
    /**
     * Store the validated destination fields.
     *
     * @param string $country
     * @param string $regionCode
     * @param string $regionName
     * @param int|null $regionId
     * @param string $postcode
     */
    public function __construct(
        public readonly string $country,
        public readonly string $regionCode,
        public readonly string $regionName,
        public readonly ?int $regionId,
        public readonly string $postcode
    ) {
    }

    /**
     * Check whether additional destination information could narrow the estimate.
     *
     * @return bool
     */
    public function isPartial(): bool
    {
        return $this->regionCode === '' || $this->postcode === '';
    }
}
