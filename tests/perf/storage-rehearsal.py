#!/usr/bin/env python3
"""Rehearsal of the storage conversion at scale: live traffic, injected failures, rollback, the way back.

  python3 tests/perf/storage-rehearsal.py --rows 5000000 --dataset fixture:7 --image mysql:8.0.46 \
      --loopfs 9 --leave 16 --baseline <6.1.5>/src/Schema/Schema.php --mirror lean \
      --out <dir>/rehearsal-5m.json [--locks <C>/locks] [--keep] [--resume]

Starts its own server (ssrc-7-rehearsal) whose data directory is a real ext4 file system of --loopfs
GiB, loads the dataset into the site database and copies it into a mirror database. --baseline makes
the site a 6.1.5 site updated to this build: 6.1.5's definitions for its own tables, this build's for
the heatmap and commerce tables the update and Pro create. --mirror lean leaves the mirror without
secondary keys (it is only read in full and written by primary key), which saves the disk of a second
set of indexes. Tracking writers then write each pageview, event, heatmap point, order, update and privacy erasure to the site and to
the mirror in one transaction, so in any consistent snapshot site == mirror row for row, and the mirror
is the pre-run copy plus exactly the committed traffic. A report reader runs beside them. The plugin's
real engine runs as the database user 'slimstat', like a site, through storage-scale.php:

  1 low space   the disk fills during the copy: the run cancels itself, preflight refuses, nothing is left
  2 failures    DB killed mid-copy, PHP killed mid-copy, DB killed mid-verify, rights lost before the
                cutover (then TRIGGER too, which stops tracking)
    cutover     DB killed and PHP killed while the cutover waits, DB killed after the switch before the
                journal records it; each resumes; every row compared under traffic
  3 rollback    back to the original tables, compared, cleaned up
  4 again       converted again, cleaned up after the rollback window, compared and measured
  5 standard    back to the standard layout, cleaned up, traffic stopped
    final       digests and CHECKSUM TABLE site == mirror, SHOW CREATE == the pre-run copy (apart from
                what a conversion changes by design: the run marker comment, foreign key names, key order,
                a column character set printed beside the collation that names it, and the keys of
                stats, archive and events, which the way back sets to a new installation's; the raw
                difference is logged), live visits all present, nothing left behind

Every check lands in the JSON (verdict PASS only if all pass); worker and engine logs sit beside it.
Each stage (setup first) is one step under heavy-7.lock: between stages the run hands the machine to a
timing run that asked for it. The JSON keeps what a later stage needs, and an aborted run keeps its
server, so --resume (same --out) continues at the next stage boundary. Per stage: minutes, the largest
data directory and site database seen (every 2 s), tracking errors and latency; rollback and each
conversion are timed on their own.
"""
import argparse
import contextlib
import difflib
import json
import re
import subprocess
import time
from pathlib import Path

from scalelib import (GROUP, UNCOMPARED, Heavy, Sampler, Server, columns, command, create, database, ddl, digest, engine, load, log, measure,
                      row_md5, tables, updated_ddl)

LIVE = "resource LIKE '/live/%'"
MIB = 1024 ** 2
# The tables whose keys Schema::standardTableSql() sets: "with the keys a new installation gets".
KEYED = ('wp_slim_stats', 'wp_slim_stats_archive', 'wp_slim_events')
# Expected minutes per million rows of each stage, for the lock file (measured at 100k and 5M).
MINUTES = {'setup': 6, 'low_space': 3, 'failures': 6, 'cutover': 5, 'rollback': 4, 'again': 8, 'standard': 7, 'final': 3}


def lean(statement):
    """The mirror's statement without secondary keys: it is read in full and written by primary key.
    MySQL adds the key a foreign key needs by itself."""
    head, sep, rest = statement.partition('(\n')
    if not sep:
        return statement  # CREATE TABLE ... LIKE
    body, _, tail = rest.rpartition('\n)')
    keep = [line.rstrip(',') for line in body.split('\n') if not re.match(r'\s*(?:INDEX|KEY)\s', line)]
    return head + sep + ',\n'.join(keep) + '\n)' + tail


def normalised(create_sql):
    """SHOW CREATE without what a conversion changes by design: the run's owner comment, the foreign key
    names (unique per run, never read by name) and the order of the keys. Columns keep their order.
    A column rebuilt from SHOW CREATE also prints its character set, which its collation already names:
    MySQL marks the collation explicit, as a mysqldump restore does. The collation itself is compared."""
    text = re.sub(r"CONSTRAINT `[^`]+`", 'CONSTRAINT `?`', re.sub(r" COMMENT='slimcompact:[0-9a-f]+'", '', create_sql))
    text = re.sub(r" CHARACTER SET (\w+) COLLATE (\1_\w+)", r" COLLATE \2", text)
    lines = [line.rstrip(',') for line in text.split('\n')]
    body = lines[1:-1]
    return lines[:1] + [c for c in body if c.startswith('  `')] + sorted(k for k in body if not k.startswith('  `')) + lines[-1:]


class Rehearsal:
    def __init__(self, a):
        self.a = a
        self.path = Path(a.out)
        self.logs = self.path.parent / (self.path.stem + '-logs')
        self.logs.mkdir(parents=True, exist_ok=True)
        self.server = Server('ssrc-7-rehearsal', a.image, a.memory, [f'--innodb-buffer-pool-size={a.pool * MIB}'], a.loopfs, agent=7)
        self.user = {'SLIMSTAT_SCALE_USER': 'slimstat'}
        self.session = self.runs = 0
        self.done, self.old_max, self.before, self.fresh = [], None, None, None
        self.traffic = self.runner = None
        self.holders = []
        if a.resume:  # The kept server, databases and evidence of an aborted run; on from its next stage.
            self.result = json.loads(self.path.read_text())
            state = self.result['state']
            self.site, self.mirror = self.result['site'], self.result['mirror']
            self.session, self.runs, self.old_max, self.done = state['session'], state['runs'], state['old_max'], state['done']
            self.before, self.fresh = self.result.get('before_create'), self.result.get('fresh_create')
            for e in self.result['events']:
                if e['event'] == 'aborted':
                    e['event'] = 'aborted_then_resumed'
            self.result.pop('verdict', None)
            self.result.setdefault('resumed', []).append({'args': vars(a), 'uptime': command('uptime'), 'after': list(self.done)})
            return
        self.site = database()
        self.mirror = 'mirror_' + self.site[-12:]
        self.result = {'args': vars(a), 'site': self.site, 'mirror': self.mirror, 'uptime_start': command('uptime'),
                       'events': [], 'checks': [], 'traffic': [], 'sizes': {}}

    # ---- bookkeeping -------------------------------------------------------------------------------
    def save(self):
        self.result['state'] = {'session': self.session, 'runs': self.runs, 'old_max': self.old_max, 'done': self.done}
        self.path.write_text(json.dumps(self.result, indent=1, default=str))

    def event(self, name, **row):
        row = {'at': time.strftime('%H:%M:%S'), 'epoch': round(time.time(), 1), 'event': name, **row}
        self.result['events'].append(row)
        log(**row)
        self.save()

    def check(self, name, ok, **detail):
        self.result['checks'].append({'check': name, 'ok': bool(ok), **detail})
        log(check=name, ok=bool(ok), **detail)
        self.save()
        return ok

    def heavy(self, what, minutes):
        if self.a.rows > 500000 and self.a.locks:
            return Heavy(self.a.locks, what, minutes, agent=7)
        return contextlib.nullcontext()

    # ---- the database ------------------------------------------------------------------------------
    def sql(self, statement, db=None, timeout=None):
        return self.server.sql(statement, db or self.site, timeout)

    def php(self, *args, offset=0, env=None):
        code, lines, err = engine(self.server, self.site, *args, offset=offset, timeout=self.a.timeout, env={**self.user, **(env or {})})
        return code, lines, err[-2000:]

    def journal(self):
        with contextlib.suppress(subprocess.CalledProcessError):
            s = json.loads(self.sql('SELECT state FROM wp_slim_storage_journal WHERE id=1') or '{}')
            cp = s.get('checkpoint', {})
            return {**{k: s.get(k) for k in ('phase', 'intent', 'attempts', 'last_error', 'cancelled_for')},
                    **{k: cp.get(k) for k in ('completed_rows', 'verified_rows', 'total_rows')}}
        return {'phase': None, 'unreadable': True}

    def owners(self):
        rows = self.sql(f"SELECT TABLE_NAME,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA='{self.site}' "
                        "AND (LEFT(TABLE_NAME,8)='wp_slim_' OR LEFT(TABLE_NAME,4)='scm_') ORDER BY TABLE_NAME")
        return {name: comment for name, _, comment in (line.partition('\t') for line in rows.splitlines())}

    def leftovers(self):
        return int(self.sql(f"SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{self.site}' "
                            "AND (LEFT(TABLE_NAME,4)='scm_' OR LEFT(TABLE_NAME,12)='slimcompact_'))"
                            f"+(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{self.site}')"))

    def creates(self, db):
        out = {}
        for t in tables(self.server, db):
            if t.startswith('wp_slim_') and t not in UNCOMPARED:
                out[t] = re.sub(r' AUTO_INCREMENT=\d+', '', self.server.sql(f'SHOW CREATE TABLE `{t}`', db).split('\t', 1)[1])
                out[t] = re.sub(r'\n  `agent_id`[^\n]*', '', out[t])  # Stays, empty, after a way back: keyed() proves it.
        return out

    def names(self):
        return [t for t in tables(self.server, self.mirror) if t.startswith('wp_slim_') and t not in UNCOMPARED]

    def keyed(self):
        """Pageviews whose browser text is in the other table."""
        return sum(int(self.sql(f'SELECT COUNT(agent_id) FROM `{t}`')) for t in ('wp_slim_stats', 'wp_slim_stats_archive')
                   if 'agent_id' in columns(self.server, self.site, t))

    def running(self):
        return command('docker', 'inspect', '-f', '{{.State.Running}}', self.server.name) == 'true'

    def kill_db(self, where, then_start=True):
        command('docker', 'kill', '-s', 'KILL', self.server.name)
        self.event('db_killed', where=where)
        if then_start:
            time.sleep(self.a.down)
            self.start_db()

    def start_db(self):
        started = time.time()
        command('docker', 'start', self.server.name)
        self.server.wait(1800)
        self.event('db_started', recovery_seconds=round(time.time() - started, 1))

    def grant(self):
        self.server.sql(f"GRANT ALL ON `{self.site}`.* TO 'slimstat'@'%'; GRANT ALL ON `{self.mirror}`.* TO 'slimstat'@'%'")

    def revoke(self, rights):
        self.server.sql(f"REVOKE {rights} ON `{self.site}`.* FROM 'slimstat'@'%'")
        self.event('rights_revoked', rights=rights)

    # ---- engine processes --------------------------------------------------------------------------
    def start_runner(self, phases='active', env=None):
        """The scheduled task: advance until one of the phases (storage-scale.php run)."""
        self.runs += 1
        self.runner = engine(self.server, self.site, 'run', phases, 86400, popen=self.logs / f'runner-{self.runs}.log', env={**self.user, **(env or {})})
        self.runner.log = self.logs / f'runner-{self.runs}.log'

    def wait_runner(self, timeout=None):
        end = time.time() + (timeout or self.a.timeout)
        while self.runner.poll() is None and time.time() < end:
            if not self.running():  # The server died: the runner would retry for ever.
                break
            time.sleep(1)
        code = self.runner.poll()
        if code is None:
            self.runner.kill()
            self.runner.wait()
            code = 'stopped by the rehearsal'
        lines = [json.loads(line) for line in self.runner.log.read_text().splitlines() if line.startswith('{')]
        return code, [line for line in lines if 'phase' in line or 'stopped' in line or 'error' in line][-12:]

    def kill_runner(self, where):
        self.runner.kill()
        self.runner.wait()
        self.event('php_killed', where=where, journal=self.journal() if self.running() else 'server down')

    def watch(self, phase, fraction, intent='', attempts=0):
        """Block until the journal shows the point; False when the run went past it or the runner ended."""
        log_file = self.logs / f'watch-{len(self.result["events"])}.log'
        proc = engine(self.server, self.site, 'watch', phase, fraction, intent, attempts, popen=log_file)
        self.holders.append(proc)  # Stopped with the run if it is interrupted while waiting.
        end = time.time() + self.a.timeout
        while proc.poll() is None and self.runner.poll() is None and time.time() < end:
            time.sleep(.02)
        if proc.poll() is None:
            proc.kill()
            proc.wait()
        lines = [json.loads(line) for line in log_file.read_text().splitlines() if line.startswith('{')]
        if proc.returncode != 0:
            self.check(f'injection point reached: {phase} {fraction} {intent} {attempts}', False, exit=proc.returncode,
                       runner_exit=self.runner.poll(), lines=lines, journal=self.journal())
            return False
        self.event('reached', phase=phase, fraction=fraction, intent=intent, attempts=attempts, seen=lines[-1])
        return True

    def hold(self, what):
        """storage-scale.php hold: a report keeping the table (mdl) or a request keeping the journal row."""
        log_file = self.logs / f'hold-{what}-{len(self.result["events"])}.log'
        proc = engine(self.server, self.site, 'hold', what, popen=log_file, stdin=subprocess.PIPE)
        self.holders.append(proc)
        for _ in range(500):
            if '"held"' in log_file.read_text():
                return proc
            if proc.poll() is not None:
                break
            time.sleep(0.01)
        raise RuntimeError('hold did not start: ' + log_file.read_text())

    @staticmethod
    def release(proc):
        with contextlib.suppress(Exception):
            proc.stdin.write('\n')
            proc.stdin.close()
        with contextlib.suppress(subprocess.TimeoutExpired):
            proc.wait(timeout=10)
        if proc.poll() is None:
            proc.kill()
            proc.wait()

    # ---- traffic -----------------------------------------------------------------------------------
    def traffic_start(self, stage):
        self.session += 1
        assert self.session <= 12, 'visit ids of the live traffic must stay inside INT UNSIGNED'
        top = int(self.sql('SELECT MAX(dt) FROM wp_slim_stats'))
        stop = self.logs / f'stop-{self.session}'
        env = {**self.user, 'SLIMSTAT_SCALE_STOP': str(stop)}
        procs = {}
        for w in range(1, self.a.writers + 1):
            seed = 10 * self.session + w
            procs[f'write-{seed}'] = engine(self.server, self.site, 'write', self.a.rate, 86400, self.mirror, top + 1, self.old_max, seed,
                                            popen=self.logs / f'write-{seed}.log', env=env)
        if self.a.reads:
            procs[f'read-{self.session}'] = engine(self.server, self.site, 'read', self.a.reads, 86400, top - self.a.window * 86400, top + 30 * 86400,
                                                   popen=self.logs / f'read-{self.session}.log', env=env)
        self.traffic = {'stage': stage, 'stop': stop, 'procs': procs, 'started': time.time()}
        self.event('traffic_started', stage=stage, session=self.session, first_dt=top + 1)

    def traffic_stop(self):
        t, self.traffic = self.traffic, None
        t['stop'].touch()
        workers = {}
        for name, proc in t['procs'].items():
            try:
                proc.wait(timeout=180)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait()
            lines = [json.loads(line) for line in (self.logs / f'{name}.log').read_text().splitlines() if line.startswith('{')]
            workers[name] = next((line['summary'] for line in reversed(lines) if 'summary' in line), {'exit': proc.returncode, 'summary': None})
        row = {'stage': t['stage'], 'session': self.session, 'seconds': round(time.time() - t['started']), 'workers': workers}
        self.result['traffic'].append(row)
        self.event('traffic_stopped', stage=t['stage'], workers=workers)
        return row

    # ---- comparisons -------------------------------------------------------------------------------
    def compare(self, label, quiet=False):
        """Every row of every table, site against mirror, in one consistent snapshot (traffic may run)."""
        names, parts, cols = self.names(), [], {}
        for db in (self.site, self.mirror):
            for t in names:
                cols[db, t], row = row_md5(self.server, db, t)
                parts.append(f"SELECT '{db}','{t}',COUNT(*),IFNULL(BIT_XOR(CAST(CONV(LEFT(h,16),16,10) AS UNSIGNED)),0),"
                             f"IFNULL(SUM(CAST(CONV(RIGHT(h,15),16,10) AS UNSIGNED)),0) FROM (SELECT {row} h FROM `{db}`.`{t}`) d")
        started = time.time()
        out = self.server.sql('START TRANSACTION WITH CONSISTENT SNAPSHOT;' + ';'.join(parts) + ';COMMIT;', timeout=self.a.timeout)
        got = {}
        for line in out.splitlines():
            db, t, *values = line.split('\t')
            got.setdefault(t, {})[db] = values
        differs = {t: got[t] for t in names if got[t][self.site] != got[t][self.mirror] or cols[self.site, t] != cols[self.mirror, t]}
        if differs and not self.traffic:  # Without traffic a chunked digest can say where.
            for t in differs:
                a, b = digest(self.server, self.site, t, 100000), digest(self.server, self.mirror, t, 100000)
                differs[t] = {'snapshot': differs[t], 'chunks': sorted(k for k in set(a) | set(b) if a.get(k) != b.get(k))[:10]}
        return self.check(f'{label}: site == mirror, every row of {len(names)} tables in one snapshot', not differs,
                          rows={t: int(got[t][self.mirror][0]) for t in names} if not quiet else sum(int(got[t][self.mirror][0]) for t in names),
                          differs=differs, seconds=round(time.time() - started), traffic=bool(self.traffic))

    def checksums(self):
        names, out = self.names(), {}
        for t in names:  # The last look at the rows: without the column keyed() found empty, both sides have the same ones.
            if 'agent_id' in columns(self.server, self.site, t):
                self.sql(f'ALTER TABLE `{t}` DROP COLUMN agent_id')
        for db in (self.site, self.mirror):
            for line in self.server.sql('CHECKSUM TABLE ' + ','.join(f'`{db}`.`{t}`' for t in names) + ' EXTENDED', timeout=self.a.timeout).splitlines():
                full, value = line.split('\t')
                out.setdefault(full.split('.', 1)[1], {})[db] = value
        return self.check('CHECKSUM TABLE EXTENDED site == mirror', all(v[self.site] == v[self.mirror] for v in out.values()), checksums=out)

    def live_counts(self, label):
        """Every committed tracking write is there, once; in-doubt commits (server killed) may or may not be."""
        writers = [w for t in self.result['traffic'] for name, w in t['workers'].items() if name.startswith('write')]
        committed, in_doubt = sum((w or {}).get('pageviews', 0) for w in writers), sum((w or {}).get('in_doubt', 0) for w in writers)
        site = [int(v) for v in self.sql(f'SELECT COUNT(*),COUNT(DISTINCT fingerprint) FROM wp_slim_stats WHERE {LIVE}').split('\t')]
        mirror = int(self.sql(f'SELECT COUNT(*) FROM wp_slim_stats WHERE {LIVE}', self.mirror))
        return self.check(f'{label}: live visits all present, none twice', committed <= site[0] <= committed + in_doubt and site[0] == mirror == site[1],
                          committed=committed, in_doubt=in_doubt, site=site[0], mirror=mirror, distinct=site[1])

    def measure(self, label):
        self.result['sizes'][label] = m = measure(self.server, self.site)
        self.event('measured', label=label, allocated=m['total']['allocated'], artifacts=m['artifacts'])

    # ---- stages ------------------------------------------------------------------------------------
    def stage(self, name):
        """One step: minutes, and the largest data directory and site database seen while it ran."""
        if name != 'setup' and not self.running():
            self.start_db()
        started = time.time()
        with Sampler(self.server, self.site) as sampler:
            getattr(self, 'stage_' + name)()
        self.done.append(name)
        self.event('stage_done', stage=name, minutes=round((time.time() - started) / 60, 1), disk=sampler.snapshot())

    def statements(self):
        """CREATE statements of the site before the run: this build's, or --baseline's own tables."""
        return updated_ddl(schema=self.a.baseline) if self.a.baseline else ddl()

    def stage_setup(self):
        a, s = self.a, self.server
        s.start()
        self.event('server', version=s.sql('SELECT VERSION()'), image=a.image, loopfs_gib=a.loopfs, datadir_free=s.free())
        statements = self.statements()
        create(s, self.site, statements)
        create(s, self.mirror, [lean(q) for q in statements] if a.mirror == 'lean' else statements)
        if a.mirror == 'lean':
            s.sql('ALTER TABLE wp_slim_stats DROP INDEX idx_ecommerce_visit', self.mirror)
        fresh = 'fresh_' + self.site[-12:]  # A new installation of this build: the keys the way back gives.
        create(s, fresh, ddl())
        self.fresh = self.result['fresh_create'] = self.creates(fresh)
        s.sql(f'DROP DATABASE `{fresh}`')
        started = time.time()
        load(s, self.site, a.rows, a.dataset, progress=500000)
        self.event('loaded', rows=a.rows, dataset=a.dataset, seconds=round(time.time() - started))
        for t in tables(s, self.site):
            key = {'wp_slim_stats': 'id', 'wp_slim_stats_archive': 'id', 'wp_slim_events': 'event_id', 'wp_slim_events_archive': 'event_id'}.get(t)
            top = int(self.sql(f'SELECT IFNULL(MAX({key}),0) FROM `{t}`')) if key else 0
            for lo in range(0, top + 1, 250000) if key else [None]:
                where = f' WHERE {key} BETWEEN {lo} AND {lo + 249999}' if key else ''
                s.sql(f'SET SESSION foreign_key_checks=0;INSERT INTO `{self.mirror}`.`{t}` SELECT * FROM `{self.site}`.`{t}`{where}')
        s.sql(f"CREATE USER 'slimstat'@'%' IDENTIFIED BY 'disposable'")
        self.grant()
        self.old_max = int(self.sql('SELECT MAX(id) FROM wp_slim_stats'))
        self.before = self.creates(self.site)
        self.result['before_create'] = self.before
        if a.mirror == 'lean':
            unkeyed = lambda d: {t: [line for line in normalised(v) if not line.startswith('  KEY ')] for t, v in d.items()}
            self.check('pre-run copy: mirror DDL == site DDL without secondary keys (lean mirror)', unkeyed(self.creates(self.mirror)) == unkeyed(self.before))
        else:
            self.check('pre-run copy: mirror DDL == site DDL', self.creates(self.mirror) == self.before)
        self.compare('pre-run copy')
        self.measure('standard_before')

    def stage_low_space(self):
        a, s = self.a, self.server
        self.traffic_start('low space')
        code, lines, err = self.php('start')
        self.check('low space: start accepted', code == 0, lines=lines, stderr=err)
        self.start_runner('verifying,cancelled', {'SLIMSTAT_COMPACT_DF': f'docker exec {s.name} df -Pk {s.datadir}'})
        if self.watch('copying', a.fill_at):
            free = s.free()
            command('docker', 'exec', s.name, 'fallocate', '-l', str(max(0, free - a.leave * MIB)), '/m/fill')
            self.event('disk_filled', free_before=free, free_after=s.free())
        code, lines = self.wait_runner()
        alive = self.running()
        self.event('after full disk', runner_exit=code, server_running=alive, runner=lines)
        if not alive:  # Keep the server's own log, then bring it back with the filler gone.
            dead = subprocess.run(['docker', 'logs', '--tail', '300', s.name], capture_output=True, text=True)
            state = subprocess.run(['docker', 'inspect', '-f', 'OOMKilled={{.State.OOMKilled}} exit={{.State.ExitCode}}', s.name],
                                   capture_output=True, text=True)
            (self.logs / 'server-after-full-disk.log').write_text(state.stdout + dead.stdout + dead.stderr)
            command('docker', 'start', s.name)
            for _ in range(60):
                if subprocess.run(['docker', 'exec', s.name, 'rm', '-f', '/m/fill'], capture_output=True).returncode == 0:
                    break
                time.sleep(0.5)
            s.wait(1800)
        j = self.journal()
        self.check('low space: the conversion cancelled itself for space', j.get('phase') == 'cancelled' and j.get('cancelled_for') == 'space',
                   journal=j, server_survived=alive)
        if j.get('phase') == 'verifying':  # The copy finished before the disk ran out: cancel, as a person would.
            self.event('cancel', result=self.php('cancel')[:2])
        if alive:
            full = s.free()
            code, lines, err = self.php('preflight', env={'SLIMSTAT_SCALE_AVAILABLE': str(full)})
            pre = lines[0]['preflight'] if lines else {}
            self.check('low space: preflight refuses on the full disk', pre.get('ready') is False and 'space_low' in pre.get('reasons', []),
                       available=full, preflight=pre, stderr=err)
            command('docker', 'exec', s.name, 'rm', '-f', '/m/fill')
        self.check('low space: nothing left behind', self.leftovers() == 0, owners=self.owners())
        code, lines, err = self.php('preflight', env={'SLIMSTAT_SCALE_AVAILABLE': str(s.free())})
        self.check('low space: preflight ready again with the space back', bool(lines) and lines[0]['preflight'].get('ready') is True,
                   preflight=lines[0]['preflight'] if lines else err)
        self.compare('low space, under traffic', quiet=True)
        self.traffic_stop()
        self.live_counts('low space')

    def stage_failures(self):
        a = self.a
        self.traffic_start('failures')
        code, lines, err = self.php('start')
        self.check('failures: start accepted', code == 0, lines=lines, stderr=err)
        self.start_runner()
        if self.watch('copying', .25):
            self.kill_db('copying, 25%')
        if self.watch('copying', .45):
            self.kill_runner('copying, 45%')
            self.start_runner()
        if self.watch('verifying', .5):
            self.kill_db('verifying, 50%')
        if self.watch('verifying', .9):
            # The host takes away the rights the switch needs. The next scheduled run connects with what is left.
            owner = self.owners().get('wp_slim_stats')
            self.revoke('CREATE, ALTER, DROP, INDEX, REFERENCES, LOCK TABLES')
            self.kill_runner('rights revoked')
            self.start_runner()
            code, lines = self.wait_runner(timeout=900)
            j = self.journal()
            self.check('rights lost: the run stops and asks a person, nothing switched', code == 3 and j.get('last_error') == 'permissions'
                       and self.owners().get('wp_slim_stats') == owner, exit=code, journal=j, runner=lines)
            # TRIGGER too: the capture triggers run with the definer's rights, so tracking writes fail meanwhile.
            self.revoke('TRIGGER')
            time.sleep(a.trigger_window)
            self.grant()
            self.event('rights_restored')
            self.event('repair_by_person', result=self.php('repair')[:2])
        self.traffic_stop()
        self.live_counts('failures, before the cutover')

    def stage_cutover(self):
        """A stage of its own so no step runs past 45 minutes at 5M; nothing runs between the two."""
        self.traffic_start('cutover')
        # The switch waits while a long report reads the table: kill the server while it waits.
        self.cutover_attempt('db', 'cutover waiting for the table')
        self.cutover_attempt('php', 'cutover waiting for the table')
        self.cutover_attempt('after_switch', 'after the switch, before the journal')
        self.start_runner()
        code, lines = self.wait_runner()
        j = self.journal()
        self.check('failures: resumed to active', code == 0 and j.get('phase') == 'active', exit=code, journal=j, runner=lines)
        self.compare('failures, active, under traffic', quiet=True)
        self.traffic_stop()
        self.live_counts('failures')
        self.compare('failures, active')
        self.measure('active_with_backup')

    def cutover_attempt(self, kill, where):
        n = (self.journal().get('attempts') or 0) + 1
        mdl = self.hold('mdl')
        self.start_runner()
        if not self.watch('cutting_over', 0, 'cutover', n):
            self.release(mdl)
            return
        if kill == 'db':
            self.kill_db(where, then_start=False)
            self.kill_runner(where)
            self.release(mdl)
            self.start_db()
        elif kill == 'php':
            time.sleep(.5)
            self.kill_runner(where)
            self.release(mdl)
        else:
            journal = self.hold('journal')  # The engine's journal write after the switch now waits on this row.
            self.release(mdl)
            for _ in range(100):  # The switch takes well under a second; the journal stays held meanwhile.
                if self.owners().get('wp_slim_stats', '').startswith('slimcompact:'):
                    break
                time.sleep(.1)
            self.kill_db(where, then_start=False)
            self.kill_runner(where)
            self.release(journal)
            self.start_db()
        j, owners = self.journal(), self.owners()
        switched = owners.get('wp_slim_stats', '').startswith('slimcompact:')
        self.event('state after the kill', kill=kill, journal=j, live_table_switched=switched, owners=owners)
        if kill == 'after_switch':
            self.check('cutover killed after the switch, before the journal', switched and j.get('phase') == 'cutting_over', journal=j)

    def stage_rollback(self):
        self.traffic_start('rollback')
        started = time.time()
        code, lines, err = self.php('rollback')
        seconds = time.time() - started
        j = self.journal()
        rows = int(self.sql('SELECT ' + '+'.join(f'(SELECT COUNT(*) FROM `{t}`)' for t in GROUP)))
        self.event('rollback_timed', seconds=round(seconds, 1), minutes=round(seconds / 60, 2), group_rows=rows,
                   rows_per_second=round(rows / max(seconds, .001)), journal=j)
        self.check('rollback: back to the original tables', code == 0 and j.get('phase') == 'rolled_back', exit=code, lines=lines, stderr=err)
        self.compare('rolled back, under traffic', quiet=True)
        self.check('rollback: original definitions back', self.creates(self.site) == self.before,
                   now={t: v for t, v in self.creates(self.site).items() if self.before.get(t) != v})
        started = time.time()
        code, lines, err = self.php('cleanup')
        self.event('cleanup_after_rollback_timed', seconds=round(time.time() - started, 1))
        self.check('rollback: cleaned up', code == 0 and self.journal().get('phase') == 'complete' and self.leftovers() == 0,
                   exit=code, lines=lines, stderr=err, leftovers=self.leftovers())
        self.check('rollback: every browser text back in its row', self.keyed() == 0, keyed=self.keyed())
        self.traffic_stop()
        self.live_counts('rollback')
        self.compare('rolled back and cleaned up')

    def convert(self, label, standard=False):
        self.traffic_start(label)
        started = time.time()
        code, lines, err = self.php('start', *(['standard'] if standard else []))
        self.check(f'{label}: start accepted', code == 0, lines=lines, stderr=err)
        self.start_runner()
        code, lines = self.wait_runner()
        active = time.time() - started
        self.check(f'{label}: active', code == 0 and self.journal().get('phase') == 'active', exit=code, runner=lines)
        self.compare(f'{label}, active, under traffic', quiet=True)
        started = time.time()
        code, lines, err = self.php('cleanup', offset=86400 + 120)  # After the one-day rollback window.
        self.event('conversion_timed', label=label, to_active_seconds=round(active, 1), cleanup_seconds=round(time.time() - started, 1))
        self.check(f'{label}: cleaned up', code == 0 and self.journal().get('phase') == 'complete' and self.leftovers() == 0,
                   exit=code, lines=lines, stderr=err, leftovers=self.leftovers())
        self.compare(f'{label}, complete, under traffic', quiet=True)
        self.traffic_stop()
        self.live_counts(label)

    def stage_again(self):
        self.convert('converted again')
        create_sql = self.creates(self.site)
        self.check('converted again: compact layout', 'idx_compact_report' in create_sql['wp_slim_stats']
                   and 'idx_compact_events' in create_sql['wp_slim_events'], stats=create_sql['wp_slim_stats'][-400:])
        self.check('converted again: browser texts in their own table', self.keyed() > 0, keyed=self.keyed())
        self.compare('converted again')
        self.measure('compact')

    def stage_standard(self):
        self.convert('back to standard', standard=True)

    def stage_final(self):
        self.compare('final')
        self.check('final: every browser text back in its row', self.keyed() == 0, keyed=self.keyed())
        self.checksums()
        now = self.creates(self.site)
        self.event('definitions_raw_difference', diff={t: [line for line in difflib.unified_diff(self.before.get(t, '').splitlines(), v.splitlines(), lineterm='', n=0)
                                                           if line[:1] in '+-' and line[:3] not in ('+++', '---')]
                                                       for t, v in now.items() if self.before.get(t) != v})
        mine, was = ({t: normalised(v) for t, v in d.items()} for d in (now, self.before))
        # The way back gives stats, archive and events the keys of a new installation of this build
        # (Schema::standardTableSql); every column, option and other table stays the pre-run copy's.
        # With this build's tables before the run that is the pre-run copy itself.
        expected = dict(was)
        for t in KEYED:
            if t in was:
                keys = [line for line in normalised(self.fresh[t])[1:-1] if not line.startswith('  `')]
                expected[t] = was[t][:1] + [line for line in was[t][1:-1] if line.startswith('  `')] + keys + was[t][-1:]
        self.event('expected_key_difference', diff={t: {'gone': sorted(set(was[t]) - set(v)), 'new': sorted(set(v) - set(was[t]))}
                                                    for t, v in expected.items() if v != was[t]})
        self.check('final: every definition == the pre-run copy (keys of stats, archive and events: a new installation\'s), '
                   'apart from the run marker comment, foreign key names, key order and the explicit column charset',
                   mine == expected, differs={t: v for t, v in mine.items() if expected.get(t) != v})
        self.check('final: nothing left behind, journal complete', self.leftovers() == 0 and self.journal().get('phase') == 'complete',
                   leftovers=self.leftovers(), journal=self.journal())
        self.measure('standard_after')

    def impact(self):
        """Tracking errors and worst latency in the 10-second windows around each injection."""
        windows = []
        for f in self.logs.glob('write-*.log'):
            windows += [json.loads(line) for line in f.read_text().splitlines() if line.startswith('{') and '"role"' in line and 'summary' not in line]
        out = []
        for e in self.result['events']:
            if e['event'] in ('db_killed', 'php_killed', 'rights_revoked', 'disk_filled', 'rights_restored'):
                near = [w for w in windows if e['epoch'] - 10 <= w['t'] <= e['epoch'] + self.a.down + 40]
                errors = {}
                for w in near:
                    for code, n in (w['errors'] or {}).items():  # PHP encodes no errors as []
                        errors[code] = errors.get(code, 0) + n
                out.append({'event': e['event'], 'where': e.get('where') or e.get('rights'), 'at': e['at'], 'errors': errors,
                            'ok': sum(w['ok'] for w in near), 'worst_ms': max((w['max'] or 0 for w in near), default=None)})
        self.result['injection_impact'] = out


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument('--rows', type=int, required=True)
    p.add_argument('--dataset', default='fixture:1')
    p.add_argument('--image', default='mysql:8.0.46')
    p.add_argument('--loopfs', type=int, required=True, help='GiB of the data directory file system')
    p.add_argument('--memory', default='1536m')
    p.add_argument('--pool', type=int, default=512, help='InnoDB buffer pool, MiB')
    p.add_argument('--leave', type=int, default=16, help='MiB left free when the disk is filled')
    p.add_argument('--fill-at', type=float, default=.15)
    p.add_argument('--writers', type=int, default=2)
    p.add_argument('--rate', type=float, default=25, help='tracked pageviews per second per writer')
    p.add_argument('--reads', type=float, default=.5, help='report screens per second')
    p.add_argument('--window', type=int, default=7, help='days a report screen covers')
    p.add_argument('--down', type=float, default=5, help='seconds a killed server stays down')
    p.add_argument('--trigger-window', type=float, default=10)
    p.add_argument('--timeout', type=int, default=4 * 3600)
    p.add_argument('--stages', default='low_space,failures,cutover,rollback,again,standard,final')
    p.add_argument('--out', required=True)
    p.add_argument('--locks')
    p.add_argument('--keep', action='store_true')
    p.add_argument('--baseline', help="another build's src/Schema/Schema.php: the site's own tables before the run (6.1.5)")
    p.add_argument('--mirror', choices=('full', 'lean'), default='full', help='lean: the mirror without secondary keys')
    p.add_argument('--resume', action='store_true', help='continue the kept run in --out at its next stage boundary')
    a = p.parse_args()
    r = Rehearsal(a)
    scale = a.rows / 1e6
    stages = [stage for stage in ['setup'] + a.stages.split(',') if stage not in r.done]
    try:
        # Every stage is a step of its own: between two the lock goes to a timing run that asked for it.
        with r.heavy(f'rehearsal, {a.rows} rows', round(sum(MINUTES[stage] for stage in stages) * scale) + 5):
            for stage in stages:
                with r.heavy(f'rehearsal {stage}, {a.rows} rows', round(MINUTES[stage] * scale) + 2):
                    r.stage(stage)
    except BaseException as e:  # Ctrl-C too: the server stays for --resume.
        r.event('aborted', error=repr(e)[-3000:])
        raise
    finally:
        if r.traffic:
            r.traffic_stop()
        if r.runner and r.runner.poll() is None:
            r.runner.kill()
        for proc in r.holders:
            if proc.poll() is None:
                proc.kill()
        r.impact()
        r.result['uptime_end'] = command('uptime')
        failed = [c['check'] for c in r.result['checks'] if not c['ok']]
        aborted = any(e['event'] == 'aborted' for e in r.result['events'])
        r.result['failed'] = failed
        r.result['stages_left'] = [stage for stage in stages if stage not in r.done]
        # A run interrupted with Ctrl-C has no failed check, but its remaining stages never ran.
        r.result['verdict'] = 'FAIL' if failed or aborted or r.result['stages_left'] else 'PASS'
        r.save()
        log(verdict=r.result['verdict'], failed=failed)
        if aborted and r.result['stages_left']:
            log(kept=r.server.name, resume='--resume with the same --out continues at the next stage boundary',
                remove=f'docker rm -f -v {r.server.name}')
        elif not a.keep:
            r.server.remove()


if __name__ == '__main__':
    main()
