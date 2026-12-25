# WooCommerce store reporting

The Store overview uses WooCommerce orders as the source of financial truth and retained SlimStat visits for measured traffic. Free and Pro share one definition of each metric. The December 2026 redesign adds comparisons, historical currency conversion, private saved views, reusable report boxes and customer cohorts.

## Everyday use

The default view has four KPIs, one chart and four primary cards: acquisition, products/categories, new/returning orders and customer country. Five ranked rows load per primary dimension. **See all** loads up to 1,000 rows for that dimension; changing its metric or sort direction queries the corresponding ranking. **More reports** loads secondary dimensions and the ordered purchase journey. Segment comparisons and cohorts run only when requested. All controls use the native dates, filters, report queue and commerce permission.

Free shows real net sales and the top two results in each primary dimension. Locked measures are explicitly labelled Pro, without illustrative numbers or blurred customer data. There is one shared upgrade action. Pro adds all measures, deeper rows, CSV, comparisons and reusable views. Use **Copy Prompt** or **AI Analysis** beside the summary, chart, ranking or purchase journey. The summary includes bounded primary rankings. Each other button uses its own report, with free-form labels withheld from the prompt and mapped locally. No report is sent to an AI provider merely by viewing it.

The chart has an exact-value table, keyboard-operable controls and one unit at a time. Missing conversion or AOV denominators remain unavailable in both cards and charts. Percentage comparisons require at least 20 included orders in both periods and complete synchronization. Small samples still show their actual totals.

## Metric contract

- Net sales: included order totals after discounts and refunds, excluding remaining tax and shipping. WooCommerce's configured paid statuses plus `refunded` are included. Zero-value and fully refunded orders keep the existing included-order contract.
- Date basis: order creation in the site's timezone. A later refund revises its original order's cohort. This differs from a refund-transaction-date report.
- Average order: net sales divided by included orders. No included orders means unavailable.
- Conversion: distinct buying visits divided by distinct eligible human visits. No observed visits means unavailable; observed visits with no purchases means a real zero. Order/customer filters cannot infer matching visit denominators.
- Page eligibility excludes 404s, static assets and WooCommerce Store API paths, including the malformed `undefinedwc/store/v1/` request. Existing background rows are filtered when reading commerce reports and order journeys; retained analytics are not deleted. Automatic server tracking also ignores non-document browser fetches while preserving document navigation, supported prefetch handling and explicit tracking APIs.
- Products: line amounts after item discounts and itemized refunds. Fees and amount-only refunds remain unallocated adjustments.
- Categories: current product category membership copied during synchronization, including a variation's parent. Products in several categories contribute to each; category sales are non-additive. Category conversion means measured category viewers who later purchased any product, not necessarily a product in that category.
- New/returning: WooCommerce Analytics' order classification. Missing classification is unknown; guest/account checkout is a separate dimension.
- Customer country: billing country, with shipping country as fallback. It is distinct from a visitor's geolocation.
- Landing/device: retained entry pageview where available, then recorded WooCommerce attribution. The copied landing path drops credentials, query strings and fragments. Missing values remain unknown.

The reconciliation detail shows order total minus refunds, remaining tax and remaining shipping equals net sales. Native traffic report sales cover orders linked to matching visits; unlinked orders are excluded. Traffic groups can overlap within a visit, so these rows must not be summed as a store total.

## Currencies and cohorts

Each order currency is independently selectable. Pro's combined view uses the current store base currency and **historical order metadata only**. Native-base orders use a rate of one. Verified adapters read WooPayments' saved default currency/rate and CURCY's saved currency snapshot. An unknown historical base, missing/invalid rate or unrepresentable result excludes that order from conversion and reports the exclusion count. Other providers are not silently assumed compatible. No live rates or external conversion API are used.

Currency multiplication/division and aggregation use database DECIMAL arithmetic. Invalid overflow is rejected before a non-strict database can clamp the result. Financial source amounts remain available in their native currency. A base-currency change requires rebuilding; old foreign amounts are never reinterpreted using today's rate.

Cohorts include customers with a retained, known first paid purchase and WooCommerce Analytics' pseudonymous customer reference. A prior retained paid order prevents a repeat customer becoming a first-purchase cohort. Erased or unknown history is excluded. Filters select the first purchase; later purchases show those customers' observed value through the selected end date. Monthly retention is distinct active customers divided by the original cohort, with future months blank. This is observed value, not predicted lifetime value. Cohort selection is bounded to one year; an oversized result asks for a shorter period instead of silently truncating it.

Pro comparisons share dates/currency/filters and show two groups' totals, trends and product drivers. Presets cover UK/US, organic/paid search and new/returning. Order-group comparisons do not invent conversion denominators.

## Setup, updates and privacy

Setup is an explicit nonce- and capability-checked action. It creates `slim_ecommerce` (one row per order) and `slim_ecommerce_items` (one row per product, coupon and category of an order), then queues imports. On a site with the earlier single table, the same action first copies it into the new tables in small resumable steps. Counts, money totals, visit links and erased marks are compared before the tables are swapped, and the earlier table is dropped only after that. Nothing changes until the action is started, and until it has finished the store reports ask for the update. While orders are copied, erasure, order deletion and retention apply to both copies, and orders placed in the meantime arrive with the import. Recent 90-day orders are imported first; the retained older history follows through stable ID cursors. Repeated setup and interrupted upgrades are resumable. Existing orders, privacy choices and retention settings are preserved. A user can explicitly choose visit linking during setup; keeping current settings is the default.

Order events queue background synchronization. Transactions replace each order atomically. The small state is autoloaded; compare-and-swap updates preserve concurrent import progress and failed-order records. Failed order retries are bounded to 20 retained IDs; overflow requires a rebuild. Viewing the storefront does not run schema setup or report aggregations.

No new email, name, address or raw customer identity is copied. The projection retains order references, country, customer classification, a WooCommerce Analytics customer reference, sanitized attribution and financial facts. These associations participate in WordPress privacy export/erasure. Erasure marks a tombstone so resynchronization cannot restore them. Partial-upgrade schemas clear every relevant column actually present. Privacy/retention hooks remain registered after WooCommerce is disabled; a lookup that needs WooCommerce explicitly reports incomplete processing until it is available.

The existing retention choice applies immediately to reporting and to background cleanup. Changing a retention setting does not recover expired data. Stored saved views are private, per user and per site, bounded to 20 entries/12 boxes, and contain only validated report configuration. They never hold report snapshots or customer identifiers. Concurrent saves fail visibly instead of overwriting another tab's changes. Private custom boxes are interactive preferences and are not offered to the site-wide email scheduler; built-in store boxes remain available for scheduled reports.

The fingerprint library is a separate local asset, loaded only on a full-consent tracking path. Consent is checked again after loading and before using a result. Denial, revocation or a failed asset load does not enable fingerprinting. Existing URL masking, exclusions, Global Privacy Control and consent adapters remain in force.

## Permissions, storage and validation

Commerce permission is required in addition to SlimStat report access. Native traffic sales and report boxes enforce the same boundary. Author-targeted email reports never contain store totals. Shortcodes cannot turn a private commerce box into public data. A Pro update paired with an older Free version registers only dimensions that version understands.

Analytics tables use SlimStat's selected database handle and WordPress's site prefix. WooCommerce CRUD and its customer classification query use the WordPress database. Network-merged commerce is refused. Switch the analytics destination or site timezone only with the normal rebuild workflow.

Reproducible database contracts are in `tests/Integration/ecommerce-store-overview-mysql.php`, `ecommerce-store-queries-mysql.php` and `ecommerce-store-upgrade-mysql.php`. They require a disposable `tests-wordpress` database. They cover exact totals, filters, conversion exclusions/overflow, category denominators, cohort months, erasure/re-import, partial upgrades, denied DDL and preservation of settings/data. The existing paid-status, refund, external-database, checkout and browser suites remain part of qualification. Hosting comparisons, exact-artifact Plugin Check, i18n and PEX simulation results must be recorded for the tested commit; source tests alone are not release evidence.
