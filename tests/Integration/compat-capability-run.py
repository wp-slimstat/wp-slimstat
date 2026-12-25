#!/usr/bin/env python3
"""Run compat-capability.php on a database server of its own, then remove that server.

    python3 compat-capability-run.py IMAGE CASE [mysqld option, ...]
    python3 compat-capability-run.py mysql:8.4 mysql8
    python3 compat-capability-run.py mysql:8.0 page-large --innodb-page-size=65536
    python3 compat-capability-run.py mariadb:10.6.5 unsupported

Never attaches to an existing database or container. One server at a time.
SLIMSTAT_COMPAT_PREFIX names the container, SLIMSTAT_COMPAT_DOCKER adds docker run options
(for example "--label owner=x --network x-net").
"""
import json, os, pathlib, secrets, shlex, subprocess, sys, time
HERE = pathlib.Path(__file__).resolve().parent
if len(sys.argv) < 3:
    sys.exit(__doc__)
IMAGE, CASE, MYSQLD = sys.argv[1], sys.argv[2], sys.argv[3:]
name = os.environ.get('SLIMSTAT_COMPAT_PREFIX', 'slimcompat-test-') + secrets.token_hex(6)
try:
    subprocess.run(['docker', 'run', '-d', '--name', name, '--label', 'slimstat.disposable=compat-capability',
                    *shlex.split(os.environ.get('SLIMSTAT_COMPAT_DOCKER', '')),
                    '--memory=768m', '--cpus=2', '-p', '127.0.0.1::3306', '-e', 'MYSQL_ROOT_PASSWORD=disposable',
                    '-e', 'MARIADB_ROOT_PASSWORD=disposable',
                    IMAGE, '--innodb-buffer-pool-size=134217728', '--performance-schema=OFF', *MYSQLD],
                   check=True, stdout=subprocess.DEVNULL)
    client = None
    for _ in range(300):
        # The image first starts a server without a network port; only the real one answers here.
        for program in ('mysql', 'mariadb'):
            command = ['docker', 'exec', name, program, '-h127.0.0.1', '-uroot', '-pdisposable', '-e']
            if not subprocess.run([*command, 'SELECT 1'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
                client = command
                break
        if client:
            break
        time.sleep(1)
    else:
        sys.exit('FAILED: disposable server did not start\n' + subprocess.run(['docker', 'logs', '--tail', '30', name], capture_output=True, text=True).stderr)
    port = json.loads(subprocess.check_output(['docker', 'inspect', name]))[0]['NetworkSettings']['Ports']['3306/tcp'][0]['HostPort']
    version = subprocess.check_output([*client, 'SELECT VERSION()', '-N'], stderr=subprocess.DEVNULL, text=True).strip()
    database = 'compact_test_' + secrets.token_hex(6)
    subprocess.run([*client, 'CREATE DATABASE ' + database], check=True, stderr=subprocess.DEVNULL)
    env = dict(os.environ, SLIMSTAT_COMPACT_DISPOSABLE='1', SLIMSTAT_COMPACT_DATABASE=database, SLIMSTAT_COMPACT_PORT=port)
    done = subprocess.run(['php', '-d', 'display_errors=stderr', '-d', 'log_errors=0', str(HERE / 'compat-capability.php'), CASE],
                          env=env, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=600)
    ok = done.returncode == 0 and done.stdout.startswith('PASS')
    print(f"{'PASS' if ok else 'FAILED'} {IMAGE} ({version}) {CASE} {' '.join(MYSQLD)}".rstrip() + ('' if ok else '\n' + done.stdout.strip()))
    sys.exit(not ok)
finally:
    subprocess.run(['docker', 'rm', '-f', '-v', name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
