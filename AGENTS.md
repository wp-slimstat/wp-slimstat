# SlimStat release safety

Read [the hosting checks](tests/hosting/README.md#before-every-release) before
changing bootstrap, tracking, reporting, storage, scheduled work or delivery.
Describe which requests run the code, how often they can write, and the failure
case. Reproduce the regression in a test before fixing it. Extend the existing
test for the affected path and run `composer test:source-level`.

Use disposable sites for integration and load tests. On a committed release
candidate run `python3 tests/hosting/guard.py`. Report the stable tag, both
commits, counters, failed or skipped checks and remaining live checks. A missing
measurement blocks release. Keep the failing evidence and fix the cause.

Commercial partnership data (partner IDs, outreach status and dates, contacts,
terms, prices, internal assessments, helpdesk references) lives only in the
private workflow repo. Never put it in tests, reports, issues, PR text, commit
messages or release files.
