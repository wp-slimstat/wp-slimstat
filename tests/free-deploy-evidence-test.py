#!/usr/bin/env python3
"""Fake transport only: malformed or unqualified existing GitHub receipts never upload."""
from copy import deepcopy
from datetime import datetime, timezone
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[1]
module = importlib.util.spec_from_file_location('qualify_deploy', root / '.github/qualify-deploy.py')
qualifier = importlib.util.module_from_spec(module)
module.loader.exec_module(qualifier)
now = datetime(2026, 9, 7, 20, tzinfo=timezone.utc)
sha = 'a' * 40
expected = subprocess.check_output(['bash', str(root / '.github/expected-lanes.sh')], text=True).splitlines()
assert expected, 'Existing expected-lane format is empty'
run = {'id': 42, 'head_sha': sha, 'event': 'push', 'status': 'completed', 'conclusion': 'success', 'updated_at': '2026-09-07T19:00:00Z'}
jobs = [{'name': name, 'run_id': 42, 'head_sha': sha, 'status': 'completed', 'conclusion': 'success', 'completed_at': '2026-09-07T18:59:00Z'} for name in expected]
hosting = expected.index('Hosting compatibility')
jobs[hosting]['steps'] = [{'name': name, 'status': 'completed', 'conclusion': 'success'}
                          for name in ('Run hosting checks', 'Upload hosting evidence')]
pages = [{'total_count': len(jobs), 'jobs': jobs}]
baseline = json.loads((root / 'tests/hosting/baseline.json').read_text())
hosting_evidence = {'passed': True, 'baseline': baseline['tag'],
                    'base': {'commit': baseline['commit'], 'version': baseline['tag'][1:]},
                    'head': {'commit': sha, 'version': '6.1.6'}}
checks = 0

def rehearsal(label, run_value, pages_value, expected_value=expected, valid=False, artifact=hosting_evidence):
    global checks
    uploads = []
    try:
        qualifier.qualify(run_value, pages_value, expected_value, sha, now, hosting=artifact)
        uploads.append('fake-only upload')
    except (ValueError, TypeError):
        pass
    assert len(uploads) == (1 if valid else 0), label
    checks += 1

rehearsal('baseline', run, pages, valid=True)
for invalid in [None, {}, dict(hosting_evidence, passed=False), dict(hosting_evidence, baseline='v6.1.4'),
                dict(hosting_evidence, base={'commit': sha, 'version': '6.1.5'}),
                dict(hosting_evidence, base={'commit': 'b' * 40, 'version': '6.1.4'}),
                dict(hosting_evidence, head={'commit': 'b' * 40, 'version': '6.1.5'}),
                dict(hosting_evidence, head={'commit': sha, 'version': '6.1.4'}),
                dict(hosting_evidence, head={'commit': sha, 'version': baseline['tag'][1:]}),
                dict(hosting_evidence, base={'commit': baseline['commit'], 'version': '6.1.3'}),
                dict(hosting_evidence, base=None), dict(hosting_evidence, head=None)]:
    rehearsal('missing/mismatched/same-version hosting artifact', run, pages, artifact=invalid)

rehearsal('hosting removed from expected lanes', run, pages, [n for n in expected if n != 'Hosting compatibility'])
bad = deepcopy(pages)
del bad[0]['jobs'][hosting]['steps']
rehearsal('no hosting steps', run, bad)
for i in range(2):
    for result in ('skipped', 'failure', 'absent', 'duplicate'):
        bad = deepcopy(pages)
        steps = bad[0]['jobs'][hosting]['steps']
        if result == 'absent':
            steps.pop(i)
        elif result == 'duplicate':
            steps.append(steps[i])
        else:
            steps[i]['conclusion'] = result
        rehearsal('hosting step ' + result, run, bad)
for result in ('skipped', 'failure', 'absent'):
    bad = deepcopy(pages)
    if result == 'absent':
        bad[0]['jobs'].pop(hosting)
        bad[0]['total_count'] -= 1
    else:
        bad[0]['jobs'][hosting]['conclusion'] = result
    rehearsal('hosting ' + result, run, bad)
rehearsal('missing run', None, pages)
rehearsal('missing jobs', run, [])
rehearsal('missing expectations', run, pages, [])
rehearsal('duplicate expectations', run, pages, expected + expected[:1])
for field, value in [('head_sha', 'b' * 40), ('event', 'pull_request'), ('status', 'in_progress'), ('conclusion', 'failure'), ('id', None), ('updated_at', '2026-08-01T00:00:00Z'), ('updated_at', '2026-09-08T00:00:00Z'), ('updated_at', 'broken')]:
    bad = dict(run, **{field: value})
    rehearsal('run ' + field + ':' + str(value), bad, pages)
for field, value in [('head_sha', 'b' * 40), ('run_id', 43), ('status', 'in_progress'), ('conclusion', 'failure'), ('conclusion', 'skipped'), ('completed_at', '2026-08-01T00:00:00Z'), ('completed_at', None)]:
    bad = deepcopy(pages)
    bad[0]['jobs'][0][field] = value
    rehearsal('job ' + field + ':' + str(value), run, bad)
bad = deepcopy(pages)
bad[0]['jobs'].pop()
rehearsal('truncated page', run, bad)
bad[0]['total_count'] -= 1
rehearsal('missing required lane', run, bad)
bad = deepcopy(pages)
bad[0]['jobs'].append(deepcopy(jobs[0]))
bad[0]['total_count'] += 1
rehearsal('duplicate lane', run, bad)
rehearsal('malformed page', run, [None])
# A genuine multi-page response is accepted only when its declared total is complete.
mid = len(jobs) // 2
split = [{'total_count': len(jobs), 'jobs': jobs[:mid]}, {'total_count': len(jobs), 'jobs': jobs[mid:]}]
rehearsal('complete pagination', run, split, valid=True)
split[1]['total_count'] += 1
rehearsal('inconsistent page total', run, split)
with tempfile.TemporaryDirectory(prefix='free-deploy-json-red-') as temporary:
    directory = Path(temporary)
    (directory / 'run.json').write_text('{"id":')
    (directory / 'jobs.json').write_text(json.dumps(pages))
    (directory / 'expected.txt').write_text('\n'.join(expected) + '\n')
    (directory / 'hosting.json').write_text(json.dumps(hosting_evidence))
    result = subprocess.run([sys.executable, str(root / '.github/qualify-deploy.py'), '--sha', sha, '--run', str(directory / 'run.json'), '--jobs', str(directory / 'jobs.json'), '--expected', str(directory / 'expected.txt'), '--hosting', str(directory / 'hosting.json')], capture_output=True, text=True)
    assert result.returncode != 0 and 'deploy refused' in result.stderr, 'truncated JSON accepted'
    checks += 1
print(f'PASS: {checks} fake-transport cases; missing/stale/mismatched/failed/incomplete evidence refuses upload')
