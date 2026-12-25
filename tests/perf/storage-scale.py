#!/usr/bin/env python3
"""Storage proof: the 6.1.5 tables against the same data after the plugin's real conversion engine.

    python3 tests/perf/storage-scale.py --rows 2000000 --dataset fixture --organic --sustained --out <file.json>

One disposable MySQL server (ssrc-3-scale, label slimstat.rc=3), databases inside it:
  source     6.1.5 schema, bulk loaded           -> base_bulk, then OPTIMIZE -> base_optimized,
             then converted in place by the engine (start, copy, verify, cutover, cleanup) -> converted
  organic    6.1.5 schema, one commit per pageview (insert, its events, dt_out update of an earlier row)
  compact    an empty 6.1.5 database converted by the engine, then grown the same way
  sustained  30 more days of traffic one commit per row into all three, then the plugin's purge
             (365-day retention, archive on); measured again
Every size is allocated bytes of every table file after FLUSH TABLES ... FOR EXPORT. Digests prove
each arm holds the same rows. Results are written after every step.
"""
import argparse
import contextlib
import json
import math
import subprocess
import threading
import time
from pathlib import Path

import scalelib as s

parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
parser.add_argument('--rows', type=int, required=True)
parser.add_argument('--dataset', default='fixture', help="fixture, fixture:<seed> or realistic:<seed>")
parser.add_argument('--image', default='mysql:8.0.46')
parser.add_argument('--organic', action='store_true', help='also grow both layouts one commit per row')
parser.add_argument('--sustained', action='store_true', help='30 days of new traffic + purge (fixture datasets)')
parser.add_argument('--out', required=True)
parser.add_argument('--locks', default=str(s.FREE.parents[0] / 'jaan-to/outputs/dev/production-readiness-20261221/final/locks'))
parser.add_argument('--keep', action='store_true', help='leave the server running')
args = parser.parse_args()
if args.sustained and not args.dataset.startswith('fixture'):
    parser.error('--sustained continues the fixture timeline; use a fixture dataset')

RETENTION = 365 * 86400
out = {'args': vars(args), 'started': time.strftime('%Y-%m-%d %H:%M:%S %Z')}
Path(args.out).parent.mkdir(parents=True, exist_ok=True)


def save():
    Path(args.out).write_text(json.dumps(out, indent=1, default=str) + '\n')


class Turn(s.Heavy):
    """COORD.md section 9: one turn may hold several steps, 45 minutes in all, if the next one still fits."""
    since, fits = 0, False

    def timing(self):
        return (self.locks / 'perf.lock').exists() or (not Turn.fits and super().timing())

    def acquire(self):
        Turn.fits = False
        super().acquire()
        Turn.since = time.time()

    def release(self):
        Turn.since = 0
        super().release()

    def __enter__(self):
        Turn.fits = time.time() - Turn.since + 60 * self.minutes <= 45 * 60
        return super().__enter__()


def heavy(what, minutes):
    return Turn(args.locks, f'storage-scale {what}, {args.rows} rows', minutes)


def timed(key, fn):
    started, before = time.monotonic(), server.counters()
    result = fn()
    after = server.counters()
    out.setdefault('steps', {})[key] = {'seconds': round(time.monotonic() - started, 1), 'counters': {k: after[k] - before[k] for k in after}}
    s.log(step=key, seconds=out['steps'][key]['seconds'])
    save()
    return result


def room(need_bytes):
    """COORD.md section 4: a step that would leave less than 6 GiB free waits for others, up to 2 hours, unlocked."""
    for _ in range(24):
        try:
            return s.guard_disk(server, need_bytes)
        except RuntimeError as short:
            s.log(waiting=str(short))
            outer.release()  # the next step's Heavy takes the lock back
            time.sleep(300)
    return s.guard_disk(server, need_bytes)


def grow(src, dst, lo, hi, last=None):
    """One autocommit statement each, as the tracker: the pageview (dt_out still 0), its events, then
    the dt_out of the pageview three rows back. Ids and values come from src. last: the final id when
    lo..hi is one part of a longer growth; the parts together run the same statements as one call."""
    stats = s.columns(server, dst, 'wp_slim_stats')
    events = ','.join(f'`{c}`' for c in s.columns(server, dst, 'wp_slim_events'))
    names = ','.join(f'`{c}`' for c in stats)
    values = ','.join('0' if c == 'dt_out' else f'`{c}`' for c in stats)
    update = f'UPDATE wp_slim_stats d JOIN `{src}`.wp_slim_stats o ON o.id=d.id SET d.dt_out=o.dt_out WHERE o.dt_out<>0 AND '
    server.sql(f"""DROP PROCEDURE IF EXISTS grow;
DELIMITER //
CREATE PROCEDURE grow(lo INT, hi INT, last INT) BEGIN
 DECLARE i INT DEFAULT lo;
 SET autocommit=1;
 WHILE i<=hi DO
  INSERT INTO wp_slim_stats ({names}) SELECT {values} FROM `{src}`.wp_slim_stats WHERE id=i;
  INSERT INTO wp_slim_events ({events}) SELECT {events} FROM `{src}`.wp_slim_events WHERE id=i ORDER BY event_id;
  {update} d.id=i-3;
  SET i=i+1;
 END WHILE;
 IF hi=last THEN {update} d.id BETWEEN hi-2 AND hi; END IF;
END//
DELIMITER ;
""", dst)
    server.sql(f'CALL grow({lo},{hi},{last or hi})', dst)


def copy_auxiliary(src, dst):
    """Archives, heatmap, commerce and dictionaries: the same rows, in key order, in every organic arm."""
    for table in ('wp_slim_stats_archive', 'wp_slim_events_archive', 'wp_slim_heatmap', 'wp_slim_ecommerce', 'wp_slim_ecommerce_items',
                  'wp_slim_user_agents', 'wp_slim_meta', 'wp_slim_heatmap_elements'):
        cols = ','.join(f'`{c}`' for c in s.columns(server, dst, table))
        server.sql(f'INSERT INTO {table} ({cols}) SELECT {cols} FROM `{src}`.{table}', dst)


def empty_compact():
    """The exact tables the engine builds: an empty 6.1.5 database converted by it."""
    db = s.database()
    s.create(server, db, ddl615)
    out['compact_template'] = s.convert(server, db)
    return db


def same(name, *dbs):
    """All databases hold the same rows (the journal and the engine's own tables aside)."""
    found = [s.digests(server, db) for db in dbs]
    out.setdefault('digests_equal', {})[name] = all(f == found[0] for f in found)
    save()
    assert out['digests_equal'][name], f'{name}: arms hold different rows'


def reduction(before, after):
    return round(100 * (1 - after['total']['allocated'] / before['total']['allocated']), 3)


def summarise():
    arms = out['arms']
    pairs = {'bulk 6.1.5 -> engine': ('base_bulk', 'converted'), 'optimized 6.1.5 -> engine': ('base_optimized', 'converted'),
             'organic 6.1.5 vs organic compact': ('organic_standard', 'organic_compact'),
             'organic 6.1.5 vs engine': ('organic_standard', 'converted'),
             '+30 days: organic 6.1.5 vs organic compact': ('sustained_organic_standard', 'sustained_organic_compact'),
             '+30 days: organic 6.1.5 vs engine': ('sustained_organic_standard', 'sustained_converted')}
    found = {name: reduction(arms[a], arms[b]) for name, (a, b) in pairs.items() if a in arms and b in arms}
    out['reduction_percent'] = found
    out['strictest'] = min(found.items(), key=lambda kv: kv[1]) if found else None
    pageviews = lambda m: m['tables']['wp_slim_stats']['rows'] + m['tables']['wp_slim_stats_archive']['rows']
    out['bytes_per_pageview'] = {k: round(m['total']['allocated'] / pageviews(m), 1) for k, m in arms.items()}
    save()


# One commit per row is slow with a flush per commit; the setting changes durability, not page layout.
server = s.Server('ssrc-3-scale', image=args.image, mysqld=('--innodb-flush-log-at-trx-commit=2',))
s.log(starting=server.name, image=args.image)
server.remove()
run = contextlib.ExitStack()
try:
    # One lock for the whole run; each step below only renames it (scalelib.Heavy nests).
    outer = run.enter_context(heavy('run', 15))
    server.start()
    out['versions'] = {'mysql': server.sql('SELECT VERSION()'), 'php': s.command('php', '-r', 'echo PHP_VERSION;'),
                       'free_head': s.command('git', '-C', str(s.FREE), 'rev-parse', 'HEAD'),
                       'free_dirty': s.command('git', '-C', str(s.FREE), 'status', '--short').splitlines()}
    ddl615 = s.ddl('v6.1.5')
    out['arms'] = arms = {}
    n = args.rows
    source = s.database()
    s.create(server, source, ddl615)
    room(n * 1200)
    with heavy('bulk load', max(5, n // 200000)):
        timed('load', lambda: s.load(server, source, n, args.dataset, progress=max(10000, n // 10 // 10000 * 10000)))
    arms['base_bulk'] = s.measure(server, source)
    save()

    if args.organic:
        compact = empty_compact()
        organic = s.database()
        s.create(server, organic, ddl615)
        room(n * 1600)
        part = 1000000  # one heavy step of at most 45 minutes each; a waiting timing run goes in between
        for lo in range(1, n + 1, part):
            hi = min(n, lo + part - 1)

            def both():
                threads = [threading.Thread(target=grow, args=(source, db, lo, hi, n)) for db in (organic, compact)]
                [t.start() for t in threads]
                [t.join() for t in threads]
                for db in (organic, compact):
                    assert int(server.sql('SELECT COUNT(*) FROM wp_slim_stats', db)) == hi, 'organic growth stopped early'
            with heavy(f'organic growth, two arms, to {hi}', 15):
                timed(f'organic_growth_{hi}', both)
        with heavy('organic arms: archives, heatmap, commerce', 5):
            [copy_auxiliary(source, db) for db in (organic, compact)]
        same('organic', source, organic, compact)
        arms['organic_standard'] = s.measure(server, organic)
        arms['organic_compact'] = s.measure(server, compact)
        save()

    before = s.digests(server, source)
    room(n * 1300)  # the new copy of the pageview table plus the sort files of its indexes
    with heavy('optimize 6.1.5 tables', max(5, n // 300000)):
        timed('optimize', lambda: server.sql('OPTIMIZE TABLE ' + ','.join(s.tables(server, source)), source))
    arms['base_optimized'] = s.measure(server, source)
    save()

    room(n * 600)
    with heavy('engine conversion', max(10, n // 200000)):
        with s.Sampler(server, source) as sampler:
            conversion = timed('conversion', lambda: s.convert(server, source, sampler=sampler))
            conversion['after_cleanup_peak'] = sampler.snapshot()
    out['conversion'] = {k: v for k, v in conversion.items() if k != 'at_active'}
    arms['during_rollback_window'] = conversion['at_active']
    arms['converted'] = s.measure(server, source)
    out.setdefault('digests_equal', {})['conversion'] = s.digests(server, source) == before
    save()
    assert out['digests_equal']['conversion'], 'the engine changed rows'
    summarise()

    if args.sustained:
        m = math.ceil(n * 30 / 365 / 10000) * 10000
        traffic = s.database()
        s.create(server, traffic, ddl615)
        kind, _, seed = args.dataset.partition(':')
        s.load_fixture(server, traffic, m, int(seed or 0), offset=n, end=n)  # the next 30 days of the same site
        out['sustained'] = {'pageviews': m}
        targets = {'sustained_converted': source}
        if args.organic:
            targets.update(sustained_organic_standard=organic, sustained_organic_compact=compact)
        for arm, db in targets.items():
            with heavy(f'30 days of traffic into {arm}', max(5, m // 40000)):
                timed(arm + '_traffic', lambda: grow(traffic, db, n + 1, n + m))
                cutoff = int(server.sql('SELECT MAX(dt) FROM wp_slim_stats', db)) - RETENTION

                def purge():
                    code, lines, err = s.engine(server, db, 'purge', cutoff)
                    assert code == 0, (lines, err)
                    return lines[-1]
                out['sustained'][arm + '_purge'] = timed(arm + '_purge', purge)
            arms[arm] = s.measure(server, db)
            save()
        same('sustained', *targets.values())
        summarise()
    out['finished'] = time.strftime('%Y-%m-%d %H:%M:%S %Z')
    save()
    s.log(done=args.out, reduction=out.get('reduction_percent'), strictest=out.get('strictest'))
finally:
    run.close()
    if not args.keep:
        server.remove()
        subprocess.run(['docker', 'network', 'rm', s.NETWORK], capture_output=True)
