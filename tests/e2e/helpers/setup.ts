/**
 * Shared test helpers for wp-config toggling, mu-plugin management,
 * DB access, and AJAX log reading.
 */
import * as fs from 'fs';
import * as path from 'path';
import { fileURLToPath } from 'url';
import * as mysql from 'mysql2/promise';
import { serialize as phpSerialize, unserialize as phpUnserialize } from 'php-serialize';
import { WP_ROOT, MYSQL_CONFIG, BASE_URL as ENV_BASE_URL, assertSafeTestDatabase } from './env';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// ─── Path constants ────────────────────────────────────────────────

const WP_CONFIG = path.join(WP_ROOT, 'wp-config.php');
const WP_CONTENT = path.join(WP_ROOT, 'wp-content');
const MU_PLUGINS = path.join(WP_CONTENT, 'mu-plugins');
const AJAX_LOG = path.join(WP_CONTENT, 'geoip-ajax-calls.log');
const LOGGER_SRC = path.join(__dirname, 'ajax-logger-mu-plugin.php');
const LOGGER_DEST = path.join(MU_PLUGINS, 'geoip-ajax-logger.php');
const NONCE_HELPER_SRC = path.join(__dirname, 'nonce-helper-mu-plugin.php');
const NONCE_HELPER_DEST = path.join(MU_PLUGINS, 'nonce-helper-mu-plugin.php');
const CRON_LINE = "define('DISABLE_WP_CRON', true);";

// ─── wp-config.php toggler ─────────────────────────────────────────

let wpConfigBackup: string | null = null;

function activePhpConfig(content: string): string {
  return content.replace(/("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')|\/\*[\s\S]*?\*\/|\/\/[^\r\n]*|#[^\r\n]*/g,
    (match, quoted) => quoted || ' '.repeat(match.length));
}

export function injectWpConfigLine(line: string): void {
  const content = fs.readFileSync(WP_CONFIG, 'utf8');
  if (wpConfigBackup === null) wpConfigBackup = content;
  // Match the exact injected form (line + newline) so the guard can't false-match
  // a partial substring, and stays symmetric with removeWpConfigLine(). Idempotent.
  if (activePhpConfig(content).includes(line + '\n')) return; // already set
  const marker = "/* That's all, stop editing!";
  const idx = content.indexOf(marker);
  if (idx === -1) throw new Error('Cannot find stop-editing marker in wp-config.php');
  fs.writeFileSync(WP_CONFIG, content.slice(0, idx) + line + '\n' + content.slice(idx), 'utf8');
}

export function enableDisableWpCron(): void {
  // WP-CLI writes spaced defines; duplicating one emits output before login cookies.
  if (/\bdefine\s*\(\s*['"]DISABLE_WP_CRON['"]\s*,\s*true\s*\)/i.test(activePhpConfig(fs.readFileSync(WP_CONFIG, 'utf8')))) return;
  injectWpConfigLine(CRON_LINE);
}

export function restoreWpConfig(): void {
  if (wpConfigBackup !== null) {
    fs.writeFileSync(WP_CONFIG, wpConfigBackup, 'utf8');
    wpConfigBackup = null;
  }
}

/**
 * Remove a specific injected line from wp-config.php (idempotent). Unlike
 * restoreWpConfig() this does not rely on the in-memory backup, so it works from
 * global teardown, which runs in a separate process from the injector.
 */
export function removeWpConfigLine(line: string): void {
  const content = fs.readFileSync(WP_CONFIG, 'utf8');
  const withNewline = line + '\n';
  if (!content.includes(withNewline)) return;
  fs.writeFileSync(WP_CONFIG, content.replace(withNewline, ''), 'utf8');
}

// ─── MU-Plugin manifest ───────────────────────────────────────────

/**
 * Deploy a mu-plugin over whatever is already there.
 *
 * `fs.copyFileSync` keeps the source mode and cannot overwrite a read-only
 * destination (EACCES). A checkout whose files are mode 444 — a pinned
 * qualification checkout, for instance — therefore made every install after
 * `installAllTestMuPlugins()` fail, taking the whole spec file with it.
 */
export function deployMuPlugin(src: string, dest: string): void {
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  // Keep an unchanged fixture present while WordPress enumerates MU-plugins.
  if (fs.existsSync(dest) && fs.readFileSync(dest).equals(fs.readFileSync(src))) return;
  fs.rmSync(dest, { force: true });
  fs.copyFileSync(src, dest);
}

interface MuPluginEntry { sourceFile: string; deployedFile: string; }

const MU_PLUGIN_MANIFEST: MuPluginEntry[] = [
  { sourceFile: 'ajax-logger-mu-plugin.php', deployedFile: 'geoip-ajax-logger.php' },
  { sourceFile: 'cron-frontend-shim-mu-plugin.php', deployedFile: 'cron-frontend-shim-mu-plugin.php' },
  { sourceFile: 'nonce-helper-mu-plugin.php', deployedFile: 'nonce-helper-mu-plugin.php' },
  { sourceFile: 'option-mutator-mu-plugin.php', deployedFile: 'option-mutator-mu-plugin.php' },
  { sourceFile: 'server-tracking-mu-plugin.php', deployedFile: 'server-tracking-mu-plugin.php' },
  { sourceFile: 'header-injector-mu-plugin.php', deployedFile: 'header-injector-mu-plugin.php' },
  { sourceFile: 'consent-simulator-mu-plugin.php', deployedFile: 'consent-simulator-mu-plugin.php' },
  { sourceFile: 'version-floor-test-mu-plugin.php', deployedFile: 'version-floor-test-mu-plugin.php' },
  { sourceFile: 'early-textdomain-mu-plugin.php', deployedFile: 'early-textdomain-mu-plugin.php' },
  { sourceFile: 'mail-sink-mu-plugin.php', deployedFile: 'mail-sink-mu-plugin.php' },
  { sourceFile: 'delayed-tracker-response-mu-plugin.php', deployedFile: 'delayed-tracker-response-mu-plugin.php' },
  { sourceFile: 'rewrite-flush-mu-plugin.php', deployedFile: 'rewrite-flush-mu-plugin.php' },
  { sourceFile: 'plugin-lifecycle-mu-plugin.php', deployedFile: 'plugin-lifecycle-mu-plugin.php' },
  { sourceFile: 'custom-db-simulator-mu-plugin.php', deployedFile: 'custom-db-simulator-mu-plugin.php' },
  { sourceFile: 'calendar-ext-simulator-mu-plugin.php', deployedFile: 'calendar-ext-simulator-mu-plugin.php' },
  { sourceFile: 'browscap-unzip-blocker-mu-plugin.php', deployedFile: 'browscap-unzip-blocker-mu-plugin.php' },
  { sourceFile: 'fileinfo-disabler-mu-plugin.php', deployedFile: 'fileinfo-disabler-mu-plugin.php' },
  { sourceFile: 'google-maps-key-mu-plugin.php', deployedFile: 'google-maps-key-mu-plugin.php' },
  { sourceFile: 'ecommerce-gateway-mu-plugin.php', deployedFile: 'ecommerce-gateway-mu-plugin.php' },
  { sourceFile: 'license-fixture-mu-plugin.php', deployedFile: 'license-fixture-mu-plugin.php' },
  { sourceFile: 'session-trace-mu-plugin.php', deployedFile: 'session-trace-mu-plugin.php' },
  { sourceFile: 'session-assignment-race-mu-plugin.php', deployedFile: 'session-assignment-race-mu-plugin.php' },
  { sourceFile: 'date-i18n-clock-mu-plugin.php', deployedFile: 'date-i18n-clock-mu-plugin.php' },
];

// ─── Generic MU-Plugin install/uninstall by name ──────────────────

export function installMuPluginByName(name: string): void {
  const entry = MU_PLUGIN_MANIFEST.find((e) => e.sourceFile === name);
  if (!entry) throw new Error(`MU-Plugin "${name}" not found in manifest`);
  deployMuPlugin(path.join(__dirname, entry.sourceFile), path.join(MU_PLUGINS, entry.deployedFile));
}

export function uninstallMuPluginByName(name: string): void {
  if (isGlobalMuPluginsManaged()) return;
  const entry = MU_PLUGIN_MANIFEST.find((e) => e.deployedFile === name || e.sourceFile === name);
  if (!entry) throw new Error(`MU-Plugin "${name}" not found in manifest`);
  const dest = path.join(MU_PLUGINS, entry.deployedFile);
  if (fs.existsSync(dest)) fs.unlinkSync(dest);
}

/**
 * Sentinel file placed by installAllTestMuPlugins() to signal that
 * per-spec afterAll uninstall calls should be no-ops.
 * This persists across the separate globalSetup worker and the test workers.
 */
const GLOBAL_MU_SENTINEL = path.join(MU_PLUGINS, '.e2e-global-managed');

function isGlobalMuPluginsManaged(): boolean {
  return fs.existsSync(GLOBAL_MU_SENTINEL);
}

export function installAllTestMuPlugins(): void {
  for (const entry of MU_PLUGIN_MANIFEST) {
    deployMuPlugin(path.join(__dirname, entry.sourceFile), path.join(MU_PLUGINS, entry.deployedFile));
  }
  fs.writeFileSync(GLOBAL_MU_SENTINEL, '', 'utf8');
}

export function uninstallAllTestMuPlugins(): void {
  if (fs.existsSync(GLOBAL_MU_SENTINEL)) fs.unlinkSync(GLOBAL_MU_SENTINEL);
  for (const entry of MU_PLUGIN_MANIFEST) {
    const dest = path.join(MU_PLUGINS, entry.deployedFile);
    if (fs.existsSync(dest)) fs.unlinkSync(dest);
  }
}

// ─── MU-Plugin manager (legacy) ───────────────────────────────────

export function installMuPlugin(): void {
  deployMuPlugin(LOGGER_SRC, LOGGER_DEST);
}

export function uninstallMuPlugin(): void {
  if (isGlobalMuPluginsManaged()) return;
  if (fs.existsSync(LOGGER_DEST)) fs.unlinkSync(LOGGER_DEST);
}

// ─── Nonce helper MU-Plugin (legacy) ─────────────────────────────

export function installNonceHelper(): void {
  deployMuPlugin(NONCE_HELPER_SRC, NONCE_HELPER_DEST);
}

export function uninstallNonceHelper(): void {
  if (isGlobalMuPluginsManaged()) return;
  if (fs.existsSync(NONCE_HELPER_DEST)) fs.unlinkSync(NONCE_HELPER_DEST);
}

// ─── AJAX log reader ───────────────────────────────────────────────

export function clearAjaxLog(): void {
  if (fs.existsSync(AJAX_LOG)) fs.unlinkSync(AJAX_LOG);
}

export interface AjaxLogEntry {
  time: number;
  user: number;
  referer: string;
  ip: string;
}

export function readAjaxLog(): AjaxLogEntry[] {
  if (!fs.existsSync(AJAX_LOG)) return [];
  const raw = fs.readFileSync(AJAX_LOG, 'utf8').trim();
  if (!raw) return [];
  return raw.split('\n').filter(Boolean).map((line) => JSON.parse(line));
}

// ─── wp-content/debug.log helpers ──────────────────────────────────

const DEBUG_LOG = path.join(WP_CONTENT, 'debug.log');

export function readDebugLog(): string {
  return fs.existsSync(DEBUG_LOG) ? fs.readFileSync(DEBUG_LOG, 'utf8') : '';
}

export function truncateDebugLog(): void {
  if (fs.existsSync(DEBUG_LOG)) fs.writeFileSync(DEBUG_LOG, '', 'utf8');
}

// ─── MySQL helper ──────────────────────────────────────────────────

let pool: mysql.Pool | null = null;

export function getPool(): mysql.Pool {
  if (!pool) {
    assertSafeTestDatabase(); // refuse to open a pool against the live "local" DB
    pool = mysql.createPool(MYSQL_CONFIG);
  }
  return pool;
}

/**
 * Make sure a WordPress user exists with this login and password, and return its ID.
 *
 * A spec that logs in as a named user was, until Run 65, betting on that user existing —
 * `gerlando` exists on one developer's LocalWP install and on nothing else, so ten tests in
 * user-overview-login-tracking spent 45 s each waiting for a wp-admin URL that a failed login
 * never produced (H-LOGIN, the second-largest family of the 132). The ID matters as much as
 * the login: the login notes those specs seed carry `[user:N]`, and N was hardcoded to the ID
 * the user happened to have on that one machine.
 *
 * The password is stored as a bare MD5. WordPress has accepted that as a legacy hash since
 * before phpass and rehashes it on the first successful login, which is exactly what we want:
 * no PHP process is needed to create a usable account, and the row self-upgrades in place.
 */
export async function ensureWpUser(
  login: string,
  password: string,
  role: string = 'administrator'
): Promise<number> {
  const pool = getPool();
  const [existing] = (await pool.execute(
    'SELECT ID FROM wp_users WHERE user_login = ?',
    [login]
  )) as any;

  let id: number;
  if (existing.length > 0) {
    id = existing[0].ID;
    // Reset the password rather than trusting it: an account left over from an earlier run
    // (or from a developer's own install) can carry any hash at all, and a wrong one fails
    // exactly like a missing user.
    await pool.execute('UPDATE wp_users SET user_pass = MD5(?) WHERE ID = ?', [password, id]);
  } else {
    const [result] = (await pool.execute(
      `INSERT INTO wp_users (user_login, user_pass, user_nicename, user_email, user_registered, display_name)
       VALUES (?, MD5(?), ?, ?, NOW(), ?)`,
      [login, password, login, `${login}@e2e.invalid`, login]
    )) as any;
    id = result.insertId;
  }

  const caps = `a:1:{s:${role.length}:"${role}";b:1;}`;
  const level = 'administrator' === role ? '10' : '0';
  for (const [key, value] of [
    ['wp_capabilities', caps],
    ['wp_user_level', level],
    ['nickname', login],
  ]) {
    // Delete-then-insert, not ON DUPLICATE KEY UPDATE: wp_usermeta's (user_id, meta_key)
    // pair carries no unique index, so the upsert clause never fires and every run would
    // add a second wp_capabilities row instead of replacing the first.
    await pool.execute('DELETE FROM wp_usermeta WHERE user_id = ? AND meta_key = ?', [id, key]);
    await pool.execute(
      'INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, ?, ?)',
      [id, key, value]
    );
  }

  return id;
}

export async function closeDb(): Promise<void> {
  if (pool) {
    await pool.end();
    pool = null;
  }
}

export async function clearGeoipTimestamp(): Promise<void> {
  await getPool().execute(
    "DELETE FROM wp_options WHERE option_name = 'slimstat_last_geoip_dl'"
  );
}

export async function getGeoipTimestamp(): Promise<number | null> {
  const [rows] = await getPool().execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_last_geoip_dl'"
  ) as any;
  if (rows.length === 0) return null;
  return parseInt(rows[0].option_value, 10);
}

export async function getSlimstatSettings(): Promise<Record<string, any>> {
  const [rows] = await getPool().execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  if (rows.length === 0) return {};
  // PHP serialized — we'll use a simple regex for the key we need
  return { _raw: rows[0].option_value };
}

export async function setSlimstatSetting(key: string, value: string): Promise<void> {
  // Read current serialized settings, do a targeted string replacement
  const [rows] = await getPool().execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  if (rows.length === 0) return;
  let raw: string = rows[0].option_value;

  // PHP serialized format: s:<len>:"key";s:<len>:"value";
  const escapedKey = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const keyPattern = new RegExp(
    `s:\\d+:"${escapedKey}";s:\\d+:"[^"]*"`,
    'g'
  );
  const replacement = `s:${key.length}:"${key}";s:${value.length}:"${value}"`;

  if (keyPattern.test(raw)) {
    keyPattern.lastIndex = 0; // Reset after test() advanced it
    raw = raw.replace(keyPattern, replacement);
  } else {
    // Key not present — not safe to inject into PHP serialized without full parser.
    // For testing, we only modify existing keys.
    console.warn(`Key "${key}" not found in slimstat_options, skipping`);
    return;
  }

  // Fix the total count in the serialized array header (a:<count>:{...})
  // The count doesn't change since we're replacing, not adding
  await getPool().execute(
    "UPDATE wp_options SET option_value = ? WHERE option_name = 'slimstat_options'",
    [raw]
  );
}

// ─── Combined setup/teardown ───────────────────────────────────────

let savedProviderValue: string | null = null;

export async function setupTest(): Promise<void> {
  enableDisableWpCron();
  installMuPlugin();
  clearAjaxLog();
  await clearGeoipTimestamp();
}

export async function teardownTest(): Promise<void> {
  restoreWpConfig();
  uninstallMuPlugin();
  clearAjaxLog();
  if (savedProviderValue !== null) {
    await setSlimstatSetting('geolocation_provider', savedProviderValue);
    savedProviderValue = null;
  }
}

export async function setProviderDisabled(): Promise<void> {
  // Save current value for restore
  const [rows] = await getPool().execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  if (rows.length > 0) {
    const raw: string = rows[0].option_value;
    const match = raw.match(/s:\d+:"geolocation_provider";s:\d+:"([^"]*)"/);
    savedProviderValue = match ? match[1] : null;
  }
  await setSlimstatSetting('geolocation_provider', 'disable');
}

// ─── Cron frontend shim mu-plugin ────────────────────────────────

const CRON_SHIM_SRC = path.join(__dirname, 'cron-frontend-shim-mu-plugin.php');
const CRON_SHIM_DEST = path.join(MU_PLUGINS, 'cron-frontend-shim-mu-plugin.php');
const E2E_TESTING_LINE = "define('SLIMSTAT_E2E_TESTING', true);";

/**
 * Enable the SLIMSTAT_E2E_TESTING constant that all test-only mu-plugins (nonce
 * helper, header injector, option mutator, …) are gated on. Called once in global
 * setup so every spec — including endpoint specs that POST straight to admin-ajax
 * (filter-ip-beyond-500-limit, filter-multivalue-columns) — gets a working
 * test_create_nonce. Per-spec installers also call injectWpConfigLine() and find
 * the line already present (idempotent).
 */
export function enableE2eTesting(): void {
  injectWpConfigLine(E2E_TESTING_LINE);
}

/** Remove the SLIMSTAT_E2E_TESTING constant (global teardown). */
export function disableE2eTesting(): void {
  removeWpConfigLine(E2E_TESTING_LINE);
}

export function installCronFrontendShim(): void {
  deployMuPlugin(CRON_SHIM_SRC, CRON_SHIM_DEST);
  injectWpConfigLine(E2E_TESTING_LINE);
}

export function uninstallCronFrontendShim(): void {
  if (isGlobalMuPluginsManaged()) return;
  if (fs.existsSync(CRON_SHIM_DEST)) fs.unlinkSync(CRON_SHIM_DEST);
  // E2E_TESTING_LINE is removed when restoreWpConfig() runs in teardown
}

// ─── GeoIP timestamp snapshot/restore ────────────────────────────

let savedGeoipRow: { value: string; autoload: string } | null | undefined = undefined;

export async function snapshotGeoipTimestamp(): Promise<void> {
  const [rows] = await getPool().execute(
    "SELECT option_value, autoload FROM wp_options WHERE option_name = 'slimstat_last_geoip_dl'"
  ) as any;
  savedGeoipRow = rows.length > 0 ? { value: rows[0].option_value, autoload: rows[0].autoload } : null;
}

export async function restoreGeoipTimestamp(): Promise<void> {
  if (savedGeoipRow === undefined) return;
  if (savedGeoipRow === null) {
    await clearGeoipTimestamp();
  } else {
    await getPool().execute(
      "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('slimstat_last_geoip_dl', ?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
      [savedGeoipRow.value, savedGeoipRow.autoload]
    );
  }
  savedGeoipRow = undefined;
}

// ─── Option mutator mu-plugin (safe WP-native serialization) ────

const OPTION_MUTATOR_SRC = path.join(__dirname, 'option-mutator-mu-plugin.php');
const OPTION_MUTATOR_DEST = path.join(MU_PLUGINS, 'option-mutator-mu-plugin.php');
const BASE_URL = ENV_BASE_URL;

export function installOptionMutator(): void {
  deployMuPlugin(OPTION_MUTATOR_SRC, OPTION_MUTATOR_DEST);
}

export function uninstallOptionMutator(): void {
  if (isGlobalMuPluginsManaged()) return;
  if (fs.existsSync(OPTION_MUTATOR_DEST)) fs.unlinkSync(OPTION_MUTATOR_DEST);
}

/**
 * Set a slimstat option via direct DB manipulation.
 * Reads the serialized slimstat_options from wp_options, updates the key,
 * and writes back. Works in both local dev and wp-env Docker CI.
 *
 * The `page` parameter is kept for API compatibility (42 spec files call this)
 * but is no longer used — all work is done via the MySQL pool.
 */
export async function setSlimstatOption(_page: import('@playwright/test').Page, key: string, value: string): Promise<void> {
  const pool = getPool();
  const [rows] = await pool.execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;

  // If the row is missing (e.g. after simulateFreshInstall()), start with
  // an empty options object and upsert instead of crashing.
  let opts: Record<string, any> = {};
  if (rows.length) {
    const unserialized = phpUnserialize(rows[0].option_value);
    if (typeof unserialized !== 'object' || unserialized === null) {
      throw new Error(`Failed to unserialize slimstat_options: got ${typeof unserialized}`);
    }
    opts = unserialized as Record<string, any>;
  }
  opts[key] = value;
  const serialized = phpSerialize(opts);

  // Upsert: INSERT if the row was deleted, UPDATE if it exists.
  // NOTE: Direct DB writes bypass the WordPress object cache. In CI
  // (wp-env default) this is fine because there is no persistent object
  // cache. In local dev with Redis/Memcached, the next get_option() call
  // may read stale cached data until the next full page load clears it.
  await pool.execute(
    "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('slimstat_options', ?, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
    [serialized]
  );
}

/**
 * Delete a slimstat option key via direct DB manipulation.
 */
export async function deleteSlimstatOption(_page: import('@playwright/test').Page, key: string): Promise<void> {
  const pool = getPool();
  const [rows] = await pool.execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  if (!rows.length) return; // nothing to delete from
  const unserialized = phpUnserialize(rows[0].option_value);
  if (typeof unserialized !== 'object' || unserialized === null) {
    throw new Error(`Failed to unserialize slimstat_options: got ${typeof unserialized}`);
  }
  const opts = unserialized as Record<string, any>;
  delete opts[key];
  const serialized = phpSerialize(opts);
  await pool.execute(
    "UPDATE wp_options SET option_value = ? WHERE option_name = 'slimstat_options'",
    [serialized]
  );
}

/**
 * Set multiple slimstat options in a single DB roundtrip.
 * Reads the serialized options once, updates all keys, writes back once.
 *
 * This took a `page` first argument for its whole life and never used it. Nothing type-checks the
 * suite — Playwright transpiles without tsc — so `setSlimstatOptions({ add_posts_column: 'on' })`
 * put the options object into `_page`, left `opts` undefined, and `Object.assign(current,
 * undefined)` wrote the settings back untouched without a word. The spec that did it
 * (php80-posts-column-interval-flip) then failed on the column it thought it had switched on, and
 * was carried as a product failure through a whole qualification round. The parameter is gone, so
 * that call is now the correct one; the guard below catches the next shape of the same mistake.
 */
export async function setSlimstatOptions(
  opts: Record<string, string>,
): Promise<void> {
  if (!opts || typeof opts !== 'object' || Array.isArray(opts) || Object.keys(opts).length === 0) {
    throw new Error(`setSlimstatOptions() needs a non-empty options object, got: ${JSON.stringify(opts)}`);
  }
  const pool = getPool();
  const [rows] = await pool.execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  let current: Record<string, any> = {};
  if (rows.length) {
    const unserialized = phpUnserialize(rows[0].option_value);
    if (typeof unserialized === 'object' && unserialized !== null) {
      current = unserialized as Record<string, any>;
    }
  }
  Object.assign(current, opts);
  const serialized = phpSerialize(current);
  await pool.execute(
    "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('slimstat_options', ?, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
    [serialized]
  );
}

// ─── Full settings snapshot/restore ──────────────────────────────

let savedOptionsSnapshot: string | null = null;

export async function snapshotSlimstatOptions(): Promise<void> {
  const [rows] = await getPool().execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
  ) as any;
  savedOptionsSnapshot = rows.length > 0 ? rows[0].option_value : null;
}

export async function restoreSlimstatOptions(): Promise<void> {
  if (savedOptionsSnapshot === null) return;
  // Upsert: works whether the row exists, was deleted by simulateFreshInstall(),
  // or the test failed before WordPress could recreate it
  await getPool().execute(
    "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('slimstat_options', ?, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
    [savedOptionsSnapshot]
  );
  savedOptionsSnapshot = null;
}

// ─── Existence-aware option snapshot/restore ─────────────────────

interface OptionSnapshot { exists: boolean; value: string | null; }
const optionSnapshots = new Map<string, OptionSnapshot>();

export async function snapshotOption(optionName: string): Promise<void> {
  const [rows] = await getPool().execute(
    'SELECT option_value FROM wp_options WHERE option_name = ?', [optionName]
  ) as any;
  optionSnapshots.set(optionName, rows.length > 0 ? { exists: true, value: rows[0].option_value } : { exists: false, value: null });
}

export async function restoreOption(optionName: string): Promise<void> {
  const snap = optionSnapshots.get(optionName);
  if (!snap) return;
  await setOptionValue(optionName, snap.exists ? snap.value : null);
  optionSnapshots.delete(optionName);
}

/** Write one wp_options row directly; null deletes it. */
export async function setOptionValue(optionName: string, value: string | null): Promise<void> {
  if (value === null) {
    await getPool().execute('DELETE FROM wp_options WHERE option_name = ?', [optionName]);
    return;
  }
  await getPool().execute(
    "INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
    [optionName, value]
  );
}

/** One wp_options row's value, or null when the row is absent. */
export async function getOptionValue(optionName: string): Promise<string | null> {
  const [rows] = await getPool().execute('SELECT option_value FROM wp_options WHERE option_name = ?', [optionName]) as any;
  return rows.length ? String(rows[0].option_value) : null;
}

export async function restoreAllOptions(): Promise<void> {
  for (const name of optionSnapshots.keys()) {
    await restoreOption(name);
  }
}

// ─── Stats table helpers ─────────────────────────────────────────

/**
 * Heatmap rows reference wp_slim_stats ids. TRUNCATE with foreign key checks off skips the
 * cascade, so they would point at ids the next pageviews reuse. The table exists only once
 * Pro capture set it up.
 */
export async function clearHeatmapTable(pool: mysql.Pool): Promise<void> {
  await pool.execute("TRUNCATE TABLE wp_slim_heatmap").catch((error) => {
    if ('ER_NO_SUCH_TABLE' !== error?.code) throw error;
  });
}

export async function clearStatsTable(): Promise<void> {
  const pool = getPool();
  // Disable FK checks — wp_slim_events has a FK reference to wp_slim_stats
  await pool.execute("SET FOREIGN_KEY_CHECKS = 0");
  await pool.execute("TRUNCATE TABLE wp_slim_stats");
  await pool.execute("TRUNCATE TABLE wp_slim_events");
  await clearHeatmapTable(pool);
  await pool.execute("SET FOREIGN_KEY_CHECKS = 1");
  await clearStatsCaches();
}

export async function clearStatsCaches(): Promise<void> {
  // Every cache derived from wp_slim_stats must go with the rows, or a spec that
  // truncates and re-seeds reads the pre-truncate answer. admin/index.php:3276
  // online_count() caches to the next minute boundary, so a `0` written while the
  // table was empty outlives the seeding of the very rows the assertion is about --
  // that is production-bug-regression.spec.ts:237 failing with `Received: 0` in
  // ~600ms while its sibling, which runs the same SQL directly, passes.
  //
  // Named families only. slimstat_matomo_searchengine and
  // slimstat_notification_fetch_lock cache/limit *outbound network* calls, and
  // slimstat_migration_offered / slimstat_migration_probe are migration state --
  // dropping any of those makes the suite noisier, not cleaner. Both
  // `slimstat_query_*` (admin/view/wp-slimstat-db.php:551) and
  // `wp_slimstat_query_*` (src/Utils/Query.php:847) exist; the earlier pattern
  // matched only the second.
  await getPool().execute(
    "DELETE FROM wp_options WHERE option_name REGEXP '^_transient_(timeout_)?(wp_)?slimstat_(adminbar_|chart_data_|query_|resource_titles)'"
  );
}

/**
 * Bulk-seed pageview rows into wp_slim_stats with a single multi-row INSERT.
 *
 * Replaces the per-spec `for (let i = 0; i < count; i++) { await getPool().execute(...) }`
 * pattern that was duplicated across many specs. ~50× faster than the loop
 * because it uses one DB roundtrip instead of N.
 *
 * @param opts.count           Number of rows to seed
 * @param opts.resourcePrefix  Each row's `resource` becomes `${prefix}${i}` (default: '/e2e-row-')
 * @param opts.baseDt          Base unix timestamp; row i gets `baseDt + i * stepSeconds` (default: now)
 * @param opts.stepSeconds     Seconds between consecutive rows (default: 1)
 * @param opts.contentType     content_type column value (default: 'post')
 */
export async function seedPageviews(opts: {
  count: number;
  resourcePrefix?: string;
  baseDt?: number;
  stepSeconds?: number;
  contentType?: string;
}): Promise<void> {
  const {
    count,
    resourcePrefix = '/e2e-row-',
    baseDt = Math.floor(Date.now() / 1000),
    stepSeconds = 1,
    contentType = 'post',
  } = opts;
  if (count <= 0) return;

  const placeholders: string[] = [];
  const values: any[] = [];
  for (let i = 0; i < count; i++) {
    placeholders.push('(?, ?, ?, ?, ?, ?, ?)');
    values.push(
      `${resourcePrefix}${i}`,
      baseDt + i * stepSeconds,
      '127.0.0.1',
      1,
      'Chrome',
      'Windows',
      contentType,
    );
  }
  await getPool().query(
    `INSERT INTO wp_slim_stats
       (resource, dt, ip, visit_id, browser, platform, content_type)
     VALUES ${placeholders.join(', ')}`,
    values,
  );
}

/**
 * Seed a single Access-Log pageview attributed to an existing WP user login
 * (sets `username` + bracket-delimited `notes` so the author cell renders the
 * known-user branch). Used by the #273 author-pencil specs.
 */
export async function seedAuthoredPageview(
  login: string,
  resource = '/e2e-authored',
): Promise<void> {
  const now = Math.floor(Date.now() / 1000);
  await getPool().query(
    `INSERT INTO wp_slim_stats
       (resource, dt, ip, visit_id, browser, platform, content_type, username, notes)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
    [resource, now, '127.0.0.1', 1, 'Chrome', 'Windows', 'post', login, `[user:${login}]`],
  );
}

/**
 * Subscribe to admin-ajax.php POST request bodies, optionally filtering by
 * an action or substring. Returns a `payloads` array that grows as matching
 * requests are observed, plus a `reset()` to clear it before a measurement
 * window.
 *
 * Replaces the `page.on('request', ...)` boilerplate that was duplicated
 * across multiple new spec files.
 *
 * @example
 *   const cap = captureAdminAjax(page, (body) => body.includes('slim_p7_02'));
 *   cap.reset();
 *   await someAction();
 *   expect(cap.payloads.length).toBeGreaterThan(0);
 */
export function captureAdminAjax(
  page: import('@playwright/test').Page,
  filter?: (body: string) => boolean,
): { payloads: string[]; reset(): void } {
  const payloads: string[] = [];
  page.on('request', (req) => {
    if (req.method() !== 'POST') return;
    if (!req.url().includes('admin-ajax.php')) return;
    const body = req.postData() || '';
    if (filter && !filter(body)) return;
    payloads.push(body);
  });
  return {
    payloads,
    reset() {
      payloads.length = 0;
    },
  };
}

export async function getLatestStat(testMarker: string): Promise<{ country: string; city: string; location: string } | null> {
  const [rows] = await getPool().execute(
    "SELECT country, city, location FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1",
    [`%${testMarker}%`]
  ) as any;
  return rows.length > 0 ? rows[0] : null;
}

export async function getLatestStatFull(testMarker: string): Promise<{ id: number; resource: string; outbound_resource: string | null; dt_out: number; country: string; city: string } | null> {
  const [rows] = await getPool().execute(
    "SELECT id, resource, outbound_resource, dt_out, country, city FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1",
    [`%${testMarker}%`]
  ) as any;
  return rows.length > 0 ? rows[0] : null;
}

export async function getLatestStatWithIp(testMarker: string): Promise<{ ip: string; country: string; city: string; location: string } | null> {
  const [rows] = await getPool().execute(
    "SELECT ip, country, city, location FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1",
    [`%${testMarker}%`]
  ) as any;
  return rows.length > 0 ? rows[0] : null;
}

export async function getLatestStatByIp(): Promise<{ country: string; city: string; location: string } | null> {
  const [rows] = await getPool().execute(
    "SELECT country, city, location FROM wp_slim_stats ORDER BY id DESC LIMIT 1"
  ) as any;
  return rows.length > 0 ? rows[0] : null;
}

// ─── Download tracking helpers ────────────────────────────────────

export async function waitForDownloadRow(
  resourceMarker: string,
  timeoutMs = 20_000,
): Promise<{ id: number; resource: string; content_type: string } | null> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const [rows] = await getPool().execute(
      "SELECT id, resource, content_type FROM wp_slim_stats WHERE content_type = 'download' AND resource LIKE ? ORDER BY id DESC LIMIT 1",
      [`%${resourceMarker}%`],
    ) as any;
    if (rows.length > 0) return rows[0];
    await new Promise((r) => setTimeout(r, 500));
  }
  return null;
}

export async function getDownloadCount(resourceMarker: string): Promise<number> {
  const [rows] = await getPool().execute(
    "SELECT COUNT(*) as cnt FROM wp_slim_stats WHERE content_type = 'download' AND resource LIKE ?",
    [`%${resourceMarker}%`],
  ) as any;
  return rows[0].cnt;
}

// ─── Shared pageview/tracker pollers ──────────────────────────────

export async function waitForPageviewRow(
  marker: string,
  timeoutMs = 20_000,
): Promise<{ id: number; resource: string; outbound_resource: string | null; dt_out: number; country: string; city: string } | null> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const row = await getLatestStatFull(marker);
    if (row) return row;
    await new Promise((r) => setTimeout(r, 500));
  }
  return null;
}

export async function waitForTrackerId(page: import('@playwright/test').Page): Promise<string> {
  await page.waitForFunction(
    () => {
      const p = (window as any).SlimStatParams;
      return p && p.id && parseInt(p.id, 10) > 0;
    },
    { timeout: 10_000 },
  );
  return page.evaluate(() => (window as any).SlimStatParams?.id ?? '');
}

// ─── Event row helpers ───────────────────────────────────────────

/**
 * Append an anchor whose click is tracked but does not navigate.
 *
 * The capture-phase preventDefault stops navigation without stopping propagation,
 * so SlimStat's body-level click delegation still fires exactly as it would for a
 * real visitor — which using an href the browser refuses to follow would not.
 */
export async function injectTrackedLink(
  page: import('@playwright/test').Page,
  opts: { id: string; href: string; className?: string; text?: string },
): Promise<void> {
  await page.evaluate(
    ({ id, href, className, text }) => {
      const a = document.createElement('a');
      a.id = id;
      a.href = href;
      if (className) a.className = className;
      // Never empty: an anchor with no text has no box, so Playwright correctly
      // refuses to click it and the test times out on an invisible element.
      a.textContent = text;
      document.body.appendChild(a);
      a.addEventListener('click', (e) => e.preventDefault(), { capture: true });
    },
    { id: opts.id, href: opts.href, className: opts.className ?? '', text: opts.text || opts.id },
  );
}

export type EventRow = {
  event_id: number;
  id: number;
  position: string | null;
  notes: string | null;
  dt: number;
};

/** Every wp_slim_events row for a pageview, oldest first. */
async function getEventRows(statId: number): Promise<EventRow[]> {
  const [rows] = await getPool().execute(
    'SELECT event_id, id, position, notes, dt FROM wp_slim_events WHERE id = ? ORDER BY event_id ASC',
    [statId],
  ) as any;
  return rows;
}

/**
 * Poll until a pageview has at least `count` event rows, then return them all.
 *
 * Returning the whole set matters: a caller that only ever sees the first row
 * cannot tell "one user action recorded once" from "one user action recorded
 * twice", and the click and submit delegations can both fire for a single click
 * on a submit button. Returns whatever it has at the deadline, so callers assert
 * on a shortfall or an excess rather than on a timeout.
 */
export async function waitForEventRows(
  statId: number,
  count = 1,
  timeoutMs = 20_000,
): Promise<EventRow[]> {
  const deadline = Date.now() + timeoutMs;
  let rows = await getEventRows(statId);
  while (rows.length < count && Date.now() < deadline) {
    await new Promise((r) => setTimeout(r, 250));
    rows = await getEventRows(statId);
  }
  return rows;
}

/**
 * Poll wp_slim_events for the newest row matching the given stat id.
 * Returns null on timeout.
 */
export async function waitForEventRow(
  statId: number,
  timeoutMs = 20_000,
): Promise<EventRow | null> {
  const rows = await waitForEventRows(statId, 1, timeoutMs);
  return rows.length ? rows[rows.length - 1] : null;
}

/**
 * Insert a row into wp_slim_events.
 * The statId MUST reference an existing wp_slim_stats.id (FK constraint).
 */
export async function seedEventRow(
  statId: number,
  position: string,
  dt?: number,
): Promise<void> {
  const timestamp = dt ?? Math.floor(Date.now() / 1000);
  await getPool().execute(
    'INSERT INTO wp_slim_events (id, position, dt) VALUES (?, ?, ?)',
    [statId, position, timestamp],
  );
}

// ─── Scenario helpers ────────────────────────────────────────────

export async function simulateFreshInstall(): Promise<void> {
  await getPool().execute("DELETE FROM wp_options WHERE option_name = 'slimstat_options'");
}

export async function simulateLegacyUpgrade(page: import('@playwright/test').Page, enableMaxmind: string): Promise<void> {
  await setSlimstatOption(page, 'enable_maxmind', enableMaxmind);
  await deleteSlimstatOption(page, 'geolocation_provider');
}

// ─── Shared waitForStat poller ───────────────────────────────────

export async function waitForStat(marker: string, timeoutMs = 10_000, intervalMs = 250): Promise<{ country: string; city: string; location: string } | null> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const stat = await getLatestStat(marker);
    if (stat) return stat;
    await new Promise((r) => setTimeout(r, intervalMs));
  }
  return null;
}

export async function waitForStatWithIp(marker: string, timeoutMs = 10_000, intervalMs = 250): Promise<{ ip: string; country: string; city: string; location: string } | null> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const stat = await getLatestStatWithIp(marker);
    if (stat) return stat;
    await new Promise((r) => setTimeout(r, intervalMs));
  }
  return null;
}

// ─── Anonymous visit helper ──────────────────────────────────────

export async function visitAsAnonymous(browser: import('@playwright/test').Browser, url: string): Promise<import('@playwright/test').Page> {
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  return page;
}

// ─── Header override helpers (for header-injector mu-plugin) ─────

const HEADER_OVERRIDES_FILE = path.join(WP_CONTENT, 'e2e-header-overrides.json');

/**
 * Write header overrides that the header-injector mu-plugin will read.
 * Requires SLIMSTAT_E2E_TESTING constant and the mu-plugin to be installed.
 */
export function setHeaderOverrides(headers: Record<string, string>): void {
  // PHP must never see a partially written fixture on a mounted filesystem.
  const pending = `${HEADER_OVERRIDES_FILE}.${process.pid}.tmp`;
  try {
    fs.writeFileSync(pending, JSON.stringify(headers), 'utf8');
    fs.renameSync(pending, HEADER_OVERRIDES_FILE);
  } finally {
    fs.rmSync(pending, { force: true });
  }
}

/** Remove the header overrides file. */
export function clearHeaderOverrides(): void {
  fs.rmSync(HEADER_OVERRIDES_FILE, { force: true });
}

/**
 * Install the header-injector mu-plugin and inject SLIMSTAT_E2E_TESTING into wp-config.
 * Call once in beforeAll/beforeEach for tests that need server-side header injection.
 */
export function installHeaderInjector(): void {
  installMuPluginByName('header-injector-mu-plugin.php');
  injectWpConfigLine(E2E_TESTING_LINE);
}

/** Uninstall the header-injector mu-plugin, clear overrides, and restore wp-config. */
export function uninstallHeaderInjector(): void {
  uninstallMuPluginByName('header-injector-mu-plugin.php');
  clearHeaderOverrides();
  restoreWpConfig();
}

// ─── Rewrite-flush mu-plugin (for adblock bypass tests) ─────────

export function installRewriteFlush(): void {
  installMuPluginByName('rewrite-flush-mu-plugin.php');
  injectWpConfigLine(E2E_TESTING_LINE);
}

export function uninstallRewriteFlush(): void {
  uninstallMuPluginByName('rewrite-flush-mu-plugin.php');
  restoreWpConfig();
}

// ─── Plugin-lifecycle mu-plugin (for health-check tests) ────────

export function installPluginLifecycle(): void {
  installMuPluginByName('plugin-lifecycle-mu-plugin.php');
  injectWpConfigLine(E2E_TESTING_LINE);
}

export function uninstallPluginLifecycle(): void {
  uninstallMuPluginByName('plugin-lifecycle-mu-plugin.php');
  restoreWpConfig();
}

// ─── Fixture file cleanup ────────────────────────────────────────

export function cleanupFixtureFiles(): void {
  const fixtures = ['e2e-header-overrides.json', 'e2e-consent-state.json', 'mu-plugins/placements-replay.php', 'mu-plugins/placements-classic.php', 'mu-plugins/e2e-insights-stale-error.php'];
  for (const f of fixtures) {
    const p = path.join(WP_CONTENT, f);
    if (fs.existsSync(p)) fs.unlinkSync(p);
  }
}

// ─── Shared CPT MU-plugin for E2E tests ──────────────────────────

const CPT_MU_PLUGIN_PATH = path.join(MU_PLUGINS, 'e2e-test-product-cpt.php');

export const CPT_MU_PLUGIN_CONTENT = `<?php
/**
 * E2E Test: Register 'product' CPT for testing.
 */
if (!defined('ABSPATH')) exit;
add_action('init', function() {
    register_post_type('product', [
        'public'       => true,
        'label'        => 'Products',
        'has_archive'  => true,
        'rewrite'      => ['slug' => 'product'],
        'supports'     => ['title', 'editor'],
        'show_in_rest' => true,
    ]);
    // Flush rewrite rules once after CPT registration (not on every request)
    if (!get_transient('e2e_product_cpt_flushed')) {
        flush_rewrite_rules();
        set_transient('e2e_product_cpt_flushed', 1, HOUR_IN_SECONDS);
    }
});
`;

export function installCptMuPlugin(): void {
  fs.mkdirSync(MU_PLUGINS, { recursive: true });
  fs.writeFileSync(CPT_MU_PLUGIN_PATH, CPT_MU_PLUGIN_CONTENT, 'utf8');
}

export function uninstallCptMuPlugin(): void {
  if (isGlobalMuPluginsManaged()) return;
  if (fs.existsSync(CPT_MU_PLUGIN_PATH)) fs.unlinkSync(CPT_MU_PLUGIN_PATH);
}

/**
 * Fill a login field and prove it kept the value.
 *
 * The login page enqueues the profile password scripts, and one of them clears
 * `#user_pass` shortly after load: a bare `page.fill()` lands before that clear
 * roughly one run in three on a warm LocalWP, and the form then submits with an
 * empty password. What that looks like downstream is the login page again with
 * no `#login_error` at all — indistinguishable, in the diagnosis JSON, from a
 * cookie or redirect problem, which is how it cost an afternoon. Re-fill instead
 * of raising the timeout: the field is not slow, it is being emptied.
 */
export async function fillAndConfirm(page: import('@playwright/test').Page, selector: string, value: string): Promise<void> {
  for (let attempt = 1; attempt <= 5; attempt++) {
    await page.fill(selector, value);
    await page.waitForTimeout(200);
    if (await page.inputValue(selector) === value) return;
  }
  throw new Error(`${selector} would not hold its value after 5 attempts — something on the login page is clearing it`);
}

/** The r, g, b numbers of a computed CSS colour such as "rgb(214, 54, 56)". */
export const rgb = (c: string) => (c.match(/[\d.]+/g) || []).slice(0, 3).map(Number);
