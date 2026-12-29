<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Basket;

class Line
{
    /**
     * Carry one physical quote item's pricing inputs.
     *
     * @param string $class
     * @param float $qty
     * @param float $weight
     * @param float $subtotal
     * @param string $weightSource
     * @param float $freeQty
     * @param string $freeMethod
     */
    public function __construct(
        public readonly string $class,
        public readonly float $qty,
        public readonly float $weight,
        public readonly float $subtotal,
        public readonly string $weightSource,
        public readonly float $freeQty,
        public readonly string $freeMethod
    ) {
    }
}
