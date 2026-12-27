#!/usr/bin/env python3
"""
Extract an anonymized seed profile from a real wp_slim_stats SQL dump (v5 or v6).

Supports:
  - v6.x 43-column dumps AND legacy v5.x 33-column dumps (auto-detected from
    `CREATE TABLE`, explicit `INSERT INTO table (cols...)`, or tuple arity).
  - Both standard multi-tuple extended `mysqldump` INSERT lines (`VALUES (...),(...);`)
    and one-tuple-per-line dumps.

Usage:
    python3 tests/bench/lib/extract-seed-profile.py <dump.sql> [-o seed-profile.json]

Privacy: the profile is committed to the repo, so it carries NO personal data.
Dropped entirely from sampled values:
    ip, other_ip, username, email, fingerprint, vid_hash, city, location,
    searchterms, notes, utm_* (campaign tags can contain personal identifiers).
Referers are reduced to scheme://host/. Resource query strings are reduced to
parameter names (=x) and numeric path segments to /N.
"""

import argparse
import collections
import json
import pathlib
import re
import sys
from urllib.parse import urlsplit

EXTRACTOR_VERSION = 3

# Legacy v5.5 33-column layout.
COLS_V5 = (
    "id ip other_ip username email country location city referer resource searchterms notes "
    "visit_id server_latency page_performance browser browser_version browser_type platform "
    "language fingerprint user_agent resolution screen_width screen_height content_type "
    "category author content_id outbound_resource tz_offset dt_out dt"
).split()

# Current v6.1.x 43-column layout (from src/Schema/Schema.php).
COLS_V6 = (
    "id ip other_ip username email country location city referer "
    "traffic_channel traffic_source utm_source utm_medium utm_campaign utm_content utm_term utm_id "
    "resource searchterms notes visit_id server_latency page_performance browser browser_version "
    "browser_type platform language fingerprint user_agent resolution screen_width screen_height "
    "content_type category author content_id outbound_resource ua_id vid_hash tz_offset dt_out dt"
).split()

# Columns whose values may NEVER be emitted into `weighted`.
PII_COLS = {
    "ip", "other_ip", "username", "email", "fingerprint", "vid_hash",
    "city", "location", "searchterms", "notes",
    "utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "utm_id",
}

# Columns whose NULL rates (ratios only, zero values) are useful to keep even if in PII_COLS.
NULL_RATE_ALLOW = {"fingerprint", "city", "location", "vid_hash", "utm_campaign"}

TOP_N = {
    "resource": 300,
    "user_agent": 150,
    "referer": 100,
    "resolution": 50,
    "country": 120,
    "browser": 60,
    "browser_version": 60,
    "platform": 25,
    "language": 40,
    "content_type": 30,
    "traffic_channel": 30,
}


def iter_tuples(sql_values_text: str):
    """
    Yield each VALUES tuple (as a list of raw SQL token strings) from either
    a single-tuple line or an extended multi-tuple `VALUES (...),(...),...;` line.
    Respects single-quoted strings and backslash escapes.
    """
    in_tuple = False
    quoted = False
    esc = False
    cur_tuple = []
    cur_field = []

    for ch in sql_values_text:
        if not in_tuple:
            if ch == "(":
                in_tuple = True
                cur_tuple = []
                cur_field = []
            continue

        if esc:
            cur_field.append(ch)
            esc = False
            continue
        if ch == "\\" and quoted:
            cur_field.append(ch)
            esc = True
            continue
        if ch == "'":
            quoted = not quoted
            cur_field.append(ch)
            continue
        if not quoted:
            if ch == ",":
                cur_tuple.append("".join(cur_field))
                cur_field = []
                continue
            if ch == ")":
                cur_tuple.append("".join(cur_field))
                yield cur_tuple
                in_tuple = False
                cur_tuple = []
                cur_field = []
                continue
        cur_field.append(ch)


def cell(raw: str):
    raw = raw.strip()
    if raw.upper() == "NULL":
        return None
    if len(raw) >= 2 and raw[0] == "'" and raw[-1] == "'":
        return raw[1:-1]
    return raw


def scrub_resource(value: str) -> str:
    """Keep path shape; replace numeric path IDs with /N and query values with =x."""
    path, sep, query = value.partition("?")
    path = re.sub(r"/\d{2,}(?=/|$)", "/N", path)
    if not sep:
        return path[:255]
    names = sorted({p.partition("=")[0] for p in query.split("&") if p})
    return (path + ("?" + "&".join(f"{n}=x" for n in names if n) if names else ""))[:255]


def scrub_referer(value: str) -> str:
    """Reduce to scheme://host/ — query strings/paths can carry search terms or tokens."""
    try:
        parts = urlsplit(value)
        if parts.scheme and parts.netloc:
            return f"{parts.scheme}://{parts.netloc}/"
    except ValueError:
        pass
    return re.sub(r"[?#].*$", "", value)[:120]


def detect_create_columns(dump_path: pathlib.Path, table: str):
    """Parse column names in order from `CREATE TABLE `table` (...)` if present."""
    create_re = re.compile(rf"^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?{re.escape(table)}`?\s*\(", re.IGNORECASE)
    col_re = re.compile(r"^\s*`([^`]+)`\s+")
    in_create = False
    cols = []
    with dump_path.open(encoding="utf-8", errors="replace") as fh:
        for line in fh:
            if not in_create:
                if create_re.match(line):
                    in_create = True
                continue
            if line.lstrip().startswith(")"):
                break
            m = col_re.match(line)
            if m:
                cols.append(m.group(1))
    return cols if cols else None


def resolve_columns(values_len: int, insert_cols, create_cols):
    if insert_cols and len(insert_cols) == values_len:
        return insert_cols
    if create_cols and len(create_cols) == values_len:
        return create_cols
    if values_len == len(COLS_V6):
        return COLS_V6
    if values_len == len(COLS_V5):
        return COLS_V5
    return None


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("dump")
    ap.add_argument("-o", "--out", default=None)
    ap.add_argument("--table", default="wp_slim_stats")
    ap.add_argument("--source-label", default="maintainers' own site (permission on file)",
                    help="who the dump came from — recorded for provenance, never PII")
    ap.add_argument("--extracted-at", default="unknown",
                    help="ISO date of extraction; pass $(date -u +%%Y-%%m-%%d)")
    args = ap.parse_args()

    dump = pathlib.Path(args.dump)
    if not dump.exists():
        print(f"dump not found: {dump}", file=sys.stderr)
        return 2

    create_cols = detect_create_columns(dump, args.table)
    insert_re = re.compile(
        rf"^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?{re.escape(args.table)}`?\s*(?:\(([^)]+)\)\s*)?VALUES\s*(.*)$",
        re.IGNORECASE,
    )
    any_insert_re = re.compile(r"^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+", re.IGNORECASE)

    counters = collections.defaultdict(collections.Counter)
    distinct_raw = collections.defaultdict(set)
    nulls = collections.Counter()
    visit_pv = collections.Counter()
    rows = 0
    dt_min = None
    dt_max = None
    in_block = False
    insert_cols = None

    with dump.open(encoding="utf-8", errors="replace") as fh:
        for line in fh:
            m = insert_re.match(line)
            if m:
                in_block = True
                col_list = m.group(1)
                insert_cols = [c.strip().strip("`") for c in col_list.split(",")] if col_list else None
                payload = m.group(2)
            elif any_insert_re.match(line):
                in_block = False
                insert_cols = None
                continue
            elif in_block:
                payload = line
            else:
                continue

            if not payload or "(" not in payload:
                continue

            for values in iter_tuples(payload):
                cols = resolve_columns(len(values), insert_cols, create_cols)
                if not cols:
                    continue

                rows += 1
                row = {k: cell(v) for k, v in zip(cols, values)}

                dt_raw = row.get("dt")
                if dt_raw and dt_raw.isdigit():
                    dt_val = int(dt_raw)
                    if dt_val > 0:
                        dt_min = dt_val if dt_min is None else min(dt_min, dt_val)
                        dt_max = dt_val if dt_max is None else max(dt_max, dt_val)

                for col, value in row.items():
                    if value is None:
                        nulls[col] += 1
                        continue
                    if col in PII_COLS or col not in TOP_N:
                        continue
                    distinct_raw[col].add(value)
                    if col == "resource":
                        value = scrub_resource(value)
                    elif col == "referer":
                        value = scrub_referer(value)
                    counters[col][value] += 1

                counters["browser_type"][row.get("browser_type") or "0"] += 1
                vid = row.get("visit_id")
                if vid and vid != "0":
                    visit_pv[vid] += 1

            if line.rstrip().endswith(";"):
                in_block = False
                insert_cols = None

    if rows == 0:
        print(f"no rows parsed for {args.table} — wrong table name or unsupported dump format?", file=sys.stderr)
        return 2

    pv_hist = collections.Counter(visit_pv.values())
    visits = sum(pv_hist.values())

    profile = {
        "_comment": "Generated by tests/bench/lib/extract-seed-profile.py. No personal data: "
                    "ip/username/email/fingerprint/vid_hash/city/searchterms/notes/utm_* are never emitted, "
                    "referers are reduced to host, resource query values to parameter names.",
        "extractor_version": EXTRACTOR_VERSION,
        "extracted_at": args.extracted_at,
        "source_label": args.source_label,
        "source_rows": rows,
        "source_visits": visits,
        "source_window": {
            "span_days": round((dt_max - dt_min) / 86400, 1) if (dt_min and dt_max and dt_max >= dt_min) else None,
            "note": "dt span in days of the source dump; exact timestamps omitted",
        },
        "null_rates": {
            c: round(nulls[c] / rows, 4)
            for c in sorted(nulls)
            if c not in (PII_COLS - NULL_RATE_ALLOW)
        },
        "browser_type_mix": {
            k: round(v / rows, 4) for k, v in sorted(counters["browser_type"].items())
        },
        "weighted": {
            col: [[v, n] for v, n in counters[col].most_common(TOP_N[col])]
            for col in TOP_N
            if counters[col]
        },
        "distinct": {col: len(distinct_raw[col]) for col in TOP_N if counters[col]},
        "pageviews_per_visit": [
            [pv, round(n / visits, 7)] for pv, n in sorted(pv_hist.items())
        ],
        "mean_pageviews_per_visit": round(sum(visit_pv.values()) / visits, 3) if visits else 0,
    }

    leaked = PII_COLS & set(profile["weighted"])
    if leaked:
        print(f"refusing to write: PII columns present {leaked}", file=sys.stderr)
        return 2

    out = args.out or str(pathlib.Path(__file__).resolve().parent.parent / "seed-profile.json")
    pathlib.Path(out).write_text(json.dumps(profile, indent=2, ensure_ascii=False) + "\n")
    print(f"wrote {out}")
    print(f"  rows={rows} visits={visits} mean_pv/visit={profile['mean_pageviews_per_visit']}")
    for col in sorted(profile["distinct"]):
        print(f"  {col:16s} distinct={profile['distinct'][col]:5d} "
              f"kept={len(profile['weighted'].get(col, []))}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
