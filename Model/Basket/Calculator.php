<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Basket;

use Closure;
use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Carrier;
use KramKit\ShippingTableRates\Model\Revision\Snapshot;
use KramKit\ShippingTableRates\Model\Shipment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Store\Model\ScopeInterface;

class Calculator
{
    /**
     * Initialize scoped policy loading and quote-item normalization.
     *
     * @param ScopeConfigInterface $config
     * @param Lines $lines
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Lines $lines
    ) {
    }

    /**
     * Rate one shipping address using a single immutable table snapshot.
     *
     * @param RateRequest $request
     * @param int $store
     * @param Snapshot $snapshot
     * @return array
     */
    public function explain(RateRequest $request, int $store, Snapshot $snapshot): array
    {
        $settings = [];
        foreach (array_keys(Policy::DEFAULTS) as $field) {
            $value = $this->config->getValue(Policy::PREFIX . $field, ScopeInterface::SCOPE_STORE, $store);
            if ($value !== null) {
                $settings[$field] = trim((string)$value);
            }
        }
        $policy = new Policy($settings);
        $items = $request->getAllItems() ?: [];
        $group = null;
        $requestFree = (bool)$request->getFreeShipping();
        $targets = [];
        $partialMarker = false;
        foreach ($items as $item) {
            $quote = $item->getQuote();
            if ($group === null && $quote && $quote->getCustomerGroupId() !== null) {
                $group = (int)$quote->getCustomerGroupId();
            }
            $free = $item->getFreeShipping();
            if ($free && $item->getFreeShippingMethod()) {
                $targets[(string)$item->getFreeShippingMethod()] = true;
            }
            if (is_numeric($free) && (float)$free > 0) {
                $qty = $item->getQty();
                $partialMarker = $partialMarker || !is_numeric($qty) || (float)$free < (float)$qty;
            }
        }

        $facts = ['lines' => [], 'virtual' => 0.0];
        if ($policy->rateLines()) {
            try {
                $facts = $this->lines->collect($items, $store, $policy);
            } catch (InvalidArgumentException $exception) {
                return ['methods' => [], 'reason' => $exception->getMessage()];
            }
            if (!$facts['lines']) {
                return ['methods' => [], 'reason' => 'No physical shipping units.'];
            }
        }

        $origin = [
            (string)$request->getDestCountryId(),
            (string)$request->getDestRegionCode(),
            (string)$request->getDestPostcode(),
        ];
        try {
            $parts = $this->partition($request, $policy, $facts['lines'], $facts['virtual']);
            $shipments = array_map(
                fn(array $part): Shipment => $this->shipment($origin, $group, $part['total']),
                $parts
            );
        } catch (InvalidArgumentException $exception) {
            return ['methods' => [], 'reason' => $exception->getMessage()];
        }
        $allowed = null;
        $globalFree = $requestFree && ($facts['lines']
            ? $this->canWaiveWholeShipment($facts['lines'])
            : (!$targets && !$partialMarker));
        $partialFree = $policy->get('partial_free') === '1';
        $amounts = [];
        $matched = [];
        $cache = [];
        $lookup = function (array $total) use ($origin, $group, $snapshot, &$cache): array {
            try {
                $shipment = $this->shipment($origin, $group, $total);
            } catch (InvalidArgumentException) {
                return [];
            }
            return $this->lookup($snapshot, $shipment, $cache);
        };
        foreach ($parts as $class => $part) {
            $quotes = $this->lookup($snapshot, $shipments[$class], $cache);
            $matched[$class] = array_keys($quotes);
            foreach (array_unique(array_column($part['lines'], 'class')) as $lineClass) {
                if ($policy->classes[$lineClass] !== ['*']) {
                    $quotes = array_intersect_key($quotes, array_fill_keys($policy->classes[$lineClass], true));
                }
            }
            $amounts[$class] = $quotes;
            $allowed = $allowed === null ? $quotes : array_intersect_key($allowed, $quotes);
        }

        $results = [];
        $trace = [];
        $takeMaximum = $policy->get('class_aggregation') === 'max';
        foreach ($allowed ?? [] as $method => $rate) {
            $price = $cost = '0.00';
            $canWaive = !$policy->freeMethods || in_array($method, $policy->freeMethods, true);
            $targetedFull = $canWaive && $requestFree && !$globalFree && ($facts['lines']
                ? $this->fullyWaived($facts['lines'], $method)
                : (!$partialMarker && count($targets) === 1 && isset($targets[Carrier::CODE . '_' . $method])));
            $fullWaiver = $canWaive && $globalFree ? 'shipment' : ($targetedFull ? 'method' : '');
            foreach ($parts as $class => $part) {
                $initialRate = $amounts[$class][$method];
                $decision = $this->ratePart(
                    $part,
                    $initialRate,
                    $method,
                    $fullWaiver,
                    $canWaive && $partialFree,
                    $lookup
                );
                $trace[$method][$class] = $decision;
                if (!isset($decision['price'])) {
                    continue 2;
                }
                $amount = $decision['price'];
                $classCost = $decision['waiver'] === 'method' ? $initialRate['price'] : $amount;
                $price = $this->aggregate($price, $amount, $takeMaximum);
                $cost = $this->aggregate($cost, $classCost, $takeMaximum);
            }
            $results[$method] = array_replace($rate, ['price' => $price, 'cost' => $cost]);
        }

        return [
            'methods' => $results,
            'group' => $group,
            'policy' => $settings,
            'partitions' => array_map(static fn(array $part): array => [
                'total' => $part['total'],
                'weights' => array_count_values(array_column($part['lines'], 'weightSource')),
                'classes' => array_values(array_unique(array_column($part['lines'], 'class'))),
            ], $parts),
            'matched' => $matched,
            'eligible' => array_map('array_keys', $amounts),
            'trace' => $trace,
        ];
    }

    /**
     * Apply shipping waivers to one already eligible method and partition.
     *
     * @param array $part
     * @param array $initialRate
     * @param string $method
     * @param string $fullWaiver
     * @param bool $partialFree
     * @param Closure $lookup
     * @return array
     */
    private function ratePart(
        array $part,
        array $initialRate,
        string $method,
        string $fullWaiver,
        bool $partialFree,
        Closure $lookup
    ): array {
        $charged = $part['total'];
        $rate = $initialRate;
        $waiver = $fullWaiver;
        if ($partialFree && $this->fullyWaived($part['lines'], $method) && $waiver === '') {
            $waiver = 'method';
        }
        if ($waiver !== '') {
            $rate['price'] = '0.00';
            $charged = ['qty' => 0.0, 'weight' => 0.0, 'subtotal' => 0.0];
        } elseif ($partialFree) {
            $charged = $this->chargeable($charged, $part['lines'], $method);
            if ($charged !== $part['total']) {
                $waiver = 'items';
                $rate = $lookup($charged)[$method] ?? null;
                if ($rate === null) {
                    return ['reason' => 'No matching chargeable rate.', 'charged' => $charged];
                }
            }
        }
        return ['row' => $rate['row'], 'charged' => $charged, 'price' => $rate['price'], 'waiver' => $waiver];
    }

    /**
     * Detect when item-level limits prevent treating Magento's address flag as a full waiver.
     *
     * @param list<Line> $lines
     * @return bool
     */
    private function canWaiveWholeShipment(array $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->freeQty > 0 && ($line->freeMethod !== '' || $line->freeQty < $line->qty)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check whether a single method covers the free quantity of every item.
     *
     * @param list<Line> $lines
     * @param string $method
     * @return bool
     */
    private function fullyWaived(array $lines, string $method): bool
    {
        foreach ($lines as $line) {
            if ($line->freeQty < $line->qty || !$this->appliesToMethod($line, $method)) {
                return false;
            }
        }
        return (bool)$lines;
    }

    /**
     * Build a shipment for the entire address or for each physical class.
     *
     * @param RateRequest $request
     * @param Policy $policy
     * @param list<Line> $lines
     * @param float $virtual
     * @return array
     */
    private function partition(RateRequest $request, Policy $policy, array $lines, float $virtual): array
    {
        $classAggregation = $policy->get('class_attribute') !== '' && $policy->get('class_aggregation') !== 'whole';
        $classes = ['whole' => []];
        if ($classAggregation) {
            $classes = [];
        }
        foreach ($lines as $line) {
            $classes[$classAggregation ? $line->class : 'whole'][] = $line;
        }
        ksort($classes);
        // A virtual line can contribute value but never creates its own shipment or shipping class.
        $virtualClass = isset($classes['default']) ? 'default' : array_key_first($classes);
        $parts = [];
        foreach ($classes as $class => $classLines) {
            $useNativeValue = !$classAggregation && $policy->get('subtotal_basis') === 'native'
                && $policy->get('virtual_subtotal') === 'include';
            $subtotal = $useNativeValue
                ? $this->nativeValue($request, $policy)
                : array_sum(array_column($classLines, 'subtotal')) + ($class === $virtualClass ? $virtual : 0.0);
            $qty = $classAggregation
                ? array_sum(array_column($classLines, 'qty'))
                : $this->numeric($request->getPackageQty());
            $weight = $classAggregation || $policy->get('dimensional') === '1'
                ? array_sum(array_column($classLines, 'weight'))
                : $this->numeric($request->getPackageWeight());
            $parts[$class] = [
                'lines' => $classLines,
                'total' => ['qty' => $qty, 'weight' => $weight, 'subtotal' => $subtotal],
            ];
        }
        return $parts;
    }

    /**
     * Keep Magento's package basis for the default whole-basket mode.
     *
     * @param RateRequest $request
     * @param Policy $policy
     * @return float
     */
    private function nativeValue(RateRequest $request, Policy $policy): float
    {
        $value = $policy->get('discount_basis') === 'after' ? $request->getPackageValueWithDiscount() : null;
        return $this->numeric($value ?? $request->getPackageValue());
    }

    /**
     * Remove the free share of quantity, weight and merchandise value from each line.
     *
     * @param array $total
     * @param list<Line> $lines
     * @param string $method
     * @return array
     */
    private function chargeable(array $total, array $lines, string $method): array
    {
        foreach ($lines as $line) {
            if ($line->freeQty <= 0 || !$this->appliesToMethod($line, $method)) {
                continue;
            }
            $share = $line->freeQty / $line->qty;
            $total['qty'] = max(0.0, $total['qty'] - $line->freeQty);
            $total['weight'] = max(0.0, $total['weight'] - $line->weight * $share);
            $total['subtotal'] = max(0.0, $total['subtotal'] - $line->subtotal * $share);
        }
        return $total;
    }

    /**
     * Match an item waiver against Magento's complete carrier and method code.
     *
     * @param Line $line
     * @param string $method
     * @return bool
     */
    private function appliesToMethod(Line $line, string $method): bool
    {
        return $line->freeMethod === '' || $line->freeMethod === Carrier::CODE . '_' . $method;
    }

    /**
     * Validate a native rate request amount before converting it.
     *
     * @param mixed $value
     * @return float
     */
    private function numeric(mixed $value): float
    {
        if (!is_numeric($value) || !is_finite((float)$value)) {
            throw new InvalidArgumentException('Invalid shipping request totals.');
        }
        return (float)$value;
    }

    /**
     * Map package inputs to the decimal precision used by rate tables.
     *
     * @param array $destination
     * @param int|null $group
     * @param array $total
     * @return Shipment
     */
    private function shipment(array $destination, ?int $group, array $total): Shipment
    {
        [$country, $region, $postcode] = $destination;
        return new Shipment(
            $country,
            $region,
            $postcode,
            number_format($total['weight'], 4, '.', ''),
            number_format($total['qty'], 4, '.', ''),
            number_format($total['subtotal'], 4, '.', ''),
            $group
        );
    }

    /**
     * Share rate decisions for identical inputs within a shipping address.
     *
     * @param Snapshot $snapshot
     * @param Shipment $shipment
     * @param array $cache
     * @return array
     */
    private function lookup(Snapshot $snapshot, Shipment $shipment, array &$cache): array
    {
        $key = $shipment->weight . ':' . $shipment->qty . ':' . $shipment->subtotal;
        return $cache[$key] ??= $snapshot->quote($shipment);
    }

    /**
     * Combine the already rounded base-currency prices of shipping classes.
     *
     * @param string $total
     * @param string $amount
     * @param bool $maximum
     * @return string
     */
    private function aggregate(string $total, string $amount, bool $maximum): string
    {
        if ($maximum) {
            return bccomp($total, $amount, 2) >= 0 ? $total : $amount;
        }
        return bcadd($total, $amount, 2);
    }
}
