<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Storefront;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Postcode;
use Magento\Directory\Model\AllowedCountries;
use Magento\Directory\Model\ResourceModel\Region\CollectionFactory;
use Magento\Store\Model\ScopeInterface;

class Directory
{
    /**
     * Use the current store permission and country directory services.
     *
     * @param AllowedCountries $countries
     * @param CollectionFactory $regionCollections
     */
    public function __construct(
        private readonly AllowedCountries $countries,
        private readonly CollectionFactory $regionCollections
    ) {
    }

    /**
     * Return the directory entries for an allowed shipping country.
     *
     * @param string $country
     * @param int $storeId
     * @return list<array{id: int, code: string, name: string}>
     */
    public function regions(string $country, int $storeId): array
    {
        if (!preg_match('/^[A-Z]{2}$/D', $country)
            || !in_array($country, $this->countries->getAllowedCountries(ScopeInterface::SCOPE_STORE, $storeId), true)
        ) {
            throw new InvalidArgumentException();
        }

        $regions = [];
        foreach ($this->regionCollections->create()->addCountryFilter($country) as $region) {
            $regions[] = [
                'id' => (int)$region->getId(),
                'code' => (string)$region->getCode(),
                'name' => (string)$region->getName(),
            ];
        }
        return $regions;
    }

    /**
     * Resolve a region code against the country directory when the country has entries.
     *
     * @param string $country
     * @param string $region
     * @param string $postcode
     * @param int $storeId
     * @return Destination
     */
    public function destination(string $country, string $region, string $postcode, int $storeId): Destination
    {
        $country = strtoupper(trim($country));
        $region = trim($region);
        $postcode = strtoupper(trim($postcode));
        $normalizedPostcode = str_replace(Postcode::SEPARATORS, '', $postcode);
        if (strlen($postcode) > 32
            || !preg_match('/^[A-Z0-9]*$/D', $normalizedPostcode)
            || !preg_match('/^[\p{L}\p{N} ._-]{0,32}$/uD', $region)
        ) {
            throw new InvalidArgumentException();
        }

        $postcode = $normalizedPostcode === '' ? '' : $postcode;
        $regions = $this->regions($country, $storeId);
        foreach ($regions as $entry) {
            if (strcasecmp($region, $entry['code']) === 0) {
                return new Destination($country, $entry['code'], $entry['name'], $entry['id'], $postcode);
            }
        }
        if ($region !== '' && $regions) {
            throw new InvalidArgumentException();
        }
        return new Destination($country, $region, $region, null, $postcode);
    }
}
