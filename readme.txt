=== SlimStat Analytics ===
Contributors: veronalabs, coolmann, toxicum, parhumm, mostafas1990
Tags: analytics, statistics, tracking, heatmap, woocommerce analytics
Text Domain: wp-slimstat
Requires at least: 5.6
Requires PHP: 7.4
Recommended PHP extensions: fileinfo (required if the Browscap library is enabled)
Tested up to: 7.2
Stable tag: 6.1.5
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted analytics with privacy controls, cookieless tracking, visitor statistics, campaigns, goals and funnels.

== Description ==
SlimStat Analytics is the real-time WordPress analytics plugin that keeps every visitor on your own server. Most analytics tools quietly hand your audience to someone else's cloud. SlimStat doesn't. Tracked pageviews and interactions are stored in your WordPress database, with consent, IP protection and retention settings controlled by you.

**SlimStat 6** turns that data into answers. A **WooCommerce revenue dashboard** puts net sales, orders and top products right beside your traffic. **Heatmaps** show which pages and buttons people actually click. **Channels and UTM Campaigns** tell you whether a visit came from search, social, email, paid ads or an AI assistant, and which campaign earned it. Set a **goal** and watch it convert, or chain steps into a **funnel** and see exactly where people slip away. And it is all **faster**: SlimStat 6 reads half as many database rows for its charts and writes far less on every pageview, so your site stays quick while you learn more.

**New in SlimStat 6.1:** **Copy Prompt** turns any report into a ready-to-paste prompt for ChatGPT, Claude or any AI assistant, unlimited in the free plugin. Click a country on the Audience Location map to follow it down to its cities. SlimStat → Videos brings video tutorials, loaded only when you ask. With SlimStat Pro, **AI Analysis** writes the findings for you right inside SlimStat.

New installations use protected IPs, no tracking cookie or browser fingerprint before consent, Do Not Track, and scheduled deletion. Configure a consent integration before enabling identifying analytics. Existing installations retain their saved settings; review them for your site and visitors. Thousands of WordPress sites already trust SlimStat to keep their analytics honest, fast and entirely their own.

See SlimStat 6 in action:

https://www.youtube.com/watch?v=cW3xr-0bMMc

= Main Features =
* **Real-time analytics** — Your site's pulse, live. Watch each visit land the instant it happens: the page, the spot on the map, the search or link that sent them, how quickly your server replied, human or bot. No sampling, no 24-hour delay.
* **WooCommerce revenue dashboard** — Net sales, orders, period comparisons, top products and where your buyers came from, in one page next to your traffic. Switch it on when you're ready; order sync runs quietly in the background and supports HPOS. WooCommerce 8.3+ required.
* **Heatmaps** — See which pages get clicked, how often, on which devices, and the five most clicked links and buttons on each page. SlimStat Pro paints full click and scroll heatmaps over your live pages.
* **Channels and UTM campaigns** — Know where every visit really came from: search, social, email, paid, AI assistants and crawlers, or a campaign you tagged. Build and copy campaign links straight from the report.
* **Copy Prompt for AI** — Turn any report into a ready-to-paste prompt for ChatGPT, Claude, Grok or any AI assistant: its rows, period and filters, copied to your clipboard and nowhere else. Unlimited in the free plugin; SlimStat Pro's AI Analysis reads the report for you inside SlimStat.
* **Goals & funnels** — Turn raw traffic into answers. Define a goal (a WooCommerce sale, a signup, a key pageview) and see uniques, totals and conversion rate. Chain steps into a funnel to spot exactly where visitors drop off. One goal is free; up to five goals and full funnels unlock with Pro.
* **Built for performance** — A light tracker that writes far less per pageview, charts that read half as many database rows, and a choice of client-side tracking for cached sites or server-side to catch every request.
* **Complete access log** — Every visit in one searchable table. Drill into the full history and break it down by date, country, browser, OS, referrer, search term or content type to answer the questions the summary charts can't.
* **Outbound links & downloads** — See which external links and files actually earn clicks, so you know what sends traffic off your site and which partnerships pull their weight.
* **Know your visitors** — Go past pageviews to the people behind them: returning readers, logged-in users, and a full audience breakdown by country, language, browser, OS and screen size. (Pro's User Overview adds per-visitor journeys, time on site.)
* **Your data, your server** — Core analytics is stored in your WordPress database. Daily IP hashing reduces stored identifiers; review the optional services described below.
* **Privacy controls** — Anonymize or hash IPs, honor Do Not Track and Global Privacy Control, auto-purge old records on a schedule, and drop in a translatable consent banner that snaps straight into the WP Consent API (WPML and Polylang welcome). Review these controls against your site’s requirements.
* **Geolocation & world map** — Put a city and country to every visitor, plus their browser and operating system, powered by [MaxMind](https://www.maxmind.com/) and [Browscap](https://browscap.org). Watch your audience light up across the globe, even from your phone, and click a country to follow it down to its top cities (map by [jsVectorMap](https://github.com/themustafaomar/jsvectormap)).
* **Shortcodes & Shortcode Playground** — Drop any report, live counter or Ecommerce KPI into a post, page or widget. Browse, preview with your own data and copy the shortcode under SlimStat → Shortcodes.
* **Admin bar stats** — Keep an eye on the numbers without leaving your work. Online visitors, pageviews and top pages sit one glance away in the WordPress admin bar, on every screen.
* **Make every report yours** — Rearrange, add or hide widgets across Real-Time, Overview, Audience, Site Analysis and Traffic Sources until each screen shows exactly what you care about.
* **Filters** — Decide who counts. Skip your own team, known bots, whole IP ranges, admin pages or entire countries so your stats reflect real visitors, not noise.
* **Export & email** — Download your reports as CSV files, or get the numbers that matter in your inbox each morning (email reports and Excel export via Pro).
* **Cache-friendly** — Plays nicely with W3 Total Cache, WP Super Cache, Cloudflare and most caching plugins.

= Pro Pack Features =
Love the free plugin? [SlimStat Pro](https://wp-slimstat.com/) is for sites that live by their numbers. It adds the heavier tools without changing a thing about how SlimStat respects your data:

* **AI Analysis** — Ask for plain-language findings on any report you can view, including Ecommerce views and page heatmaps, through an AI provider connected in WordPress 7.0 or newer. Visitor identifiers, URLs and free-text labels are never sent, results stay in a private, searchable library, and provider charges may apply.
* **City-level insights** — The country-to-city drilldown lists every city, not just the top one.
* **Heatmaps that show you what to fix** — Click and scroll heatmaps on a phone, tablet or desktop preview, with plain-language insights on dead clicks, rage clicks and scroll drop-off, and an overlay painted right over your live pages.
* **WooCommerce, deeper** — Campaigns, landing pages, devices, guest and account buyers, coupons and product refunds added to the revenue dashboard, plus filtered CSV export.
* **Email reports** — Wake up to the numbers that matter. Schedule the reports you care about, including store revenue and heatmap insights, and have them land in your inbox as clean HTML tables or CSV.
* **More goals & funnels** — Up to five conversion goals and three full funnels, with ready-made templates for WooCommerce checkout, signups and content engagement.
* **User overview** — Follow individual registered users: what they viewed, how long they stayed and how fast your server answered, with Gravatars to put a face to the visit.
* **Extended overview** — Add your own columns to the User Overview report and export file, so it tracks exactly what your site cares about.
* **Network analytics** — Run reports and settings across an entire multisite network from one place.
* **MaxMind integration** — Connect MaxMind's geolocation API for richer, more precise detail on where your visitors come from.
* **Custom database** — Store all your analytics in a separate, external database to keep your main WordPress DB lean.
* **Export to Excel** — Download any report as a ready-to-share Excel file.

= Requirements =
* WordPress 5.6+
* PHP 7.4+
* MySQL 5.6+ (or MariaDB 10.0+)
* At least 5 MB of free web space (240 MB if you plan on using the external libraries for geolocation and browser detection)
* At least 10 MB of free DB space
* At least 32 Mb of free PHP memory for the tracker (peak memory usage)

= Privacy setup for new and existing sites =

Go to SlimStat > Settings > Privacy & GDPR. The summary describes saved settings, not a scan of stored personal data or a legal approval. New installs use reduced collection; updates keep your choices and existing history.

If all analytics must wait for consent, turn on Require visitor consent and Wait for consent before any analytics, then select a working consent source. This includes cookieless counts and Pro activity. A missing source stops all counting in this mode. The option is off until you choose it; the reduced-collection preset does not turn it on. Without it, limited counts may continue before consent or after decline. Cookieless analytics, truncated IPs and daily hashes are not automatically exempt from consent requirements.

Test your banner in a private window before choosing, after Decline, after Accept and after withdrawing. Repeat with page caching enabled. Clear cached pages and tracker assets after updating; already-open pages need a reload. WP Consent API needs a banner that sends statistics decisions.

Choose live and archive retention separately; archiving is not deletion. Shortening retention can erase older records during cleanup. Masking only changes report visibility, and turning collection off does not erase history. Use WordPress privacy tools for email-linked data and the Privacy tab for an IP request after verifying the requester. Review backups, downloaded reports, Pro email recipients and external providers separately. The Privacy tab includes a setup guide and links to the WordPress privacy policy guide.

== Installation ==
1. In your WordPress admin, go to Plugins > Add New
2. Search for Slimstat Analytics
3. Click on **Install Now** next to Slimstat Analytics and then activate the plugin
4. Make sure your template calls `wp_footer()` or the equivalent hook somewhere (possibly just before the `</body>` tag)

== Please note ==
* **Optional database downloads:** If an administrator enables or updates browser detection or DB-IP geolocation, SlimStat downloads the Browscap database from GitHub and the DB-IP Lite database from jsDelivr. If an administrator chooses MaxMind GeoLite2 instead and enters a MaxMind license key, SlimStat downloads that database from MaxMind (https://download.maxmind.com) with the key. No analytics data is sent with these requests.
* **Notifications and offers:** While **SlimStat notifications** is on (Settings → General; on by default), your server asks https://connect.wp-slimstat.com, our service, about once an hour for release notes, feature news and offers to show administrators inside SlimStat. The request names only the plugin: no analytics data, settings or site address. Like any web request, it shows our service your server's IP address. Turn the setting off and nothing is requested. See the [wp-slimstat.com privacy policy](https://wp-slimstat.com/privacy-policy/).
* **Optional Moz rankings:** Only if an administrator enters Mozscape API keys (Settings → Reports), the Rankings report asks Moz (https://lsapi.seomoz.com) for your home page's link metrics, sending your site's address and the access ID. See the [Moz privacy policy](https://moz.com/privacy-policy).
* **Optional video tutorials:** SlimStat → Videos lists tutorials published on wp-slimstat.com, our website. Nothing is requested until you choose **Show videos**, or turn on the new-video marker, on that screen. Your browser then downloads the list (https://wp-slimstat.com/videos/videos.json) and its thumbnails directly from wp-slimstat.com, with no referrer and no analytics or account data, and the list request without cookies; your WordPress server sends nothing. Like any web request, this shows wp-slimstat.com your IP address and browser, and the list request also names this site's address (the browser's standard Origin header). Show videos also turns the marker on, and it can be turned off on the same screen. With the marker on, your browser checks the list at most once a day. Your choices are kept in your browser only, and videos play on wp-slimstat.com in a new tab. See the [wp-slimstat.com privacy policy](https://wp-slimstat.com/privacy-policy/).
* **SlimStat Pro license check:** Only when SlimStat Pro is active and a license key is saved, SlimStat asks the license server (https://my.wp-slimstat.com) through SlimStat Pro whether the license is valid for this site: about every 12 hours, and at once when an administrator saves License settings. It sends the license key and this site's domain, never analytics data. Without SlimStat Pro, nothing is sent. See the [wp-slimstat.com privacy policy](https://wp-slimstat.com/privacy-policy/).
* **Your stats survive uninstalling.** Deleting Slimstat Analytics keeps every visit, setting and table in your database, so reinstalling picks up exactly where you left off.
* If you *want* the data gone — decommissioning a site, or honouring a data-erasure request — turn on **Settings → Data & maintenance → "Delete data on uninstall"** *before* deleting the plugin, then delete it. That is the only one-step option that removes **everything**, archive tables included. Deleting the plugin on its own will not clear the database.
* **Delete Records** (Settings → Data & maintenance) clears your live records but **not** the archived ones in `wp_slim_stats_archive` / `wp_slim_events_archive`, which still count as retained data under GDPR. If you are handling an erasure request and want to keep the plugin installed, clear the records *and* empty those archive tables.
* Slimstat's browser-detection cache (in `wp-content/uploads/wp-slimstat`) is always removed on uninstall — it is a rebuildable cache, not your analytics. The geolocation database there is removed only if you opted into full deletion, because some hosts require it to be uploaded by hand.

= Report Bugs =
Found a bug, or want to suggest a feature? Please [open an issue](https://github.com/wp-slimstat/wp-slimstat/issues/new/choose) on GitHub and pick the matching form. Kindly note that [GitHub](https://github.com/wp-slimstat/wp-slimstat) is for bug reports and feature requests only — support questions belong in the WordPress.org support forum and will be closed there.

For security vulnerabilities, please report them through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/wordpress/plugin/wp-slimstat/vdp). The Patchstack team will validate, triage, and handle any security issues.

== Privacy and external services ==

Tracking cookies and browser fingerprints are collected only when identifying analytics is allowed by the selected consent settings. FingerprintJS monitoring is disabled. The built-in banner provides Privacy settings to change a choice, and the `[slimstat_privacy_settings]` shortcode can place the same control elsewhere. Existing consent preferences use a one-year cookie. Anonymous counts use daily protected IP identifiers; these are not a guarantee of legal anonymization.

After installing the privacy update, clear full-page and CDN caches so visitors receive the current tracker. Pageview tokens now have a separate signature from visit cookies. Pages already open with an old token stop follow-up tracking until navigation; their recorded pageviews remain unchanged and are not replayed. Existing visit cookies remain valid.

Geolocation database downloads can contact DB-IP through jsDelivr or MaxMind. Browscap updates download browser-detection data from GitHub. Enabled news/notification and add-on listings contact SlimStat services, and some requests include the site URL. These maintenance requests do not upload visitor analytics. Default local database geolocation does not make a remote request for each visitor. Review optional Pro email, AI, external database and geolocation features separately.

The Mask personal data setting hides visitor identity from report viewers without administrator settings permission, including CSV exports and scheduled reports. It is enabled on new installations; existing installations keep their saved report access. Aggregate counts are unchanged. Report avatars are off by default. A developer can explicitly enable WordPress avatars using the `slimstat_report_avatars` filter; the selected avatar provider may then receive viewer requests and email hashes. WordPress privacy export/erasure can locate records linked to a verified email address. Anonymous records cannot be located by an email address that was never collected. Archive retention is configured separately from live-data retention; upgrading preserves existing settings and archives until the administrator chooses their lifetime.

== Frequently Asked Questions ==

= Where is my analytics data stored? =
Core analytics is stored in your WordPress database. FingerprintJS monitoring is disabled. Optional services and Pro features have separate data flows, listed below and in the Pro readme.

= Is SlimStat a good alternative to Google Analytics or Jetpack Stats? =
Yes, if you care about ownership and timing. Core analytics is self-hosted, with no reporting delay, and you choose how long to keep it. You see visits the moment they happen, with the depth you'd expect from a hosted service.

= Does SlimStat work with WooCommerce? =
Yes. SlimStat 6 adds a WooCommerce revenue dashboard with net sales, orders, period comparisons, top products and where your buyers came from, all next to your traffic reports. Switch it on in the Ecommerce page; order sync runs in small background jobs and supports HPOS. WooCommerce 8.3 or newer is required.

https://www.youtube.com/watch?v=cjEofK7uSW0

SlimStat Pro adds campaigns, landing pages, devices, coupons, refunds and CSV export.

= Can I see where visitors click? =
Yes. The Heatmaps page lists every page with clicks, pageviews, clicks per pageview and device split, and shows the five most clicked links and buttons on each page.

https://www.youtube.com/watch?v=q8Gyr_LXyuo

SlimStat Pro adds full click and scroll heatmaps on phone, tablet and desktop previews, with insights on dead clicks, rage clicks and scroll drop-off.

= Does SlimStat track UTM campaigns and traffic channels? =
Yes. Traffic Sources opens with Channels and UTM Campaigns side by side, and tells search, social, email, paid, AI assistants and crawlers apart. A campaign link builder sits in the report header.

https://www.youtube.com/watch?v=5dfmRJq1aGc

Attribution starts with new pageviews after you update.

= Can SlimStat tell when ChatGPT or another AI assistant sends me visitors? =
Yes. Visits referred from ChatGPT, Perplexity, Claude, Gemini, Copilot, Grok and other assistants get their own AI Assistants channel in Traffic Sources, so you can see how much traffic they send and what those visitors read. Automated requests from AI crawlers such as GPTBot and ClaudeBot are reported separately when your tracking settings collect them.

https://www.youtube.com/watch?v=otZpOyqGkLs

Google AI Overviews cannot be told apart from a normal Google search, so those visits stay in Organic Search.

= Will SlimStat slow down my site? =
It's built to stay light, and version 6 is lighter still: the tracker writes far fewer option updates per pageview and the admin charts read half as many database rows. Choose client-side tracking for cached sites. Server-side tracking records requests that reach WordPress; pages served entirely by a cache do not run the PHP tracker.

= Which tracking URLs should I exclude from page caches and CDNs? =

Use the URLs in your site's rendered tracker settings, including any site subdirectory. Exclude the bypass path `/request/{hash}/`, the `/wp-json/slimstat/` tracking routes, plain-permalink requests containing `?rest_route=/slimstat/`, and `/wp-admin/admin-ajax.php` at each applicable page, server and CDN cache. The bypass path exists only when the Ad-blocker bypass tracking method is selected. Do not cache tracking POST requests or rejection responses.

Apply exclusions before purging cached tracking responses. Then check that an ordinary frontend page still gets a cache HIT and that tracking returns a pageview ID instead of HTML, including when bypass is the only available transport. Plugin no-store headers cannot fix a response already served by an earlier cache. Purge outdated tracker assets when updating; a query parameter alone may not bypass caches configured to ignore it. Compatibility depends on the cache version and configuration.

= How do I configure analytics privacy? =
New installations protect IP addresses and do not set analytics cookies or create browser fingerprints before consent. Select a consent integration before enabling identifying analytics. Review the settings and suggested privacy-policy text for your use case; the plugin cannot determine your legal obligations. Existing settings and archives are preserved on upgrade. Use Archive retention under Settings → Privacy & GDPR to set an expiration period for archived records.

= Can SlimStat track without cookies? =
Yes. Turn off **Use cookies to recognize returning visitors** and turn on **Hash IP addresses** under Settings → Privacy & GDPR, and SlimStat counts unique visitors with a daily one-way hash instead of a cookie. Prefer server-side tracking? Set **Tracking mode** to Server under Settings → Tracking to record every visit without JavaScript (best on sites without page caching).

= Is it safe to update to SlimStat 6? =
Yes, and we designed the update to be boring in the best way. Your settings and data carry over. The database steps only add columns and indexes, remove no rows, and run only when you click them on the new Migration screen. Older versions keep working on the updated tables if you ever go back. As with any major release, back up your database first.

= Do I need the Pro version? =
Not to get real value. The free plugin covers real-time tracking, dozens of reports, the WooCommerce revenue dashboard, heatmap click counts, channels and campaigns, geolocation and one conversion goal. Pro adds full heatmaps, email reports, funnels, more goals, multisite and more.

= Where can I find more help? =
An extensive knowledge base is available on our [website](https://www.wp-slimstat.com/).

== Screenshots ==
1. **Overview** — Every visit, understood at a glance: pageviews, visitors, top content, sources and countries for any date range, inside your WordPress dashboard.
2. **WooCommerce revenue** — Net sales, orders, average order value and purchase rate from WooCommerce, with the channels and products behind every order. Pro adds campaigns, coupons, refunds and devices.
3. **Heatmaps (Pro)** — Click, scroll, dead-click and rage-click maps on your live pages, with plain-language insights about what to fix. Free lists clicks per page.
4. **Channels (Pro)** — Organic search, social, email, paid, referral, AI and more, grouped automatically with the sources behind each one. Free shows the top channels and campaigns.
5. **AI traffic (Pro)** — Visits from ChatGPT, Perplexity, Gemini and Claude, plus GPTBot and ClaudeBot crawls, reported as their own channels.
6. **UTM link builder** — Build campaign links in the dashboard, then see which newsletter, ad or post actually sent visitors.
7. **Goals & Funnels (Pro)** — Set a goal in seconds, from a page URL to a custom event, then string goals into funnels to see where visitors drop off. Free includes one goal.
8. **Real-time** — Visitors, pages and countries online, a live access log with server and page timings, and a world map of your audience. Pro adds the minute-by-minute chart.
9. **Shortcodes** — Pick a report, set the period and limit, check the preview and copy the shortcode. Reports render in your theme's fonts and colours.
10. **Privacy settings** — GDPR mode with a consent banner or your consent plugin, IP anonymisation and hashing, Do Not Track, and every record stored in your own database.

== Upgrade Notice ==

= 6.1.5 =
Older versions keep working, added columns stay, and it removes no rows. Security: fixes a chart script XSS. Adds Dashboard, editor and WooCommerce order insights; fixes permalink filters, non-UTC dates and Server-mode bots. Back up before MyISAM repairs; tracking may pause during a rebuild.

= 6.1.4 =
Older versions keep working, added columns stay, and it removes no rows. Security: prevents forged pageview updates. Fixes visit grouping, Redis tracking lockouts, Heatmaps page lists and geolocation recovery; improves migration guidance. Update promptly.

= 6.1.3 =
Older versions keep working, added columns stay, and it removes no rows. Security fix only: the Access Log user-agent tooltip shows plain text. Update promptly.

= 6.1.2 =
Older versions keep working, added columns stay, and it removes no rows. Adds Copy Prompt, AI Analysis (Pro), city drilldown and video tutorials. Fixes privacy exports, tracking, filters, geolocation and RTL layouts. Back up first; repairs wait for your click.

= 6.0.0 =
SlimStat 6 adds heatmaps, WooCommerce revenue, campaign channels and faster reports. Back up first. The update adds columns and indexes and removes no rows; older versions keep working and the added columns stay. Database steps wait for your click. Some totals change on purpose: see changelog.


== Changelog ==

= 6.1.6 - Unreleased =

* Consent setup: WP Consent API with SlimStat consent checks off now shows a dismissible warning. Optional strict consent waits for an explicit grant, including with opt-out providers. Saved settings are preserved.

* Settings are grouped by goal, with a Privacy & GDPR tab that sums up what your privacy settings do, an Advanced tab, search and an unsaved-changes bar. Every saved setting keeps its value and old links still work. Notices are quieter, and the privacy review can be marked complete. Reworded labels show in English until translated.
* Privacy and security: consent gates identifiers, fingerprints and queued events on every request; withdrawal stays available and no longer enriches earlier anonymous history. Sensitive URL parameters and guest comment identities are excluded.
* Fix: Historical chart buckets retain all views across database timezone and daylight-saving changes.
* New installations use privacy-focused defaults. Existing settings are preserved; administrators can set archive retention and mask personal data for report viewers. Global Privacy Control is honored alongside Do Not Track, and report avatars are off by default.
* Privacy exports include additional stored fields; erasure clears heatmap labels and related caches. Tracker diagnostics store error categories without visitor values.

= 6.1.5 - 2026-12-17 =

**New**

* Dashboard summary on the WordPress Dashboard: today's traffic compared with yesterday and your top pages, plus a live activity chart with SlimStat Pro. Hide it from Screen Options.
* Post and page insights in the block and Classic editors: pageviews over the last 28 days and the main traffic source. SlimStat Pro adds a daily trend.
* WooCommerce order journeys show the recorded checkout visit for each order, including HPOS stores. No new tracking or database changes.
* Each new panel can be switched off in SlimStat settings.

**Improved**

* With default client tracking, SlimStat keeps setup writes off the first public page after activation. Pageviews still save in a separate request.
* When live analytics cannot be read, the Dashboard summary offers a retry instead of showing zero traffic or a database error.

**Fixed**

* Order insights show only the verified checkout visit. Other visits are no longer associated with an order through a matching browser fingerprint, keeping their pages and sources separate.
* Posts and Pages counts and report links keep the static front page and parent pages separate from other pages, including plain permalinks. [#457](https://github.com/wp-slimstat/wp-slimstat/issues/457)
* Top Bounce Pages links preserve trailing slashes so they open reports for the recorded page. [#458](https://github.com/wp-slimstat/wp-slimstat/issues/458)
* Fixed missing report refresh controls and incorrect online visitor lists on sites with calendar or date-filtering plugins.
* Editor stats keep query-string case variants separate and exclude visits after the current site time. Order journeys recheck erased checkout links and omit ambiguous local times during the repeated daylight-saving hour.
* Automatic Server tracking excludes HEAD requests and WordPress-served robots.txt and favicon responses, and recognizes the reported prefetch proxy and Gort traffic. Modern browser prefetches remain eligible so reused navigations are not lost; unused prefetches may also count in Server mode. ([#448](https://github.com/wp-slimstat/wp-slimstat/issues/448))
* Client tracking waits until a prerendered page is opened before starting consent-aware tracking. Unused prerendered pages do not send pageviews.
* Report date presets use the site timezone consistently, so non-UTC sites include the correct stored pageviews. Custom date ranges and historical analytics remain unchanged.
* Permalink filters and report links preserve plain-permalink query strings, Unicode paths, plus signs and percent escapes. A filter such as `hello+world` also finds pages stored with a space. ([#452](https://github.com/wp-slimstat/wp-slimstat/issues/452), [#459](https://github.com/wp-slimstat/wp-slimstat/issues/459))
* Report filter values can be opened and applied with the keyboard, and Saved Filters has a labeled Close button.
* Report WHOIS and open-page icons have larger click targets, and Copy Prompt buttons stay centered with long translations.
* Pages and Posts counts and their report links no longer mix plain-permalink IDs that share a numeric prefix, while retaining visits with query parameters and fragments.
* Migration now provides host-reviewed repair SQL for missing browser columns on MyISAM tables and clears the warning after verified completion. Updating alone does not repair the tables. ([#445](https://github.com/wp-slimstat/wp-slimstat/issues/445))

**Security**

* Fixes a stored cross-site scripting (XSS) issue reported through Patchstack: a Contributor could add markup to a post that made the chart script run code for editors previewing the post and for visitors. Charts now accept data only from markup laid out like SlimStat's own charts, which post content from Contributors cannot produce, and show labels as plain text.

= 6.1.4 - 2026-11-26 =

**Improved**

* Sale offers now come only from Horizon; the built-in Black Friday strip is removed.

**Fixed**

* WooCommerce Analytics now counts custom paid statuses such as Shipped and Delivered. Reports follow changes to the store's paid-status configuration without a rebuild. ([#442](https://github.com/wp-slimstat/wp-slimstat/issues/442))
* The Live Analytics chart keeps a stable height on phones during refreshes, and its empty-state message stays above the axis labels. Its refresh button and scrolling work with the keyboard, its translated chart title follows the selected metric for screen readers, the LIVE label and selected metrics have clearer contrast, and setup and getting-started notice links are underlined.
* Access Log browser, platform, country and delete controls keep at least 24-pixel click targets on desktop and phones, including right-to-left layouts. Heatmaps Refresh also has a larger click target. Report tooltips stay within the screen on phones and in right-to-left layouts.
* Canceled report batches no longer start extra requests while leaving a page; manual refresh and fallback after server errors keep working.
* Quickly reopened city reports finish loading and restore focus to the latest country.
* Customize has a labeled destination menu for moving reports between screens and restoring inactive reports without dragging. Locked reports prioritize the licence action when Pro is already active, and chart previews distinguish illustrative bars from measured counters.
* Resource links preserve query URLs, ports and Unicode paths. Access Log filter icons have explicit accessible names, filter placeholders meet contrast requirements, and daily averages retain fractional values on low-traffic sites.
* Date presets support keyboard navigation and activation. Custom ranges have labeled date fields with validation, and Escape returns focus to the date button. Heatmaps Help explains page-path search.
* Empty reports describe missing matching data without implying that all pageviews are missing from the selected period.
* Live visitor lists show their counts without misleading percentages based on the selected historical period.
* Empty Audience reports show “Not available” for bounce rate, pageviews per visit, visit-duration percentages and average visit duration, while visit counts remain zero. Overview explains which counters use live time windows.
* Weekly chart labels work in Dashboard widgets and respect each report's dates. Report controls improve screen-reader labels, keyboard scrolling, contrast and link visibility. Free export buttons identify Pro; Settings pages avoid a missing-date-picker warning.
* Access Log shows each pageview on one line again, with its details at the far edge, as in 5.5. A long page title or a narrow screen still moves the details below the page.
* On desktop, when you hide reports, the ones left grow to fill the window instead of keeping their fixed height. This covers a full-width report at the end of the page (such as the Access Log), a report left on its own, and a few reports that share one row. Charts and phones keep their usual size. ([#295](https://github.com/wp-slimstat/wp-slimstat/issues/295))
* Delayed pageview updates preserve their original visit, including after cookie expiry and concurrent consent changes.
* Access Log keeps a visit together when some pageviews have no browser fingerprint.
* Migration shows failed repair details beside the step, explains unavailable online repairs, and offers the utf8mb4 conversion and legacy repair sequence before host SQL guidance.
* Long translated diagnostics remain valid UTF-8 when saved, so their messages remain visible after reloading.
* Real-time page, country and visitor counts use less database work while keeping long reads included.
* Heatmaps preserve line breaks, spaces within patterns, plus signs and encoded paths in Pages to track. Pasted URLs match their paths; older collapsed wildcard and URL lists are recovered without turning path fragments into separate wildcards. Entries with encoded query or fragment delimiters are ignored to keep capture within the selected pages. ([#420](https://github.com/wp-slimstat/wp-slimstat/issues/420))
* JavaScript URL updates preserve plus signs and accept valid paths. Late consent events keep cookieless visits together when GDPR mode is disabled.
* Dashboard widget filter links for visitor IP, username and more open the filtered Real-time report instead of a "not allowed" page. ([#418](https://github.com/wp-slimstat/wp-slimstat/issues/418))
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

**New**

* **Copy Prompt:** below each report's title, Copy Prompt copies the report's rows, period and filters with your site's title, tagline and address as a ready-to-paste prompt for ChatGPT, Claude, Grok or any AI assistant. It only goes to your clipboard. It is unlimited in Free and covers Ecommerce reports and Heatmaps too; reports that list individual visitors have no button.
* **AI Analysis (SlimStat Pro):** ✨ AI Analysis reads a report for you inside SlimStat through an AI provider connected in WordPress, only when you ask and without visitor identifiers, URLs or free-text labels, and keeps a private library of saved results. A new SlimStat → AI Analysis page explains both, and SlimStat → Pro presents AI Analysis and City-Level Insights.
* **Country to city drilldown:** click a country on the Audience Location map, its country list or Top Countries to see that country's top cities for the same dates and filters. Free shows the top city; Pro lists every city. Cities need Geolocation precision set to City (Settings → Tracker).
* **Video tutorials:** SlimStat → Videos lists tutorials from wp-slimstat.com, fetched by your browser only when you choose to load them, with an optional menu marker for new videos.

**Improved**

* **Audience Location map:** city dots are back, one per city and sized by pageviews, with a legend under a bigger map and the country list beside it where there is room. The map makes no outside requests, and its styles no longer affect other Dashboard widgets or your theme. ([#402](https://github.com/wp-slimstat/wp-slimstat/issues/402))
* Dates and filters follow you: Heatmaps keep the report's date range and apply shared filters to clicks and scroll data, and AI Analysis, Email Reports, Shortcodes and Settings pass the selected dates and filters on to the next report. The date picker keeps your chosen preset selected.
* **Faster reports:** the WordPress Dashboard loads quickly again on upgraded sites, nearby report widgets load up to three at a time, offscreen widgets load as you scroll, historical reports reuse cached results, and pageviews are sent as soon as the page is ready. ([#361](https://github.com/wp-slimstat/wp-slimstat/issues/361), [#365](https://github.com/wp-slimstat/wp-slimstat/issues/365), [#408](https://github.com/wp-slimstat/wp-slimstat/issues/408))
* AI results show formatting and real row names. A failed analysis explains the cause, links the fix and offers Retry only when it can help.
* Migrations try a fast metadata-only change first, wait at most five seconds for table locks, and leave unsupported online changes pending instead of copying tables.
* Missing browser-detection (Browscap) data you opted into recovers in the background, with a manual retry, and geolocation database problems say what went wrong. ([#363](https://github.com/wp-slimstat/wp-slimstat/issues/363))
* **Custom database:** sites still on the retired Custom DB addon keep recording visits in the same external database, and SlimStat explains how to move to SlimStat Pro. Turning off the database provider warns that new visits will go to WordPress's database; existing history is never moved.
* Persian and English layouts keep arrows, dates, live metrics, notices and report controls aligned on desktop and mobile, and the SlimStat header adapts to narrow screens. Scrolling a report continues onto the page, and Ecommerce chart dates follow the admin language.

**Fixed**

* Server tracking no longer counts trailing-slash duplicates twice. ([#396](https://github.com/wp-slimstat/wp-slimstat/issues/396))
* Server-only visits get visit IDs, Online Users leaves out bots, self-identifying headless browsers and Lighthouse count as bots, and opt-in URL normalization keeps campaign attribution. Chart refreshes keep your filters and comparison setting. ([#257](https://github.com/wp-slimstat/wp-slimstat/issues/257), [#272](https://github.com/wp-slimstat/wp-slimstat/issues/272), [#364](https://github.com/wp-slimstat/wp-slimstat/issues/364), [#276](https://github.com/wp-slimstat/wp-slimstat/issues/276), [#158](https://github.com/wp-slimstat/wp-slimstat/issues/158))
* More accurate numbers: reports that span midnight keep grouped counts and top-list rankings exact, Pageviews charts include visits whose IP address is unavailable, database errors no longer become cached empty reports, and goal conversion rates never pass 100%. Some top lists change to their true counts.
* Fully refunded WooCommerce orders show zero net sales, shipping and tax, and orders from social and messaging apps are attributed correctly. ([#368](https://github.com/wp-slimstat/wp-slimstat/issues/368))
* Heatmaps show readable page titles, sample across pageviews and count backdated clicks once. ([#369](https://github.com/wp-slimstat/wp-slimstat/issues/369), [#372](https://github.com/wp-slimstat/wp-slimstat/issues/372), [#373](https://github.com/wp-slimstat/wp-slimstat/issues/373), [#374](https://github.com/wp-slimstat/wp-slimstat/issues/374))
* Migration spots an incomplete visit-counter setup and offers a retry, first visits keep recording while the visitor-identity step waits, and optional repairs cover legacy column differences without changing recorded values. ([#395](https://github.com/wp-slimstat/wp-slimstat/issues/395), [#360](https://github.com/wp-slimstat/wp-slimstat/issues/360))
* Trackers loaded in the page head capture clicks and form submissions once the page is ready, offline tracking survives a failed reconnect and page reload, report pagination no longer jumps back to page 1, and Real-time charts keep their history. ([#120](https://github.com/wp-slimstat/wp-slimstat/issues/120))
* JavaScript tracking retries short external-database outages from the browser's queue for up to 30 minutes (delivery is not guaranteed), and database warnings tell interrupted tracking apart from maintenance problems.
* The Dashboard Access Log no longer shows a Pro promotion. ([#388](https://github.com/wp-slimstat/wp-slimstat/issues/388))
* Report SQL diagnostics cover cached and network reports and show errors safely, and the deprecated tracker and geolocation helpers are back for code that still calls them. ([#362](https://github.com/wp-slimstat/wp-slimstat/issues/362), [#227](https://github.com/wp-slimstat/wp-slimstat/issues/227))

**Security**

* Forged proxy headers are rejected: Cloudflare headers count only from Cloudflare's network, and other proxies must be trusted explicitly.
* Consent withdrawal works again, the consent banner works in server tracking mode, saving Tracker settings keeps the consent options you did not change, and hidden banners no longer block form controls. Heatmaps discard activity from before consent, and WooCommerce attribution waits for consent. ([#366](https://github.com/wp-slimstat/wp-slimstat/issues/366), [#367](https://github.com/wp-slimstat/wp-slimstat/issues/367), [#375](https://github.com/wp-slimstat/wp-slimstat/issues/375), [#181](https://github.com/wp-slimstat/wp-slimstat/issues/181))
* Personal-data exports and erasure cover live and archived data, erasure uses the external analytics database when one is set up, and both stop on database errors. IP anonymization includes archives.
* Retention cleanup checks archived values before deleting old records and pauses instead of losing fields it cannot archive.
* Report-access allowlists match complete usernames; a partial username no longer grants access.
* Unknown or malformed saved filters cannot apply a partial or unfiltered report, and they stay available for deletion. ([#351](https://github.com/wp-slimstat/wp-slimstat/pull/351))

= 6.0.0 - 2026-10-24 =

**SlimStat 6: see where visitors click, which campaigns bring sales, and trust every number.** Your settings and data carry over, migration steps wait for your click, and older versions keep working if you ever go back.

**New**

* **Heatmaps:** a new Heatmaps page shows which pages, links and buttons visitors click, with device split and any date range. Clicks SlimStat already recorded appear right away. SlimStat Pro adds opt-in recording of any element, scroll depth, dead clicks and rage clicks; it follows consent and Do Not Track and never stores what visitors type.
* **WooCommerce Analytics:** an opt-in revenue dashboard puts net sales, orders, top products and the purchase journey next to your traffic, on your own server. Works with HPOS and legacy order storage.
* **Channels and UTM Campaigns:** see whether visits come from search, social, email, paid ads or AI assistants, and which campaign earned them. Build campaign links right from the report. Attribution starts with new pageviews.
* **Shortcode Playground:** preview any report with your own data, tune its filters and copy the shortcode. New live visitor, page and country counters.
* **Migration screen:** lists the database steps the update needs. Required steps only add columns and indexes, wait for your click, and tracking keeps working meanwhile. As in every release, the first admin visit after updating creates any missing tables and small indexes.

**Improved**

* **Faster reports:** admin charts read half as many database rows, and tracking writes 62% fewer option updates per pageview.
* A cleaner admin: consistent wording, accessible dialogs, empty reports that explain what to do next, a Get started panel for new sites and a rewritten Help panel.
* Goals and Funnels share one tidy panel, and the Funnels preview names the five ready-made templates in Pro.
* The admin bar's real-time Online preview is back, chart included.
* Changing dates keeps your filters, and saved segments keep their dates.
* Email Report previews the weekly email built from your own last 7 days and can send you a sample.
* Supports PHP 7.4+ and WordPress 5.6+, tested up to WordPress 7.1.

**Fixed**

* More accurate numbers: consent given through the WP Consent API, anonymous page refreshes and overlapping funnel steps no longer count twice, so some totals go down to their true value.
* Form-submit, tel: and mailto: conversion goals record one hit per press, and funnels no longer show silent zeros.
* Overview "Today" and "Yesterday" no longer read 0, and cookieless visits no longer split every 5 minutes.
* Sites that had "Enable CDN" on record visits again; the setting is removed. If you track external pages, replace your old tracking snippet.
* Multisite subsites created on WordPress 5.1+ or activated with WP-CLI now track, and Network View totals are network-wide.
* Per-author email reports show each author's own numbers.
* Deleting the plugin keeps your analytics unless you turned on "Delete Data on Uninstall". ([#327](https://github.com/wp-slimstat/wp-slimstat/issues/327))
* No more white-screen lockouts after an interrupted update. ([#325](https://github.com/wp-slimstat/wp-slimstat/issues/325))

**Security**

* Fixed a SQL injection that logged-in users could reach when the optional "Posts and Pages" report column was on (off by default). Found in-house; no report of it in the wild.
* Shortcodes show personal data, access logs and user reports only to people allowed to view analytics.
* WooCommerce order-access keys are removed from newly stored page URLs and referrers.

**[See the full changelog for every version on GitHub](https://github.com/wp-slimstat/wp-slimstat/blob/master/CHANGELOG.md)**
