# Store overview: development vs PRs

Unedited browser captures from a disposable WordPress 7.2 / PHP 8.2 / WooCommerce 11.4.1 test store. Desktop viewport: 1440 × 1200 CSS pixels (2× screenshots), scrolled to the report. Synthetic orders only. Scope: December 10, 2026, USD; net sales $115.00. Pro: 4 orders, $28.75 average, 1 buying visit / 120 eligible visits (0.83%). Tracking-cookie-off coverage is shown as configured, not hidden.

Free baseline: development b4f195f0158768ef5170a94c18521b2ba6b626dc, Pro inactive.
Free result: PR #471, 809291a58041a19fdd385e4c8158b95dee51dcca, Pro inactive.
Pro baseline: development f36cea378c3b5c755805fac4ccff23c1ac31ae12 paired with Free development b4f195f0.
Pro result: PR #80, 1d84271a2ae2d25f1d9cf538b0a32797d1c712dc paired with Free PR #471, 809291a5. Its shipping payload equals 54c19ab2 (follow-up changes only a test).

Packages built from pinned commits. Reporting setup/import completed and the same synthetic orders synchronized through each version. Browser assets refreshed between packages. These images compare visible UI, not comprehensive performance or correctness qualification. No production data. This evidence-only branch does not alter either PR commit.
