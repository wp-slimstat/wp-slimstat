# Settings & Migrations

Settings & Migrations persists admin options safely without autoload bloat or per-request rewrite flushes, applies online schema/index migrations with bounded lock timeouts, and cleans up properly on uninstall.

## Sub-features

- `settings-save` updates `slimstat_options` from **SlimStat → Settings** with capability + nonce checks and persists on reload.
- `schema-online-ddl` runs `Schema::alterOnline()` with bounded lock timeouts and safe retry behavior.
- `migration-safety` handles optional/bounded migrations with deadlines, locks, and accurate UI status notices.

## How to get to it (user POV)

- Open **SlimStat → Settings** (`admin.php?page=slimconfig`) and save changes across tabs (General, Tracker, Reports, Maintenance, Permissions, Exclusions).
- Run schema/index maintenance actions or upgrade from a previous plugin version.

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes.
- Snapshot options before any settings mutation: `node bin/drive.mjs state save before --site <slug>`.

- **Read current settings (L2).** Run `node bin/drive.mjs option slimstat_options --site <slug>`. Expect `exists: true` and an object of settings.
- **Online DDL lock-safety proof (L2).** Run `node bin/drive.mjs wp --file tests/Integration/schema-online-mysql.php --site <slug>`. Expect exit `0` and PASS.
- **Render Settings UI cleanly (L4).** Run `node bin/drive.mjs browser "/wp-admin/admin.php?page=slimconfig" --as admin --wait-selector "form" --screenshot settings --site <slug>`. Expect `ok: true`, `status: 200`, `consoleErrors: []`, `failedRequests: []`.
- **Restore option state after testing (L2).** Run `node bin/drive.mjs state restore before --site <slug>`. Expect `verified: true`.

## Gotchas

- Never commit manual schema/table additions without routing through `Schema::alterOnline()` and testing lock-timeout behavior.
- Always run `state restore before` after toggling settings on a devsite so subsequent checks see clean defaults.
