# The smaller layout: size and speed checks

New sites start with the smaller layout: the same plain InnoDB tables, with the indexes reports use, each browser
text stored once in `slim_stats_agents`, and a store order in one row with its lines in a table of their own. Every
pageview, value and event is kept, and nothing is compressed. A site with data keeps its layout until a person
changes it under SlimStat → Storage Optimization (`src/StorageOptimization/README.md`).

An earlier version of this layout used compressed pages. It saved more disk space, but reports became slower at two
million pageviews and it worked on MySQL 8 only, so it was dropped before release.

## Size

| Pageviews | 6.1.5 | 6.1.6 without the smaller layout | Smaller layout |
| --- | ---: | ---: | ---: |
| 200,000, new site | 240 MiB | 233 MiB | 164 MiB (32 % less than 6.1.5) |
| 2,000,000, new site | 1,889 MiB | 1,761 MiB | 1,153 MiB (39 % less) |
| 2,000,000, 6.1.5 site updated and changed | 1,889 MiB | | 1,152 MiB (39 % less) |
| the last one after 200,000 more pageviews and a clean-up | 1,897 MiB | | 1,168 MiB (38 % less) |

Sizes are allocated files of all SlimStat tables after rows arrived in date order, the way a site grows, not after a
rebuild. How much a site saves depends on its data: long browser texts and many short visits save more.

## Check the layout yourself

```sh
python3 tests/perf/storage.py mysql:8.0.46 2000000 --compact
```

This builds pageviews and events twice in a throwaway container without network, once with the 6.1.5 indexes and once
with the smaller set, compares row counts and checksums, and fails when the files do not shrink enough. Browser texts
stay in the rows here, so it measures the indexes only. `tests/Integration/browser-texts-mysql.php` covers the texts
and `tests/Integration/ecommerce-store-upgrade-mysql.php` the store tables.

## Non-empty report coverage

The scale fixture includes logged-in users (including the end of the reporting
window), outbound links, feeds, missing pages, internal searches, categories,
tags and downloads. Persian text and IPv6 values exercise those same paths.
Use the identical generator for both layouts; measurements from older fixtures
must remain labelled separately.

After capturing `tests/docker/report-answers.php` on each layout with identical
start/end bounds and application code, require matching populated reports:

```sh
python3 tests/perf/report-coverage.py baseline-answers.log compact-answers.log
```

This gate rejects the fifteen previously empty checks, missing inventories,
report errors and changed answers. `count_exit_pages` remains explicitly
unsupported: it probes a historical method absent from the current database
class and is not counted as positive accuracy coverage. Storage checks also
require positive counts for the fixture's eight underlying report predicates.
