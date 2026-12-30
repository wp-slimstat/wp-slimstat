"""Exercise the publication boundary with synthetic, deliberately sensitive diagnostics."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCANNER = ROOT / 'tests/public-results-test.php'
BUILDER = ROOT / 'tests/public-artifacts.py'

with tempfile.TemporaryDirectory() as folder:
    work = Path(folder)
    for path in [work / 'missing', work / 'empty', work / 'binary']:
        if path.name != 'missing':
            path.mkdir()
        if path.name == 'binary':
            (path / 'trace.zip').write_bytes(b'PK\x03\x04')
        run = subprocess.run(['php', str(SCANNER), str(path)], capture_output=True)
        assert run.returncode != 0, 'Missing, empty or uninspected artifacts must fail'
    (work / 'safe.json').write_text('{"status":"pass"}')
    assert subprocess.run(['php', str(SCANNER), str(work / 'safe.json')], capture_output=True).returncode == 0
    sensitive = 'PP' + '-' + str(99123)
    (work / 'unsafe.json').write_text(json.dumps({'detail': sensitive}))
    run = subprocess.run(['php', str(SCANNER), str(work / 'unsafe.json')], capture_output=True, text=True)
    assert run.returncode != 0 and sensitive not in run.stdout + run.stderr
    report = {'suites': [{'specs': [{'file': 'privacy-audit.spec.ts', 'line': 12, 'column': 1,
        'title': sensitive, 'tests': [{'status': 'unexpected', 'expectedStatus': 'passed',
        'projectName': sensitive, 'results': [{'status': 'failed', 'retry': 0, 'duration': 17,
        'stdout': [{'text': sensitive}], 'errors': [{'message': sensitive}],
        'attachments': [{'body': sensitive, 'path': 'trace.zip'}]}]}]}]}],
        'errors': [{'message': sensitive}], 'config': {'metadata': sensitive}}
    source, output = work / 'raw.json', work / 'public.json'
    source.write_text(json.dumps(report))
    run = subprocess.run([sys.executable, str(BUILDER), str(source), str(output)], capture_output=True, text=True)
    assert run.returncode == 0, run.stderr
    text = output.read_text()
    assert sensitive not in text and 'attachments' not in text and 'stdout' not in text
    data = json.loads(text)
    assert data['counts'] == {'expected': 0, 'unexpected': 1, 'flaky': 0, 'skipped': 0}
    assert data['errors'] == 1 and data['tests'][0]['results'][0]['errors'] == 1
    assert subprocess.run(['php', str(SCANNER), str(output)], capture_output=True).returncode == 0
    for invalid in [{}, {'suites': []}, {'suites': [sensitive]}, {'suites': [{'specs': [{'file': sensitive, 'tests': [{}]}]}]}]:
        source.write_text(json.dumps(invalid))
        run = subprocess.run([sys.executable, str(BUILDER), str(source), str(output)], capture_output=True, text=True)
        assert run.returncode != 0 and not output.exists(), 'Invalid or absent evidence must not leave a publishable result'
        assert sensitive not in run.stdout + run.stderr
print('PASS: artifact publication rejects absent/uninspected inputs and excludes diagnostic payloads')
