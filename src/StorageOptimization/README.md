# Optional storage optimization

Copies SlimStat's tables into a smaller layout, compares every row, then swaps the names. Tracking
goes on the whole time. The smaller layout has fewer and shorter indexes and stores each browser
text (`user_agent`) once, in `slim_stats_agents`. Nothing here runs on activation, on an update or for visitors: a person
starts it under SlimStat → Storage Optimization. The standard layout stays fully supported, and the
same steps lead back to it.

New sites start with the smaller layout on every supported database. This tool moves a site that
already has data.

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
- An account with CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER and LOCK TABLES. With binary
  logging on, which is the default in MySQL 8, the server also needs
  `log_bin_trust_function_creators = 1` or an administrator account.
- SlimStat tables that use InnoDB and have only the columns, keys and triggers SlimStat made.
- Free disk space for the copy. SlimStat reads it only when the database runs on the same machine.
  A person always confirms it, and also that a backup exists: a database account can verify neither.
  The copy never uses the last 64 MB (`MigrationEngine::RESERVE`): below that it cancels itself.
- No waiting database updates. Those come first.

`MySqlPrimitives::probe()` tries the server needs on empty tables of its own
(`slimcompact_probe_*`, removed afterwards) and answers with one reason. The screen turns each
reason into words a site owner can pass to the host (`StorageOptimization::reasons()`):

| Reason | Meaning |
| --- | --- |
| `version` | MariaDB, or MySQL older than 8.0.13. |
| `innodb` | No InnoDB engine. |
| `permissions` | The account lacks a right listed above. |
| `engine`, `structure`, `triggers` | A SlimStat table is not InnoDB, was changed by hand, or has foreign triggers. |

A new need gets a reason here, a text in `reasons()` and a case in the tests below. Both directions
need the same things.

## Phases

`preparing → copying → verifying → cutting_over → active → cleaning → complete`

`paused`, `cancelling → cancelled` and `rolling_back → rolled_back` are the ways out.

- Every step is a short transaction or one table statement, and can be repeated. The open page and
  a scheduled event both do steps; either is enough. Batches shrink after an error and grow again.
- `preparing` first moves the browser texts out of the rows of the live tables
  (`Schema\Agents::move()`), or back into them on the way to the standard layout. Reports, tracking
  and exports read both forms, so this needs no swap and can stop anywhere.
- A table is done after a step that found fewer rows than it asked for. Waiting for an empty step
  would follow new visitors for ever on a busy site; the triggers bring those rows.
- Triggers on the live tables carry each change to the copy in the same transaction. The copy never
  misses an erased visitor, and an error in the trigger also stops the visitor's own statement, so
  the two sides cannot drift apart.
- Before the swap every row and value is compared. A difference stops the conversion; the live
  tables stay as they are. The swap is one `RENAME TABLE` of the whole group.
- After five failures of one step the work stops, SlimStat's screens show a notice, and a person
  chooses between trying again and cancelling. Database errors and values never reach the screen.
- Cancelling, and removing the smaller copy after a rollback, also return the texts to the rows.

## Old copy, rollback and cleanup

After the swap the old tables remain and keep receiving every change, including erasures, so going
back loses nothing. This costs their disk space and a second write per change. Rollback stays
possible for as long as the old copy exists. The person chooses 1 to 90 days (7 by default); after
that the screen offers to remove the copy. **Nothing is ever removed without a click**, and cleanup
compares both sides once more first.

If the comparison before cleanup keeps failing, a separate button with its own confirmation removes
the unused copy anyway. It never touches the tables in use.

Uninstalling SlimStat or deleting the site removes the copies and the journal along with the tables.

## Moving a site to another database server

Both layouts are plain InnoDB tables without server-specific options. A dump of either one can be
imported on every supported MySQL and MariaDB version.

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

The last one covers copying under live traffic, a killed connection, a missing right, a full disk,
damaged copies and the full trip there and back. Sizes and timings are in
`tests/perf/compact.md`.
