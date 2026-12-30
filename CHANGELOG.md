= 6.1.6 - 2026-12-28 =

**Fixed: correctness and compatibility**
* Bound browser detection work for oversized headers while retaining the existing 2,048-character storage limit.
* Isolate Store privacy requests by subject, including visits without an assigned visit number.
* Correct strict-mode SQL, bound value ordering, category membership and concurrent maintenance leases.
* Reuse consented cookieless visits within their session without reconnecting earlier anonymous identities.
* Bundle the MIT-licensed fingerprint library and retain consent-gated local loading.

**New: Form Analytics**
* See which forms are seen, started and confirmed by their builder, with device and traffic-source comparisons, trends and careful suggestions. All form integrations are included in Free.
* Form Analytics uses SlimStat privacy settings and native dates, filters, saved segments and Copy AI Prompt. Answers are never collected; pages without eligible forms load no form module and make no Form Analytics requests.
* New sites start with form tracking on. Updated sites keep it off until an administrator turns it on in Form Analytics → Setup & privacy; the report says so and links there. Your saved choice and your consent settings are never changed by the update.

* New sites need less database space. Pageviews, events and archives have fewer and shorter indexes, and each browser text is stored once in the new `slim_stats_agents` table. Every visit and value is kept, nothing is compressed, and it works on every supported MySQL and MariaDB version.
* SlimStat → Storage Optimization moves a site that already has data to the same layout (MySQL 8.0.13 or newer). It never starts by itself. It checks free disk space first, works in small steps while tracking continues, compares every row before the switch, and can pause, cancel or go back. Other sites keep their layout, and nothing is required after updating.
* WooCommerce analytics store one row per order and keep products, categories and coupons in their own table. The guided Store update moves existing orders in small steps, compares counts and exact sums, and removes the earlier table only after that.
* For developers: on the smaller layout `slim_stats.user_agent` is empty and `agent_id` points to `slim_stats_agents`; `SlimStat\Schema\Agents::sql()` returns an expression that reads both. SlimStat 6.1.5 and older show an empty browser text for those pageviews, so return to the standard layout before you install an older version.
* Avoid per-visitor option writes while checking spam exclusions on sites without a persistent object cache.
* Keep WooCommerce order-deletion cleanup available while an existing Store schema is waiting for its upgrade.
* New WooCommerce orders keep their link to the visit that placed them while the Store report update is waiting or running, so order journeys and sales sources stay complete before and after you start it.
* Reports on InnoDB tables read only the rows of the chosen date range, so large sites load reports faster.
* The Migration screen offers an optional cleanup that removes two short pageview indexes from live and archived pageviews where longer indexes already cover them, so each pageview writes less. It runs without blocking tracking, and new installations no longer create these indexes.
* Updating needs no database step for privacy requests. Personal data erasure now locks only the pageviews it removes, so tracking keeps running while it works. The Migration screen offers an optional index on pageview email addresses that makes export and erasure faster on large sites; tracking keeps running while it builds.
* Dashboard widgets load their pageview total in the same query as their other counts.
* Updating from 4.8.4 or older keeps the old browser plugins column instead of deleting it. New visits do not fill it, and it goes when its pageview is purged or erased. An upgrade that was interrupted continues with the steps that are left, and the Migration screen says how long it waits before trying again.
* Hourly charts line up rows and labels when either period starts or ends partway through an hour.
* Cookieless visitors with fixed-length sessions are matched to their visit in one consistent database read. The tracker no longer rescans the page's scripts on unrelated page changes.
* Keep background assets and WooCommerce Store API requests out of automatic server pageviews. Exclude 404s and previously recorded background requests from commerce eligibility, conversion denominators and order journeys without deleting analytics history (#469, #470).
* WooCommerce Store overview: four focused metrics, a shared trend, compact revenue drivers and secondary reports loaded on demand. Country, category and new/returning customer breakdowns load when you open More reports, and distinguish unknown history from observed results. The Store update prepares the tables it needs; the plugin update does not.
* Compatibility: preserve retention and deleted-order cleanup while the Store schema upgrade is pending; quote the returning-customer column for fresh and upgraded MariaDB installations.
* Store accuracy and setup: show missing tracking coverage and excluded orders, reconcile net sales with discounts/refunds/tax/shipping, import the newest 90 days first and retry failed orders. Upgrades preserve existing privacy choices and erased order associations.
* Connect sales to acquisition, country and entry-page reports; add reusable store report boxes to Overview. Pro adds comparisons, historical currency conversion, private saved views, configurable boxes and customer cohorts with the companion update.
* Load the fingerprint library only for eligible full tracking; anonymous and blocked visits do not download it.
* Privacy: check stored live and archived pageviews from Privacy & GDPR. The optional scan runs in small batches, can pause and resume, and shows counts without exposing visitor values. It does not change settings, tracking or stored records; its scope and limits are shown with the results.
* Privacy requests: reject empty and invalid email subjects before reading or erasing pageviews, events, heatmaps or Ecommerce associations. Valid WordPress export and erasure requests keep their existing behavior.
* Privacy tools describe their actual scope: active-record deletion keeps archives, and IP cleanup clears selected identity fields rather than claiming complete erasure. Incomplete related-data cleanup correctly asks for another run, even before pageview fields change. Saved settings and tracking behavior are unchanged.
* Masked report viewers cannot filter raw URLs or personal identifiers to infer hidden values. Unavailable filters and links are removed; saved filter links explain how to return to reports. Administrators, overall totals and saved goal definitions keep their behavior.
* Consent withdrawal removes the tracking cookie when a banner immediately reloads a cached page or blocks the analytics REST endpoint. The fallback can only revoke consent; it cannot send pageviews or grant permission.
* Defer the toolbar refresh script on supported WordPress versions. Clarify Free privacy controls and Pro benefits in settings, and shorten the plugin description so privacy disclosures are not truncated.
* Privacy setup: guide new and updating sites through consent, a banner and retention. Reducing collection no longer dismisses the review reminder. Add a visitor test checklist, keyboard-friendly setup links and a separate personal-data request section.
* Privacy: add optional consent-only counting for Free and Pro, preserve upgrade choices, and clarify consent verification, historical archives and privacy-policy guidance.
* Consent setup: warn administrators when WP Consent API is available but SlimStat consent checks are off. Strict consent also waits for an explicit grant when the provider uses opt-out. No saved choice is changed automatically.
* Settings are grouped by goal. A new Privacy & GDPR tab holds consent, visitor identifiers and data retention, with a plain summary of what the saved settings do and a review reminder you can dismiss; expert options move to a new Advanced tab. Search finds any setting, a save bar shows unsaved changes, and old links to a moved setting still open it. Every saved setting keeps its value.
* Notices are quieter. The SlimStat 6 release card no longer shows on the Dashboard and Plugins screens (it stays in the SlimStat header), the locked-license banner is one line outside License settings, and the privacy review is information, not a warning. A missing consent source still shows its own warning until it is fixed.
* Translations: 99 reworded settings strings (tab names, labels and help text) show in English until translators update them.
* Privacy and security: consent gates identifiers, fingerprints and queued events on every request; withdrawal stays available and no longer enriches earlier anonymous history.
* Privacy, on every site: new pageviews no longer store the name and email address that WordPress remembers for guest commenters. Logged-in users are recorded as before, following your consent and identity settings. Names and emails already in your history stay until you erase them or retention removes them.
* Privacy, on every site: parameters that can carry personal data or access keys are removed from page, referrer and outbound addresses before they are saved: `email`, `phone`, `username`, `login`, `password`, `pass`, `pwd`, `token`, `key`, `secret`, `nonce`, `auth`, `authorization`, `signature`, `session`, `sessionid`, `jwt` and `rp`, alone or as part of a longer name such as `reset_key`. Sign-in details inside an address (`user:password@`) are removed too. Campaign (`utm_`) parameters and all other parameters stay, and addresses already in your history are unchanged. Developers can change the list with the `slimstat_sensitive_query_parameters` filter.
* Fix: Historical chart buckets retain all views across database timezone and daylight-saving changes.
* New installations use privacy-focused defaults. Existing settings are preserved; administrators can set archive retention and mask personal data for report viewers. Global Privacy Control is honored alongside Do Not Track, and report avatars are off by default.
* Privacy exports include additional stored fields; erasure clears heatmap labels and related caches. Tracker diagnostics store error categories without visitor values.

= 6.1.5 - 2026-12-17 =

**New**

* Dashboard summary on the WordPress Dashboard home: today's traffic compared with yesterday, top pages, and a live activity chart with SlimStat Pro. It opens at the top of the first column, keeps any saved widget order, and can be hidden from Screen Options.
* Post and page insights in the block and Classic editors: pageviews for the current URL over the last 28 days, the main traffic source, and a link to the full report once the post is published. SlimStat Pro adds a daily trend.
* WooCommerce order journeys show the recorded checkout visit for an order, for legacy and HPOS order storage. SlimStat Pro pages through longer journeys. No new tracking or database changes.
* Each new panel can be switched off in SlimStat settings.

**Improved**

* A compact post-update announcement highlights the new features available in your edition. Free users see their new panels with a quieter Pro discovery link; Pro customers see their added insights and account or license guidance. Dismissal is shared across Dashboard and Plugins for each user, site and version; the banner expires 14 days after the saved update.

* New insight panels explain their Pro additions with contextual examples. Hide a Pro preview without hiding your stats; existing customers get activation or license guidance.

* With default client tracking, SlimStat keeps setup writes off the first public page after activation. Pageviews still save in a separate request.
* A failed live analytics read is no longer remembered as zero traffic. The Dashboard summary offers a retry and does not show database errors.

**Fixed**

* Full data deletion removes this site's notice dismissals and their cached copies. Migration-notice resets remain effective after rolling back and updating again.
* Order insights show only the verified checkout visit. Other visits are no longer associated through a matching browser fingerprint, and unused speculative pageviews cannot displace checkout evidence. Successful cart or checkout actions can verify a consumed Server-mode prefetch, including localized URLs and visits spanning an upgrade, while preserving consent, document identity and visit checks.
* Posts and Pages counts include all matching URL variants, count each IP once per post, and keep the static front page and parent pages separate, including plain permalinks. [#457](https://github.com/wp-slimstat/wp-slimstat/issues/457)
* Top Bounce Pages links preserve trailing slashes so they open reports for the recorded page. [#458](https://github.com/wp-slimstat/wp-slimstat/issues/458)
* Report refresh buttons, the Access Log countdown, online visitor reports, and AJAX date-range limits now use the same clock as recorded visits when another plugin filters WordPress dates. Both report header implementations preserve historical ranges. [#450](https://github.com/wp-slimstat/wp-slimstat/issues/450)
* Editor stats keep query-string case variants separate and exclude visits after the current site time. Order journeys recheck erased checkout links and omit ambiguous local times during the repeated daylight-saving hour.
* Permalink filters such as `hello+world` also find pages stored with a space, while literal plus signs still match. Negative filters exclude both spellings. [#459](https://github.com/wp-slimstat/wp-slimstat/issues/459)
* Copy Prompt buttons stay centered and long translations wrap, even when WordPress loads its button styles after SlimStat's.
* Automatic Server tracking skips HEAD requests and WordPress-served robots.txt and favicon responses. Explicit tracking API calls retain their consent behavior. Chrome's prefetch proxy and Gort are recognized as automated traffic. Modern browser document prefetches remain eligible in Server mode so cached navigations are not lost; unused speculative documents can also be counted because the server cannot observe activation. [#448](https://github.com/wp-slimstat/wp-slimstat/issues/448)
* Client tracking waits for prerender activation before starting the existing consent-aware runtime. Unused prerendered documents do not send pageviews.
* Report date presets use the site timezone consistently, so non-UTC sites include the correct stored pageviews. Custom date ranges and historical analytics remain unchanged.
* Permalink filters now match plain-permalink URLs, query strings and encoded Unicode paths. Report links preserve equals signs, plus signs and percent escapes. [#452](https://github.com/wp-slimstat/wp-slimstat/issues/452)
* Report filter values can be opened and applied with the keyboard. Closing the value menu returns focus to its button.
* Permalink suggestions retain encoded characters, URL labels retain literal plus signs, and report WHOIS and open-page icons have larger click targets.
* Pages and Posts counts and their report links preserve URL case and no longer mix plain-permalink IDs that share a numeric prefix, while retaining visits with query parameters and fragments.
* Saved Filters has a labeled Close button and a clearer dialog heading. Save confirmation text stays legible until it disappears.
* The optional browser dimension now gives MyISAM sites recovery SQL on the Migration page and clears its warning after a verified successful retry. Automatic migrations still refuse blocking table rebuilds. [#445](https://github.com/wp-slimstat/wp-slimstat/issues/445)

**Security**

* Fixes a stored cross-site scripting (XSS) issue in the chart script, reported through Patchstack and present in 6.1.4 and earlier. A user with the Contributor role could place markup in a post that the chart script read as chart data and wrote into the page, so it ran for editors previewing the post and for visitors. Charts now read data only from markup laid out like SlimStat's own charts (a data element followed by its legend and canvas, which post content from Contributors cannot produce), legends and comparison tooltips are built as plain text, and the saved chart interval is matched against the real options.

= 6.1.4 - 2026-11-26 =

**Improved**

* Sale offers now come only from Horizon; the built-in Black Friday strip is removed.

**Fixed**

* WooCommerce Analytics includes custom paid order statuses such as Shipped and Delivered in summaries, charts, breakdowns and exports. Reports follow changes to the store's paid-status configuration without a rebuild, while preserving refunds and unpaid-order exclusions. [#442](https://github.com/wp-slimstat/wp-slimstat/issues/442)
* The Live Analytics chart keeps a stable height on phones during refreshes, and its empty-state message stays above the axis labels. Its refresh button and scrolling work with the keyboard, its translated chart title follows the selected metric for screen readers, the LIVE label and selected metrics have clearer contrast, and setup and getting-started notice links are underlined.
* Access Log browser, platform, country and delete controls keep at least 24-pixel click targets on desktop and phones, including right-to-left layouts. Heatmaps Refresh also has a larger click target. Report tooltips stay within the screen on phones and in right-to-left layouts.
* Canceled report batches no longer start extra requests while leaving a page; manual refresh and fallback after server errors keep working.
* Quickly reopening a country’s city report no longer leaves it stuck loading, and closing it returns focus to the latest country.
* Customize has a labeled destination menu for moving reports between screens and restoring inactive reports without dragging. Locked reports prioritize the licence action when Pro is already active, and chart previews distinguish illustrative bars from measured counters.
* Resource links preserve query URLs, ports and Unicode paths. Access Log filter icons have explicit accessible names, filter placeholders meet contrast requirements, and daily averages retain fractional values on low-traffic sites.
* Date presets support keyboard navigation and activation. Custom ranges have labeled date fields with validation, and Escape returns focus to the date button. Heatmaps Help explains page-path search.
* Empty reports describe missing matching data without implying that all pageviews are missing from the selected period.
* Live visitor lists retain their counts without dividing them by totals from the selected historical period.
* Audience reports distinguish unavailable visit-based ratios from measured zero values. Empty periods show “Not available” for bounce rate, pageviews per visit, visit-duration percentages and average visit duration; CSV exports leave those unavailable values blank. Overview explains which counters use live time windows.
* Weekly chart labels use each report's own dates, including Dashboard widgets that load later. Chart interval controls have accessible names, report bodies support keyboard scrolling, and report controls have clearer contrast and links. Free export buttons identify the Pro requirement, and Settings pages no longer initialize a missing report date picker.
* Access Log shows each pageview on one line again, with its details at the far edge, as in 5.5. A long page title or a narrow screen still moves the details below the page.
* On desktop, when you hide reports, the ones left grow to fill the window instead of keeping their fixed height. This covers a full-width report at the end of the page (such as the Access Log), a report left on its own, and a few reports that share one row. Charts and phones keep their usual size. ([#295](https://github.com/wp-slimstat/wp-slimstat/issues/295))
* Access Log keeps a visit together when some pageviews have no browser fingerprint.
* Migration shows failed repair details beside the step, explains unavailable online repairs, and offers the utf8mb4 conversion and legacy repair sequence before host SQL guidance.
* Long translated diagnostics remain valid UTF-8 when saved, so their messages remain visible after reloading.
* Delayed pageview updates keep their original visit when a cookie expires or the request identity changes. Concurrent updates cannot split an established visit or undo a consent merge.
* Real-time page, country and visitor counts use separate date ranges for new views and long reads, reducing database work while preserving the counts.
* Heatmaps preserve line breaks, spaces within patterns, plus signs and encoded paths in Pages to track. Pasted URLs match their paths; older collapsed wildcard and URL lists are recovered without turning path fragments into separate wildcards. Entries with encoded query or fragment delimiters are ignored to keep capture within the selected pages. ([#420](https://github.com/wp-slimstat/wp-slimstat/issues/420))
* JavaScript URL updates preserve plus signs and accept valid paths. Late consent events keep cookieless visits together when GDPR mode is disabled.
* Visitor IP, username and other filter links in WordPress Dashboard widgets now open the filtered Real-time report instead of a "not allowed" page. ([#418](https://github.com/wp-slimstat/wp-slimstat/issues/418))
* Simultaneous first visits now share the same daily visitor salt, keeping cookieless identities consistent.
* Access Log handles historical visitor rows with missing notes or operating-system details without PHP deprecation warnings. Missing labels also remain safe in report exports and email reports. Users by Page also handles historical pageviews with no resource without PHP deprecation warnings.
* Server tracking: fixed inflated Human Visits when tracking cookies are blocked or disabled, and improved detection of automated HTTP clients. Cookieless visits now honour Extend duration, including when the browser starts accepting tracking cookies during a visit. On a site upgraded from 5.x this starts once "Add the anonymous visitor identity column" has run under SlimStat → Migration; until then visits are counted as before. ([#417](https://github.com/wp-slimstat/wp-slimstat/issues/417))
* Geolocation downloads begin shortly after activation instead of waiting a week. Missing databases are scheduled from admin visits and settings saves, and repeated GeoIP errors respect the 15-minute throttle after sanitization. ([#430](https://github.com/wp-slimstat/wp-slimstat/issues/430))
* SlimStat → Migration offers a way out when the database refuses to widen older text columns: it shows repair SQL for your host to review and run during maintenance, or inspection steps for customized columns, and the database warning clears once a reload confirms the repair. ([#429](https://github.com/wp-slimstat/wp-slimstat/issues/429))
* Tracking resumes after the five-second rate-limit window on Redis Object Cache, including for visitors blocked before upgrading. ([#435](https://github.com/wp-slimstat/wp-slimstat/issues/435))
* Successful geolocation database updates clear old errors from Settings and Tracker Health. Failed updates keep their diagnostics. ([#436](https://github.com/wp-slimstat/wp-slimstat/issues/436))

**Security**

* Prevents a visitor from using a tracking cookie to change another visitor's pageview. Existing visit cookies continue to work.

= 6.1.3 - 2026-11-21 =

**Security**

* Access Log: with "Show user agent" on, the browser icon's tooltip now shows the visitor's user agent as plain text.

= 6.1.2 - 2026-11-16 =

**SlimStat 6.1: turn any report into plain-language findings with AI, follow a country down to its cities, and learn SlimStat from video tutorials.** Your settings and data carry over, database repairs wait for your click, and older versions keep working if you ever go back.

**New: Copy Prompt and AI Analysis**
* Copy Prompt, below each report's title, copies the report's rows, period and filters with your site's title, tagline and address as a ready-to-paste prompt for ChatGPT, Claude, Grok or any AI assistant. It only goes to your clipboard, is unlimited in Free and covers Ecommerce reports and Heatmaps too; reports that list individual visitors have no button.
* With SlimStat Pro, ✨ AI Analysis reads the report for you inside SlimStat through an AI provider connected in WordPress, only when you ask and without visitor identifiers, URLs or free-text labels, and keeps a private library of saved results.
* A new SlimStat → AI Analysis page explains both, and SlimStat → Pro now presents AI Analysis and City-Level Insights.
* AI results show formatting and real row names. A failed analysis says why, links the fix and offers Retry only when it can help.

**New: Country to city drilldown**
* Click a country on the Audience Location map, its country list or Top Countries to see that country's top cities for the same dates and filters. Free shows the top city; Pro lists every city.
* Cities need Geolocation precision set to City (Settings → Tracker); until then the drilldown explains how to switch. Hold a modifier key to filter every report by the country instead.

**Audience Location map, rebuilt**
* City dots are back, one per city and sized by pageviews, with a legend under a bigger map and the country list beside it where there is room. The map ships inside SlimStat with no outside requests, and its styles no longer affect other Dashboard widgets or your theme. ([#402](https://github.com/wp-slimstat/wp-slimstat/issues/402))

**Also new**
* **Video tutorials:** SlimStat → Videos lists tutorials from wp-slimstat.com, fetched by your browser only when you choose to load them, with an optional menu marker for new videos.

**Faster**
* The WordPress Dashboard loads quickly again on upgraded sites, and SlimStat widgets appear as soon as their data arrives. ([#361](https://github.com/wp-slimstat/wp-slimstat/issues/361), [#408](https://github.com/wp-slimstat/wp-slimstat/issues/408))
* Pageviews are sent as soon as the page is ready. ([#365](https://github.com/wp-slimstat/wp-slimstat/issues/365))
* Nearby report widgets load up to three at a time, offscreen widgets load as you scroll, and historical reports reuse cached results.
* Column migrations try the database's instant, metadata-only change first.
* Report pages and the Dashboard no longer load the Settings code editor.

**Dates and filters follow you**
* Heatmaps keep the report's date range and apply shared filters to clicks and scroll data, and say which filters they cannot apply. AI Analysis, Email Reports, Shortcodes and Settings pass your dates and filters on to the next report.
* The date picker keeps your chosen preset selected when two presets cover the same dates.

**Numbers you can trust** (some change on purpose, to their true value)
* Server tracking no longer counts trailing-slash duplicates twice. ([#396](https://github.com/wp-slimstat/wp-slimstat/issues/396))
* Server-only tracking assigns visit IDs, and Online Users leaves out bots. ([#257](https://github.com/wp-slimstat/wp-slimstat/issues/257), [#272](https://github.com/wp-slimstat/wp-slimstat/issues/272))
* Opt-in URL normalization keeps campaign attribution, and chart refreshes keep your filters and comparison setting. ([#276](https://github.com/wp-slimstat/wp-slimstat/issues/276), [#158](https://github.com/wp-slimstat/wp-slimstat/issues/158))
* Self-identifying headless browsers (HeadlessChrome, PhantomJS) and Lighthouse count as bots. ([#364](https://github.com/wp-slimstat/wp-slimstat/issues/364))
* WooCommerce orders from social and messaging apps are attributed correctly. ([#368](https://github.com/wp-slimstat/wp-slimstat/issues/368))
* Fully refunded WooCommerce orders show zero net sales, shipping and tax.
* Heatmaps show page titles correctly, sample across pageviews, discard activity from before consent and count backdated clicks once. ([#369](https://github.com/wp-slimstat/wp-slimstat/issues/369), [#372](https://github.com/wp-slimstat/wp-slimstat/issues/372), [#373](https://github.com/wp-slimstat/wp-slimstat/issues/373), [#374](https://github.com/wp-slimstat/wp-slimstat/issues/374))
* Reports that span midnight keep counts and top-list rankings exact, Pageviews charts include visits whose IP address is unavailable, and database errors no longer become cached empty reports.
* Goal conversion rates for ranges that include today stay current and never pass 100%.

**Upgrade with confidence**
* Migration spots an incomplete visit-counter setup and offers a retry. ([#395](https://github.com/wp-slimstat/wp-slimstat/issues/395))
* First pageviews keep recording on older database schemas while the visitor-identity step waits in Migration.
* The optional online repair covers more legacy column differences without changing recorded values. ([#360](https://github.com/wp-slimstat/wp-slimstat/issues/360))
* Migrations wait at most five seconds for table locks and leave unsupported online changes pending instead of copying tables.
* Sites still on the retired Custom DB addon keep recording visits in the same external database, including connections with no table prefix, and switching databases reseeds the visit counter above existing IDs.
* SlimStat recognizes the original Custom DB 1.5 folder and explains how to move to SlimStat Pro. Turning off the database provider warns that new visits will go to WordPress's database; existing history is never moved.

**Rock-solid reliability**
* Trackers loaded in the page head capture clicks and form submissions once the page is ready. ([#120](https://github.com/wp-slimstat/wp-slimstat/issues/120))
* Missing Browscap data you opted into recovers in the background, with a manual retry, and geolocation database problems say what went wrong. ([#363](https://github.com/wp-slimstat/wp-slimstat/issues/363))
* Report SQL diagnostics cover cached and network reports and show errors safely. ([#362](https://github.com/wp-slimstat/wp-slimstat/issues/362))
* The Dashboard Access Log widget no longer shows a Pro promotion. ([#388](https://github.com/wp-slimstat/wp-slimstat/issues/388))
* Deprecated tracker and geolocation helpers are back for code that still calls them. ([#227](https://github.com/wp-slimstat/wp-slimstat/issues/227))
* Offline tracking survives a failed reconnect and page reload, pagination no longer jumps back to page 1, and Real-time charts keep their history.
* JavaScript tracking retries short external-database outages from the browser's queue. Queued hits expire after 30 minutes, and delivery depends on the visitor returning, so it is not guaranteed; server-side tracking has no outage queue.
* Database warnings tell interrupted tracking apart from maintenance problems. Each administrator can dismiss them separately, and an ongoing tracking interruption returns after 24 hours.
* Tested with WordPress up to 7.1.4. The WordPress.org Plugin Check now passes with the bundled libraries included; only the long-standing note about the plugin's own slug remains.

**Layout and languages**
* Persian and English layouts keep arrows, dates, live metrics, notices, report icons and report controls aligned on desktop and mobile, and the SlimStat header adapts to narrow screens and right-to-left languages.
* Scrolling a report continues onto the page at its top or bottom, and Ecommerce chart dates follow the admin language.
* Sale notices in the SlimStat header follow their start and end times and disappear once they expire. Links to wp-slimstat.com carry campaign attribution and keep existing campaign parameters and coupon codes.

**Security and privacy**
* Forged proxy headers are rejected: Cloudflare headers count only from Cloudflare's network, and other proxies must be trusted explicitly.
* Consent withdrawal works again, and saving Tracker settings keeps the consent options you did not change. ([#366](https://github.com/wp-slimstat/wp-slimstat/issues/366), [#367](https://github.com/wp-slimstat/wp-slimstat/issues/367))
* The consent banner works in server tracking mode, and WooCommerce attribution waits for banner consent before writing its first cookie. ([#375](https://github.com/wp-slimstat/wp-slimstat/issues/375))
* Hidden consent banners no longer block clicks or keyboard focus on form controls. ([#181](https://github.com/wp-slimstat/wp-slimstat/issues/181))
* Personal-data exports and erasure cover live and archived data, erasure uses the external analytics database when one is set up, and both stop on database errors. IP anonymization includes archives.
* Retention cleanup checks archived values before deleting old records and pauses instead of losing fields it cannot archive.
* Report-access allowlists match complete usernames; a partial username no longer grants access.
* Unknown or malformed saved filters cannot apply a partial or unfiltered report, and they stay available for deletion. ([#351](https://github.com/wp-slimstat/wp-slimstat/pull/351))

**Translators:** new and reworded strings need translation; a few labels show in English until then.

= 6.0.0 - 2026-10-24 =

**SlimStat 6 is here: see where visitors click, which campaigns bring sales, and trust every number.** It is the biggest SlimStat release in years and the safest to install: your settings and data carry over, nothing in your database changes until you click, and older versions keep working if you ever go back.

**New: Heatmaps**
* A Heatmaps page lists every page visitors click on: clicks, pageviews, clicks per pageview, device split and the last click. Search, sort and pick any date range. Open it from the SlimStat menu or the Heatmap button in the admin bar.
* The link and button clicks SlimStat already recorded show up right away. Without Pro, "View heatmap" reveals each page's five most clicked links and buttons.
* With SlimStat Pro, opt-in recording captures clicks on any element, scroll depth, dead clicks and rage clicks on a sampled share of the pages you choose. It follows consent and Do Not Track and never stores what visitors type.
* Every click keeps the screen size it was recorded at, so heatmap points land where people really clicked, on phones, tablets and desktops alike.
* Heatmap data lives in its own tables, respects restricted-author permissions and follows your retention, privacy-erasure and uninstall settings. Deleting it asks you to type a confirmation.

**New: Channels and UTM Campaigns**
* Traffic Sources opens with Channels and UTM Campaigns side by side: pageviews, shares and source breakdowns, with exact totals even under result caps.
* Channels tell AI assistants, AI crawlers and AI fetches apart from search, social, email and paid traffic. Direct visits are no longer mistaken for internal navigation, and campaign tags keep their case.
* Build and copy campaign links from the report header. The builder checks required tags and keeps your URL's own parameters.
* Without Pro, each report shows its top two groups and names up to five more.
* Attribution starts with new pageviews; existing pageviews stay unattributed.

**New: WooCommerce revenue dashboard**
* Your store's numbers next to your traffic, on your own server: net sales, orders, period comparisons, top products, acquisition and a consented purchase journey, with interactive metric charts, tabbed revenue rankings and inline drill-downs.
* Currency, refunds, purchase rate and unmatched orders have clear definitions, configured WooPayments currencies are included, and charts explain their gaps.
* Setup is opt-in. Order sync runs in small background jobs, supports HPOS and legacy storage, and follows your dates, filters, saved segments, retention and privacy erasure. See [the Ecommerce guide](docs/ecommerce.md).
* If setup cannot finish, the Ecommerce page says why and offers a retry. A MyISAM analytics table is named as the cause, with the fix: convert it to InnoDB.

**New: Shortcode Playground**
* Under SlimStat → Shortcodes: browse reports, preview them with your data, tune filters, then copy or test the shortcode.
* New live visitor, page and country counters and Ecommerce KPI tables. Shortcodes support multiple columns and UTM and channel counts.

**A cleaner, friendlier admin**
* One voice and native WordPress controls everywhere: consistent wording, accessible dialogs, the WordPress focus ring, higher-contrast fields and one pagination style.
* Empty reports explain why and what to do next, and a Get started panel helps new sites record their first pageview.
* Free screens show what Pro adds honestly, with no blurred mock reports. Email Report previews the weekly email built from your own last 7 days and sends you a sample. Export opens the Pro page instead of posting your filters to wp-slimstat.com.
* Goals and Funnels share one tidy Pro panel in both boxes, with even spacing, and the locked Funnels preview names the five ready-made templates Pro ships instead of a vague sample.
* The admin bar's Online preview is back, chart included, with "See traffic as it happens" and a keyboard-accessible "See Pro plans" action for administrators.
* Notifications arrive on schedule again, not only when you press Refresh. Dismissals stick across the site, and drawing a report never makes a notification request.
* Changing dates keeps your filters, and saved segments keep their dates.
* "New" badges mark each new menu page for 15 days.
* The SlimStat menu moves up the sidebar, above Appearance, instead of sitting below Settings.
* After updating, a SlimStat 6 card on the Dashboard and Plugins screens and a compact bar on SlimStat's own pages say what is new, once any pending database migration is done. Dismissing either hides both for you; otherwise they hide after 14 days. New installs never see them.
* The Help (?) panel is rewritten in plain language. It opens on the topic for the screen you are on, explains every filter under the name the filter list uses, and covers Channels and UTM, Goals and funnels, Ecommerce, Heatmaps, Shortcodes and what Pro adds.
* Users without the Settings permission see what Pro adds without purchase links.
* Clearer labels on At a Glance, Traffic Summary, Access Log, Customize and Migration. Customize cards move by drag or keyboard, and Reset layout asks first.

**Faster**
* Admin charts read half as many database rows (304,454 → 152,227 on the weekly chart over a 150,000-row test corpus).
* Tracking writes 62% fewer option updates per pageview and 96% fewer per blocked bot.
* Pages per visit reads 49.5% fewer rows, and the post-update table check runs 4 statements instead of 14.
* The Heatmaps list answers search, sort and auto-refresh from one cached query.

**Numbers you can trust** (some change on purpose, to their true value)
* Sites that had "Enable CDN" on start recording again. The setting is gone: it loaded a tracker file that did not exist yet. The snippet for tracking external pages now points at your own site; replace any copy of the old one.
* No more double counting: consent given through the WP Consent API updates the original pageview, also before you run Migration, anonymous same-page refreshes count once, and overlapping funnel steps stop inflating. Some totals go down.
* Form-submit, tel: and mailto: goals work, one hit per press. Funnels no longer show silent zeros.
* Overview "Today" and "Yesterday" no longer read 0, "Currently Online" follows the date filter, and unique browser and country counts are no longer capped at 28 days.
* The weekly chart's previous-period total matches its bars.
* Cookieless visits no longer split every 5 minutes, and anonymous IDs are full-length private hashes that cannot collide.
* Multisite: subsites created on WordPress 5.1+ or activated with WP-CLI now track, and Network View totals are truly network-wide.
* Per-author email reports show each author's own numbers.
* Archived events appear, top lists keep a stable order, numbers and their bars round the same way, ranges across midnight keep browser versions apart, and missing names are left out instead of shown as Guest.
* External-database installs read the right database and never create a second schema or show the hostname.

**Upgrade with confidence**
* Your settings carry over, including disabled tracking, consent, Heatmaps, user exclusions and network overrides. New installs turn on bot filtering and async loading.
* A new Migration screen lists the database steps. Nothing runs until you click, and tracking keeps working. Required steps only add columns and indexes (about 8 seconds per 440,000 rows on MySQL 8) and change or remove no data. A notice on the Dashboard, Plugins and Updates screens says when a step is waiting, and the Migration screen warns if a MyISAM analytics table will pause tracking while a step runs.
* Two optional table rebuilds, the browser backfill and the utf8mb4 conversion, run only when you pick them by name. To postpone everything, set `SLIMSTAT_DISABLE_MIGRATIONS` to true in `wp-config.php`.
* On the first admin visit after updating, SlimStat creates any missing tables and small indexes, as in every release. Columns and the three new indexes over page addresses and event notes are added only when you run Migration.
* Back up your database first, as with any major release.

**Rock-solid reliability**
* Deleting the plugin keeps your analytics. Data is removed only if you turned on "Delete Data on Uninstall" under Settings → Maintenance. ([#327](https://github.com/wp-slimstat/wp-slimstat/issues/327))
* No more white-screen lockouts: if a plugin file is out of sync after an interrupted update, SlimStat loads it directly or switches off only that feature and tells administrators what stopped. If a blank screen persists, flush your host's PHP opcache. ([#325](https://github.com/wp-slimstat/wp-slimstat/issues/325))
* Uninstall always removes the rebuildable browser-detection cache; the geolocation database goes only with full data deletion. Deactivating clears the daily salt task.
* Migrations never run twice at once, resume from checkpoints and can be switched off. The heat-map position repair finishes instead of offering itself forever.
* Reports verified byte-identical on MySQL 5.6, 5.7 and 8.0. Supports PHP 7.4+ and WordPress 5.6+, tested up to WordPress 7.1, with fewer PHP notices on older setups.
* Passes the WordPress.org Plugin Check, apart from the bundled third-party libraries and the long-standing note about the plugin's own slug.
* Dependencies build reproducibly from the lockfile with WP Scoper. ([#339](https://github.com/wp-slimstat/wp-slimstat/issues/339))
* Real-time shows the visitors, pages and countries online and the minute chart as soon as the page opens. In the 6.0.0 beta they read 0 until the first refresh a minute later.

**Security and privacy**
* Fixed a SQL injection that any logged-in user could reach on sites with the "Posts and Pages" report column turned on (off by default). Found in-house; no report of it in the wild.
* Shortcodes show personal data, access logs and user reports only to people allowed to view analytics; visitors see nothing.
* WooCommerce order-access keys are removed from newly stored page URLs and referrers.
* Shortcode text and campaign values stay escaped and inert across forms, AJAX, summaries and shortcodes.

**Translators:** new and reworded strings need translation; a few labels show in English until then.

= 5.5.0 - 2026-06-24 =

**New: Goals & Funnels**

- **Goals** — track a conversion such as a signup, checkout, or pricing-page view, with its unique visitors, total conversions, and conversion rate (retroactive over your full visit history).
- **Funnels** — chain 2 to 5 steps into a journey and see exactly where visitors drop off at each stage (SlimStat Pro).
- **Funnel templates** — start from a ready-made funnel (WooCommerce purchase, checkout completion, landing to contact, and more) instead of building every step by hand.

**Security**

- Fixed a stored cross-site scripting (XSS) issue on sites using the **Cloudflare** geolocation provider: a crafted `CF-IPCountry` request header could be saved as a visitor's country and run script when an administrator opened the Audience or Access Log report. The country is now validated to a two-letter code before it is stored, and country and language values are escaped everywhere they are rendered into report flag images and links. Reported via WPScan.

**Filters & traffic sources**

- Fixed: Google Discover and other Android/iOS app traffic is recorded again. Since 5.4.0, referrers that start with `android-app://` (such as `com.google.android.googlequicksearchbox` from Google Discover) were silently dropped, so that traffic showed up as "direct" with no source. The tracker now preserves app-scheme referrers while still blocking unsafe ones. ([#306](https://github.com/wp-slimstat/wp-slimstat/issues/306))
- Fixed: The "is empty" and "is not empty" report filters work again. Since 5.4.0 they were silently ignored — the filter chip appeared but every row was still shown — and the filter was lost when you paginated, refreshed, or changed the date range. They now apply on the first click and survive in-session navigation. ([#305](https://github.com/wp-slimstat/wp-slimstat/issues/305))
- Fixed: The Access Log filter dropdown now accepts pasted or typed values that aren't in the visible list. Previously, on busy sites, a value clearly visible in the log (for example a specific IP) could return "No matching options found" and the filter couldn't be applied. The dropdown now searches the full column history and lets you apply the value you typed. ([#298](https://github.com/wp-slimstat/wp-slimstat/issues/298))

**Reports & admin UI**

- Fixed: In the Real-Time view, "User Logged In / Logged Out" entries show the username cleanly again. Some logins were displaying with stray brackets (e.g. `[jane]`) or leaking unrelated note data because of a change to how login notes are stored; usernames that contain a colon now render correctly too.
- Fixed: Stats shortcodes can display the Country, Browser, Platform and Language columns again, and the `w="*"` (all columns) shortcut works. These were valid columns but were silently rejected and returned an empty result. ([#277](https://github.com/wp-slimstat/wp-slimstat/issues/277))
- Fixed: The "Average Visit Duration" figure is correct again. It was formatted with a month number instead of minutes — for example 10 minutes showed as "01:00" — and now shows minutes:seconds (and hours for long sessions) properly. ([#78](https://github.com/wp-slimstat/wp-slimstat/issues/78))
- Added: Access Log author rows now include a direct link to the user's WordPress profile, alongside the existing link to their posts. The link only appears for users you have permission to edit. ([#273](https://github.com/wp-slimstat/wp-slimstat/issues/273))
- Added: The Settings page now shows when the GeoIP database was last downloaded (or "Never" if it hasn't been downloaded yet). ([#77](https://github.com/wp-slimstat/wp-slimstat/issues/77))
- Added: The Access Log now shows its color-code legend inline on the page instead of only inside a hover tooltip. ([#281](https://github.com/wp-slimstat/wp-slimstat/issues/281))

**Compatibility & stability**

- Removed: The admin "Feedback" widget (powered by feedbackbird.io) has been removed. It loaded a script from a third-party CDN and sent your email address, PHP version, and active-plugin list off-site with no opt-out. SlimStat no longer makes this external call.
- Fixed: WordPress admin no longer crashes on PHP 7.4 hosts. Some admin pages were calling a function that only exists in PHP 8.0 and newer, which broke wp-admin entirely. Replaced with a compatible alternative.
- Fixed: Visit tracking no longer fails with a 500 error on hosts that don't have the optional PHP `fileinfo` extension (common on managed and minimal PHP builds). When the extension is missing, the plugin now falls back to its built-in browser detector and shows a dismissible admin notice so you can ask your host to enable the extension or turn off the Browscap library.
- Fixed: An IP-filter bug on PHP 8.1 silently added 8 extra binary bits when the tracker was handed an invalid IP, which could make rules like "ignore my IP" behave incorrectly. Filters now match correctly across all PHP versions.
- Fixed: On PHP 8.0 and newer, clearing the Posts-list "pageviews in the last N days" interval no longer rendered an empty day count in the column header — it now falls back to 28 days exactly as it always did on PHP 7 (a PHP 8.0 comparison-semantics change had broken the fallback).
- Tested up to WordPress 7.0. Removed an obsolete WordPress-3.3 version check that read an internal global directly.

**PHP 8.1+ readiness**

- Cleaned up six internal function signatures so they no longer trigger PHP 8.1+ deprecation warnings in your `debug.log`. These warnings would have become fatal errors on PHP 9.0 — the plugin is now ready for that transition.
- Added a compatibility shim so modern PHP idioms (like `str_contains`) work the same on older PHP 7.4 hosts. No behavior change for end users.

**Quality & developer experience**

- Expanded automated CI testing to cover PHP 7.4 through 8.5 (was 7.4–8.3). The PHP 7.4 lane now runs real tests on every change instead of just lint checks — which is what caught the bugs above before they could ship.
- New regression guards make sure the same class of compatibility issues can't sneak back in.
- Added a `CONTRIBUTING.md` documenting the test suite for contributors, plus a few small style cleanups in the tests themselves.
- CI now boots the full WordPress version matrix (5.6 → 7.0) end-to-end on every relevant change, instead of testing a single version, so version-specific regressions surface before release. PHP 8.0/8.3/8.4 are now also blocking lanes (were nightly-only).
- Added PHPStan static analysis to catch type and null-safety issues before they ship.
- Migrated the admin JavaScript off the jQuery event shorthands that jQuery 4.0 removes (no behavior change on today's jQuery). The bundled third-party libraries remain shimmed by jQuery Migrate.
- Removed a stray, never-loaded bundled Symfony helper file.

= 5.4.12 - 2026-05-13 =

**Security**

- Authenticated SQL injection in the chart AJAX endpoint (`wp_ajax_slimstat_fetch_chart_data`) is now blocked. `chart_data.where` is validated against the registered report definitions before being inlined into the SQL query — only WHERE clauses declared by trusted reports (and by Pro addons that register reports via the `slimstat_reports_info` filter) are accepted. Reported via Patchstack (CVSS 8.5, High). The `data1` / `data2` allowlist introduced in PR #232 already covered the aggregate-expression vector; this release closes the parallel `where` vector.
- Patched unauthenticated stored XSS via the `User-Agent` header ([CVE-2026-7634](https://nvd.nist.gov/vuln/detail/CVE-2026-7634), CVSS 7.2). `Storage::updateRow()` now mirrors `insertRow()`'s `sanitize_text_field()`/`sanitize_url()` loop so a redirect (`Processor::updateContentType`) or AJAX follow-up (`Ajax::process` navigation/outbound/event branches) can no longer overwrite the inserted row with raw HTML. The User-Agent header is also sanitized on capture in `Browscap::_get_user_agent()`, and `wp_slimstat_reports::inline_help()` defangs unsafe HTML via `wp_kses_post()` before rendering — defense in depth across capture, storage, and output. Reported by Supakiad S. (m3ez) — E-CQURITY (Thailand) via Wordfence. Required `show_complete_user_agent_tooltip` to be enabled (off by default) for the stored payload to render in the admin Browsers report.

**Bot detection hardening**

- Chrome-based mobile Googlebot and Bingbot are now correctly blocked when Browscap classifies them as mobile devices (#14843, [#291](https://github.com/wp-slimstat/wp-slimstat/issues/291)). The bot-detection safety net previously only re-checked desktop-classified UAs (`browser_type === 0`); it now re-checks every non-crawler type (desktop, mobile, touch) so Android/Chrome-suffixed crawler UAs no longer slip through.
- Google-InspectionTool mobile UA is now detected as a crawler on both client and server tracking modes.
- `BOT_GENERIC_REGEX` extended with 15 new vendor-specific tokens to catch bare-name bots that expose neither a URL nor a conventional `bot`/`crawl`/`spider` keyword: Mediapartners-Google, Google-InspectionTool, Google-Site-Verification, Google Favicon, GoogleOther, GoogleAgent-Mariner (new March 2026), Google-Safety, DuplexWeb-Google, BingPreview, YandexDirect, YandexFavicons, WhatsApp preview, SkypeUriPreview, anthropic-ai, cohere-ai.

**Tests**

- 40-cell local real-production matrix (10 UAs × 2 tracking modes × 2 branches) verified every bot blocked on the fix branch with zero regressions on real browsers.
- Unit tests converted to static `@dataProvider` methods for PHPUnit 10/11 compatibility.

= 5.4.11 - 2026-04-17 =

**Report fixes**

- Clicking next/previous page in the Access Log no longer resets your date range — it stays on the dates you picked ([#287](https://github.com/wp-slimstat/wp-slimstat/issues/287))
- The auto-refresh interval in Settings → Reports is now respected. Previously the countdown was stuck at 60 seconds no matter what you set ([#258](https://github.com/wp-slimstat/wp-slimstat/issues/258))
- All "Recent" panels (Users, Posts, Pages Not Found, Outbound Links, Downloads, Countries, Browsers, Languages, Operating Systems, Viewport Sizes, Categories, Tags) now show unique items instead of duplicating the same entry for every pageview ([#288](https://github.com/wp-slimstat/wp-slimstat/issues/288))
- The last page of the Access Log now shows data instead of "No data to display" — the query engine correctly distributes OFFSET across split date-range partitions
- Pagination totals are now consistent — the count no longer changes when you move between pages
- Top Web Pages and other "Top" reports now respect the result limit after merging split date-range partitions — previously up to 2× the configured limit could leak through
- Top reports are re-sorted after split-query merge so row order stays correct when counthits change after summing partitions
- Top Posts now normalizes trailing slashes, matching the Recent Posts panel
- Currently Online panel switched to grouped query — no more duplicate IPs
- Recent Outbound Links now aggregates by URL with hit counts and shows the most recent timestamp in the tooltip
- Top Outbound Links and Recent Outbound Links now use the correct sort order — Recent sorts by last click time, Top sorts by hit count ([#15081](https://github.com/wp-slimstat/wp-slimstat/issues/15081))
- Outbound link URLs are now sanitized before storage, and the concatenation column is capped at 2048 characters to prevent unbounded growth ([#15081](https://github.com/wp-slimstat/wp-slimstat/issues/15081))
- Navigating past the last page of a report no longer shows a blank page — pagination now clamps to the nearest valid page
- Top report hit counts and percentages are now shown inline (count + percentage) instead of swapping between the two
- Split-query merge now correctly preserves duplicate rows for non-aggregated queries (e.g. Access Log)
- Visit Duration report buckets are now sorted by most hits first, with Average Visit Duration always at the bottom

**Tracking & bot detection**

- Chrome-based crawlers (Googlebot, Bingbot) that Browscap identifies as regular browsers are now caught by a UA keyword safety net ([#291](https://github.com/wp-slimstat/wp-slimstat/issues/291))
- Bots that execute JavaScript are now checked on follow-up AJAX events, not just the initial pageview ([#291](https://github.com/wp-slimstat/wp-slimstat/issues/291))
- Browscap result is memoized within each PHP request to avoid repeated file I/O on follow-up AJAX calls
- Googlebot and Bingbot UA regex patterns loosened to match Chrome-based variants that don't end with the expected suffix

**Heatmap**

- Click position sanitization now validates strict "x,y" format — tampered payloads are rejected outright instead of being character-stripped ([#278](https://github.com/wp-slimstat/wp-slimstat/issues/278), [#293](https://github.com/wp-slimstat/wp-slimstat/issues/293))
- New one-time migration recovers corrupted heatmap positions where the comma was previously stripped, restoring historical click coordinates when a single unambiguous split exists ([#278](https://github.com/wp-slimstat/wp-slimstat/issues/278))

**Usability improvements**

- Auto-refresh pauses when you hover over the Access Log, scroll inside it, or switch to another browser tab — no more losing your place
- Scroll position is preserved across refreshes — the panel no longer jumps to the top
- Report panels now use native scrolling with a visible scrollbar. Fixes the long-standing issue where the scrollbar was invisible or unusably slow on macOS ([#156](https://github.com/wp-slimstat/wp-slimstat/issues/156))

**Developer notes**

- The bundled SlimScroll jQuery plugin has been removed. If your code listens for `slimscrolling` or `slimscroll` events, switch to the native `scroll` event on `.inside` containers.
- "Top" reports no longer use SQL OFFSET — pagination is handled PHP-side via `array_slice` after the full result set (up to `limit_results`) is fetched. Custom report code that relied on SQL-level pagination for `get_top()` should be updated.
- Added `.githooks/pre-commit` hook that runs `php -l` on all staged PHP files.

= 5.4.9 - 2026-04-03 =
* Fix: Scoped sortable handler to Slimstat Customize page only — prevents corrupting WordPress Dashboard widget layout
* Fix: Use sanitized URI in dashboard widget enqueue condition for consistency

= 5.4.8 - 2026-03-31 =

This release fixes remaining tracking issues from the 5.4.x upgrade cycle. If you upgraded from
5.3.x through 5.4.0-5.4.6, this update restores session cookies and client-side tracking automatically.

**Tracking**
- Session cookies now restored for all upgrade paths, not just GDPR-disabled sites
- Client-side (JavaScript) tracking restored — fixes zero tracking on cached sites
- Returning visitors are now recognized correctly again thanks to restored fingerprint generation
- Consent check in the browser now matches the server-side logic when the SlimStat banner is off

**External Database Addon**
- Charts, reports, real-time analytics, filters, and visit counters now all query the correct database when using the External DB addon

**Reports & Filters**
- Country percentages no longer exceed 100% — stale cache cleared for live date ranges ([#270](https://github.com/wp-slimstat/wp-slimstat/issues/270))
- The red "x" button to remove a filter works again
- Outbound Link, Notes, and Category filters now show individual values instead of jumbled strings
- Chart granularity (Daily/Weekly/Monthly) now saves correctly and syncs across all charts ([#265](https://github.com/wp-slimstat/wp-slimstat/issues/265))

**Browscap (Browser Detection)**
- Browser detection library now downloads and extracts reliably on all hosts ([#14843](https://github.com/wp-slimstat/wp-slimstat/issues/14843))
- Errors show specific failure details instead of generic messages

= 5.4.6 - 2026-03-23 =

We heard you — upgrading to 5.4.x broke tracking for many of you. Visitor counts dropped to
zero, IPs were masked without your permission, and a consent banner appeared on sites that
never asked for one. This release fixes all of that. After updating, your site works the way
it did before 5.4.0 — no manual steps required.

If you want to enable GDPR features
- Consent banner: Settings → Tracker → Data Protection → GDPR Compliance Mode = On, then
  Settings → Tracker → Consent Management → choose SlimStat Banner, WP Consent API, or
  Real Cookie Banner
- Anonymize IPs: Settings → Tracker → Data Protection → Anonymize IP Addresses = On
- Hash IPs: Settings → Tracker → Data Protection → Hash IP Addresses = On

Fixed
- Visitor counts dropping to zero after upgrading: a consent banner was silently enabled on
  every site, blocking all anonymous visitors. The banner is now off by default. If you had
  configured opt-in or opt-out privacy features in an earlier version, we detect that and
  keep consent enabled for you automatically.
- IPs being masked or hashed without your permission: v5.4.0 changed IP storage defaults,
  so full IP addresses were replaced with anonymized or hashed values. Your IPs are now
  stored in full again, matching pre-5.4 behavior.
- Tracking broken on sites using WP Rocket, W3TC, or other caching plugins: fresh installs
  defaulted to server-side tracking, which doesn't work with page caching. We've restored
  browser-based (JavaScript) tracking as the default — it works with every caching setup.
- Ad-blocker bypass failing after plugin updates: the bypass URL included the plugin version,
  so cached pages had a stale URL after every update. The bypass URL is now stable across
  versions, and we flush the rewrite rules on activation so caching plugins route it correctly.
- Internal tracking URLs and bypass file URLs appearing as pages in the Access Log. All
  SlimStat-internal URLs are now filtered from both reports and server-side tracking.
- Access Log pagination showing the same rows when clicking the next-page arrow. The second
  page now correctly shows the next set of results.
- Pageviews silently lost when a transport fails: the tracker now tries adblock-bypass, AJAX,
  and REST fallbacks before giving up.
- Stale cached tracker data causing abandoned pageviews: the tracker recovers gracefully.
- "Respect Do Not Track" setting only working when GDPR mode was on: DNT is now honored
  regardless of your GDPR setting. The DNT toggle is now always visible in settings.
- Migration admin notice linking to a non-existent settings page. The link now correctly
  opens Settings → Tracker → Data Protection.

Improved
- Tracker health diagnostics now distinguish between fatal errors and recoverable warnings.
- Session cookies are restored by default — returning visitors are recognized across pages
  again, just like in v5.3.x.
- Cookie info registered with WP Consent API now uses proper plural-aware translations.

= 5.4.5 - 2026-03-20 =

**Fixed**
- User exclusion rules now work correctly across all consent and role scenarios ([#246](https://github.com/wp-slimstat/wp-slimstat/issues/246))
- GDPR consent banner now displays reliably on cached pages
- Tightened security on report filters and fingerprint inputs ([#243](https://github.com/wp-slimstat/wp-slimstat/issues/243), [#244](https://github.com/wp-slimstat/wp-slimstat/issues/244))
- Attachments now appear under their correct content type in reports ([#236](https://github.com/wp-slimstat/wp-slimstat/issues/236))
- Dashboard widget styles no longer conflict with other plugins ([#247](https://github.com/wp-slimstat/wp-slimstat/issues/247))
- Increased Access Log widget height on the WordPress Dashboard
- Visit tracking no longer loses data when multiple events fire quickly

= 5.4.4 - 2026-03-17 =

Fixed
- Chart data not showing due to incorrect bounds check ([PR #232](https://github.com/wp-slimstat/wp-slimstat/pull/232))
- Weekly chart not showing today's data and not respecting start_of_week setting ([PR #235](https://github.com/wp-slimstat/wp-slimstat/pull/235))

Improved
- Added `cpt:` prefix guidance to content type exclusion setting

= 5.4.3 - 2026-03-16 =

Fixed
- Fixed fatal error on servers without the PHP calendar extension ([PR #229](https://github.com/wp-slimstat/wp-slimstat/pull/229))
- Added defensive fallback for corrupted `start_of_week` option in calendar-related reports

Improved
- Moved day names array to a class constant in DataBuckets for better maintainability

= 5.4.2 - 2026-03-15 =

Fixed
- Fixed tracking data not being recorded on some server configurations — REST API and admin-ajax endpoints now return responses correctly ([PR #218](https://github.com/wp-slimstat/wp-slimstat/pull/218))
- Fixed visitor locations showing a proxy server IP instead of the real visitor IP on Cloudflare-powered sites ([#150](https://github.com/wp-slimstat/wp-slimstat/issues/150))
- Fixed 503 errors that could occur on high-traffic sites due to inefficient visit ID generation ([#155](https://github.com/wp-slimstat/wp-slimstat/issues/155))
- Fixed excessive server requests when WP-Cron is disabled, caused by repeated geolocation lookups ([#164](https://github.com/wp-slimstat/wp-slimstat/issues/164))
- Fixed a CSS rule that could accidentally disable animations across your entire site, not just on SlimStat pages ([#167](https://github.com/wp-slimstat/wp-slimstat/issues/167))
- Fixed outbound link clicks, file downloads, and page-exit events not being recorded — a silent regression in recent versions ([#174](https://github.com/wp-slimstat/wp-slimstat/issues/174))
- Fixed consent rejections being ignored — visitors who declined tracking could still be tracked, and unconfigured consent types were incorrectly treated as granted ([PR #178](https://github.com/wp-slimstat/wp-slimstat/pull/178))
- Fixed a crash when the WP Consent API plugin is not installed alongside SlimStat ([PR #172](https://github.com/wp-slimstat/wp-slimstat/pull/172))
- Fixed a crash during background geolocation database updates ([#180](https://github.com/wp-slimstat/wp-slimstat/issues/180))
- Fixed geolocation database updates not retrying after a failed download — previously blocked retries for up to a month ([PR #185](https://github.com/wp-slimstat/wp-slimstat/pull/185))
- Fixed admin page styling conflicts with WordPress core styles ([PR #175](https://github.com/wp-slimstat/wp-slimstat/pull/175))
- Fixed Email Reports page layout not matching other SlimStat admin pages ([PR #177](https://github.com/wp-slimstat/wp-slimstat/pull/177))
- Fixed browser detection failing due to a library compatibility issue ([#187](https://github.com/wp-slimstat/wp-slimstat/issues/187))
- Fixed the external page tracking snippet being completely broken — the snippet only set the legacy `ajaxurl` parameter while the tracker expects transport-specific endpoints ([#220](https://github.com/wp-slimstat/wp-slimstat/issues/220))

Improved
- Every fix in this release is backed by ~329 automated tests across 46 test files — covering tracking, geolocation, consent, performance, and upgrade safety
- Restored the server-side tracking API (`wp_slimstat::slimtrack()`) for themes and plugins that track visits programmatically ([#171](https://github.com/wp-slimstat/wp-slimstat/issues/171))
- Unique visitor counts now work correctly even when IP addresses are anonymized or hashed ([PR #178](https://github.com/wp-slimstat/wp-slimstat/pull/178))
- 261+ previously untranslated strings are now available for translation in all languages ([#173](https://github.com/wp-slimstat/wp-slimstat/issues/173))
- Geolocation now works consistently across all request types, including background tasks
- DB-IP restored as the default geolocation provider for new installations
- Faster admin page loads by removing redundant database queries ([PR #189](https://github.com/wp-slimstat/wp-slimstat/pull/189))

= 5.4.1 - 2026-03-09 =

- The GDPR consent banner message, accept, and decline labels can now be translated with WPML and Polylang ([#145](https://github.com/wp-slimstat/wp-slimstat/issues/145))
- Fixed the GDPR consent banner appearing even when GDPR Compliance Mode was turned off ([#140](https://github.com/wp-slimstat/wp-slimstat/issues/140))
- Fixed duplicate Accept/Deny buttons showing in the consent banner when the custom message contained links ([#144](https://github.com/wp-slimstat/wp-slimstat/issues/144))
- Fixed charts not loading in older browsers including Firefox before version 121 ([#139](https://github.com/wp-slimstat/wp-slimstat/issues/139))
- Fixed a potential error when chart data was missing from the page
- Fixed real URLs (e.g., privacy policy links) being incorrectly stripped from the consent banner message
- Fixed refresh button not resetting countdown timer ([#153](https://github.com/wp-slimstat/wp-slimstat/issues/153))


= 5.4.0 - 2026-03-08 =

- Full release notes → [WordPress Real-time Analytics Plugin](https://wp-slimstat.com/wordpress-analytics-plugin-slimstat-5-4-release-notes/?utm_source=wordpress&utm_medium=changelog&utm_campaign=changelog&utm_content=5-4-0) – Slimstat 5.4 – Real-Time, Real Privacy

Breaking
- Legacy internal REST/tracker APIs changed; custom add-ons using old internals must update. See the Migration Guide for details.

New
- View real-time site stats directly from the WordPress admin bar — see online visitors, pageviews, and top pages at a glance.
- Hover over any bar in the real-time chart to see detailed analytics in an interactive tooltip.
- Refreshed analytics experience with a redesigned header and richer real-time visuals.
- Integration with Consent Management Platforms (CMPs) for GDPR compliance: WP Consent API support with configurable consent categories
- GDPR Compliance Mode toggle - Enable/disable GDPR compliance requirements (default: enabled)
- Consent change listener that automatically resumes tracking when user grants consent via CMP.
- Centralized consent utility (`Consent` class) for tracking eligibility and PII operations.
- GDPR-compliant salted hash IP address functionality with daily salt rotation for enhanced privacy protection.
- IP-based rate limiting for AJAX tracking to prevent excessive requests and improve security.
- WordPress Privacy Policy content registration for GDPR Article 13/14 compliance with built-in data export/erase support.
- Admin migration tools to optimize key database indexes and improve report responsiveness.

Enhancement
- Optimized script enqueuing to load scripts in the footer for better page load times.
- Redesigned date picker with persistent date range for improved reporting UX.
- Improved flag icon rendering in reports with better readability checks.
- Optimized transient caching for remote API responses in the i18n module.
- Refactored code structure with new Query manager and improved caching system.
- Added 'Clear Cache' button functionality for better cache management.
- Moved Query class to src directory following PSR-4 autoloading standards.
- The geolocation functionality has been completely refactored and improved. It now correctly handles different providers, including DB-IP (the default), MaxMind (which requires a free license key), and Cloudflare. The underlying logic for downloading, updating, and using the geolocation database has been fixed to ensure that location data is accurately tracked and stored.
- Refactored GDPR architecture - consent management fully delegated to external CMPs.
- Smart IP handling - automatically upgrades from anonymized/hashed IP to full IP when consent is granted.
- Improved JavaScript consent handling with polling-based consent state monitoring.
- Enhanced code quality with proper namespace imports and Query builder pattern throughout.
- Conditional fingerprint storage - only collected when PII is allowed.
- Better privacy controls - anonymous tracking option prevents all PII collection.
- Code modernization with arrow functions and improved caching in Query class.
- Default data retention period set to 420 days (14 months) for GDPR compliance.

Fix
- Fixed SlimStat JavaScript API not being accessible to external code (e.g., opt-out buttons, custom tracking) after bundling changes ([#121](https://github.com/wp-slimstat/wp-slimstat/issues/121), [#109](https://github.com/wp-slimstat/wp-slimstat/issues/109))
- Fixed FingerprintJS v4 compatibility issues that could affect visitor fingerprint tracking.
- Fixed date-range, timezone, and report-filter issues that caused incorrect analytics output.
- Fixed IP processing and geolocation edge cases for more accurate visitor reporting.
- Enhanced query security and cleanup for better data integrity.
- Optimized database indexing, caching, and AJAX handling.
- Legacy mode now conservatively denies PII collection when GDPR enabled and no CMP configured.
- Consent revocation properly deletes tracking cookie when user opts out via banner.
- Removed legacy cookie-based opt-in/opt-out handling for cleaner, CMP-based consent flow.

Security
- Stronger SQL/XSS protections, stricter nonce validation, timing-safe HMAC checks, and improved IP hashing/anonymization.

> **For add-on developers**: This release includes breaking API changes. Add-ons using `RESTService`, direct property access to `$data_js`/`$stat`, or calling `wp_slimstat::slimtrack()` directly must be updated.

= 5.3.6 =
* Security: Hardened output escaping in reports

= 5.3.5 - 2025-12-31 =
* Security: Hardened plugin security

= 5.3.4 - 2024-12-28 =
* Security: Hardened plugin security

= 5.3.3 - 2025-12-17 =
* Maintenance: Stability and compatibility improvements.

= 5.3.2 - 2025-11-24 =
- Fix: Minor improvements & Hardened plugin security.

= 5.3.1 - 2025-09-09 =
- **Fix**: Resolved "Invalid Date, NaN" error in monthly charts for 12-month ranges.
- **Fix**: Real-time report date filters not properly cleared during auto-refresh.
- **Fix**: Real-time report not updating at midnight with filters.
- **Fix**: Undefined variable $unpacked in PHP tracking logic;
- **Enhancement**: Enhanced responsive design for the "Access Log" report.
- **Enhancement**: Improved tracking logic to prevent duplicate pageviews and events.
- **Enhancement**: Enhanced interaction tracking and heartbeat finalization.
- **New**: Real-time data visualization with live analytics dashboard for instant insights.
- **New**: GDPR-compliant salted hash IP address functionality for enhanced privacy protection.
- **New**: IP-based rate limiting for AJAX tracking to prevent excessive requests and improve security.

= 5.3.0 - 2025-08-25 =
- Full release notes → [WordPress Real-time Analytics Plugin](https://wp-slimstat.com/wordpress-analytics-plugin-slimstat-5-3-release-notes/?utm_source=wordpress&utm_medium=changelog&utm_campaign=changelog&utm_content=5-3-0) – Slimstat 5.3 – Smarter Charts, Better Tracking

- **New**: Tracker type options (REST API + Ad-blocker bypass) for improved tracking flexibility.
- **New**: Support for WordPress date format setting in charts.
- **New**: Hourly, daily, weekly, monthly, and yearly chart granularities for deeper insights.
- **Enhancement**: Redesigned line charts for better readability.
- **Enhancement**: Compatibility with WordPress's Interactivity API for seamless integration.
- **Enhancement**: Added new 3 date ranges formats (Last 2 weeks, Previous month, This month).

= 5.2.13 - 2025-04-29 =
- **Fix**: Resolved issues with pagination in reports.

= 5.2.12 - 2025-04-26 =
- **Enhancement**: Removed red color from report export boxes to reduce eye strain and improve user experience.

= 5.2.11 - 2025-04-25 =
- Full release notes → [WordPress Real-time Analytics Plugin](https://wp-slimstat.com/wordpress-analytics-plugin-slimstat-5-2-11-release-notes/?utm_source=wordpress&utm_medium=changelog&utm_campaign=changelog&utm_content=5-2-11) – SlimStat 5.2.11 Release Notes
- **Visual Enhancement**: Improved UI with eye-catching visual elements for better user experience.
- **Enhancement**: Optimized SQL query to reduce the chances of errors and improve overall performance.
- **Enhancement**: The "Export" button for non-Pro users now links to the Slimstat PRO version page, improving clarity around upgrade options.
- **Enhancement**: Added support for the WordPress date format setting for the charts.
- **Fix**: Fatal error in EmailReportsAddon.php for missing `get_plugins` method.
- **Fix**: Prevented PHP warning by checking if 'referer' array key is set in searchterms reports view.
- **Fix**: Fix a database error related to the notes column.
- **Fix**: Prevented horizontal scrolling in the reports area and improved page loading animations by ensuring styles are applied correctly.
- **Fix**: Addressed several user-reported issues to enhance overall stability and user experience.
- **Fix**: Investigate and resolve the "Division by zero" fatal error in `wp-slimstat-db.php` caused by PHP version 8.2.22. Further investigation needed to determine the root cause and provide a fix.

= 5.2.10 - 2025-03-09 =
- **Enhancement**: Improved SQL update query to support offset with `LIMIT`.

= 5.2.9 - 2024-11-12 =
- **Enhancement**: Ensured compatibility with WordPress version 6.7.
- **Fix**: Resolved the Top Referring Domain Issue.

= 5.2.8 - 16.10.2024 =
* Fix: UTF-8 characters are now preserved during sanitization.

= 5.2.7 - 11.10.2024 =
* Fix: Minor improvements & Hardened plugin security.

= 5.2.6 - 10.09.2024 =
* Enhancement: Optimized sorting of originating IP methods for better performance.
* Enhancement: Improved backward compatibility and minor improvements.
* Fix: Resolved issue with the Top Cities shortcode in widget display.
* Dev: Introduced new filter `slimstat_track_event_enabled` for enhanced customization.

= 5.2.5 - 05.08.2024 =
* Enhancement: Mozart: Implemented to avoid plugin namespace conflicts.
* Enhancement: Replaced default IP lookup service with a new provider offering fewer limitations and integrated map functionality.
* Fix: Resolved an issue occurring during the uninstallation process in certain cases.

= 5.2.4 - 17.07.2024 =
* Fix: Resolved issues with capabilities in the sub-menu.
* Enhancement: Added a missing title for Screen Options.

= 5.2.3 - 03.07.2024 =
* Fix: Resolved issue with extracting the MaxMind GeoIP database file.
* Enhanced: Added backward compatibility for the GeoIP database.
* Enhanced: Included the plugin version in admin.js to prevent browser caching issues.

= 5.2.2 - 26.06.2024 =
* New: Automatic and manual updates added for GeoIP Database and Update strings.
* Fix: Array slice error in admin reports view.
* Enhanced: Improvements to GeoIP Database functionality.

= 5.2.1 =
* Fix: Resolved issue with saving the GeoIP Database Update Source field value in the settings.
* Fix: Corrected the `upload_dir` bug.
* Fix: Addressed multiple bugs affecting GeoIP and Browscap functionalities.

= 5.2 =
* New: Added option to load Maxmind GeoIP from [jsDelivr](https://www.jsdelivr.com/) without requiring a license
* Fix: Resolved reset factory bug
* Fix: Addressed Deprecated Warning: Ensure referer is set before parsing URL
* Enhancement: Auto-loaded Vendor libraries and performed cleanup
* Enhancement: Cleaned up Utils classes and improved method naming
* Enhancement: Made minor improvements

= 5.1.5 =
* Enhancement: Minor improvements.

= 5.1.4 =
* Fixes: Update maxmind plugin to get `wp_slimstat` version
* Enhancement: Sanitized input `filter_array`
* Enhancement: Added minimum cap to ajax callback report to prevent unauthorized use by low-privileged users

= 5.1.3 =
* Enhancement: PHP v8.2 compatibility
* Enhancement: Refactor IP Anonymization Logic to Use `wp_privacy_anonymize_ip()` Function
* Enhancement: Enhance exclusion options in fingerprinting prevention
* Enhancement: Fix passing Fingerprint2 options
* Enhancement: Updated jQuery Dependency for SlimStat vMap Scripts in Reports
* Enhancement: Minor improvements and cleanups and fixed some wrong documents URLs
* Enhancement: Updated reference to Git repository to download the latest Browscap
* Enhancement: Updated the POT file

= 5.1.2 =
* Fix: Fixed loading of Constants.php for users not logged in.
* Enhancement: Improved CSS color styles for new visitors.

= 5.1.1 =
* Enhancement: Ensured compatibility with PHP version 8.2.
* Enhancement: Refined color scheme to enhance differentiation and visibility of new visitors.
* Fix: An issue with handling multiple array parameters in URLs.

= 5.1 =
We're excited to announce the release of Slimstat v5.1! This update includes a big design change, as well as a number of new features and improvements.

* New: Improved layout and design. We've tidied up the design so it's clearer and more user-friendly. We've also chosen softer colors to make the design easier on the eyes.
* New: Add-Ons are back, but they've been formally collected into a version pack called [SlimstatPro](https://wp-slimstat.com/pricing).
* Fix: Plenty of improvements and error fixes.

We still have some plans to make Slimstat better, so please keep your feedback coming, please [click here](https://wp-slimstat.com/1973/big-changes-slimstat-v5-1/) to read more.

= 5.0.10.2 =
* Fix: The shortcode issues have been fixed
* Fix: Displaying the Access Log IPs have been fixed

= 5.0.10 =
* Fix: Skip Error Responses: Handling Empty Referer in Results Array
* Fix: Escape shortcode attributes
* Fix: Skip to accept the invalid argus in shortcode
* Fix: Minor improvements & Hardened plugin security

= 5.0.9 =
* Fix: Hardened plugin security and sanitization of GeoIP argument

= 5.0.8 =
* Fix: Fixed the save customize page issue.

= 5.0.7 =
* Fix: Resolved an issue with chart dataSet.
* Fix: Fixed the messy layout on the customize page.

= 5.0.6 =
* New: Integrated a Feedback button powered by [FeedbackBird!](https://feedbackbird.io/) in the admin area to gather user feedback.
* Fix: Resolve STRPOS error when enqueuing scripts.
* Fix: Ensure backward compatibility for null values.
* Fix: Fix broken access in delete_pageView and notices_handler functions.
* Fix: Resolve escaping issue with literal '%' character in wpdb->prepare().

= 5.0.5.1 =
* Fix: Backward compatibility

= 5.0.5 =
* Fix: Hardened plugin security and prepare the queries
* Fix: Fixed comparison view issue
* Fix: Removed GeoIP download archive in error cases as well

= 5.0.4 =
* Fix: Backward compatibility

= 5.0.3 =
* Fix: Fix & compatibility with the Add-Ons

= 5.0.2 =
We recently encountered an issue with the license of some libraries that did not comply with [WordPress.org](http://wordpress.org/) regulations. As a result, we have replaced those libraries in this release:

* Fix: Replaced the chart library from amCharts with Chart.js.
* Fix: Replaced the map world library from AmMap with JQVMap.
* Fix: Improved plugin security and argument sanitization.

= 4.9.4 =
* Fix: Hardened plugin security and sanitization of arguments

= 4.9.3.3 =
* Fix: Disabled shortcode's filtering WHERE statement and make security harder.

= 4.9.3.2 =
* Fix: The filtering issue

= 4.9.3.1 =
* Fix: Query issue in UTF-8 slugs

= 4.9.3 =
* Update: New logo and icon for the plugin!
* Fix: Hardened plugin security and sanitization of user input and escaped output

= 4.9.2 =
* Fix: Fixed tweak notice errors while activating the plugin in fresh installation
* Update: Tested up to WordPress v6.1

= 4.9.0.1 =
* Fix: Entries in the Top Referring Domains report were pointing to broken links (thank you, [s7ech](https://github.com/slimstat/wp-slimstat/issues/21)).
* Fix: The new Browscap Library requires at least PHP 7.4, up from 7.1. (thank you, [Daniel Jaraud](https://github.com/slimstat/wp-slimstat/issues/22)).

= 4.9 =
* New: Browscap Library is now bundled with the main plugin, only definition files are downloaded dynamically.
* New: Support MaxMind License Key for GeoLite2 database downloads.
* New: Speedup Browscap version check when repository site is down.
* New: Delete plugin settings and stats only if explicitly enabled in settings
* Fix: Addressed a PHP warning of undefined variable when parsing a query string looking for search term keywords (thank you, [inndesign](https://wordpress.org/support/topic/line-747-and-line-1574-undefined)).
* Fix: Fixed SQL error when Events Manager plugin is installed, 'Posts and Pages' is enabled, and no events are existing (thank you, [lwangamaman](https://wordpress.org/support/topic/you-have-an-error-in-your-sql-syntax-22/).
* Fix: Starting with 4.9, PHP 7.4+ is required (thank you, [stephanie-mitchell](https://wordpress.org/support/topic/slimstats-4-8-8-1-fails-on-php-5-3-26-but-no-warning-during-installation/).
* Fix: Opt-Out cookie does not delete slimstat cookie.

= 4.8.8.1 =
* Update: The Privacy Mode option under Slimstat > Settings > Tracker now controls the fingerprint collection mechanism as well. If you have this option enabled to comply with European privacy laws, your visitors' IP addresses will be masked and they won't be fingerprinted (thank you, Peter).
* Update: Improved handling of our local DNS cache to store hostnames when the option to convert IP addresses is enabled in the settings.
* Fix: Redirects from the canonical URL to its corresponding nice permalink were being affected by a new feature introduce in version 4.8.7 (thank you, [Brookjnk](https://wordpress.org/support/topic/slimstat-forces-wordpress-to-use-302-redirects-instead-of-301/)).
* Fix: The new tracker was throwing a Javascript error when handling events attached to DOM elements without a proper hierarchy (thank , you [pollensteyn](https://wordpress.org/support/topic/another-javascript-error/)).
* Fix: Tracking downloads using third-party solutions like [Download Attachments](https://wordpress.org/plugins/download-attachments/) was not working as expected (thank you, [damianomalorzo](https://wordpress.org/support/topic/downolads-stats/)).
* Fix: Inverted stacking order of dots on the map so that the most recent pageviews are always on top, when dots are really close to each other.
* Fix: A warning message was being returned by the function looking for search keywords in the URL (thank you, Ryan).

= 4.8.8 =
* New: Implemented new [FingerPrintJs2](https://github.com/Valve/fingerprintjs2) library in the tracker. Your visitors are now associated with a unique identifier that does not rely on cookies, IP address or other unreliable information. This will allow Slimstat to produce more accurate results in terms of session lenghts, user patterns and much more.
* New: Added event handler for 'beforeunload', which will allow the tracker to better meausure the time spent by your visitors on each page. This will make our upcoming new charts even more accurate.
* Update: Improved algorithm that scans referrer URLs for search terms, and introduced a new list of search engines. Please help us improve this list by submitting your missing search engine entries.
* Update: Added title field to Slimstat widgets (thank you, [jaroslawistok](https://wordpress.org/support/topic/broken-layout-from-3rd-widget-in-footer/)).
* Update: Reverted a change to the Top Web Pages report that was now combining URLs with a trailing slash and ones without one into one result. As James pointed out, this is a less accurate measure and hides the fact that people might be accessing the website in different ways.
* Update: The event tracker now annotates each event with information about the mouse button that was clicked and other useful data.
* Fix: The Country shortcode was not working as expected because of a change in how we handle localization files.
* Fix: Renamed slim_i18n class to avoid conflict with external libraries.

= 4.8.7.3 =
* New: Implemented a simple query cache to minimize the number of requests needed to crunch and display the data in the reports.
* Update: Extended tracker to also record the 'fragment' portion of the URL, if available (this feature is only available in Client Mode).
* Update: Do not show the resource title in Network View mode.
* Fix: Some reports were not optimized for our Network Analytics add-on (thank you, Peter).
* Fix: The notice displayed to share the latest news with our users would not disappear even after clicking the X button to close it (thank you, Anton).
* Fix: The 'Top Web Pages' reports was listing duplicate entries.
* Fix: A regression bug was affecting the Currently Online report, by showing incorrect information for the IP addresses.
* Fix: After resetting the Customizer view, all reports were being listed twice (thank you, Anton).
* Fix: A new feature introduced by our Javascript tracker was not working as expected in IE11 (thank you, [51nullacht](https://wordpress.org/support/topic/js-error-in-wp-slimstat-js321/)).

= 4.8.7.2 =
* Fix: The new tracker was having problems recording clicks on SVG elements within a link (thank you, [pollensteyn](https://wordpress.org/support/topic/javascript-error-typeerror/#post-11926542)).
* Fix: The event handler is now capable of tracking events on BUTTONs within FORM elements.
* Fix: Permalinks containing post query strings were not being recorded as expected.

= 4.8.7.1 =
* Note: We are in the process of deprecating the two columns *type* and *event_description* in the events table, and consolidating that information in the *notes* field. Code will be added to Slimstat in a few released to actually drop these columns from the database. If you are using those two columns in your custom code, please feel free to contact our support team to discuss your options and how to update your code using the information collected by the new tracker.
* Fix: A warning message was being displayed when enabling the opt-out feature with certain versions of PHP.
* Fix: PHP warning being displayed when trying to update some of the add-ons' settings.
* Fix: The new tracker was recording the number of posts on an archive page even when the single article was being displayed.
* Fix: License keys for premium add-ons were not being saved as expected, due to a side effect of the new security features we implemented in the Settings.

= 4.8.7 =
* New: With this update, we are introducing an *updated tracker* (both server and client-side): a new simplified codebase that gets rid of a few layers of convoluted functions and algorithms accumulated over the years. We have been working on this update for quite a while, and the recent conflict with another plugin discovered by some users convinced us to make this our top priority. Even though we have tested our new code using a variety of scenarios, you can understand how it would be impossible to cover all the possible environments available out there. Make sure to clear your caches (local, Cloudflare, WP plugins, etc), to allow Slimstat to append the new tracking script to your pages. Also, if you are using Slimstat to track *external* pages (outside of your WP install), please make sure to update the code you're using on those pages with the new one you can find in Slimstat > Settings > Tracker > External Pages.
* New: Increased minimum WordPress requirements to version 4.9, given that we are now using some more modern functions to enqueue the tracker and implement the customizer feature.
* Update: We tweaked the SQL query to retrieve 'recent' results, and added a GROUP BY clause to remove duplicates. This might affect some custom reports you might have created, so please don't hesitate to contact us if you have any question or experience any issues.
* Update: The columns to store event type and description are being deprecated, and consolidated into the existing 'notes' column. Our function `ss_track()` will only accept the note parameter moving forward. Please update your custom code accordingly. In a few releases, we are going to drop those columns from the database.
* Update: Changed wording on Traffic Sources report to explain what kind of search engine result pages are being counted (thank you, Nina).
* Fix: The button to delete all the records from the database was not working as expected (thank you, [Softfully](https://wordpress.org/support/topic/delete-all-records-doesnt-work/)).
* Fix: When the plugin was network activated on a group of existing blogs, the tables used to store all the records were not initialized as expected, under given circumstances.
* Fix: A bug was affecting certain shortcodes when PHP 7.2 was enabled (thank you, Peter).
* Fix: Emptying one of the settings and saving did not produce the desired effect.
