# Optional storage optimization

Copies SlimStat's tables into a smaller layout, compares every row, then swaps the names. Tracking
goes on the whole time. Nothing here runs on activation, on an update or for visitors: a person
starts it under SlimStat → Storage Optimization. The standard layout stays fully supported, and the
same steps lead back to it.

**No release offers it yet.** Five search-term reports are clearly slower on the smaller layout at 2
million pageviews, so `SiteStorage::start()` refuses a move to it and the screen has no menu entry.
The way back stays open: a site that already uses the smaller layout, or stopped half way, gets every
action at `wp-admin/admin.php?page=slimstat_storage_optimization`. Tests switch the start on with
`define( 'SLIMSTAT_COMPACT_STORAGE', true );`. Do not use that on a live site.

| Class | Job |
| --- | --- |
| `SiteStorage` | Connects the parts to this site: own PDO connection, scheduled event, notice option. |
| `MigrationEngine` | Phases, retries, pause, cancel, rollback. Saves the state before and after each step. |
| `MySqlGroupDriver` | One small step at a time: create copies and triggers, copy, compare, swap, remove. |
| `MySqlJournal` | The saved state (`{prefix}slim_storage_journal`) and the lock that allows one worker. |
| `MySqlPrimitives` | Reads table definitions and tries out what the server and the account allow. |
| `Services\Admin\StorageOptimization` | The settings screen. |

The two layouts are defined in `Schema\Schema` (`compactTableSql()`, `standardTableSql()`).

## What it needs

A site that misses any of these keeps the standard layout. Nothing changes for it: tracking,
reports and updates work as before, and the screen says which need is missing.

- The `pdo_mysql` PHP extension. The work runs on a second connection of its own, which must reach
  the same server and database as WordPress (and use TLS when WordPress does).
- MySQL 8.0.13 or newer with InnoDB. MariaDB and MySQL 5.7 cannot use it: the group `RENAME TABLE`
  under `LOCK TABLES` arrived in 8.0.13.
- Compression support: InnoDB page compression (`COMPRESSION='zlib'`, which needs a file system with
  hole punching) and `ROW_FORMAT=COMPRESSED`, which needs `innodb_page_size` of 16 KB or less.
- An account with CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER and LOCK TABLES. With binary
  logging on, which is the default in MySQL 8, the server also needs
  `log_bin_trust_function_creators = 1` or an administrator account.
- SlimStat tables that use InnoDB and have only the columns, keys and triggers SlimStat made.
- Free disk space for the copy. SlimStat reads it only when the database runs on the same machine.
  A person always confirms it, and also that a backup exists: a database account can verify neither.
  The copy never uses the last 64 MB (`MigrationEngine::RESERVE`): below that it cancels itself.
- **Free disk space afterwards too.** A file with page compression has holes, so rewriting one of its
  pages can need a new disk block. When there is none, MySQL aborts (`fil0fil.cc … err == DB_SUCCESS`)
  and stops every site on that server until it restarts with free space. Standard tables return
  "table is full" instead. The plugin can only prevent this while copying, and only where it can
  measure the disk; on a separate database server the person's confirmation is the only guard.
- No waiting database updates. Those come first.

`MySqlPrimitives::probe()` tries the server needs on empty tables of its own
(`slimcompact_probe_*`, removed afterwards) and answers with one reason. The screen turns each
reason into words a site owner can pass to the host (`StorageOptimization::reasons()`):

| Reason | Meaning |
| --- | --- |
| `version` | MariaDB, or MySQL older than 8.0.13. |
| `innodb` | No InnoDB engine. |
| `page_size` | `innodb_page_size` above 16 KB. |
| `compression` | The server refuses the compressed formats, or accepts them and quietly drops them. |
| `permissions` | The account lacks a right listed above. |
| `engine`, `structure`, `triggers` | A SlimStat table is not InnoDB, was changed by hand, or has foreign triggers. |

A new need gets a reason here, a text in `reasons()` and a case in the tests below. The way back to
the standard layout (`probe(true)`) asks for no compression but still needs 8.0.13 and the rights.

## Phases

`preparing → copying → verifying → cutting_over → active → cleaning → complete`

`paused`, `cancelling → cancelled` and `rolling_back → rolled_back` are the ways out.

- Every step is a short transaction or one table statement, and can be repeated. The open page and
  a scheduled event both do steps; either is enough. Batches shrink after an error and grow again.
- Triggers on the live tables carry each change to the copy in the same transaction. The copy never
  misses an erased visitor, and an error in the trigger also stops the visitor's own statement, so
  the two sides cannot drift apart.
- Before the swap every row and value is compared. A difference stops the conversion; the live
  tables stay as they are. The swap is one `RENAME TABLE` of the whole group.
- After five failures of one step the work stops, SlimStat's screens show a notice, and a person
  chooses between trying again and cancelling. Database errors and values never reach the screen.

## Old copy, rollback and cleanup

After the swap the old tables remain and keep receiving every change, including erasures, so going
back loses nothing. This costs their disk space and a second write per change. Rollback stays
possible for as long as the old copy exists. The person chooses 1 to 90 days (7 by default); after
that the screen offers to remove the copy. **Nothing is ever removed without a click**, and cleanup
compares both sides once more first.

If the comparison before cleanup keeps failing, a separate button with its own confirmation removes
the unused copy anyway. It never touches the tables in use.

Uninstalling SlimStat or deleting the site removes the copies and the journal along with the tables.

## Moving a compact site to another database server

The compact layout uses MySQL-only table options (`COMPRESSION='zlib'`, `ROW_FORMAT=COMPRESSED`).
MariaDB and MySQL older than 8.0.13 cannot read a dump that carries them.

**Best:** before the move, choose *Return to the standard layout* on the Storage Optimization
screen, wait until it finishes, then make the dump. Nothing needs editing.

**If the dump already exists**, edit three things in it before the import, then import normally:

```sh
sed -e "s/ COMPRESSION='zlib'//" \
    -e "s/ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4/ROW_FORMAT=DYNAMIC/" \
    -e "s/utf8mb4_0900_ai_ci/utf8mb4_unicode_520_ci/g" site.sql > site-standard.sql
```

Tested on MariaDB 10.6.5, 10.6.28, 10.11.20 and 11.4.14: every visit and event arrives, reports match
the MySQL source, tracking and the admin work, and the Storage screen says the layout is not
available on that server. (MariaDB 11.4 also knows the MySQL 8 collation, so the third edit is only
needed for older servers.)

**Never import with `--force`.** The import then skips every compressed table without stopping;
SlimStat creates empty ones on the next page load and the site looks fine, but the visit history is
gone (tested: 150,013 visits and 45,000 events lost on every MariaDB version).

**MariaDB 10.6.0 to 10.6.5** (and later 10.6 with `innodb_read_only_compressed=ON`) open
`ROW_FORMAT=COMPRESSED` tables read-only. Tracking and reports keep working, but the retention job
cannot archive and says so: "Archive copy failed; original rows retained". Nothing is lost. Fix it
on that server with

```sql
ALTER TABLE wp_slim_stats_archive  ROW_FORMAT=DYNAMIC KEY_BLOCK_SIZE=0;
ALTER TABLE wp_slim_events_archive ROW_FORMAT=DYNAMIC KEY_BLOCK_SIZE=0;
```

(this works while the tables are read-only), or update MariaDB to 10.6.6 or newer. The next
retention run then archives as usual. The warning on the screen clears on its own within 3 hours.

## Rules for other code

While a conversion is open (the option `slimstat_storage_operation` exists):

- Never `TRUNCATE` a SlimStat table; triggers do not see it. Use `DELETE`.
- Do not change columns, keys or triggers of these tables. The next step refuses to go on, and the
  person has to cancel. **A future database update must check for an open conversion first**, and a
  release that adds a column has to handle both layouts.
- A foreign key from a new table into this group must be added to the list in `Schema`.

`slim_user_agents`, `slim_meta` and `slim_heatmap_elements` are small and are not converted.

## Tests

```sh
vendor/bin/phpunit --filter MigrationEngineTest        # phases and failures, without a database
php tests/storage-optimization-admin-test.php          # the screen
python3 tests/Integration/compact-migration-run.py     # real servers in throwaway containers
```

The last one covers copying under live traffic, a killed connection, a missing right, a full disk, a
server without compression, damaged copies and the full trip there and back. Sizes and timings are in
`tests/perf/compact.md`.
