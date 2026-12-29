# Shipping rate operations

[Installation and rate columns](../README.md) · [Product estimates](Storefront.md) · [Basket policies](BasketPolicies.md)

## Assign access

Under **System → Permissions → User Roles**, open the Sales operations permissions. Give each workspace user **View Shipping Rates**. Add **Create Shipping Rate Drafts** for importing, editing and copying, **Approve Shipping Rates** for review, or **Publish Shipping Rates** for activation. The permissions can belong to separate roles. A person with all permissions can perform all three steps. The workspace covers active storefront views across the installation. Grant access only to operators responsible for those views. Magento delivery configuration and shell access are separate administrative privileges.

## Migrate an existing tariff

1. Export the current rates, record the store view, base currency, weight unit, tax rules and promotion behavior, and keep the old carrier working while preparing the replacement. Create synthetic examples for each important route, boundary and special contract.
2. For an existing KramKit configuration, open the store view in **Sales → Shipping Rates**. The working table starts from the inherited configuration until a revision is published. Preserve that source before editing. For a standard Magento export, use the native format for weight, order subtotal or item count, choose a stable method code and label, then import. A file import replaces the working rate grid. Combine multiple services by adding rows or by combining converted exports under a single header.
3. Native imports require the unmodified en_US five-column header and two- or three-letter country codes from Magento Directory. Region values must be Magento region codes. Each threshold is inclusive until the next threshold for that destination. More specific country, region and postal rules take precedence in that order. A five-digit US ZIP creates an additional nine-digit range for ZIP+4. An explicit nine-digit rate takes precedence over that expansion. Verify other hyphenated postcodes and local formatting manually. The rate engine normalizes spaces and hyphens. Missing destination fields can withhold a service where native Magento would quote a broad fallback.
4. Select the intended merchandise basis and review virtual items, partial free shipping, discounts and dimensional units. Validate the resulting package values in checkout. A native CSV contains rates, without the carrier's configuration, tax settings or exclusions.
5. Save, compare, approve and publish on staging. Check actual Magento method IDs such as `kramkitrates_ground` in restrictions, checkout customizations and delivery calendars. Arrange the switch between carriers to avoid duplicate delivery methods. Saving a draft never turns the carrier on.

## Zones and exceptions

Paste [zones.csv](../examples/zones.csv) into **Zone definitions**. For the example below, use the header from [rates.csv](../examples/rates.csv). The sample zone named `mainland` covers the US with the two explicit regional exceptions in the file. The second row assigns an independent fee to Alaska.

```csv
ground,Ground,@mainland,*,*,*,0,25,,,,,5,0,0.50,0,,,0
ground,Ground,US,AK,*,*,0,25,,,,,16,0,1,0,,,0
```

A zone needs at least one inclusion. Set `exclude` to 1 for each exception, up to 100 per zone. Use a lowercase zone name beginning with a letter, up to 32 letters, digits or underscores. Set the rate's region and postcode to * when referencing a zone. An exclusion removes destinations only from that zone. Separate rows can still deliver there. Equal-priority overlaps for one service block the import. A broader higher-priority row can shadow a lower row and trigger a warning.

## Review and recover

Use **Test scenarios** for repeatable synthetic checks. Each unique name in [scenarios.csv](../examples/scenarios.csv) represents one shipment. Enter the weight, quantity, subtotal, customer group and a 0 or 1 free-shipping flag. A blank group represents an unknown group. Set `expected_method` to require a service. A blank service lets the price ceiling apply to every available service. A blank `max_price` removes that ceiling. Require a service when an uncovered route must block approval.

The report counts service results by added, lost, unchanged, increased, decreased or unavailable. A route with no matching service appears even when both revisions lack coverage. Follow the old and new row numbers to inspect the price formula or a boundary change. Check newly free rates even when a price ceiling passes. The report shows up to 200 warnings and up to 30,000 service results. The approval check reruns the saved suite and requires at least one scenario with zero failed expectations across the entire suite. Other changes require operator judgment. Review CSV exports with postal and text columns treated as text.

Each draft contains a snapshot of rates, zones and scenarios, plus the generation it was prepared against. Approval leaves checkout unchanged. Publishing advances the store's active pointer inside a database transaction. A running shipment keeps its original snapshot. A stale draft or approval must be copied and reviewed against the new active version. Delivery configuration, catalog data, promotions and third-party rules remain independent of tariff history.

For a price incident, select a prior publication in **Revision history**, choose **Restore as draft**, inspect differences and repeat approval and publication. Check both new and existing carts, forcing shipping totals to recalculate. Magento may retain rates already collected on an existing quote until the next collection. For an urgent shutdown, disable this carrier at the affected scope, refresh caches and confirm a working alternative. Preserve revision data when rolling back code. A pre-revision release can only read the fallback table.

## Automate validation

Use absolute local file paths from the Magento host. The following example assumes a store code of `luma`, a returned generation of 0, then a returned draft ID of 1. Substitute the values actually printed by the two commands.

```sh
php bin/magento kramkit:shipping:import --store=luma --status
samples="$PWD/app/code/KramKit/ShippingTableRates/examples"
php bin/magento kramkit:shipping:import --store=luma --generation=0 --label="First tariff" \
    --file="$samples/rates.csv" --zones="$samples/zones.csv" --scenarios="$samples/scenarios.csv"
php bin/magento kramkit:shipping:compare --store=luma --revision=1 --format=json
php bin/magento kramkit:shipping:compare --store=luma --revision=1 --format=csv \
    --fail-on-loss --fail-on-free > changes.csv
```

The default format for import is `kramkit`. Native adapters use `--format=weight`, `--format=price` or `--format=qty` with `--method=ground --title=Ground`. A successful import records CLI as the draft author. The commands cannot approve or publish. The comparison returns exit 0 for passing checks, 1 for empty or failed checks or enabled change guards, and 2 for rejected input. Infrastructure failures can also produce a nonzero exit. Treat an incomplete report as a failure. A first comparison against an empty table may flag intentional free services.

## Troubleshooting

| Symptom | Action |
|---|---|
| Invalid file or missing rows | Retain the exact header, UTF-8 encoding and one physical line per record. Use the rejected-row download. Correct the indicated line and any other row named in the message. A rejected transaction leaves the prior revision intact. |
| Large web import fails | Check web server and PHP POST limits, request timeouts and MySQL packet limits. URL-encoded requests can exceed the file size. Prefer the CLI for large files. After a timeout, reload the history before retrying. |
| Large or overlapping table rejected | Stay within 12 MiB of source, 100,000 expanded rows, 200 service codes and 48 MiB of normalized rule data. Split overly broad areas. Conflict detection stops beyond 1.5 million candidate intersections for one method. Use repeated local benchmarks for your data distribution. |
| A method is missing | Check country and region codes, leading zeros, complete address, group, upper limits and zone exclusions. Then check available shipping classes, dimensional policy, free-unit rerating, checkout restrictions and shipping calendar settings. |
| The estimate differs from checkout | Match store, currency, selected options, quantity, active cart, discounts, applied coupons, complete address and tax display. Compare base charges before shipping tax and recalculate checkout totals. |
| A published change is invisible | Check the selected store view, enabled flag and active revision. A configured fallback is ignored after the first publication. Refresh configuration after changing policy fields. A current tariff lookup reads the active pointer directly. |
