# KramKit Shipping Table Rates & Estimator

> [Guided demo](https://kramkit.com/extensions/shipping-table-rates/#demo) · [Screenshots](https://kramkit.com/extensions/shipping-table-rates/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/shipping-table-rates/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=shipping-table-rates)

**1.0.0 · Magento Open Source**

Run a shipping tariff locally in Magento. Import a spreadsheet, compare prices and coverage against the active revision, and publish after review. Shoppers can estimate a selected product alone or with their current cart. Each checkout shipment uses one version of the tariff, including when a merchant publishes a replacement during calculation.

[Operations and CLI](docs/Operations.md) · [Basket pricing](docs/BasketPolicies.md) · [Storefront and GraphQL](docs/Storefront.md) · [Changes](CHANGELOG.md) · [License](LICENSE)

## Install or upgrade

The Composer acceptance profile used Magento Open Source 2.4.8-p5, PHP 8.4.29, `magento/magento-jwt-framework:2.0.3`, and Adobe Community Edition security patches from July through revised October 2026 with the separate VULN-39341 hotfix. See Adobe's [patch verification guidance](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-50927) and [hotfix instructions](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146). Keep Composer security checks enabled. Install on the configured profile with `composer require kramkit/module-shipping-table-rates:1.0.0`, then run the Magento deployment steps below.

The isolated fixture verified four import comparisons, authorized Admin approval and publication, and native quote estimates for Massachusetts, Alaska and Canada, including the free-shipping boundary. The stale revision request was rejected. Verify checkout, order placement and your store's tax and delivery policies independently.

The carrier starts disabled. Install KramKit Core and the dependencies in [composer.json](composer.json) first. Use the PHP release supported by your Magento version, with BCMath and mbstring. Local verification used Magento Open Source 2.4.9, PHP 8.4, MySQL 8.4, Luma and Hyvä. Verify your Magento patch level, tax setup, extensions and theme before enabling the carrier for customers.

1. Back up the database, configuration and previous module code. Extract the archive into an empty `app/code/KramKit/ShippingTableRates` directory with `registration.php` directly inside. For an upgrade, replace the prior module files in the new release directory. Avoid installing the same module twice through Composer and `app/code`.
2. Use your regular Magento deployment procedure. On a disposable development installation with all dependencies enabled, run the following from the Magento root.

```sh
php bin/magento module:enable KramKit_ShippingTableRates
php bin/magento setup:upgrade
php bin/magento cache:clean config layout block_html full_page
```

3. For a production-mode staging build include `php bin/magento setup:di:compile` and `php bin/magento setup:static-content:deploy en_US` with the required locales. Refresh Admin permissions and sign back in.
4. The upgrade adds `kramkit_rate_revision`, `kramkit_rate_rule` and `kramkit_rate_live`. Existing `carriers/kramkitrates` settings remain readable. No automatic publication, scheduled job or external service is required. The first publication for a store view supersedes its inherited fallback. Back up the fallback before that step.

## Verify a tariff on staging

1. Open **Sales → Shipping Rates**. Select one test store view and import [rates.csv](examples/rates.csv) using the KramKit format. Load the example scenarios or paste [scenarios.csv](examples/scenarios.csv). Use synthetic test data only.
2. Name the draft and choose **Save draft**. Select **Compare with active rates**. For the local parcel in Massachusetts, expect Ground 6.00, Express 14.50 and Local delivery 3.00. At a subtotal of 75, Ground becomes free. For the Alaska scenario it costs 18.00.
3. Review any new free services, service losses, price changes and missing coverage. Select **Approve revision** and then **Publish revision** on the test store. For a second draft, change the Ground base in row 2 from 5 to 6. Only the local parcel's Ground charge should increase from 6.00 to 7.00 across the four example scenarios.
4. In **Stores → Configuration → Sales → Delivery Methods → KramKit Shipping Table Rates & Estimator**, enable the carrier and product estimates in the intended store view. Refresh invalidated caches. Confirm the settings for delivery classes, weight, currency and discounts.
5. Visit a saleable simple or configurable product, complete its options and choose **Estimate shipping**. Compare both modes with a cart containing the corresponding items. Verify all offered services, including unavailable destinations and a free-delivery threshold.

The configuration page retains the fallback editor and its single-package preview. That preview compares the open field with its initial value. Use **Sales → Shipping Rates** for active revision comparisons, approval and recovery.

## CSV contract

Use the exact [header and column order](examples/rates.csv). One UTF-8 record per line, up to 100,000 expanded rate rows, 1,024 bytes per record and 12 MiB per rate file. Each zone or scenario library accepts up to 1,000 records and 256 KiB. A UTF-8 BOM and CRLF are accepted. Use comma separators, double quotes for labels containing commas, a decimal point and up to four fractional digits. Preserve postal codes as text in spreadsheets. Blank lines count toward the reported line number. A saved revision requires at least one valid rate. The optional fallback field accepts a smaller table of up to 500 rows and 60,000 bytes.

| Column | Meaning |
|---|---|
| `method`, `title` | Stable method code starting with a lowercase letter, up to 32 lowercase letters, digits or underscores. Use one plain title per code, up to 80 characters. A store view can supply a localized table. |
| `country`, `region` | Two-letter country code or *, and the Magento region code or *. For a named zone, enter `@mainland` with * for both region and postcode. A blank region is unrestricted. Use store directory codes. Configuration validates their shape, not their existence. |
| `postcode` | Exact, prefix such as K1A*, inclusive equal-width numeric interval such as 01000..01999, or * for any. A blank cell is unrestricted. Spaces and hyphens are ignored in literal codes, and matching is case-insensitive. |
| `group` | Numeric Magento customer group ID. Guest is 0. Blank or * accepts all. A request with no known group cannot use a group-specific rate. |
| `min_weight`, `max_weight`, `min_qty`, `max_qty`, `min_subtotal`, `max_subtotal` | Lower bounds are inclusive and upper bounds exclusive. Blank means no bound. Weight uses the configured store unit. Subtotal uses Magento's discounted base package value when available. |
| `base`, `per_item`, `per_weight`, `percent` | A required nonnegative base charge, optional charge per unit of quantity and weight, and a percentage from 0 to 100. Blank optional components are zero. |
| `minimum`, `maximum` | Optional fee floor and ceiling applied to the calculated charge. |
| `priority` | Highest number wins independently for each method. Allowed range 0–99999, blank means 0. Overlapping rows for one method at the same priority are invalid. File order never breaks a tie. |

The amount equals **base + per_item × quantity + per_weight × weight + percent × subtotal ÷ 100**. Clamp the total between the fee limits, then round half up once to two decimal places. Use the website base currency for every amount. The storefront converts the result for display. Magento calculates shipping tax separately.

A missing region or postal code can hide a method if a higher-priority row could still change its price. Never enter a low-priority worldwide catch-all unless you genuinely deliver worldwide. An unmatched or invalid table offers no methods from this carrier. Other carriers remain independent.

## Scope and verification

- The carrier calculates merchant-owned table rates. It does not purchase labels, reserve stock, optimize packing or promise a delivery date. The optional service descriptions are merchant-supplied plain text.
- Scenario suites use prepared package values. Use a Magento cart to check catalog options, discounts, taxes, class allocation, address-specific restrictions and delivery calendars. Product estimates show this carrier's charges before separate shipping tax. The checkout determines the final options.
- Every revision keeps its original three inputs and an indexed representation. Back up all three tables together and monitor database growth. No history is automatically deleted.
- The dependency constraints are installation bounds. Older Magento versions, Adobe Commerce-specific role restrictions, custom themes and full multi-address order flows require separate acceptance testing.

Run the bundled tests in a Magento developer installation with PHPUnit and development dependencies.

```sh
vendor/bin/phpunit --do-not-cache-result --bootstrap vendor/autoload.php app/code/KramKit/ShippingTableRates/Test/Unit
```

Run the storefront response-order tests with Node.js 20 or later. They use the built-in test runner and require no package installation.

```sh
node --test app/code/KramKit/ShippingTableRates/Test/JavaScript/estimator.test.cjs
```
