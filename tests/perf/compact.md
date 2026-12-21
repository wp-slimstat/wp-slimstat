# Optional compact layout for a new test installation

This is an experimental storage profile for a dedicated InnoDB database. Normal activation and upgrades keep the standard layout. No automatic conversion runs. Validate on the target host before considering a rollout. The measured environment was MySQL 8.0.46 with 16 KiB native pages and file-per-table enabled.

Run the two-table comparison in a disposable network-disabled container from the plugin directory.

```sh
python3 tests/perf/storage.py mysql:8.0.46 2000000 --compact
python3 tests/perf/storage.py mysql:8.0.46 5000000 --compact
```

This runner measures allocated files for pageviews and events, verifies compressed page sizes and compares row counts and table checksums. The manual workflow checks the two-file 75% budget at 2M and 5M. It does not qualify a complete installation.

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
