<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Import;

use InvalidArgumentException;

class Rejected extends InvalidArgumentException
{
    /**
     * Retain structured row errors for a download without echoing raw input.
     *
     * @param array $errors
     */
    public function __construct(public readonly array $errors)
    {
        $first = reset($errors);
        parent::__construct(sprintf('Row %d. %s', $first['row'], $first['message']));
    }
}
