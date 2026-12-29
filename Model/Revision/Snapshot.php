<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Revision;

use Closure;
use KramKit\ShippingTableRates\Model\Shipment;

class Snapshot
{
    /**
     * Bind all partitions of a shipment to one published revision or legacy table.
     *
     * @param int $id
     * @param Closure $evaluate
     */
    public function __construct(public readonly int $id, private readonly Closure $evaluate)
    {
    }

    /**
     * Return the matching services only.
     *
     * @param Shipment $shipment
     * @return array
     */
    public function quote(Shipment $shipment): array
    {
        return ($this->evaluate)($shipment, false)['methods'];
    }

    /**
     * Include candidate decisions for operators.
     *
     * @param Shipment $shipment
     * @return array
     */
    public function explain(Shipment $shipment): array
    {
        return ($this->evaluate)($shipment, true);
    }
}
