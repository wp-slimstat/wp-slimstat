"""Compare report-answers.php logs; require positive coverage of compact fixture gaps."""
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'docker'))
from answers_population import comparable_keys

REQUIRED = {
    'get_top_outbound', 'recent_user_pinned', 'top_user_pinned',
    'slim_p4_01_recent_outbound', 'slim_p4_04_recent_feeds',
    'slim_p4_05_recent_not_found', 'slim_p4_06_recent_internal_searches',
    'slim_p4_07_top_categories', 'slim_p4_09_top_downloads',
    'slim_p4_13_top_internal_searches', 'slim_p4_152_recent_tags',
    'slim_p4_15_recent_categories', 'slim_p4_16_top_not_found',
    'slim_p4_19_top_tags', 'slim_p4_20_recent_downloads',
}


def read(path):
    records = {}
    for line in Path(path).read_text().splitlines():
        if line.startswith('SLIMSTAT-'):
            name, value = line.split(' ', 1)
            if name in records:
                raise ValueError('Duplicate record: ' + name)
            records[name] = json.loads(value)
    answers = records['SLIMSTAT-ANSWERS']
    primary = {k: answers[k] for k in comparable_keys(answers, answers)}
    surfaces = records['SLIMSTAT-CAPS']['_arm_surfaces']
    statuses = records['SLIMSTAT-CAPS']['_arm_status']
    if len(primary) != 23 or len(surfaces) != 64:
        raise ValueError('Incomplete report inventory')
    if set(statuses) != set(primary) - {'window_start', 'window_end'}:
        raise ValueError('Incomplete primary report classifications')
    for name in REQUIRED:
        result = surfaces[name]
        if result['class'] != 'ok' or result['value'] in (None, [], {}, '', 0):
            raise ValueError('Missing non-empty coverage: ' + name)
    for name, result in surfaces.items():
        allowed = {'unsupported'} if name == 'count_exit_pages' else {'ok', 'zero'}
        if result['class'] not in allowed:
            raise ValueError('Unqualified report: ' + name + ': ' + result['class'])
    if any(v['class'] not in {'ok', 'zero'} for v in statuses.values()):
        raise ValueError('Unqualified primary report')
    return ({k: (statuses[k]['class'] if k in statuses else None, v)
             for k, v in primary.items()},
            {k: (v['class'], v['value']) for k, v in surfaces.items()})


def compare(baseline, candidate):
    before, after = map(read, (baseline, candidate))
    for old, new in zip(before, after):
        if old.keys() != new.keys():
            raise ValueError('Report inventory differs')
        changed = [key for key in old if old[key] != new[key]]
        if changed:
            raise ValueError('Report results differ: ' + ', '.join(changed))


def selftest():
    from copy import deepcopy
    from tempfile import TemporaryDirectory

    primary = {f'report_{i}': 1 for i in range(21)}
    surfaces = {name: {'class': 'ok', 'value': [1]} for name in REQUIRED}
    surfaces.update({f'surface_{i}': {'class': 'ok', 'value': [1]}
                     for i in range(48)})
    surfaces['count_exit_pages'] = {'class': 'unsupported', 'value': None}
    records = {
        'SLIMSTAT-ANSWERS': dict(primary, window_start=1, window_end=2),
        'SLIMSTAT-CAPS': {
            '_arm_status': {name: {'class': 'ok'} for name in primary},
            '_arm_surfaces': surfaces,
        },
    }

    def serialize(value):
        return ''.join(k + ' ' + json.dumps(v) + '\n' for k, v in value.items())

    with TemporaryDirectory(prefix='slimstat-report-coverage-') as directory:
        baseline, candidate = [Path(directory) / name for name in ('baseline', 'candidate')]
        baseline.write_text(serialize(records))
        candidate.write_text(serialize(records))
        compare(baseline, candidate)
        for case in ('empty', 'error', 'changed', 'missing', 'classification', 'duplicate'):
            bad = deepcopy(records)
            result = bad['SLIMSTAT-CAPS']['_arm_surfaces']['get_top_outbound']
            if case == 'empty':
                result.update({'class': 'empty', 'value': []})
            elif case == 'error':
                bad['SLIMSTAT-CAPS']['_arm_status']['report_0']['class'] = 'error'
            elif case == 'changed':
                result['value'] = [2]
            elif case == 'missing':
                del bad['SLIMSTAT-CAPS']['_arm_surfaces']['get_top_outbound']
            elif case == 'classification':
                del bad['SLIMSTAT-CAPS']['_arm_status']['report_0']
            candidate.write_text(serialize(bad) * (2 if case == 'duplicate' else 1))
            try:
                compare(baseline, candidate)
            except (ValueError, KeyError):
                continue
            raise ValueError('Negative control accepted: ' + case)
    print('PASS: report coverage accepts matching populated reports and rejects six invalid captures')


def main():
    if sys.argv[1:] == ['--selftest']:
        selftest()
        return
    if len(sys.argv) != 3:
        raise ValueError('Usage: report-coverage.py baseline.log candidate.log | --selftest')
    compare(*sys.argv[1:])
    print('PASS: 23 primary and 64 extended entries agree; all 15 fixture gaps have data; '
          'historical count_exit_pages remains explicitly unsupported')


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError) as exc:
        sys.exit(str(exc))
