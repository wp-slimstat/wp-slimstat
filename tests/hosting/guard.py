"""Run the last stable Free tag and the committed candidate on private, disposable sites."""
from base64 import urlsafe_b64encode
from contextlib import contextmanager
import hashlib
from http.client import HTTPConnection
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
WP = '7.1.4'
JETPACK = '16.4'
JETPACK_SHA256 = '7252ef239f6763b6d09bdd5cbbaf6ed52e6e30044e1a48ae8fd10d16b075c9f2'
CACHE_HEADERS = ('set-cookie', 'cache-control', 'pragma')
UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36'


def require(ok, message):
    if not ok:
        raise ValueError(message)


def published_baseline(root):
    baseline = json.loads((root / 'tests/hosting/baseline.json').read_text())
    require(isinstance(baseline, dict) and re.fullmatch(r'v\d+\.\d+\.\d+', baseline.get('tag', ''))
            and re.fullmatch(r'[0-9a-f]{40}', baseline.get('commit', '')), 'Invalid published baseline pin')
    return baseline


def check_baseline(evidence, sha, root):
    baseline = published_baseline(root)
    base, head = evidence.get('base', {}), evidence.get('head', {})
    require(isinstance(base, dict) and isinstance(head, dict), 'Missing hosting package identities')
    require(evidence.get('baseline') == baseline['tag'] and base.get('commit') == baseline['commit'],
            'Hosting evidence does not use the published baseline')
    require(head.get('commit') == sha and sha != baseline['commit'], 'Hosting comparison must use distinct commits')
    old, new = base.get('version', ''), head.get('version', '')
    require(old == baseline['tag'][1:] and re.fullmatch(r'\d+\.\d+\.\d+', new), 'Invalid hosting package versions')
    require(tuple(map(int, new.split('.'))) > tuple(map(int, old.split('.'))), 'Hosting must test a version upgrade')


def check_page(headers, metrics):
    for name in headers:
        require(name.lower() not in CACHE_HEADERS, 'Anonymous HTML sent ' + name)
    require(metrics['writes'] == 0, f'Anonymous HTML wrote to MySQL: {metrics}')


def check_hits(hits, *, geoip):
    require(len(hits) == 8 and all(h['inserts'] == 1 and h['writes'] > 0 for h in hits),
            'Expected one pageview insert per separate tracking request')
    expected = [1] + [0] * 7 if geoip else [0] * 8
    require([h['geoip_writes'] for h in hits] == expected, f'Expected DB-IP writes {expected}')
    # Each new session may advance the atomic visit counter. No per-hit diagnostic/transient.
    require(all(h['option_writes'] <= 1 for h in hits[1:]), 'Extra tracking option writes')


def compare(before, after):
    for kind, count in [('html', 2), ('tracking', 8), ('report', 1), ('consented', 8)]:
        for arm in (before, after):
            require(len(arm.get(kind, [])) == count, 'Missing samples for ' + kind)
        for i, (old, new) in enumerate(zip(before[kind], after[kind])):
            for sample in (old, new):
                for key in ('queries', 'Rows_examined', 'Handler_read_key'):
                    require(sample.get(key, 0) > 0, f'Missing {kind} counter: {key}')
                sample['handler_reads'] = sum(v for k, v in sample.items() if k.startswith('Handler_read_'))
            # Internal review thresholds. Allow small plan differences, never new writes or disk spills.
            for key, allowance in [('writes', 0), ('option_writes', 0), ('Created_tmp_disk_tables', 0),
                                   ('queries', 2), ('Rows_examined', 20), ('handler_reads', 20)]:
                limit = old[key] + (max(allowance, old[key] // 10) if allowance else 0)
                require(new[key] <= limit, f'{kind} #{i+1} {key}: {old[key]} -> {new[key]} (limit {limit})')


def check_jetpack_state(state, mode):
    require(mode in ('offline', 'disconnected', 'synthetic_registration'), 'Unknown local Jetpack mode')
    expected = dict(version=JETPACK, offline=mode == 'offline', ready=mode == 'synthetic_registration',
                    registered=mode == 'synthetic_registration', user_connected=False, external_http_blocked=True)
    require(state == expected, f'Unexpected local Jetpack {mode} state: {state}')


def jetpack_lifecycle(arm, wp, site, directory, database, plugin, packages, verify, samples):
    """Restore one local snapshot for each mode; fake registration never verifies WordPress.com."""
    _, password, container = database
    name = 'tests_hosting_' + arm
    plugins = site / 'wp-content/plugins'
    if arm == 'head':
        wp('plugin', 'deactivate', plugin)
    wp('config', 'set', 'JETPACK_DEV_DEBUG', 'true', '--raw')
    wp('plugin', 'install', directory / 'jetpack.zip', '--activate')
    snapshot = run('docker', 'exec', container, 'mysqldump', '-uroot', '-p' + password,
                   '--single-transaction', '--no-tablespaces', '--skip-comments', '--hex-blob', name)
    samples['jetpack_local'] = dict(genuine_connected=False, cases={})
    for mode in ('offline', 'disconnected', 'synthetic_registration'):
        # Restore both files and data: each upgrade must start from the actual old installation.
        shutil.rmtree(plugins / plugin)
        run('unzip', '-q', packages[arm], '-d', plugins)
        run('docker', 'exec', '-i', container, 'mysql', '-uroot', '-p' + password, name, input=snapshot)
        wp('config', 'set', 'JETPACK_DEV_DEBUG', 'true' if mode == 'offline' else 'false', '--raw')
        if mode == 'synthetic_registration':
            wp('eval', 'Jetpack_Options::update_option("id", 123456); Jetpack_Options::update_option("blog_token", "fixture.local");')

        def state():
            result = json.loads(wp('eval', r"""
                echo wp_json_encode([
                    'version' => JETPACK__VERSION,
                    'offline' => (new \Automattic\Jetpack\Status())->is_offline_mode(),
                    'ready' => Jetpack::is_connection_ready(),
                    'registered' => (bool) Jetpack_Options::get_option('id'),
                    'user_connected' => Jetpack::connection()->has_connected_owner(),
                    'external_http_blocked' => defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL,
                ]);
            """))
            check_jetpack_state(result, mode)
            return result

        case = samples['jetpack_local']['cases'][mode] = dict(before=state())
        if arm == 'head':
            wp('plugin', 'activate', plugin)
        else:
            shutil.rmtree(plugins / plugin)
            run('unzip', '-q', packages['head'], '-d', plugins)
        verify()
        case['after'] = state()
    samples['jetpack'] = 'upgrade' if arm == 'base' else 'activation'


def run(*args, **kwargs):
    return subprocess.check_output(args, text=True, **kwargs).strip()


@contextmanager
def mysql():
    password = secrets.token_hex(16)
    container = run('docker', 'run', '--rm', '-d', '-p', '127.0.0.1::3306',
                    '-e', 'MYSQL_ROOT_PASSWORD=' + password, 'mysql:8.0')
    try:
        db = run('docker', 'port', container, '3306/tcp')
        require(re.fullmatch(r'127\.0\.0\.1:\d+', db), 'Expected a private database')
        for _ in range(90):
            try:
                run('docker', 'exec', container, 'mysql', '-h127.0.0.1', '-uroot', '-p' + password,
                    '-e', 'CREATE DATABASE tests_hosting_base; CREATE DATABASE tests_hosting_head;',
                    stderr=subprocess.DEVNULL)
                break
            except subprocess.CalledProcessError:
                time.sleep(1)
        else:
            raise RuntimeError('Disposable MySQL failed to start')
        yield db, password, container
    finally:
        subprocess.run(['docker', 'rm', '-f', '-v', container], check=True)


def measure(arm, directory, database, archive, samples):
    site = directory / arm / 'wordpress'
    shutil.copytree(directory / 'core', site)
    observer = site / 'wp-content/mu-plugins/observe.php'
    observer.parent.mkdir(exist_ok=True)
    shutil.copyfile(HERE / 'observe.php', observer)
    metrics = site.parent / 'metrics.json'

    def wp(*args, **kwargs):
        return run('wp', *args, cwd=site, **kwargs)

    def counters():
        data = json.loads(metrics.read_text())
        metrics.unlink()
        return data

    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    url = f'http://127.0.0.1:{port}'
    host, password, _ = database
    wp('config', 'create', '--dbname=tests_hosting_' + arm, '--dbuser=root', '--dbpass=' + password,
       '--dbhost=' + host, '--skip-salts', '--extra-php', input="""
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('SLIMSTAT_HOSTING_DISPOSABLE', true);
define('SAVEQUERIES', true);
""")
    wp('core', 'install', '--url=' + url, '--title=Hosting', '--admin_user=admin',
       '--admin_password=' + secrets.token_hex(16), '--admin_email=admin@example.invalid', '--skip-email')

    @contextmanager
    def serve():
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}'], cwd=site)
        try:
            for _ in range(100):
                require(server.poll() is None, 'PHP server failed to start')
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=1):
                        break
                except ConnectionRefusedError:
                    time.sleep(.05)
            else:
                raise RuntimeError('Disposable WordPress failed to start')
            yield
        finally:
            server.terminate()
            server.wait()

    def request(form=None, cookie=None):
        metrics.unlink(missing_ok=True)
        client = HTTPConnection('127.0.0.1', port, timeout=30)
        try:
            headers = {'User-Agent': UA}
            path = '/'
            if form:
                path = '/wp-admin/admin-ajax.php'
                headers['Content-Type'] = 'application/x-www-form-urlencoded'
            elif cookie:
                path = '/wp-admin/plugins.php'
            if cookie:
                headers['Cookie'] = cookie
            client.request('POST' if form else 'GET', path, urlencode(form) if form else None, headers)
            response = client.getresponse()
            body = response.read().decode()
            require(response.status == 200 and 'Fatal error' not in body, f'HTTP {response.status} for {arm} {path}')
            return response.headers, body, counters() if form or not cookie else None
        finally:
            client.close()

    def track(kind, ci, *, geoip, cookie=None):
        for i in range(8):
            resource = urlsafe_b64encode(f'{url}/?hosting={kind}-{i}'.encode()).decode().rstrip('=')
            _, reply, data = request({'action': 'slimtrack', 'res': resource, 'ci': ci}, cookie=cookie)
            samples[kind].append(data)
            require(re.fullmatch(r'[1-9]\d*\.[0-9a-f]{64}', reply.strip()), 'Tracker did not accept pageview')
            if i < 7:
                time.sleep(1.05)  # A same-second retry can hide a timestamp rewrite (#430).
        check_hits(samples[kind], geoip=geoip)

    with serve():
        # Populate core theme caches before activation. Never discard the first SlimStat render.
        control, _, _ = request()
        require('Set-Cookie' not in control and 'Cache-Control' not in control, 'Uncacheable WordPress control')
        wp('plugin', 'install', archive, '--activate')

        for _ in range(2):
            headers, html, data = request()
            data['headers'] = [h for h in headers if h.lower() in CACHE_HEADERS]
            samples['html'].append(data)
            if arm == 'head':
                check_page(headers, data)
            match = re.search(r'var SlimStatParams\s*=\s*(\{.*?\});', html)
            params = json.loads(match[1]) if match else {}
            require(params.get('transport') == 'ajax' and params.get('ci') and not params.get('id')
                    and params['ajaxurl'] in ('/wp-admin/admin-ajax.php', url + '/wp-admin/admin-ajax.php')
                    and 'wp-slimstat.min.js' in html,
                    'Missing default client tracker')
        # Older stable tags permitted GeoIP by default. Fresh installs now require consent.
        if arm == 'head':
            require(params['gdpr_enabled'] == 'on', 'Fresh installs must require consent for identifiers')
        track('tracking', params['ci'], geoip=params['gdpr_enabled'] == 'off')
        # Exercise normal CLI maintenance after the uninterrupted public visit.
        scheduled = wp('eval', """
            $next = wp_next_scheduled('wp_slimstat_update_geoip_database');
            if (!WP_DEBUG && wp_slimstat::$settings['slimstat_debug'] !== 'on'
                && get_option('slimstat_options')['_migration_5460'] === SLIMSTAT_ANALYTICS_VERSION
                && get_option('slimstat_daily_salt') && has_action('slimstat_daily_cron_hook')
                && $next && $next <= time() + 120 && wp_next_scheduled('slimstat_daily_cron_hook')
                && wp_next_scheduled('slimstat_notifications_cron_hook')) { echo 'scheduled'; }
        """)
        require(scheduled == 'scheduled', 'Default cron bootstrap or debug settings changed')

    require(wp('eval-file', HERE / 'seed-live.php') == 'seeded', 'Live report fixture failed')
    metrics.unlink(missing_ok=True)
    counts = wp('--user=admin', 'eval', r"""
        $report = new \SlimStat\Reports\Types\Analytics\LiveAnalyticsReport();
        echo wp_json_encode($report->get_all_live_counts());
    """)
    samples['report'].append(counters())
    require(json.loads(counts) == {'users': 2, 'pages': 2, 'countries': 2}, 'Live report answers changed: ' + counts)

    # Exercise the missing-file path under the same explicit consent on both versions.
    wp('eval', """
        update_option('slimstat_options', array_merge(get_option('slimstat_options'), [
            'gdpr_enabled' => 'on', 'consent_integration' => 'slimstat_banner',
            'use_slimstat_banner' => 'on', 'set_tracker_cookie' => 'on',
        ]));
        delete_option('slimstat_geoip_error');
    """)
    with serve():
        track('consented', params['ci'], geoip=True, cookie='slimstat_gdpr_consent=accepted')
    require(wp('eval', """global $wpdb; echo $wpdb->get_var("SELECT COUNT(DISTINCT resource)
        FROM wp_slim_stats WHERE resource LIKE '%hosting=consented-%'");""") == '8',
        'Expected eight distinct consented pageviews')

    # Local Jetpack behavior is separate from the external connected-site release gate.
    observer.unlink()
    def verify_jetpack_lifecycle():
        # Visit a real admin screen as the disposable site owner to trigger admin_init.
        cookie = wp('--skip-plugins', '--user=admin', 'eval', """
            echo AUTH_COOKIE . '=' . wp_generate_auth_cookie(get_current_user_id(), time() + 120);
        """)
        with serve():
            _, body, _ = request(cookie=cookie)
            require('wp-slimstat/wp-slimstat.php' in body, 'Admin plugin list failed')
        require(wp('eval', """
            if (did_action('init') && class_exists('wp_slimstat')
                && get_option('slimstat_options')['version'] === SLIMSTAT_ANALYTICS_VERSION) { echo 'ready'; }
        """) == 'ready', 'SlimStat failed after activation/update')
    jetpack_lifecycle(arm, wp, site, directory, database, 'wp-slimstat',
                      {key: directory / (key + '.zip') for key in ('base', 'head')},
                      verify_jetpack_lifecycle, samples)


def main():
    os.chdir(ROOT)
    output = ROOT / 'tests/perf/results/hosting.json'
    output.parent.mkdir(parents=True, exist_ok=True)
    evidence = dict(wordpress=WP, jetpack=JETPACK, jetpack_sha256=JETPACK_SHA256,
                    genuine_connected=False, passed=False)
    try:
        require(not run('git', 'status', '--porcelain'), 'Commit the candidate first. ZIPs contain committed files only.')
        baseline = published_baseline(ROOT)
        stable = baseline['tag']
        base = run('git', 'rev-parse', stable + '^{commit}')
        head = run('git', 'rev-parse', 'HEAD')
        require(base == baseline['commit'] and base != head, 'Published baseline moved or equals the candidate')
        evidence.update(baseline=stable, php=run('php', '-r', 'echo PHP_VERSION;'))
        with tempfile.TemporaryDirectory(prefix='slimstat-hosting-') as name:
            directory = Path(name)
            for arm, ref in [('base', base), ('head', head)]:
                archive = directory / (arm + '.zip')
                subprocess.run(['bash', 'tests/docker/build-free.sh', ref], check=True,
                               env=dict(os.environ, FREE_ZIP_OUT=str(archive), WPSS_FREE_BUILD_DIR=str(directory / 'build')))
                version = re.search(r'^ \* Version:\s*(\S+)', run('git', 'show', ref + ':wp-slimstat.php'), re.M)
                require(version, 'Missing package version at ' + ref)
                evidence[arm] = dict(commit=Path(str(archive) + '.ref').read_text().strip(), version=version[1],
                                     sha256=Path(str(archive) + '.sha256').read_text().strip(),
                                     html=[], tracking=[], report=[], consented=[])
            check_baseline(evidence, head, ROOT)
            run('wp', 'core', 'download', '--version=' + WP, '--path=' + str(directory / 'core'), cwd=directory)
            jetpack = directory / 'jetpack.zip'
            run('curl', '-fsSL', '--retry', '3', 'https://downloads.wordpress.org/plugin/jetpack.' + JETPACK + '.zip', '-o', jetpack)
            require(hashlib.sha256(jetpack.read_bytes()).hexdigest() == JETPACK_SHA256, 'Unexpected Jetpack archive')
            with mysql() as database:
                for arm in ('base', 'head'):
                    measure(arm, directory, database, directory / (arm + '.zip'), evidence[arm])
            compare(evidence['base'], evidence['head'])
            evidence['passed'] = True
    finally:
        output.write_text(json.dumps(evidence, indent=2) + '\n')
        print('Hosting evidence:', output)
    print('PASS: anonymous HTML, tracking, live report, local Jetpack activation and upgrade against ' + stable)
    print('NOT VERIFIED: genuine WordPress.com connection and remote Jetpack services')


if __name__ == '__main__':
    main()
