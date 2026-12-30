# Changelog

## 1.0.0 — 2026-12-30

- Publish the runtime from `v1.0.0-rc.1`. The candidate entry below records its tariff and revision changes.
- Verified Composer installation, tariff comparison and authorized publication, native quote estimates and stale revision rejection on the isolated [Magento profile](README.md). Checkout and order placement require separate acceptance.

## 1.0.0-rc.1 — 2026-12-28

- Added the Sales workspace, searchable rate grid, immutable store-view drafts, independent approval and publication permissions, and restoration through a reviewed copy.
- Added transactional imports, indexed postal lookups, named zones with exclusions, native table rate conversion and download of rejected rows.
- Added reusable shipment checks, reports with previous and proposed prices and row numbers, and draft import and comparison commands for automation.
- Added shipping classes, dimensional weight, partial waivers and configurable subtotal policies.
- Added product estimates for selected variants and options, a combined-cart mode, Hyvä layout support, service descriptions and an uncached product estimate GraphQL query.
- The module now requires a schema upgrade. Existing configured tariffs stay effective until the first publication for each store view. See the [migration and recovery guide](docs/Operations.md).

## 0.1.0-alpha.1 — 2026-12-28

- Added a disabled-by-default Magento shipping carrier with store-scoped CSV validation, multiple methods, postal masks, group filters, quantity, weight and subtotal bands.
- Added bounded pricing from fixed charges, quantity, weight and subtotal percentage.
- Added a draft comparison with row-level decisions in shipping configuration.
- Added a Luma simple-product estimator using the shared rating engine, Magento directory data and private POST responses.
- Included a sample table and unit tests. This alpha is intended for isolated evaluation.
