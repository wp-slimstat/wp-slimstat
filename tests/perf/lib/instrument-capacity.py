#!/usr/bin/env python3
"""Instrument only a disposable exported candidate, never the release checkout."""
from pathlib import Path
import sys
root = Path(sys.argv[1])
assert str(root) == '/tmp/slimstat-dec2-capacity-current'
file = root / 'src/Tracker/Processor.php'
text = file.read_text()
statements = {
    'geo': ('$geolocation_data = $geoService->locate($originalIpForGeo);', 1),
    'geo_upgrade': ('$geolocation_data = $geoService->locate($geoIp);', 1),
    'browser': ('$browser = Browscap::get_browser();', 1),
    'session': ('$cookie_has_been_set = Session::ensureVisitId($forceVisitIdAssign);', 1),
    'insert': ("$write = Storage::insertRow($stat, $GLOBALS['wpdb']->prefix . 'slim_stats');", 2),
}
for label, (statement, count) in statements.items():
    assert text.count(statement) == count, (label, text.count(statement))
    start = "$slimstat_profile_" + label
    before = "if (isset($GLOBALS['slimstat_perf_phases'])) { " + start + " = microtime(true); }"
    after = "if (isset($GLOBALS['slimstat_perf_phases'])) { $GLOBALS['slimstat_perf_spans']['" + label + "'] = ($GLOBALS['slimstat_perf_spans']['" + label + "'] ?? 0) + microtime(true) - " + start + "; }"
    text = text.replace(statement, before + "\n        " + statement + "\n        " + after)
file.write_text(text)
print('Instrumented geo, browser, session and insert spans in disposable export.')
