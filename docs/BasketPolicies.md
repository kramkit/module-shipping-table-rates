# Basket pricing policies

Configure basket pricing per store view under **Stores > Configuration > Sales > Delivery Methods > KramKit Shipping Table Rates & Estimator**. By default, the carrier uses Magento's package quantity and weight, discounted package value, and address-level free shipping. Rules continue to match independently per shipping method. The carrier reads the customer group from the quote, including group `0` for guests. Use `*` in the tariff to match all groups.

## Dimensional weight

Create decimal product attributes for length, width, and height. Assign them to the applicable attribute sets and enter positive dimensions in one unit. Set the three attribute codes and choose centimeters, millimeters, or inches. The carrier converts volume to cubic centimeters and divides by the configured cubic centimeters per kilogram. It converts that result to the store's Magento weight unit and uses the greater of actual and dimensional weight for each physical unit. Packaged dimensions should include the item's own packaging. The carrier sums billable item weights for tariff matching.

Choose **Use Actual Weight for That Item** to use the product's actual weight when any dimension is unavailable, zero, or invalid. Choose **Withhold This Carrier** when the tariff requires complete dimensions. Configure the divisor specified by the tariff. For a divisor of 5,000, a 50 × 30 × 20 cm item has a dimensional weight of 6 kg. Its billable weight is 6 kg when the actual weight is 3 kg.

Simple products and independent items from grouped products use their own measurements. Configurable products use the selected variant's measurements. Bundles shipped together use the bundle product measurements. Bundles shipped separately use component measurements. A fixed bundle weight is apportioned to physical components by quantity.

## Shipping classes and freight

Create a text product attribute such as `shipping_class`. Set its code in **Shipping Class Attribute**. A blank product value uses the required `default` class. A product with an undefined class withholds this carrier for the shipment. Class values follow the same product, variant, and component selection as dimensional attributes.

Enter one rule per line using the method codes from the table. The following rules allow two parcel services for standard products and reserve bulky products for freight. A mixed basket can use freight because both classes allow it.

```text
default=ground,express,freight
oversize=freight
```

Set `default=*` to allow every tariff method for the default class. Select **Rate Entire Shipment** to apply a method once to the whole basket. Select **Sum Class Rates** to rate each class separately and add the amounts. Select **Use Highest Class Rate** to charge the highest class amount. Every physical class must support the offered method and have a matching rate when it is priced separately. Classes control rating and eligibility within one address. Magento still presents one method for the address.

## Subtotal and promotions

- **Merchandise Subtotal Tax Basis** defaults to Magento's package value. The explicit tax-inclusive and tax-exclusive modes use Magento's merchandise row values in base currency. When tax is calculated after discounts and the configured discount and subtotal tax bases differ, the carrier apportions the recorded discount by the row's tax-inclusive to tax-exclusive ratio. This shipping threshold basis can differ from final tax rounding or amounts added by later collectors.
- **Merchandise Discounts in Subtotal** controls whether applied Magento merchandise discounts, including coupons, reduce the rating subtotal. Product prices already reflect applicable catalog pricing. Shipping discounts and payment fees are outside the merchandise subtotal.
- **Virtual Merchandise in Subtotal** controls whether priced virtual rows contribute value. Virtual products carry no shipping quantity, weight, or class. With per-class pricing, their value is counted once in the `default` partition if it exists, otherwise in the first physical class by code. For a fixed-price bundle, Magento assigns the price to the parent, so a bundle with physical components keeps its full price. A fixed price for a separately shipped bundle is allocated by physical component quantity.
- **Exclude Free Units from Shipping Fees** is off by default. Enable it to rerate an otherwise eligible method using its chargeable quantity, weight, and subtotal. Free quantities are removed proportionally from their merchandise lines. A method that matches the original shipment still needs a matching chargeable rate after the adjustment. An entirely free eligible shipment, or an entirely free eligible class with per-class pricing, is waived.
- **Methods Eligible for Magento Free Shipping** accepts the rate-table method codes, such as `ground`. Leave it blank to allow every method eligible for a Magento waiver. When Magento supplies a selected method for an item or promotion, the waiver applies to that full carrier and method code. A bounded item promotion retains its quantity limit even when Magento marks its address as free.

## Check your configuration

Use an isolated store and known products to compare a regular parcel, a freight-only item, a mixed shipment, a virtual and shippable combination, and a basket with a bounded free-shipping promotion. Test just below and at each weight and subtotal threshold. Confirm a selected simple variant uses its own measurements and class. Ensure the isolated rate table includes all lower bands required by partial waivers.

Programmatic acceptance tests can call `Model\Basket\Calculator::explain()` with a synthetic Magento rate request, store ID, and rate-book snapshot. It returns the customer group, effective overrides, aggregate partition inputs, weight source counts, method eligibility and row selections, and quantities used after waivers. The Admin tariff comparison accepts prepared package totals. Use Magento quote fixtures for diagnostics that depend on actual product and cart data.
