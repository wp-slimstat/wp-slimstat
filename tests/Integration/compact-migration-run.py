#!/usr/bin/env python3
"""Small isolated correctness fixture; never attaches to an existing DB/container."""
import json, os, pathlib, secrets, subprocess, time
root = pathlib.Path(__file__).resolve().parents[2]
label = secrets.token_hex(6)
name = 'slimcompact-test-' + label
database = 'compact_test_' + label
def run(*args, **kw):
    return subprocess.run(args, check=True, text=True, **kw)
created = False
try:
    run('docker', 'run', '-d', '--name', name, '--label', 'slimstat.disposable=compact-migration', '--label', 'slimstat.run='+label,
        '--memory=512m', '--cpus=1', '-p', '127.0.0.1::3306', '-e', 'MYSQL_ROOT_PASSWORD=disposable', '-e', 'MYSQL_DATABASE='+database,
        'mysql:8.0.46', '--innodb-buffer-pool-size=134217728', '--performance-schema=OFF')
    created = True
    for _ in range(180):
        p = subprocess.run(['docker','exec',name,'mysqladmin','-h127.0.0.1','-uroot','-pdisposable','ping'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        if p.returncode == 0: break
        time.sleep(1)
    else: raise RuntimeError('Disposable MySQL failed to start')
    port = json.loads(subprocess.check_output(['docker','inspect',name],text=True))[0]['NetworkSettings']['Ports']['3306/tcp'][0]['HostPort']
    env = dict(os.environ, SLIMSTAT_COMPACT_DISPOSABLE='1', SLIMSTAT_COMPACT_DATABASE=database, SLIMSTAT_COMPACT_PORT=port)
    run('php',str(root/'tests/Integration/compact-migration-mysql.php'),env=env)
    run('php',str(root/'tests/Integration/compact-migration-driver.php'),env=env)
    run('php',str(root/'tests/Integration/compact-migration-protocol.php'),env=env)
    run('php',str(root/'tests/Integration/compact-migration-slimstat.php'),env=env)
finally:
    if created: run('docker','rm','-f','-v',name)
