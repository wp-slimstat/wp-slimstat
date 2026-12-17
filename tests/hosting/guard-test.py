"""Required failures for the hosting gate, independent of Docker and WordPress."""
from copy import deepcopy
import unittest

from guard import check_page, compare, check_hits


class HostingTest(unittest.TestCase):
    def setUp(self):
        page = dict(writes=0, option_writes=0, geoip_writes=0, inserts=0, queries=20,
                    Handler_read_key=42, Handler_read_next=24, Rows_examined=100, Created_tmp_disk_tables=0)
        hit = dict(page, inserts=1, writes=2, option_writes=1)
        self.samples = dict(html=[page, page], tracking=[hit] * 8, report=[page],
                            consented=[dict(hit, geoip_writes=1, option_writes=2, writes=3)] + [hit] * 7)

    def test_anonymous(self):
        page = self.samples['html'][0]
        check_page({}, page)
        for headers in [{'Set-Cookie': 'anything'}, {'Cache-Control': 'public, max-age=60'},
                        {'Cache-Control': 'private, no-store'}, {'Pragma': 'no-cache'}, {'set-cookie': 'a=b'}]:
            with self.assertRaises(ValueError):
                check_page(headers, page)
        with self.assertRaises(ValueError):
            check_page({}, dict(page, writes=1))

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
