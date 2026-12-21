# Experimental optional storage migration

These classes are inactive: no registration, hooks, cron, activation/update code or
normal-request option writes. `MySqlGroupDriver` defaults to unqualified. Do not
turn its qualification argument on in a production factory on the strength of the
small tests below. It preserves all existing indexes and compresses selected
clones to 4 KiB; it does **not** implement the compact index-omission profile or
claim that profile's storage saving.

## Integration contract

Create a dedicated PDO analytics connection lazily on the authenticated admin
screen. Never reuse the WordPress request connection: the driver sets session
lock waits, strict InnoDB mode and fresh metadata statistics, and owns transactions
and temporary table locks. Require the existing administration capability and
nonce before actions. Parent integration must coordinate other SlimStat schema
jobs and prevent unrelated DDL, TRUNCATE and table-reset operations while an operation
is pending; row triggers cannot capture TRUNCATE.

Construct `MySqlGroupDriver($pdo, $parentFirstTables, $compressedTables, false)`,
`MySqlJournal($pdo, $siteSpecificJournalTable)` and
`MigrationEngine($driver, $journal)`. `ConnectionBound` requires both objects to
share the exact same dedicated PDO instance. A database-wide advisory mutex
serializes calls regardless of journal name; the explicitly created
`slimstat_compact_owner` registry retains ownership between batches until cancel
or cleanup completes. Include this registry and the journal in storage accounting
and eventual uninstall handling. A missing/corrupt previous owner journal stops
a different journal from taking over. All incoming and outgoing foreign-key tables
must belong to the supplied group, including installed heatmap and ecommerce
children. The primitive refuses cycles, cross-database FKs, composite foreign
keys, noninteger primary keys, generated columns, existing triggers and extra
unique indexes. Foreign-key chains deeper than one parent level are refused; the
SlimStat pageview-to-events/heatmap/ecommerce group is one level. Composite integer primary keys and unsigned BIGINT values are
supported. Missing archives must be handled explicitly by the integrating table
inventory; do not silently create or omit a table with incoming references.

The actual supported six-table group, in parent-first order, is:
`{prefix}slim_stats`, `{prefix}slim_stats_archive`, `{prefix}slim_events`,
`{prefix}slim_events_archive`, `{prefix}slim_heatmap`, `{prefix}slim_ecommerce`.
Include the last two only when installed; never omit a referencing table found by
preflight. Compress the first four; heatmap/ecommerce participate to preserve FK
ownership through rename and retain their original physical layout.

`slim_user_agents` (binary PK), `slim_meta` (string PK), and
`slim_heatmap_elements` (binary PK) stay at their original names and are never
copied, renamed or restored. The current Schema manifest has no FK from these
three into the moving group. Any new/custom incoming relationship makes preflight
refuse instead of silently leaving a coupled table behind. Exact fact columns,
including dictionary IDs, remain unchanged. The tiny actual-manifest test creates
all nine tables, executes the six-table migration/rollback/cleanup, exercises
composite heatmap/ecommerce actions, and checks all three untouched tables' rows
and DDL before/after.

`status()` returns `[]` for a missing journal without creating it. A malformed
existing journal throws. `start($evidence)` performs preflight and writes the
first state only after success, creating the journal under a connection-owned
advisory lock. Start is explicit and is never part of Apply All or an update.
A cancelled run, or a rolled-back run whose redundant copy was explicitly cleaned,
can be started again after a fresh preflight.

`continue()` does one bounded step. `pause()`, `resume()`, `cancel()`, `rollback()`,
`cleanup()` and `repair()` are explicit actions. No cron is necessary. A non-null
`intent` means interruption and requires `repair()` before other mutations.
Repair inspects physical rename markers; it does not trust a post-DDL phase flag.
A failed cutover that left the original group authoritative goes back to full
verification. Missing/replaced capture is rejected under the final write fence.
Restoring a trigger alone does not authorize cutover after a capture gap; stale
rows fail re-verification and the operator can safely cancel.

Status fields: `phase`, opaque `checkpoint`, `batch` (adaptive 1–1000; SQL scans
cap at 250), `rollback_days` (1–90), `intent`, `last_error`, `rollback_until` (Unix
seconds after cutover), and `resume_phase` only while paused. `completed_rows`
reports actual processed copy rows, not an estimated percentage. `total_rows` is
unknown and omitted. Preflight exposes `ready`, `reasons`, `required_bytes`, and
`available_bytes`; it makes no physical storage saving or completion-time claim.

Phases: preparing → copying → verifying → cutting_over → active. Pause/cancel
are available before cutting_over. Cancel transitions through cancelling to
cancelled. Active rollback is available before `rollback_until`, through
rolling_back to rolled_back. Cleanup is available after the active rollback
period, or explicitly after rollback, through cleaning to complete. Pausing stops
copy work; **capture and privacy propagation remain active**. The mirrored copy
still consumes disk and adds synchronous write cost until cleanup.

## Evidence acquisition, not form assertions

The form's `backup_confirmed` is consent only. It cannot provide machine evidence.
The factory must obtain these fields from a trusted host/backup integration:

- `capacity`: actual `server_id` (`@@server_uuid`), `database`, `checked_at`, and
  integer `available_bytes` on the database server. Use the host's storage/quota
  API, or a server-side agent that measures the actual datadir, temp, redo and
  backup volumes and applies the restrictive quota. WordPress's local free space
  is not evidence for a remote database. Unknown capacity refuses safely.
- `backup`: the same identity fields, `checked_at`, `restore_verified: true`, and
  a `reference` to the actual verified restore. A backup-provider adapter should
  take a consistent snapshot, restore into its disposable verification target,
  compare schemas/sequences/rows, and report successful readiness to this screen.
  A human checkbox or merely finding a dump file is insufficient. No such provider
  adapter is supplied in this patch; the standard layout remains usable without it.
- `capabilities`: use `MySqlPrimitives::probe()` on the **same database connection
  and account**, after capacity/backup checks and explicit preflight authorization.
  It performs actual create, compression, DML, trigger, lock, rename, alter and drop
  operations on unique empty probe objects and returns `passed`, server/database
  identity and `checked_at`. Never copy another account's probe result.

Evidence is fresh for five minutes and bound to the actual server and database.
The conservative operation headroom floor is three times the current table/index
allocation, at least 64 MiB. This is **not** a proved peak bound: the provider must
reserve additional temp, undo/redo and traffic-growth headroom. There is no
portable MySQL query for filesystem capacity or a generic verified-backup API.
An achievable normal workflow therefore needs an actual supported host/backup
adapter; enabling a Boolean alone cannot close this integration blocker.

## Protocol and recovery

The journal persists a random run ID, owned table names, source schema/DDL and a
plan integrity digest before DDL. Each empty shadow creation and trigger creation
is a separate retryable step. DELETE capture is installed before UPDATE and then
INSERT, so inter-step erasures cannot leave a captured insert behind. Parent-first, FK-complete groups keep their own
referential actions. A child mutation can seed its not-yet-copied parent. Parent
DELETE/PK UPDATE propagation causes the shadow's own FK cascade/SET NULL, covering
changes for which MySQL does not fire child triggers.

Forward and reverse triggers select their active branch from reserved target
existence. A single group rename switches both authoritative tables and capture
without requiring a subsequent journal write. Copy/verification batches use
repeatable-read row/gap locks; explicit LOCK TABLES cannot execute baseline DML
whose inactive trigger branch references a not-yet-existing backup. Exact
bidirectional row comparisons, columns, keys, FK rules/targets and fresh sequence
metadata gate the final WRITE-locked group rename. Rollback verifies the continuously
maintained standard group, including later updates and erasures, before reversing
that rename. An old standalone backup is never restored over newer data.

Cleanup drops redundant children before parents while keeping capture attached
until each destination is gone. It then drops inactive triggers. Cancel never
drops authoritative tables. Ambiguous ownership, missing authoritative tables,
schema drift, corrupt state or a failed SQL statement stops the operation.

## Qualification still required

The small actual nine-table schema fixture passed. Still run real plugin operations
with all optional tables and reports;
restricted accounts/server versions; simultaneous writers, retention and privacy
jobs; server/process death at every individual DDL boundary; disk exhaustion;
metadata-lock timeout, deadlock and resource pressure; every supported runtime;
and large/sustained workloads. Current tests interleave mutations and prove a
second connection remains fenced after sequence ALTER, but do not constitute a
sustained concurrent-writer matrix. The exact final compact index/compression
profile, backup/capacity adapter, trigger overhead, resource bounds, normal
application schema-job coordination and whole-installation qualification remain
release blockers. Parent owns bootstrap/autoload/UI integration and release gates.
