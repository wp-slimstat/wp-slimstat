#!/usr/bin/env bash
# Optional full report context: pinned Woo package, native fixture entitlement and orders.
report_fixture_wpc() {
  dc exec -T -u www-data "${CLOCK_ENV[@]}" -e SLIMSTAT_REPORT_FIXTURE=1 wp wp --path=/var/www/html "$@"
}
report_context_install() {
  [ -n "${SLIMSTAT_REPORT_WOO_ZIP:-}" ] || return 0
  [ -n "${SLIMSTAT_REPORT_WOO_SHA256:-}" ] && [ "$(digest "$SLIMSTAT_REPORT_WOO_ZIP")" = "$SLIMSTAT_REPORT_WOO_SHA256" ] \
    || { err 'Pinned Woo package is missing or changed'; return 1; }
  clock_wpc config set SLIMSTAT_E2E_TESTING true --raw >>"$ART/install.log" 2>&1 || return 1
  clock_wpc config set WP_HTTP_BLOCK_EXTERNAL true --raw >>"$ART/install.log" 2>&1 || return 1
  mkdir -p "$WP_DIR/wp-content/mu-plugins" || return 1
  cp "$PLUGIN_SRC/tests/e2e/helpers/license-fixture-mu-plugin.php" "$WP_DIR/wp-content/mu-plugins/benchmark-license.php" || return 1
  cp "$PLUGIN_SRC/tests/bench/lib/context-mu.php" "$WP_DIR/wp-content/mu-plugins/benchmark-context.php" || return 1
  cp "$PLUGIN_SRC/tests/bench/lib/capture-mu.php" "$WP_DIR/wp-content/mu-plugins/benchmark-capture.php" || return 1
  chmod -R a+rX "$WP_DIR/wp-content/mu-plugins" || return 1
  dc cp "$SLIMSTAT_REPORT_WOO_ZIP" wp:/tmp/benchmark-woocommerce.zip >/dev/null || return 1
  clock_wpc plugin install /tmp/benchmark-woocommerce.zip --activate >>"$ART/install.log" 2>&1 || return 1
  clock_wpc plugin get woocommerce --field=version >"$ART/woocommerce-version.txt" || return 1
  printf '%s\n' "$SLIMSTAT_REPORT_WOO_SHA256" >"$ART/woocommerce-zip.sha256"
  if [ -n "${SLIMSTAT_REPORT_FORMS_ZIP:-}" ]; then
    [ "$(digest "$SLIMSTAT_REPORT_FORMS_ZIP")" = "$SLIMSTAT_REPORT_FORMS_SHA256" ] || return 1
    dc cp "$SLIMSTAT_REPORT_FORMS_ZIP" wp:/tmp/benchmark-forms.zip >/dev/null || return 1
    clock_wpc plugin install /tmp/benchmark-forms.zip --activate >>"$ART/install.log" 2>&1 || return 1
  fi
}
report_context_license() {
  [ -n "${SLIMSTAT_REPORT_WOO_ZIP:-}" ] || return 0
  clock_wpc eval 'wp_set_current_user(get_user_by("login", "admin")->ID); $_POST["state"]="valid"; do_action("wp_ajax_e2e_license");' >"$ART/report-license.json" 2>"$ART/report-license.log" || return 1
  python3 - "$ART/report-license.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]));assert d.get('success') is True and d.get('data',{}).get('state')=='valid'
PY
}
report_context_seed() {
  [ -n "${SLIMSTAT_REPORT_WOO_ZIP:-}" ] || return 0
  report_fixture_wpc eval-file wp-content/plugins/wp-slimstat/tests/bench/lib/commerce-fixture.php seed >"$ART/canonical-commerce.json" 2>"$ART/canonical-commerce.log"
}
report_context_project() {
  [ -n "${SLIMSTAT_REPORT_WOO_ZIP:-}" ] || return 0
  # Only an explicitly marked disposable fixture may reset its rebuildable projections.
  report_fixture_wpc eval 'if (DB_NAME !== "wordpress" || !defined("SLIMSTAT_E2E_TESTING") || !SLIMSTAT_E2E_TESTING || get_option("slimstat_benchmark_orders")["format"] !== "slimstat-canonical-commerce-v1") { throw new RuntimeException("Not a canonical disposable fixture"); }' \
    >"$ART/commerce-guard.log" 2>&1 || return 1
  mysql_q 'DROP TABLE IF EXISTS wordpress.wp_slim_ecommerce_items, wordpress.wp_slim_ecommerce;' || return 1
  report_fixture_wpc eval-file wp-content/plugins/wp-slimstat/tests/bench/lib/commerce-fixture.php project >"$1" 2>"$1.log"
}
