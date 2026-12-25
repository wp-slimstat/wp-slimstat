# Optional compact layout for a new test installation

This is an experimental storage profile for a dedicated InnoDB database. Normal activation and upgrades keep the standard layout. No automatic conversion runs. Validate on the target host before considering a rollout. The measured environment was MySQL 8.0.46 with 16 KiB native pages and file-per-table enabled.

Run the two-table comparison in a disposable network-disabled container from the plugin directory.

```sh
python3 tests/perf/storage.py mysql:8.0.46 2000000 --compact
python3 tests/perf/storage.py mysql:8.0.46 5000000 --compact
```

This runner measures allocated files for pageviews and events, verifies compressed page sizes and compares row counts and table checksums. The manual workflow checks the two-file 75% budget at 2M and 5M. It does not qualify a complete installation.

## Release qualification checkpoint: 21 December 2026

**NO-GO for production optimization.** The current fresh-provision compact
profile meets the storage target but fails the performance requirement. Keep
normal installations on the standard layout; no automatic conversion is added.

The independent nine-table fixture comparison includes live and archived
pageviews/events, user agents, metadata, heatmaps/elements and Ecommerce, with
all tables populated. Field-level ordered digests match on both layouts. The
candidate is additionally charged 12,369,920 bytes for supporting storage:

| Pageviews | Standard allocated bytes | Compact including allowance | Reduction |
| --- | ---: | ---: | ---: |
| 2,000,000 | 1,823,866,880 | 441,630,720 | 75.786% |
| 5,000,000 | 4,403,363,840 | 999,473,152 | 77.302% |

These are fresh-layout measurements on MySQL 8.0.46, not live-migration,
retained-rollback-copy or sustained-churn storage claims. The inactive migration
driver preserves existing indexes and has not established these savings.

Five fresh 100k-pageview/30k-event runs per arm, with two identical standard
controls, reproduced a median paired compact ingestion time of 3.056 times the
controls and database CPU of 3.347 times the controls. Control B/A differed by
3.94% at the median; the compact regression occurred in every run. Exact fixture
counts, checksums and seven query answers matched. These are batch-ingestion
measurements, not tracking HTTP latency. Browser, platform and screen queries
also lose covering indexes; the country index is retained in the current profile.

Restoring three covering indexes improves those query plans but increases write
cost. Both tested 8 KiB variants still regress ingestion by approximately 60%.
Transparent page compression preserves the full 2M fixture but saves only 66.942%
with all tables and supporting storage included. None of these alternatives
satisfies both mandatory targets. The full evidence, raw logs, reproduction
scripts and remaining release gates are retained in the workspace qualification
package under `jaan-to/outputs/dev/production-readiness-20261221/continued/`.

The final integrated compatibility matrix, 60-minute sustained run and two
full-scale live migration/recovery rehearsals remain unqualified. Small recovery
tests and historical offline rehearsals cannot replace those gates.

## Provisioning

1. Select a new, empty test database. Confirm the actual WordPress prefix and collation. Check compression support, free space, backups and the host's DDL limits first.
2. Before plugin activation, use the following command to **print** the proposed DDL. Substitute the installation's prefix and collation. Inspect all statements before applying them on the isolated target. Use a client that stops on the first error.

   ```sh
   php tests/perf/compact-ddl.php wp_ utf8mb4_unicode_520_ci
   ```

3. Verify the four created tables have 4,096-byte compressed pages in information_schema.innodb_tablespaces, and verify the live event foreign key. Stop if any statement or check fails. An archive created with LIKE inherits the pageview layout.
4. Activate the plugin. Confirm the two compact keys on live and archive tables. Run schema reconciliation, export, erasure, retention and representative reports. Check accepted writes and compare against the standard layout. Capture both size and execution plans after the workload reaches steady state.

Every pageview column and all event indexes remain available. The resource and fingerprint indexes use short prefixes for lookup. Queries still evaluate the complete stored values. New compact tables retain the country/date covering index. Previously provisioned compact tables remain supported without automatically building this index on update; the existing explicit index action can add it after checking resources. The compact profile omits several other covering indexes and can increase scanned rows and CPU during ingestion and reporting. Explicitly enabling additional indexes can reduce the saving. Restoring the standard code alone will not decompress a table.

Do not apply this generator to an existing installation. For offline rehearsal, restore a consistent snapshot into a separately provisioned database. Preserve IDs, references, sequence state and every intervening update or deletion. Verify all tables in primary-key order. Never route writes to both copies without a reconciliation mechanism. A reverse restore must include all later writes and erasures. No online conversion or automated rollback for this profile is provided.

## Non-empty report coverage

The scale fixture includes logged-in users (including the end of the reporting
window), outbound links, feeds, missing pages, internal searches, categories,
tags and downloads. Persian text and IPv6 values exercise those same paths.
Use the identical generator for both layouts; measurements from older fixtures
must remain labelled separately.

After capturing `tests/docker/report-answers.php` on each layout with identical
start/end bounds and application code, require matching populated reports:

```sh
python3 tests/perf/report-coverage.py baseline-answers.log compact-answers.log
```

This gate rejects the fifteen previously empty checks, missing inventories,
report errors and changed answers. `count_exit_pages` remains explicitly
unsupported: it probes a historical method absent from the current database
class and is not counted as positive accuracy coverage. Storage checks also
require positive counts for the fixture's eight underlying report predicates.
