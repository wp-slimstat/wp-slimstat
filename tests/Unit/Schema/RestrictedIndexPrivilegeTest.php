<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Schema;

use Mockery;
use SlimStat\Schema\Schema;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * A host that gives WordPress a database user without the INDEX privilege.
 *
 * Such a site finished every update until a release declared one more index. The refused CREATE
 * INDEX then counted as a failed upgrade: the version was never stored and every admin page sent
 * the same statement again.
 */
class RestrictedIndexPrivilegeTest extends WpSlimstatTestCase
{
    private const NEW_INDEX = 'wp_slim_stat_events_archive_id_idx';

    /** @var string[] */
    private $writes = [];

    /** Every table and index present except the listed ones; every write fails with $error. */
    private function ensure(string $error, array $absentIndexes = [self::NEW_INDEX], array $absentTables = []): array
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $tables         = array_values(array_diff(array_map(static fn ($s) => 'wp_' . $s, Schema::tables()), $absentTables));
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn ($value) => $value);
        $db->shouldReceive('prepare')->andReturnUsing(static fn ($sql, ...$args) => vsprintf(str_replace('%s', "'%s'", $sql), $args));
        $db->shouldReceive('get_col')->andReturnUsing(static function ($sql) use ($tables) {
            preg_match("/LIKE '(.+)'/", $sql, $m);
            $like = str_replace(['\\', '%'], ['', '*'], $m[1] ?? '*');
            return array_values(array_filter($tables, static fn ($table) => fnmatch($like, $table)));
        });
        $db->shouldReceive('get_var')->andReturn(null);
        $db->shouldReceive('get_row')->andReturn(['Engine' => 'InnoDB']);
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($db, $absentIndexes) {
            $db->last_error = ''; // wpdb::flush() does this before every statement
            preg_match('/wp_(slim_[a-z_]+)/', $sql, $m);
            $rows = [];
            if (0 === strpos($sql, 'SHOW COLUMNS')) {
                foreach (Schema::columns($m[1]) as $field => $definition) {
                    $rows[] = ['Field' => $field, 'Type' => strtolower(explode(' ', $definition)[0])];
                }
                return $rows;
            }
            foreach (Schema::indexes($m[1]) as $name => $definition) {
                if (in_array(Schema::resolve($name, 'wp_'), $absentIndexes, true)) {
                    continue;
                }
                foreach (explode(',', $definition) as $i => $part) {
                    preg_match('/^([a-z0-9_]+)(?:\(([0-9]+)\))?$/i', trim($part), $c);
                    $rows[] = ['Key_name' => Schema::resolve($name, 'wp_'), 'Seq_in_index' => $i + 1, 'Column_name' => $c[1],
                        'Sub_part' => $c[2] ?? null, 'Non_unique' => 1, 'Index_type' => 'BTREE', 'Collation' => 'A'];
                }
            }
            return $rows;
        });
        $db->shouldReceive('query')->andReturnUsing(function ($sql) use ($db, $error) {
            $this->writes[]  = $sql;
            $db->last_error = $error;
            return false;
        });
        return Schema::ensure($db, 'wp_', static fn () => 'utf8mb4_unicode_ci');
    }

    public function test_a_refused_index_does_not_keep_the_update_from_finishing(): void
    {
        $report = $this->ensure("INDEX command denied to user 'wp'@'localhost' for table 'wp_slim_events_archive'");
        $this->assertCount(1, $this->writes);
        $this->assertSame([], $report['failed'], 'run_schema_upgrade() never stores the version while anything is failed');
        $this->assertSame([self::NEW_INDEX], $report['indexes_refused']);
        $this->assertNotContains(self::NEW_INDEX, $report['present'], 'a refused index must never be recorded as built');
        $this->assertNotContains(self::NEW_INDEX, $report['indexes']);
    }

    public function test_any_other_index_error_still_blocks_completion(): void
    {
        foreach (['The table is full', 'Lock wait timeout exceeded; try restarting transaction', ''] as $error) {
            $report = $this->ensure($error);
            $this->assertSame([self::NEW_INDEX], $report['failed'], $error);
            $this->assertSame([], $report['indexes_refused'] ?? [], $error);
        }
    }

    public function test_a_table_the_user_may_not_create_still_blocks_completion(): void
    {
        $report = $this->ensure("CREATE command denied to user 'wp'@'localhost'", [], ['wp_slim_events_archive']);
        $this->assertSame(['wp_slim_events_archive'], $report['failed']);
    }
}
