"""Shared by storage-scale.py, storage-rehearsal.py and storage-load.py.

Each starts a MySQL server of its own (named ssrc-3-*, label slimstat.rc=3), fills it with a
deterministic dataset, drives the plugin's real conversion engine through storage-scale.php and
measures what the files really take. Nothing here attaches to a server it did not start.
"""
import contextlib
import hashlib
import json
import os
from pathlib import Path
import random
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import threading
import time

HERE = Path(__file__).resolve().parent
FREE = HERE.parents[1]
ENGINE = HERE / 'storage-scale.php'
GROUP = ['wp_slim_stats', 'wp_slim_stats_archive', 'wp_slim_events', 'wp_slim_events_archive', 'wp_slim_heatmap', 'wp_slim_ecommerce']
# The conversion's own notes, and the texts row_md5() reads as part of their pageviews.
UNCOMPARED = ('wp_slim_storage_journal', 'wp_slim_stats_agents')
NETWORK = 'ssrc-3-net'
GIB = 1024 ** 3


def command(*args, **kwargs):
    return subprocess.run(args, text=True, capture_output=True, check=True, **kwargs).stdout.strip()


def log(**row):
    print(json.dumps({'at': time.strftime('%H:%M:%S'), **row}, default=str), flush=True)


class Server:
    """A disposable MySQL server. The name must start with ssrc-3-; it is removed with its volume.

    loopfs (GiB): the data directory lives on an ext4 file system of that size inside the container,
    so a test can run it out of space for real (Docker's size option is ignored on this host). That
    needs a privileged container; it can only reach its own loop device and is removed afterwards.
    """

    def __init__(self, name, image='mysql:8.0.46', memory='1536m', mysqld=(), loopfs=None, agent=3):
        # agent: whose server (COORD.md section 4): name ssrc-<agent>-*, label slimstat.rc=<agent>, network ssrc-<agent>-net.
        assert re.fullmatch(rf'ssrc-{int(agent)}-[a-z0-9-]+', name), name
        self.agent, self.network = int(agent), NETWORK if int(agent) == 3 else f'ssrc-{int(agent)}-net'
        self.name, self.image, self.memory, self.loopfs = name, image, memory, loopfs
        self.datadir = '/m/data' if loopfs else '/var/lib/mysql'
        self.mysqld = ['--skip-log-bin', '--innodb-buffer-pool-size=536870912', '--innodb-redo-log-capacity=268435456',
                       '--innodb-flush-log-at-trx-commit=1', *mysqld]

    def start(self):
        if subprocess.run(['docker', 'network', 'inspect', self.network], capture_output=True).returncode:
            command('docker', 'network', 'create', '--label', f'slimstat.rc={self.agent}', self.network)
        with socket.socket() as probe:  # A fixed host port: a restarted server must answer where it did.
            probe.bind(('127.0.0.1', 0))
            host_port = probe.getsockname()[1]
        run = ['docker', 'run', '-d', '--name', self.name, '--label', f'slimstat.rc={self.agent}', '--network', self.network,
               f'--memory={self.memory}', '--cpus=2', '-p', f'127.0.0.1:{host_port}:3306', '-e', 'MYSQL_ROOT_PASSWORD=disposable']
        if not self.loopfs:
            command(*run, self.image, *self.mysqld)
        else:
            # Runs again on every restart: the image file and the tools stay in the container's layer.
            # discard gives freed blocks back to the host; fallocate fills the disk without writing data.
            script = ('set -e; command -v fallocate >/dev/null || microdnf -y install e2fsprogs util-linux >/dev/null; '
                      f'[ -f /d.img ] || {{ truncate -s {int(self.loopfs)}G /d.img; mkfs.ext4 -q -m 0 /d.img; }}; '
                      'mkdir -p /m; mountpoint -q /m || mount -o loop,discard /d.img /m; mkdir -p /m/data; chown mysql:mysql /m/data; '
                      'exec docker-entrypoint.sh "$@"')
            command(*run, '--privileged', '--entrypoint', 'sh', self.image, '-c', script, 'sh', 'mysqld',
                    f'--datadir={self.datadir}', *self.mysqld)
        self.wait()
        return self

    def wait(self, seconds=900):
        # A loop file system installs its tools first, which takes minutes on a busy host.
        deadline = time.time() + seconds
        while time.time() < deadline:
            # The image first starts a server without networking; only the real one answers 0 here.
            with contextlib.suppress(subprocess.CalledProcessError):
                if self.sql('SELECT @@skip_networking') == '0':
                    return
            time.sleep(1)
        tail = subprocess.run(['docker', 'logs', '--tail', '20', self.name], capture_output=True, text=True)
        raise RuntimeError(f'MySQL did not start: {self.name}\n{tail.stdout}{tail.stderr}')

    def remove(self):
        subprocess.run(['docker', 'rm', '-f', '-v', self.name], capture_output=True)

    def sql(self, statement, db=None, timeout=None):
        return command('docker', 'exec', '-i', '-e', 'MYSQL_PWD=disposable', self.name, 'mysql', '-uroot', '-NBr',
                       '--default-character-set=utf8mb4', *([db] if db else []), input=statement, timeout=timeout)

    def port(self):
        return json.loads(command('docker', 'inspect', self.name))[0]['NetworkSettings']['Ports']['3306/tcp'][0]['HostPort']

    def du(self, *paths):
        """Allocated KiB per path inside the server (sparse files count their real blocks)."""
        # One du per path: GNU du skips a directory already counted under an earlier argument.
        lines = command('docker', 'exec', self.name, 'sh', '-c', 'for p; do du -sk "$p"; done', 'sh', *paths).splitlines()
        assert len(lines) == len(paths), lines
        return [int(line.split()[0]) * 1024 for line in lines]

    def free(self):
        return int(command('docker', 'exec', self.name, 'df', '-Pk', self.datadir).splitlines()[-1].split()[3]) * 1024

    def counters(self):
        names = ('Innodb_data_written', 'Innodb_os_log_written', 'Innodb_pages_written', 'Innodb_dblwr_pages_written',
                 'Innodb_data_read', 'Innodb_rows_inserted', 'Innodb_rows_updated', 'Innodb_rows_deleted',
                 'Innodb_row_lock_waits', 'Innodb_row_lock_time', 'Created_tmp_disk_tables', 'Created_tmp_tables')
        rows = self.sql('SHOW GLOBAL STATUS WHERE Variable_name IN (' + ','.join(f"'{n}'" for n in names) + ')')
        return {line.split('\t')[0]: int(line.split('\t')[1]) for line in rows.splitlines()}

    def cgroup(self):
        read = lambda f: command('docker', 'exec', self.name, 'cat', '/sys/fs/cgroup/' + f)
        cpu = dict(line.split() for line in read('cpu.stat').splitlines())
        return {'cpu_usec': int(cpu['usage_usec']), 'memory': int(read('memory.current')), 'memory_peak': int(read('memory.peak')),
                'io': read('io.stat')}


def database():
    """compact-migration-lib.php accepts only these names."""
    return 'compact_test_' + secrets.token_hex(6)


def ddl(ref=None, schema=None):
    """CREATE statements of the standard tables, in creation order: the working tree, or a released ref.
    schema: path to the Schema.php of another build (an extracted release zip), used as it is."""
    php = r'''require $argv[1]; $out=[];
foreach (SlimStat\Schema\Schema::creationOrder() as $s) { $out[]=SlimStat\Schema\Schema::createTableSql($s,'wp_','utf8mb4_unicode_520_ci',[]); }
echo json_encode($out);'''
    if schema:
        return json.loads(command('php', '-r', php, str(schema)))
    if not ref:
        return json.loads(command('php', '-r', php, str(FREE / 'src/Schema/Schema.php')))
    with tempfile.NamedTemporaryFile('w', suffix='.php') as scratch:
        scratch.write(command('git', '-C', str(FREE), 'show', ref + ':src/Schema/Schema.php') + '\n')
        scratch.flush()
        return json.loads(command('php', '-r', php, scratch.name))


def table_name(statement):
    return re.search(r'TABLE IF NOT EXISTS `?(\w+)', statement).group(1)


# Created by the update to this build (heatmap) or by the Store update (commerce), so with this build's definitions.
BUILT_BY_UPDATE = ('wp_slim_heatmap', 'wp_slim_heatmap_elements', 'wp_slim_ecommerce', 'wp_slim_ecommerce_items')


def updated_ddl(ref=None, schema=None):
    """CREATE statements of a site of an older build after the update to this one: its own tables, plus BUILT_BY_UPDATE."""
    old = {table_name(q): q for q in ddl(ref, schema)}
    return [q if table_name(q) in BUILT_BY_UPDATE else old[table_name(q)]
            for q in ddl() if table_name(q) in BUILT_BY_UPDATE or table_name(q) in old]


def create(server, db, statements):
    server.sql('CREATE DATABASE ' + db)
    server.sql(';'.join(statements) + ';', db)
    # Built on first use of the commerce reports; present in every arm (the stricter comparison).
    server.sql('ALTER TABLE wp_slim_stats ADD INDEX idx_ecommerce_visit (visit_id, dt, id)', db)


def fixture(seed=0):
    """tests/perf/pageview-batch.sql; another seed changes the page walk, the timeline and the visitor ids."""
    text = (HERE / 'pageview-batch.sql').read_text()
    if seed:
        for old, new in (('*7919)%999983', f'*{7919 + 2 * seed})%999983'), ('1750000000+', f'{1750000000 + seed * 604800}+'),
                         ('md5(v%350000)', f"md5(concat(v%350000,'s{seed}'))"), ('unhex(md5(v))', f"unhex(md5(concat(v,'s{seed}')))")):
            assert text.count(old) == 1, old
            text = text.replace(old, new)
    return text


def load_fixture(server, db, rows, seed=0, offset=0, end=None, progress=None):
    """Rows offset+1..offset+rows in 10,000-row transactions; end sets the timeline (defaults to the dataset size)."""
    digits = '(' + ' UNION ALL '.join(f'SELECT {i} n' for i in range(10)) + ') '
    nums = 'SELECT ' + '+'.join(f'd{i}.n*{10 ** i}' for i in range(4)) + ' AS n FROM ' + ','.join(digits + f'd{i}' for i in range(4))
    source = fixture(seed)
    assert rows % 10000 == 0 and offset % 10000 == 0
    for i in range(offset, offset + rows, 10000):
        server.sql('START TRANSACTION;' + source.format(start=i + 1, i=i, stop=i + 10000, end=end or offset + rows, nums=nums) + 'COMMIT;', db)
        if progress and (i + 10000 - offset) % progress == 0:
            log(loaded=i + 10000 - offset, of=rows, db=db)


def realistic_rows(count, seed, first_id=1):
    """A second, independent dataset: interleaved visits, long-tail pages, agents and referrers,
    anonymised IPs and per-visit random identifiers (hard to compress). Streams; never holds the set."""
    rnd, site = random.Random(seed), random.Random(99)
    words = [''.join(site.choice('bcdfghlmnprstvw') + site.choice('aeiou') for _ in range(site.randint(2, 4))) for _ in range(900)]
    pages = [('/' + ('blog/' if site.random() < .6 else 'product/') + '-'.join(site.choices(words, k=site.randint(2, 7))) + '/',
              site.randint(20, 90000), site.choice(['anna', 'editor', 'marc-d']), ','.join(str(site.randint(2, 60)) for _ in range(site.randint(1, 3))),
              site.choice(['post', 'post', 'page', 'cpt:product'])) for _ in range(3000)]
    systems = [('win10', 'Windows NT 10.0; Win64; x64'), ('macos', 'Macintosh; Intel Mac OS X 10_15_7'), ('android', 'Linux; Android 10; K'),
               ('ios', 'iPhone; CPU iPhone OS 18_%d like Mac OS X'), ('linux', 'X11; Linux x86_64')]
    agents = []
    for _ in range(260):
        system, text = site.choices(systems, [30, 14, 30, 24, 2])[0]
        text = text % site.randint(0, 6) if '%d' in text else text
        v = site.randint(118, 143)
        if system == 'ios':
            minor = site.randint(0, 6)
            agents.append(('Safari', f'18.{minor}', 2, system, f'Mozilla/5.0 ({text}) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.{minor} Mobile/15E148 Safari/604.1'))
        elif site.random() < .12:
            agents.append(('Firefox', f'{v}.0', 0, system, f'Mozilla/5.0 ({text}; rv:{v}.0) Gecko/20100101 Firefox/{v}.0'))
        else:
            agents.append((site.choice(['Chrome', 'Chrome', 'Edge']), f'{v}.0', 2 if system == 'android' else 0, system,
                           f'Mozilla/5.0 ({text}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{v}.0.0.0 {"Mobile " if system == "android" else ""}Safari/537.36'))
    weights = [1 / (i + 1) ** .6 for i in range(len(agents))]
    refs = ['https://www.google.com/', 'https://www.bing.com/', 'https://duckduckgo.com/', 'https://t.co/'] + \
           [f'https://{site.choice(words)}{site.choice(words)}.{site.choice(["com", "org", "de", "net"])}/{"-".join(site.choices(words, k=3))}' for _ in range(400)]
    screens = [(1920, 1080), (1536, 864), (1366, 768), (2560, 1440), (1440, 900), (390, 844), (393, 873), (412, 915), (360, 800), (430, 932), (375, 812)]
    markets = [('us', 'en-us'), ('gb', 'en-gb'), ('de', 'de-de'), ('fr', 'fr-fr'), ('ca', 'en-ca'), ('in', 'en-in'), ('jp', 'ja'), ('br', 'pt-br')]
    active, t, visit = [], 1750000000 + seed * 3600, 1000 * seed
    for k in range(first_id, first_id + count):
        t += int(rnd.expovariate(1 / 6))
        if not active or rnd.random() < .45:
            visit += 1
            agent = rnd.choices(agents, weights)[0]
            country, language = rnd.choices(markets, [40, 9, 12, 7, 5, 8, 6, 5])[0]
            ip = '.'.join(str(rnd.randint(1, 254)) for _ in range(3)) + '.0' if rnd.random() < .75 else '2a02:' + ':'.join('%x' % rnd.getrandbits(16) for _ in range(3)) + '::'
            consent = rnd.random() < .6
            active.append(dict(visit_id=visit, ip=ip, country=country, language=language, agent=agent,
                               fingerprint=hashlib.md5(str(rnd.random()).encode()).hexdigest() if consent else None,
                               vid_hash=None if consent else rnd.randbytes(16), screen=rnd.choice(screens),
                               referer=rnd.choice(refs) if rnd.random() < .7 else None, left=min(12, int(rnd.expovariate(.5)) + 1)))
            s = active[-1]
        else:
            s = rnd.choice(active[-40:])
        page = pages[min(2999, int(rnd.paretovariate(.55)) - 1)]
        query = '' if rnd.random() < .9 else '?utm_source=newsletter&utm_campaign=' + rnd.choice(words[:12])
        yield dict(id=k, ip=s['ip'], country=s['country'], language=s['language'], browser=s['agent'][0], browser_version=s['agent'][1],
                   browser_type=s['agent'][2], platform=s['agent'][3], user_agent=s['agent'][4], fingerprint=s['fingerprint'], vid_hash=s['vid_hash'],
                   visit_id=s['visit_id'], screen_width=s['screen'][0], screen_height=s['screen'][1], referer=s['referer'], resource=page[0] + query,
                   content_id=page[1], author=page[2], category=page[3], content_type=page[4], server_latency=rnd.randint(40, 900),
                   page_performance=rnd.randint(300, 6000), dt=t, dt_out=t + rnd.randint(3, 400) if rnd.random() < .6 else 0,
                   utm_source='newsletter' if query else None, utm_campaign=query.split('=')[-1] or None,
                   outbound_resource='https://example.org/' + rnd.choice(words) if rnd.random() < .03 else None)
        s['referer'] = None
        s['left'] -= 1
        if s['left'] <= 0:
            active.remove(s)


def literal(value):
    if value is None:
        return 'NULL'
    if isinstance(value, bytes):
        return "X'" + value.hex() + "'"
    if isinstance(value, int):
        return str(value)
    return "'" + value.replace('\\', '\\\\').replace("'", "''") + "'"


def load_realistic(server, db, rows, seed, offset=0, progress=None):
    columns = list(next(realistic_rows(1, seed)).keys())
    proc = subprocess.Popen(['docker', 'exec', '-i', '-e', 'MYSQL_PWD=disposable', server.name, 'mysql', '-uroot', '--default-character-set=utf8mb4', db],
                            stdin=subprocess.PIPE, text=True)
    batch = []
    done = 0
    for row in realistic_rows(rows, seed, offset + 1):
        batch.append('(' + ','.join(literal(row[c]) for c in columns) + ')')
        if len(batch) == 10000:
            done += len(batch)
            ids = f'id>{done + offset - 10000} AND id<={done + offset}'
            proc.stdin.write(f"START TRANSACTION;INSERT INTO wp_slim_stats ({','.join(columns)}) VALUES {','.join(batch)};"
                             f"INSERT INTO wp_slim_events(event_id,id,dt,type,event_description,notes) SELECT id,id,dt+1,1,'click',concat('event-',id%83) FROM wp_slim_stats WHERE {ids} AND id%10<3;COMMIT;\n")
            batch = []
            if progress and done % progress == 0:
                log(loaded=done, of=rows, db=db)
    assert not batch, 'rows must be a multiple of 10,000'
    proc.stdin.close()
    if proc.wait():
        raise RuntimeError('realistic load failed')


def load(server, db, rows, dataset, progress=None):
    """dataset: 'fixture' / 'fixture:<seed>' / 'realistic:<seed>'."""
    kind, _, seed = dataset.partition(':')
    if kind == 'realistic':
        load_realistic(server, db, rows, int(seed or 1), progress=progress)
    else:
        load_fixture(server, db, rows, int(seed or 0), progress=progress)
    fill_auxiliary(server, db, rows)


def columns(server, db, table, order='ORDINAL_POSITION'):
    return server.sql(f"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{db}' AND TABLE_NAME='{table}' ORDER BY {order}").splitlines()


def fill_auxiliary(server, db, n):
    """Archives, heatmap, commerce and dictionaries: the same values in every arm (as the layout lab)."""
    fields = columns(server, db, 'wp_slim_stats')
    shift = {'id': f'id+{n}', 'visit_id': f'visit_id+{n}', 'dt': 'dt-3024000', 'dt_out': 'IF(dt_out,dt_out-3024000,0)'}
    names = ','.join('`' + c + '`' for c in fields)
    projection = ','.join(shift.get(c, '`' + c + '`') for c in fields)
    server.sql(f'INSERT INTO wp_slim_stats_archive ({names}) SELECT {projection} FROM wp_slim_stats WHERE id<={n // 20} ORDER BY id;'
               f'INSERT INTO wp_slim_events_archive SELECT event_id+{n},type,event_description,notes,position,id+{n},dt-3024000 FROM wp_slim_events WHERE id<={n // 20} ORDER BY event_id;', db)
    server.sql("INSERT INTO wp_slim_meta VALUES ('fixture_one','storage-scale',0),('fixture_two','preserved',0);"
               "INSERT INTO wp_slim_user_agents SELECT UNHEX(LEFT(MD5(CONCAT_WS(CHAR(31),browser,browser_version,browser_type,platform)),16)),browser,browser_version,browser_type,platform,MIN(dt) FROM wp_slim_stats WHERE id<=10000 GROUP BY browser,browser_version,browser_type,platform;"
               "INSERT INTO wp_slim_heatmap_elements VALUES (UNHEX(LEFT(MD5('a.product'),16)),'a.product','Product');", db)
    commerce(server, db, 1, n)


def commerce(server, db, lo, hi):
    """Heatmap points and orders of pageviews lo..hi (every 20th and 200th pageview)."""
    server.sql(f"INSERT INTO wp_slim_heatmap(id,kind,seq,page,dt,device,vw,vh,dh,x,y,sel) SELECT id,0,1,UNHEX(LEFT(MD5(resource),16)),dt,1,1200,800,2000,100,100,UNHEX(LEFT(MD5('a.product'),16)) FROM wp_slim_stats WHERE id BETWEEN {lo} AND {hi} AND id%20=0 ORDER BY id;"
               f"INSERT INTO wp_slim_ecommerce(order_id,dt,currency,status,stat_id,net,refund,quantity) SELECT id,dt,IF(id%300=0,'CAD','USD'),'completed',id,50,IF(id%1100=0,5,NULL),1 FROM wp_slim_stats WHERE id BETWEEN {lo} AND {hi} AND id%200=0 ORDER BY id;"
               f"INSERT INTO wp_slim_ecommerce_items(order_id,item_id,kind,product_id,net,refund,quantity) SELECT id,1,1,content_id,50,IF(id%1100=0,5,NULL),1 FROM wp_slim_stats WHERE id BETWEEN {lo} AND {hi} AND id%200=0 ORDER BY id;", db)


def tables(server, db):
    return server.sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' ORDER BY TABLE_NAME").splitlines()


def measure(server, db):
    """Every table of the database: allocated file bytes after flushing, logical data/index, free, rows, index pages."""
    names = tables(server, db)
    server.sql('ANALYZE TABLE ' + ','.join(names), db)
    files = server.sql(f'FLUSH TABLES {",".join(names)} FOR EXPORT;'
                       f"SELECT SUBSTRING_INDEX(NAME,'/',-1),FILE_SIZE,ALLOCATED_SIZE,ZIP_PAGE_SIZE,PAGE_SIZE FROM information_schema.INNODB_TABLESPACES WHERE NAME LIKE '{db}/%';UNLOCK TABLES;", db)
    # Bracketed: an empty last field would be stripped with the output's trailing whitespace.
    meta = server.sql(f"SELECT TABLE_NAME,DATA_LENGTH,INDEX_LENGTH,DATA_FREE,ROW_FORMAT,CONCAT('[',CREATE_OPTIONS,']') FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}'")
    stats = server.sql(f"SELECT table_name,index_name,stat_value FROM mysql.innodb_index_stats WHERE database_name='{db}' AND stat_name='size'")
    declared = int(server.sql(f"SELECT COUNT(DISTINCT TABLE_NAME,INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='{db}'"))
    out = {}
    for line in files.splitlines():
        name, size, allocated, zip_size, page = line.split('\t')
        out[name] = {'file_size': int(size), 'allocated': int(allocated), 'page': int(zip_size) or int(page), 'indexes': {}}
    for line in meta.splitlines():
        name, data, index, free, row_format, options = line.split('\t')
        out[name].update(data_length=int(data), index_length=int(index), data_free=int(free), row_format=row_format, options=options)
        out[name]['rows'] = int(server.sql(f'SELECT COUNT(*) FROM `{name}`', db))
    for line in stats.splitlines():
        name, index, pages = line.split('\t')
        out[name]['indexes'][index] = int(pages) * out[name]['page']
    # Every index has a size statistic; otherwise the index totals below are incomplete.
    assert sum(len(t['indexes']) for t in out.values()) == declared, 'incomplete index statistics'
    leftovers = int(server.sql(f"SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' AND LEFT(TABLE_NAME,4)='scm_')+(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{db}')"))
    total = {k: sum(t[k] for t in out.values()) for k in ('allocated', 'file_size', 'data_length', 'index_length', 'data_free')}
    return {'tables': out, 'total': total, 'artifacts': leftovers, 'du_bytes': server.du(f'{server.datadir}/{db}')[0]}


def row_md5(server, db, table):
    """The columns of a table by name and the MD5 of a row over them. The browser text counts wherever the
    layout keeps it: a key without a text there makes the row differ. The key itself is left out."""
    cols = columns(server, db, table, 'COLUMN_NAME')
    value = {c: f'`{c}`' for c in cols if c != 'agent_id'}
    if 'agent_id' in cols:
        value['user_agent'] = f'IF(agent_id IS NULL,`user_agent`,(SELECT a.user_agent FROM `{db}`.wp_slim_stats_agents a WHERE a.hash=agent_id))'
    return list(value), 'MD5(CONCAT_WS(0x2c,' + ','.join(f"IFNULL(HEX(CAST({v} AS BINARY)),'-')" for v in value.values()) + '))'


def digest(server, db, table, chunk=None):
    """Order-independent and duplicate-sensitive: count, XOR and SUM of each row's MD5 over name-sorted columns."""
    cols, row = row_md5(server, db, table)
    key = cols[0] if 'id' not in cols else 'id'
    group = f'`{key}` DIV {chunk}' if chunk else '0'
    query = (f'SELECT {group} g,COUNT(*),BIT_XOR(CAST(CONV(LEFT(h,16),16,10) AS UNSIGNED)),SUM(CAST(CONV(RIGHT(h,15),16,10) AS UNSIGNED)) '
             f'FROM (SELECT {"`" + key + "`," if chunk else ""}{row} h FROM `{table}`) d GROUP BY g ORDER BY g')
    return {line.split('\t')[0]: line.split('\t')[1:] for line in server.sql(query, db).splitlines()}


def digests(server, db, names=None, chunk=None):
    return {t: digest(server, db, t, chunk) for t in (names or [t for t in tables(server, db) if t.startswith('wp_slim_') and t not in UNCOMPARED])}


def engine(server, db, *args, offset=0, timeout=None, popen=None, env=None, stdin=None):
    """One storage-scale.php command. popen: a file to stream its output to, and the process is returned."""
    env = dict(os.environ, SLIMSTAT_COMPACT_DISPOSABLE='1', SLIMSTAT_COMPACT_DATABASE=db, SLIMSTAT_COMPACT_PORT=server.port(),
               SLIMSTAT_SCALE_CLOCK_OFFSET=str(offset), SLIMSTAT_SCALE_MARK=f'{tempfile.gettempdir()}/{db}.agents', **(env or {}))
    argv = ['php', '-d', 'display_errors=stderr', '-d', 'memory_limit=512M', str(ENGINE), *map(str, args)]
    if popen:
        return subprocess.Popen(argv, env=env, text=True, stdin=stdin, stdout=open(popen, 'a'), stderr=subprocess.STDOUT)
    done = subprocess.run(argv, env=env, text=True, capture_output=True, timeout=timeout)
    lines = [json.loads(line) for line in done.stdout.splitlines() if line.startswith('{')]
    return done.returncode, lines, done.stderr.strip()


def convert(server, db, standard=False, sampler=None):
    """start → active through the real engine, then cleanup after the rollback window; returns evidence."""
    out = {}
    code, lines, err = engine(server, db, 'start', *(['standard'] if standard else []))
    assert code == 0, (lines, err)
    out['preflight'] = lines[0]['preflight']
    started = time.monotonic()
    code, lines, err = engine(server, db, 'run', 'active', 86400)
    out['to_active'] = {'seconds': time.monotonic() - started, 'phases': lines, 'exit': code}
    assert code == 0 and lines[-1]['phase'] == 'active', (lines, err)
    if sampler:
        out['peak'] = sampler.snapshot()
    out['at_active'] = measure(server, db)
    started = time.monotonic()
    code, lines, err = engine(server, db, 'cleanup', 86400, offset=86400 + 120)
    out['cleanup'] = {'seconds': time.monotonic() - started, 'phases': lines, 'exit': code}
    assert code == 0 and lines[-1]['phase'] == 'complete', (lines, err)
    return out


class Sampler:
    """Polls allocated bytes of the data directory and one database every two seconds."""

    def __init__(self, server, db):
        self.server, self.db, self.rows, self.stop = server, db, [], threading.Event()
        self.thread = threading.Thread(target=self.run, daemon=True)

    def run(self):
        while not self.stop.is_set():
            with contextlib.suppress(Exception):
                datadir, database = self.server.du(self.server.datadir, f'{self.server.datadir}/{self.db}')
                self.rows.append((round(time.time(), 1), datadir, database))
            self.stop.wait(2)

    def __enter__(self):
        self.thread.start()
        return self

    def __exit__(self, *exc):
        self.stop.set()
        self.thread.join()

    def snapshot(self):
        rows = list(self.rows)
        return {'samples': len(rows), 'datadir_max': max((r[1] for r in rows), default=None), 'database_max': max((r[2] for r in rows), default=None),
                'datadir_first': rows[0][1] if rows else None, 'database_first': rows[0][2] if rows else None}


class Heavy:
    """COORD.md sections 5 and 8: heavy-3.lock while working, heavy-3.wanted while a timing run is in the way.

    A run wraps its steps in one outer Heavy and each step in an inner one. Between steps the lock is
    kept unless a timing run asked for the machine (perf.wanted): then the run hands it over and waits,
    with heavy-3.wanted written, so the timing agent lets its next step go first (section 8). Keep each
    inner step under 45 minutes."""
    depth = 0

    def __init__(self, locks, what, minutes, agent=3):
        self.locks, self.what, self.minutes, self.agent = Path(locks), what, minutes, int(agent)  # agent: heavy-<agent>.lock

    def timing(self):
        return (self.locks / 'perf.wanted').exists() or (self.locks / 'perf.lock').exists()

    def acquire(self):
        wanted = self.locks / f'heavy-{self.agent}.wanted'
        # Polled every second: the gap between two timing runs can be shorter than a minute.
        waited = 0
        while self.timing():
            if not wanted.exists():
                wanted.write_text(f'agent {self.agent}, {self.what}, {self.minutes} min expected, {time.strftime("%Y-%m-%d %H:%M:%S")}\n')
            if not waited % 60:
                log(waiting='timing run holds the machine', what=self.what)
            time.sleep(1)
            waited += 1
        if shutil.disk_usage('/').free < 6 * GIB:
            raise RuntimeError('less than 6 GiB free on /')
        with contextlib.suppress(FileNotFoundError):
            wanted.rename(self.locks / f'heavy-{self.agent}.lock')

    def release(self):
        with contextlib.suppress(FileNotFoundError):
            (self.locks / f'heavy-{self.agent}.lock').unlink()

    def __enter__(self):
        if not Heavy.depth:
            self.acquire()
        elif self.timing():
            log(yielding='timing run asked for the machine', next=self.what)
            self.release()
            self.acquire()
        Heavy.depth += 1
        now = time.time()
        (self.locks / f'heavy-{self.agent}.lock').write_text(f'{self.what}; started {time.strftime("%Y-%m-%d %H:%M", time.localtime(now))}; '
                                                 f'expected end {time.strftime("%H:%M", time.localtime(now + 60 * self.minutes))}\n')
        log(heavy=self.what)
        return self

    def __exit__(self, *exc):
        Heavy.depth -= 1
        if not Heavy.depth:
            self.release()


def guard_disk(server, need_bytes):
    """Stop before a step that would leave less than 6 GiB free on the host or the server's disk."""
    host, inside = shutil.disk_usage('/').free, server.free()
    if min(host, inside) - need_bytes < 6 * GIB:
        raise RuntimeError(f'disk: host {host / GIB:.1f} GiB, server {inside / GIB:.1f} GiB free, step needs {need_bytes / GIB:.1f} GiB')
    return {'host_free': host, 'server_free': inside}
