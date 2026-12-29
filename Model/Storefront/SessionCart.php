<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Storefront;

use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

class SessionCart
{
    /**
     * Access the current session and the read-only quote loader.
     *
     * @param Session $checkout
     * @param QuoteFactory $quotes
     * @param QuoteResource $resource
     */
    public function __construct(
        private readonly Session $checkout,
        private readonly QuoteFactory $quotes,
        private readonly QuoteResource $resource
    ) {
    }

    /**
     * Combine the current session cart and selection in a fresh quote.
     *
     * @param Quote $selected
     * @param int $customerId
     * @return Quote
     */
    public function withSelection(Quote $selected, int $customerId): Quote
    {
        $cartId = (int)$this->checkout->getQuoteId();
        if ($cartId <= 0) {
            return $selected;
        }

        // Loading through the model or checkout session can trigger a save during recollection.
        $cart = $this->quotes->create()->setStoreId($selected->getStoreId());
        $this->resource->loadActive($cart, $cartId);
        if (!$cart->getId() || (int)$cart->getCustomerId() !== $customerId
            || (int)$cart->getStoreId() !== (int)$selected->getStoreId()
        ) {
            return $selected;
        }
        $combined = $this->quotes->create()->setStoreId($selected->getStoreId());
        $combined->setCustomerId($selected->getCustomerId());
        $combined->setCustomerGroupId($selected->getCustomerGroupId());
        $combined->setCustomerIsGuest($selected->getCustomerIsGuest());
        return $combined->merge($cart)->merge($selected);
    }
}
