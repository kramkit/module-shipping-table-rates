<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit\Storefront;

use KramKit\ShippingTableRates\Model\Storefront\SessionCart;
use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\TestCase;

class SessionCartTest extends TestCase
{
    public function testMissingCartDoesNotLoadOrCreateAnything(): void
    {
        $checkout = $this->checkout(0);
        $quotes = $this->createMock(QuoteFactory::class);
        $quotes->expects(self::never())->method('create');
        $resource = $this->createMock(QuoteResource::class);
        $resource->expects(self::never())->method('loadActive');
        $selected = $this->createStub(Quote::class);

        self::assertSame($selected, (new SessionCart($checkout, $quotes, $resource))->withSelection($selected, 0));
    }

    public function testOnlyTheSessionCustomersCartIsMerged(): void
    {
        $checkout = $this->checkout(8);
        $selected = $this->quote(5, 17);
        $otherCart = $this->quote(5, 31, 8);
        $quotes = $this->createMock(QuoteFactory::class);
        $quotes->expects(self::once())->method('create')->willReturn($otherCart);
        $resource = $this->createMock(QuoteResource::class);
        $resource->expects(self::once())->method('loadActive')->with($otherCart, 8)->willReturnSelf();

        self::assertSame($selected, (new SessionCart($checkout, $quotes, $resource))->withSelection($selected, 17));
    }

    public function testDoesNotMixStoreViewsForTheSameCustomer(): void
    {
        $checkout = $this->checkout(8);
        $selected = $this->quote(5, 17);
        $otherCart = $this->quote(5, 17, 8);
        $quotes = $this->createMock(QuoteFactory::class);
        $quotes->expects(self::once())->method('create')->willReturn($otherCart);
        $resource = $this->createMock(QuoteResource::class);
        $resource->expects(self::once())->method('loadActive')->willReturnCallback(
            static function (Quote $cart) use ($resource): QuoteResource {
                $cart->setStoreId(6);
                return $resource;
            }
        );

        self::assertSame($selected, (new SessionCart($checkout, $quotes, $resource))->withSelection($selected, 17));
    }

    public function testMergesBothSelectionsIntoAnUnpersistedQuoteAtTheCurrentStore(): void
    {
        $checkout = $this->checkout(8);
        $selected = $this->quote(5, 17);
        $selected->setCustomerGroupId(9);
        $cart = $this->quote(5, 17, 8);
        $combined = $this->quote(5, 0);
        $quotes = $this->createMock(QuoteFactory::class);
        $quotes->expects(self::exactly(2))->method('create')->willReturnOnConsecutiveCalls($cart, $combined);
        $resource = $this->createMock(QuoteResource::class);
        $resource->expects(self::once())->method('loadActive')->with($cart, 8)->willReturnSelf();
        $resource->expects(self::never())->method('save');
        $merged = [];
        $combined->expects(self::exactly(2))->method('merge')->willReturnCallback(
            static function (Quote $quote) use ($combined, &$merged): Quote {
                $merged[] = $quote;
                return $combined;
            }
        );

        $result = (new SessionCart($checkout, $quotes, $resource))->withSelection($selected, 17);

        self::assertSame([$cart, $selected], $merged);
        self::assertSame($combined, $result);
        self::assertNull($result->getId());
        self::assertSame(17, $result->getCustomerId());
        self::assertSame(9, $result->getCustomerGroupId());
    }

    private function checkout(int $quoteId): Session
    {
        $checkout = $this->createMock(Session::class);
        $checkout->method('getQuoteId')->willReturn($quoteId);
        $checkout->expects(self::never())->method('getQuote');
        $checkout->expects(self::never())->method('setQuoteId');
        return $checkout;
    }

    private function quote(int $storeId, int $customerId, ?int $id = null): Quote
    {
        $quote = $this->createPartialMock(Quote::class, ['merge', 'save', 'loadActive']);
        $quote->expects(self::never())->method('save');
        $quote->expects(self::never())->method('loadActive');
        $quote->setIdFieldName('entity_id');
        $quote->setId($id);
        $quote->setStoreId($storeId);
        $quote->setCustomerId($customerId);
        return $quote;
    }
}
