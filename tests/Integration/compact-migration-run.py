#!/usr/bin/env python3
"""Run the storage conversion tests on database servers of their own, then remove those.

    python3 compact-migration-run.py [mysql image] [script name, ...]

Never attaches to an existing database or container. The servers run side by side.
"""
import concurrent.futures, json, os, pathlib, secrets, subprocess, sys, time
HERE = pathlib.Path(__file__).resolve().parent
IMAGE = sys.argv[1] if len(sys.argv) > 1 else 'mysql:8.0.46'
ONLY = sys.argv[2:]
SERVERS = [
    ([], [], [['mysql'], ['driver'], ['protocol'], ['hosts', 'account']]),
    ([], [], [['slimstat']]),
    ([], [], [['traffic']]),
    ([], ['--innodb-page-size=4096'], [['hosts', 'no-compression']]),
    (['--tmpfs', '/var/lib/mysql:size=320m'], ['--skip-log-bin', '--innodb-redo-log-capacity=16777216'], [['hosts', 'full-disk']]),
]


def serve(server):
    """Results of one server's scripts, as (name, exit code, output) rows."""
    docker, mysqld, scripts = server
    scripts = [s for s in scripts if not ONLY or s[-1] in ONLY]
    if not scripts:
        return []
    name = 'slimcompact-test-' + secrets.token_hex(6)
    client = ['docker', 'exec', name, 'mysql', '-h127.0.0.1', '-uroot', '-pdisposable', '-e']
    try:
        subprocess.run(['docker', 'run', '-d', '--name', name, '--label', 'slimstat.disposable=compact-migration',
                        '--memory=768m', '--cpus=2', '-p', '127.0.0.1::3306', '-e', 'MYSQL_ROOT_PASSWORD=disposable',
                        *docker, IMAGE, '--innodb-buffer-pool-size=134217728', '--performance-schema=OFF', *mysqld],
                       check=True, stdout=subprocess.DEVNULL)
        for _ in range(180):
            # The image first starts a server without a network port; only the real one answers here.
            if not subprocess.run([*client, 'SELECT 1'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
                break
            time.sleep(1)
        else:
            raise RuntimeError('Disposable MySQL failed to start')
        port = json.loads(subprocess.check_output(['docker', 'inspect', name]))[0]['NetworkSettings']['Ports']['3306/tcp'][0]['HostPort']
        rows = []
        for script, *case in scripts:
            database = 'compact_test_' + secrets.token_hex(6)
            subprocess.run([*client, 'CREATE DATABASE ' + database], check=True, stderr=subprocess.DEVNULL)
            env = dict(os.environ, SLIMSTAT_COMPACT_DISPOSABLE='1', SLIMSTAT_COMPACT_DATABASE=database, SLIMSTAT_COMPACT_PORT=port,
                       **({'SLIMSTAT_COMPACT_DF': f'docker exec {name} df -Pk /var/lib/mysql'} if case == ['full-disk'] else {}))
            done = subprocess.run(['php', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'memory_limit=512M', str(HERE / f'compact-migration-{script}.php'), *case],
                                  env=env, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=600)
            rows.append((' '.join([script, *case]), done.returncode, done.stdout))
        return rows
    finally:
        subprocess.run(['docker', 'rm', '-f', '-v', name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


with concurrent.futures.ThreadPoolExecutor(len(SERVERS)) as pool:
    results = [row for rows in pool.map(serve, SERVERS) for row in rows]
for script, code, output in results:
    print(output.strip() if code == 0 and output.startswith('PASS') else f'FAILED {script} (exit {code})\n{output.strip()}')
sys.exit(not results or any(code or not output.startswith('PASS') for _, code, output in results))
