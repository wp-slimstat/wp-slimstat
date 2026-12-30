"""Publish a Playwright census without diagnostic text, metadata or binary attachments.

Raw HTML, blobs, traces, images, videos and server logs remain local diagnostics.
Only this generated JSON is eligible for the public CI upload.
"""
import json
from pathlib import Path
import subprocess
import sys

# The companion Pro repository uses this same publication policy from its own cwd.
ROOT = Path.cwd()
OUTCOMES = ('expected', 'unexpected', 'flaky', 'skipped')
STATUSES = ('passed', 'failed', 'timedOut', 'skipped', 'interrupted')


def number(value):
    if isinstance(value, bool) or not isinstance(value, (int, float)) or value < 0:
        raise ValueError('invalid numeric result')
    return value


def census(report):
    tracked = set(subprocess.check_output(['git', '-C', str(ROOT), 'ls-files', 'tests/e2e', 'tests/forms'], text=True).splitlines())
    data = {'counts': dict.fromkeys(OUTCOMES, 0), 'errors': len(report.get('errors', [])), 'tests': []}

    def walk(suites):
        for suite in suites:
            walk(suite.get('suites', []))
            for spec in suite.get('specs', []):
                name = spec['file']
                candidates = [name, 'tests/e2e/' + name, 'tests/forms/' + name]
                files = [path for path in candidates if path in tracked and path.endswith('.spec.ts')]
                if len(files) != 1:
                    raise ValueError('result does not identify a tracked test')
                for test in spec['tests']:
                    outcome = test['status']
                    if outcome not in OUTCOMES or test['expectedStatus'] not in STATUSES:
                        raise ValueError('invalid test outcome')
                    results = []
                    for result in test['results']:
                        if result['status'] not in STATUSES:
                            raise ValueError('invalid attempt status')
                        results.append({'status': result['status'], 'retry': number(result['retry']),
                                        'duration': number(result['duration']), 'errors': len(result.get('errors', []))})
                    if not results:
                        raise ValueError('missing attempt evidence')
                    data['counts'][outcome] += 1
                    data['tests'].append({'file': files[0], 'line': number(spec['line']),
                        'column': number(spec['column']), 'status': outcome,
                        'expectedStatus': test['expectedStatus'], 'results': results})
    walk(report['suites'])
    if not data['tests']:
        raise ValueError('no tests were recorded')
    return data


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit('Usage: public-artifacts.py INPUT.json OUTPUT.json')
    source, output = map(Path, sys.argv[1:])
    try:
        if source.resolve() == output.resolve():
            raise ValueError('input and output must differ')
        output.unlink(missing_ok=True)
        result = census(json.loads(source.read_text()))
        output.parent.mkdir(parents=True, exist_ok=True)
        output.write_text(json.dumps(result, indent=2, allow_nan=False) + '\n')
    except (ValueError, KeyError, TypeError, AttributeError, OSError, subprocess.SubprocessError):
        # Never echo exception messages, input paths or diagnostic payloads into public logs.
        sys.exit('FAIL: missing or invalid test evidence; no public artifact created')
    print('PASS: public test census created without diagnostic payloads')
