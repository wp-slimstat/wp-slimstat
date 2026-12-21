"""Compare index layouts in a new offline container. No external database target."""
import argparse
import json
import pathlib
import subprocess
import time

HERE = pathlib.Path(__file__).resolve().parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("image", choices=["mysql:5.7.44", "mysql:8.0.46", "mysql:8.4.7",
                                      "mariadb:10.11.14", "mariadb:11.4.8"])
parser.add_argument("rows", type=int, choices=[100000, 1000000, 1500000, 2000000, 5000000])
parser.add_argument("--compact", action="store_true", help="Test the opt-in 4 KiB layout on MySQL 8")
args = parser.parse_args()
if args.compact and not args.image.startswith("mysql:8."):
    parser.error("The compact allocation probe requires MySQL 8 innodb_tablespaces")
client = "mariadb" if args.image.startswith("mariadb") else "mysql"
batch = (HERE / "pageview-batch.sql").read_text()
digits = "(" + " UNION ALL ".join(f"SELECT {i} n" for i in range(10)) + ") "
nums = "SELECT " + "+".join(f"d{j}.n*{10**j}" for j in range(4)) + " AS n FROM " + ",".join(
    f"{digits}d{j}" for j in range(4))


def output(*command, **options):
    return subprocess.check_output(command, text=True, **options).strip()


def sql(query, **options):
    return output("docker", "exec", "-i", container, client, "-uroot", "-NB",
                  input=query, **options)


def check(condition, message):
    if not condition:
        raise RuntimeError(message)


def measure(layout):
    ddl = output("php", "-r", r"""
        require 'src/Schema/Schema.php';
        use SlimStat\Schema\Schema;
        foreach (['slim_stats', 'slim_events'] as $suffix) {
            echo Schema::createTableSql($suffix, 'wp_', 'utf8mb4_unicode_520_ci', [], 'compact' === $argv[1]), ";\n";
        }
        if ('baseline' === $argv[1]) {
            foreach (Schema::FALLBACK_INDEXES as $short => $long) {
                echo Schema::addIndexSql('slim_stats', $short, 'wp_'), ";\n";
            }
        }
    """, layout, cwd=HERE.parents[1])
    sql("CREATE DATABASE fixture; USE fixture;" + ddl)
    if args.compact:
        page_size = 4096 if layout == "compact" else 0
        verified = sql("SELECT count(*) FROM information_schema.innodb_tablespaces "
                       f"WHERE name IN ('fixture/wp_slim_stats','fixture/wp_slim_events') AND zip_page_size={page_size}")
        check(verified == "2", "unexpected physical layout")
    started = time.monotonic()
    for i in range(0, args.rows, 10000):
        sql("USE fixture;" + batch.format(i=i, start=i+1, stop=i+10000, end=args.rows, nums=nums))
    elapsed = time.monotonic() - started
    sql("USE fixture; ANALYZE TABLE wp_slim_stats,wp_slim_events")
    counts = sql("USE fixture; SELECT COUNT(*), COUNT(DISTINCT visit_id),"
                 " (SELECT COUNT(*) FROM wp_slim_events) FROM wp_slim_stats")
    check(list(map(int, counts.split())) == [args.rows, args.rows*4//5, args.rows*3//10],
          "unexpected pageviews, visits or event count")
    # Exercise report predicates, not just row totals: empty/empty parity proves nothing.
    coverage = sql("USE fixture; SELECT "
                   "SUM(outbound_resource IS NOT NULL AND outbound_resource <> ''),"
                   "SUM(notes LIKE '%user:%' AND username IS NOT NULL),"
                   "SUM(content_type='feed'),SUM(content_type='404'),"
                   "SUM(content_type='search' AND searchterms <> ''),"
                   "SUM(content_type='category' AND category <> ''),"
                   "SUM(content_type='tag' AND category <> ''),"
                   "SUM(content_type='download') FROM wp_slim_stats")
    check(len(coverage.split()) == 8 and all(int(n) > 0 for n in coverage.split()),
          "fixture leaves reports unexercised")
    unit = "4096" if layout == "compact" else "@@innodb_page_size"
    sizes = sql(f"SELECT table_name,index_name,stat_value*{unit} "
                "FROM mysql.innodb_index_stats WHERE database_name='fixture' "
                "AND stat_name='size' ORDER BY 1,2").splitlines()
    check(len(sizes) == {"baseline": 20, "candidate": 18, "compact": 13}[layout], "incomplete index statistics")
    data = sum(int(line.split()[2]) for line in sizes if line.split()[1] == "PRIMARY")
    total = sum(int(line.split()[2]) for line in sizes)
    checksum = sql("USE fixture; CHECKSUM TABLE wp_slim_stats,wp_slim_events")
    check(len(checksum.splitlines()) == 2 and "NULL" not in checksum, "missing checksums")
    allocated = None
    if args.compact:
        allocated = int(sql("SELECT SUM(allocated_size) FROM information_schema.innodb_tablespaces "
                            "WHERE name LIKE 'fixture/%'"))
        check(allocated > 0, "no allocated storage")
    print(json.dumps(dict(layout=layout, allocated=allocated, version=sql("SELECT VERSION()"), counts=counts,
                          data=data, indexes=total-data, seconds=elapsed, sizes=sizes,
                          checksum=checksum)), flush=True)
    sql("DROP DATABASE fixture")
    return (allocated if args.compact else total), checksum


container = output("docker", "run", "--rm", "-d", "--network=none",
                   "-e", "MYSQL_ALLOW_EMPTY_PASSWORD=yes", args.image,
                   "--skip-log-bin", "--innodb-buffer-pool-size=256M")
try:
    for _ in range(120):
        try:
            # Wait for the final server, not the entrypoint's socket-only bootstrap.
            if sql("SELECT @@skip_networking", stderr=subprocess.DEVNULL) == "0":
                break
        except subprocess.CalledProcessError:
            pass
        time.sleep(1)
    else:
        raise RuntimeError("database startup failed")
    old, before = measure("baseline")
    new, after = measure("compact" if args.compact else "candidate")
    check(before == after, "different fixture contents")
    check(new < old, "index layout did not save any space")
    print(json.dumps({"metric": "allocated_files" if args.compact else "tree_pages",
                      "reduction": 1 - new/old, "meets_75_percent": new*4 <= old}))
    if args.compact and args.rows >= 2000000:
        check(new*4 <= old, "two-table compact storage budget exceeded")
finally:
    subprocess.run(["docker", "rm", "-fv", container], check=True, stdout=subprocess.DEVNULL)
