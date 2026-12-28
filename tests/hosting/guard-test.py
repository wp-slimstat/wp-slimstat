"""Required failures for the hosting gate, independent of Docker and WordPress."""
from copy import deepcopy
import unittest
import json
import os
from pathlib import Path
import tempfile
from unittest.mock import patch
import guard

from guard import check_page, compare, check_hits


class HostingTest(unittest.TestCase):
    def setUp(self):
        page = dict(writes=0, option_writes=0, geoip_writes=0, inserts=0, queries=20,
                    Handler_read_key=42, Handler_read_next=24, Rows_examined=100, Created_tmp_disk_tables=0)
        hit = dict(page, inserts=1, writes=2, option_writes=1)
        self.samples = dict(html=[page, page], tracking=[hit] * 8, report=[page],
                            consented=[dict(hit, geoip_writes=1, option_writes=2, writes=3)] + [hit] * 7)

    def test_release_tag_cannot_replace_the_published_baseline(self):
        candidate = 'a' * 40
        pinned = json.loads((Path(__file__).parent / 'baseline.json').read_text())
        resolved = pinned['commit']
        calls = []
        class StopBeforeBuild(Exception):
            pass
        def command(*args):
            if args == ('git', 'status', '--porcelain'):
                return ''
            if args == ('git', 'tag', '--sort=-version:refname'):
                return 'v6.1.5\nv6.1.4'
            if args[:2] == ('git', 'rev-parse'):
                return resolved if args[-1] == pinned['tag'] + '^{commit}' else candidate
            if args[:2] == ('git', 'show'):
                return ' * Version: 6.1.4' if args[-1].startswith(pinned['commit']) else ' * Version: 6.1.5'
            if args[:2] == ('php', '-r'):
                return '8.2.29'
            raise AssertionError(args)
        def stop_build(args, **kwargs):
            calls.append(args)
            raise StopBeforeBuild()
        original = Path.cwd()
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            (root / 'tests/hosting').mkdir(parents=True)
            (root / 'tests/hosting/baseline.json').write_text(json.dumps(pinned))
            try:
                with patch.object(guard, 'ROOT', root), patch.object(guard, 'run', side_effect=command), patch.object(guard.subprocess, 'run', side_effect=stop_build):
                    with self.assertRaises(StopBeforeBuild):
                        guard.main()
                self.assertEqual(calls[0][:3], ['bash', 'tests/docker/build-free.sh', pinned['commit']])
                for resolved in ('b' * 40, candidate):
                    calls.clear()
                    with patch.object(guard, 'ROOT', root), patch.object(guard, 'run', side_effect=command), patch.object(guard.subprocess, 'run', side_effect=stop_build):
                        with self.assertRaisesRegex(ValueError, 'baseline moved or equals'):
                            guard.main()
                    self.assertEqual(calls, [], 'An invalid baseline must fail before building either package')
                (root / 'tests/hosting/baseline.json').write_text(json.dumps(dict(pinned, commit=candidate)))
                with patch.object(guard, 'ROOT', root), patch.object(guard, 'run', side_effect=command), patch.object(guard.subprocess, 'run', side_effect=stop_build):
                    with self.assertRaisesRegex(ValueError, 'baseline moved or equals'):
                        guard.main()
                self.assertEqual(calls, [], 'A baseline pinned to the candidate cannot qualify itself')
            finally:
                os.chdir(original)

    def test_anonymous(self):
        page = self.samples['html'][0]
        check_page({}, page)
        for headers in [{'Set-Cookie': 'anything'}, {'Cache-Control': 'public, max-age=60'},
                        {'Cache-Control': 'private, no-store'}, {'Pragma': 'no-cache'}, {'set-cookie': 'a=b'}]:
            with self.assertRaises(ValueError):
                check_page(headers, page)
        with self.assertRaises(ValueError):
            check_page({}, dict(page, writes=1))

    def test_local_jetpack_states_cannot_claim_a_connected_account(self):
        for mode in ('offline', 'disconnected', 'synthetic_registration'):
            state = dict(version=guard.JETPACK, offline=mode == 'offline',
                         ready=mode == 'synthetic_registration',
                         registered=mode == 'synthetic_registration',
                         user_connected=False, external_http_blocked=True)
            guard.check_jetpack_state(state, mode)
            for key in ('offline', 'ready', 'registered', 'user_connected', 'external_http_blocked'):
                with self.assertRaises(ValueError, msg=(mode, key)):
                    guard.check_jetpack_state(dict(state, **{key: not state[key]}), mode)
            for broken in ({}, dict(state, version='0.0')):
                with self.assertRaises(ValueError):
                    guard.check_jetpack_state(broken, mode)
        with self.assertRaises(ValueError):
            guard.check_jetpack_state(state, 'connected')

    def test_tracking(self):
        anonymous, hits = self.samples['tracking'], self.samples['consented']
        check_hits(anonymous, geoip=False)
        check_hits(hits, geoip=True)
        with self.assertRaises(ValueError):
            check_hits(hits, geoip=False)
        with self.assertRaises(ValueError):
            check_hits(anonymous, geoip=True)
        for broken in [[], hits[:7], [hits[-1]] * 8,
                       hits[:1] + [dict(hits[-1], option_writes=2)] * 7, [dict(hits[0], inserts=0)] * 8,
                       [dict(hits[0], geoip_writes=1)] * 8]:
            with self.assertRaises(ValueError):
                check_hits(broken, geoip=True)

    def test_counters(self):
        compare(self.samples, self.samples)
        for kind in self.samples:
            for field in ['writes', 'option_writes', 'queries', 'Handler_read_next', 'Rows_examined', 'Created_tmp_disk_tables']:
                worse = deepcopy(self.samples)
                worse[kind][-1][field] += 1000
                with self.assertRaises(ValueError, msg=(kind, field)):
                    compare(self.samples, worse)
        for bad in [{}, dict(self.samples, report=[]), dict(self.samples, html=[{}])]:
            with self.assertRaises(ValueError):
                compare(self.samples, bad)


if __name__ == '__main__':
    unittest.main()
