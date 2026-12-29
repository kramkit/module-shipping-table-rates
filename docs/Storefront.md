# Storefront shipping estimates

Enable **Show Product Shipping Estimate** under **Stores → Configuration → Sales → Delivery Methods → KramKit Shipping Table Rates** in the intended store view. On a physical simple or configurable product page, choose the quantity, variant and any required options. Open **Estimate shipping**, choose whether to include the current cart, and enter the destination. The prices use the selected storefront currency. Checkout confirms final availability, shipping tax and price.

**This product** starts with the product and quantity shown on the page. **This product plus my current cart** adds those units to the active cart for the current store view and shopper session for calculation. If the session has no active cart for that store view, the result covers the selected product. Magento applies its totals, promotions, carrier and availability rules to an in-memory quote. The action never saves a quote, reserves stock, selects a shipping method or updates the shipping address.

The estimator supports single-choice, multiple-choice, text and native Magento date or time custom options. A file upload cannot be submitted for an estimate. The storefront block is hidden for products with file options. Configurable estimates require a complete variant selection linked to the parent product in the current website. The requested destination uses the store’s allowed countries and Magento’s localized region directory.

Luma and Hyvä use the same native JavaScript and server action. The Hyvä layout places the estimate below the main product controls. Custom layouts must keep the `product_addtocart_form` ID and the standard Magento control names. The product page HTML contains no estimated rates, destinations or cart contents. The estimate is a form-key-protected POST with a private, non-cacheable response. Changing the product or destination inputs clears the displayed estimate and aborts a pending request. Service titles and descriptions display as plain text.

## Headless storefronts

Use the uncached GraphQL field `kramkitProductShippingEstimate`. Send requests as POST to Magento’s `/graphql` endpoint. Use the standard `Store` and currency headers and the Magento customer bearer token for authenticated pricing. Magento resolves the store, website, customer and customer group. The query covers the selected product.

```graphql
query ProductShippingEstimate {
  kramkitProductShippingEstimate(
    input: {
      product_id: 42
      qty: "2"
      country: "US"
      region: "MA"
      postcode: "01001"
      variant: [{id: 93, value_id: 52}]
      options: [{id: 16, text: "Studio"}]
    }
  ) {
    incomplete
    methods {
      code
      title
      description
      price
      amount
      currency
    }
  }
}
```

Use the configurable attribute and value IDs from the selected product. Omit `variant` for simple products. For each custom option, supply the option ID and one of `text`, `value_id`, `value_ids` or `date`. Dates accept the same date and time components as Magento’s product controls. Omit `options` when the product has no selected custom options. Keep quantities in decimal format and postal codes as strings to preserve leading zeros. The method `code` is the service code within the KramKit carrier. The localized `price` is ready for display. `amount` is the rounded numeric value in `currency`. When the method list is empty and `incomplete` is true, prompt the shopper to complete the destination.

## Verification

Use matching selected products, quantities, currency, customer group and destinations when comparing GraphQL and the product page to Magento’s cart shipping estimates. Exercise product-only and combined mode with a nonempty cart, a signed-out session, a signed-in customer with a distinct group, and a second store view. Check each layout by keyboard and on a narrow viewport. Change quantity, variant and destination while delaying the response. Confirm the estimate clears and the cart’s items, coupon and selected shipping address remain the same after each estimate.
