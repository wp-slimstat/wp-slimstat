<?php
/**
 * Query builder unit tests for wp_slimstat_db SQL generation.
 *
 * @package WpSlimstat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;

/**
 * Unit tests for wp_slimstat_db query builder.
 *
 * Exercises the SQL-generation methods (get_single_where_clause,
 * _get_sql_where, get_combined_where) without touching a real database.
 *
 * We intentionally skip wp_slimstat_db::init() — it pulls in date logic,
 * $_GET/$_REQUEST parsing, and count_records(). Instead we set the static
 * properties ($columns_names, $all_columns_names, $filters_normalized)
 * directly via Reflection.
 *
 * @see \wp_slimstat_db
 */
class QueryBuilderTest extends WpSlimstatTestCase
{
    /**
     * Mock wpdb instance shared across tests.
     *
     * @var \Mockery\MockInterface&\stdClass
     */
    private $wpdb;

    /**
     * Minimal $columns_names map — only the dimensions used in tests.
     * Format mirrors the production data: [ 'column' => ['Label', 'type'] ]
     */
    private static array $testColumns = [
        'browser'          => ['Browser', 'varchar'],
        'country'          => ['Country Code', 'varchar'],
        'ip'               => ['IP Address', 'varchar'],
        'other_ip'         => ['Originating IP', 'varchar'],
        'resource'         => ['Permalink', 'varchar'],
        'referer'          => ['Referer', 'varchar'],
        'language'         => ['Language', 'varchar'],
        'user_agent'       => ['User Agent', 'varchar'],
        'city'             => ['City', 'varchar'],
        'username'         => ['Username', 'varchar'],
        'page_performance' => ['Page Speed', 'int'],
        'visit_id'         => ['Visit ID', 'int'],
        'screen_width'     => ['Screen Width', 'int'],
        'screen_height'    => ['Screen Height', 'int'],
        'content_id'       => ['Resource ID', 'int'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Stub WP functions the class file may reference at include time or
        // in method bodies.
        Functions\stubs([
            '__'                  => static fn(string $text): string => $text,
            'apply_filters'       => static fn(string $tag, $value) => $value,
            'sanitize_key'        => static fn($v) => $v,
            'sanitize_text_field' => static fn($v) => $v,
            'absint'              => static fn($v) => abs((int) $v),
        ]);

        // Build a mock wpdb whose prepare() mimics the real placeholder
        // replacement: %s → quoted string, %d → integer.
        $this->wpdb = Mockery::mock('wpdb');
        $this->wpdb->prefix = 'wp_';

        $this->wpdb->shouldReceive('prepare')
            ->andReturnUsing(static function (string $query, ...$args): string {
                // Flatten arrays (used by the 'between' operator).
                $flat = [];
                foreach ($args as $arg) {
                    if (is_array($arg)) {
                        foreach ($arg as $v) {
                            $flat[] = $v;
                        }
                    } else {
                        $flat[] = $arg;
                    }
                }

                $i = 0;
                return preg_replace_callback('/%[sd]/', static function ($m) use ($flat, &$i) {
                    $val = $flat[$i] ?? '';
                    $i++;
                    if ($m[0] === '%d') {
                        return (string) intval($val);
                    }
                    return "'" . addslashes((string) $val) . "'";
                }, $query);
            });

        // A database without slim_stats_agents: every browser text is in its row.
        $this->wpdb->shouldReceive('suppress_errors')->andReturn(false)->byDefault();
        $this->wpdb->shouldReceive('query')->andReturn(false)->byDefault();
        $this->wpdb->shouldReceive('esc_like')->andReturnUsing(static fn ($value) => addcslashes($value, '_%\\'));

        $GLOBALS['wpdb'] = $this->wpdb;

        // Ensure the wp_slimstat stub has expected settings.
        \wp_slimstat::$settings['geolocation_country'] = 'off';
        \wp_slimstat::$settings['show_sql_debug']      = 'off';

        // Load the class under test exactly once.
        $dbFile = dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
        if (!class_exists('wp_slimstat_db', false)) {
            require_once $dbFile;
        }

        // Populate the static column maps without calling init() (which
        // triggers date parsing, count_records, toggle_date_i18n_filters, etc.).
        $ref = new \ReflectionClass(\wp_slimstat_db::class);

        $colNames = $ref->getProperty('columns_names');
        $colNames->setValue(null, self::$testColumns);

        $allColNames = $ref->getProperty('all_columns_names');
        $allColNames->setValue(null, array_merge(self::$testColumns, [
            'dt'      => ['Timestamp', 'int'],
            'dt_out'  => ['Exit Timestamp', 'int'],
            'hour'    => ['Hour', 'int'],
            'day'     => ['Day', 'int'],
            'month'   => ['Month', 'int'],
            'year'    => ['Year', 'int'],
        ]));
    }

    protected function tearDown(): void
    {
        // Reset static state to avoid leaking between tests.
        $ref = new \ReflectionClass(\wp_slimstat_db::class);

        $filtersNorm = $ref->getProperty('filters_normalized');
        $filtersNorm->setValue(null, []);

        $sqlWhere = $ref->getProperty('sql_where');
        $sqlWhere->setValue(null, ['columns' => '', 'time_range' => '']);

        $colNames = $ref->getProperty('columns_names');
        $colNames->setValue(null, []);

        $allColNames = $ref->getProperty('all_columns_names');
        $allColNames->setValue(null, []);

        // The schema-presence memo must not leak one test's mocked SHOW COLUMNS
        // into the next (guarded: the property arrives with the vid_hash fix).
        if ($ref->hasProperty('fact_columns_present')) {
            $ref->getProperty('fact_columns_present')->setValue(null, []);
        }
        \wp_slimstat::$wpdb = null;

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // get_single_where_clause — operator coverage
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_single_where_equals_generates_correct_sql(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'equals', 'Firefox');

        $this->assertStringContainsString('browser', $sql);
        $this->assertStringContainsString("'Firefox'", $sql);
        // The 'equals' (default) operator uses "column = %s"
        $this->assertMatchesRegularExpression('/browser\s*=\s*/', $sql);
    }

    public function test_filter_identifiers_reject_sql_and_values_remain_bound(): void
    {
        $this->assertSame('1=0', \wp_slimstat_db::get_single_where_clause('browser OR 1=1 --', 'equals', 'x'));
        $this->assertSame('1=0', \wp_slimstat_db::get_single_where_clause('browser', 'equals', 'x', 't1; DROP TABLE x'));
        $this->assertSame('1=0', \wp_slimstat_db::get_combined_where('', '*', true, 't1; DROP TABLE x'));
        $this->assertSame("browser = ''", \wp_slimstat_db::get_single_where_clause('browser', 'equals', ''));
        $this->assertSame("browser = '0'", \wp_slimstat_db::get_single_where_clause('browser', 'equals', '0'));
        $this->assertSame("t1.user_login = 'author'", \wp_slimstat_db::get_single_where_clause('user_login', 'equals', 'author', 't1'));
        $this->assertSame('1=0', \wp_slimstat_db::get_single_where_clause('screen_width', 'between', '320'));
    }

    /**
     * BUG GUARD (M1, query layer) — build_goal_where() must drop a value-bearing
     * operator that has an empty value, preserving the goal validation contract
     * for legacy stored goals as well as newly saved goals.
     *
     * @test
     */
    public function test_build_goal_where_drops_empty_value_for_value_bearing_operator(): void
    {
        $build = new \ReflectionMethod(\wp_slimstat_db::class, 'build_goal_where');
        $build->setAccessible(true);

        // Value-bearing operator + empty value → no clause (no unbound %s reaches SQL).
        $this->assertSame(
            '',
            $build->invoke(null, ['dimension' => 'resource', 'operator' => 'equals', 'value' => ''], 't1')
        );

        // A real value still yields a prepared clause with no leftover placeholder.
        $real = $build->invoke(null, ['dimension' => 'resource', 'operator' => 'equals', 'value' => '/pricing'], 't1');
        $this->assertStringNotContainsString('%s', $real, 'A prepared clause must not contain a raw %s placeholder');
        $this->assertStringContainsString("'/pricing'", $real);

        // A valueless operator (is_empty) is still allowed with no value.
        $valueless = $build->invoke(null, ['dimension' => 'resource', 'operator' => 'is_empty', 'value' => ''], 't1');
        $this->assertNotSame('', $valueless);
        $this->assertStringNotContainsString('%s', $valueless);
    }

    /** Heatmap Visitors filter: pageviews from visits that did, or didn't, reach a goal in the range. */
    public function test_goal_visits_where_scopes_pageviews_by_conversion(): void
    {
        $goal = ['dimension' => 'resource', 'operator' => 'equals', 'value' => '/thanks'];

        $this->assertSame(
            "t1.visit_id IN (SELECT g1.visit_id FROM wp_slim_stats g1 WHERE g1.resource = '/thanks' AND g1.visit_id > 0 AND g1.dt BETWEEN 100 AND 200)",
            \wp_slimstat_db::goal_visits_where($goal, true, 100, 200)
        );
        $this->assertStringStartsWith('t1.visit_id NOT IN (SELECT g1.visit_id ', \wp_slimstat_db::goal_visits_where($goal, false, 100, 200));

        $event = \wp_slimstat_db::goal_visits_where(['dimension' => 'event_notes', 'operator' => 'contains', 'value' => 'buy'], true, 1, 2);
        $this->assertStringContainsString('FROM wp_slim_stats g1 INNER JOIN wp_slim_events ge ON ge.id = g1.id WHERE ge.notes LIKE', $event);

        // A goal that can't be evaluated matches no pageviews either way, never all of them.
        $this->assertSame('1=0', \wp_slimstat_db::goal_visits_where(['dimension' => 'resource', 'operator' => 'equals', 'value' => ''], true, 1, 2));
        $this->assertSame('1=0', \wp_slimstat_db::goal_visits_where(['dimension' => 'resource', 'operator' => 'equals', 'value' => ''], false, 1, 2));
    }

    /**
     * @test
     */
    public function test_single_where_contains_uses_like(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'contains', 'Fire');

        $this->assertStringContainsString('LIKE', $sql);
        // Value should be wrapped with % wildcards
        $this->assertStringContainsString('%Fire%', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_does_not_contain_uses_not_like(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'does_not_contain', 'bot');

        $this->assertStringContainsString('NOT LIKE', $sql);
        $this->assertStringContainsString('%bot%', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_not_equal_to(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('country', 'is_not_equal_to', 'US');

        $this->assertStringContainsString('<>', $sql);
        $this->assertStringContainsString('country', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_starts_with(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('resource', 'starts_with', '/blog');

        $this->assertStringContainsString('LIKE', $sql);
        // starts_with wraps value as "value%"
        $this->assertStringContainsString('/blog%', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_ends_with(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('resource', 'ends_with', '.html');

        $this->assertStringContainsString('LIKE', $sql);
        $this->assertStringContainsString('%.html', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_empty_for_varchar_uses_is_null(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'is_empty', '');

        $this->assertStringContainsString('IS NULL', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_not_empty_for_varchar_uses_is_not_null(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'is_not_empty', '');

        $this->assertStringContainsString('IS NOT NULL', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_empty_for_int_uses_zero(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('visit_id', 'is_empty', '');

        $this->assertStringContainsString('= 0', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_greater_than(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('page_performance', 'is_greater_than', '500');

        $this->assertStringContainsString('>', $sql);
        $this->assertStringContainsString('page_performance', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_is_less_than(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('page_performance', 'is_less_than', '100');

        $this->assertStringContainsString('<', $sql);
        $this->assertStringContainsString('page_performance', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_between(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('screen_width', 'between', '320,1920');

        $this->assertStringContainsString('BETWEEN', $sql);
        $this->assertStringContainsString('320', $sql);
        $this->assertStringContainsString('1920', $sql);
    }

    /**
     * @test
     */
    public function test_category_equality_matches_a_whole_category_id(): void
    {
        self::assertSame("FIND_IN_SET( '5', category ) > 0", \wp_slimstat_db::get_single_where_clause('category', 'equals', '5'));
        self::assertSame("FIND_IN_SET( '5', s.category ) = 0", \wp_slimstat_db::get_single_where_clause('category', 'is_not_equal_to', '5', 's'));
    }

    public function test_empty_regex_is_portable_and_does_not_broaden_positive_filters(): void
    {
        self::assertSame('1=0', \wp_slimstat_db::get_single_where_clause('resource', 'matches', ''));
        self::assertSame('1=1', \wp_slimstat_db::get_single_where_clause('resource', 'does_not_match', ''));
    }

    public function test_single_where_matches_uses_regexp(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('user_agent', 'matches', '^Mozilla');

        $this->assertStringContainsString('REGEXP', $sql);
        $this->assertStringNotContainsString('NOT REGEXP', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_does_not_match_uses_not_regexp(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('user_agent', 'does_not_match', 'bot$');

        $this->assertStringContainsString('NOT REGEXP', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_sounds_like(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('city', 'sounds_like', 'London');

        $this->assertStringContainsString('SOUNDEX', $sql);
    }

    // ------------------------------------------------------------------
    // Special-character escaping
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_single_where_escapes_single_quotes(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'equals', "O'Reilly");

        // htmlentities with ENT_QUOTES converts ' to &#039; before prepare().
        // Our mock's addslashes then escapes the apostrophe in &#039; is a no-op,
        // so the raw unescaped O'Reilly must not appear.
        $this->assertStringNotContainsString("O'Reilly'", $sql, 'Raw single-quote must not break out of the SQL string');
    }

    /**
     * @test
     */
    public function test_single_where_escapes_percent_in_like(): void
    {
        // The 'contains' operator wraps with %...% — an embedded % in the value
        // must be escaped to \% so it matches a literal percent sign, not a wildcard.
        $sql = \wp_slimstat_db::get_single_where_clause('resource', 'contains', '100%');

        $this->assertStringContainsString('LIKE', $sql);
        $this->assertStringContainsString(addslashes('100\%'), $sql, 'Stored percent signs remain literal in resource filters');
    }

    /** @dataProvider resourceFilterValues */
    public function test_resource_filter_matches_stored_url(string $input, string $stored): void
    {
        $this->assertSame("resource = '" . addslashes($stored) . "'",
            \wp_slimstat_db::get_single_where_clause('resource', 'equals', $input));
        $this->assertSame("resource <> '" . addslashes($stored) . "'",
            \wp_slimstat_db::get_single_where_clause('resource', 'is_not_equal_to', $input));
        $contains = "resource LIKE '%" . addslashes(addcslashes($stored, '_%\\')) . "%' ESCAPE 0x5c";
        if ('/a+b/100%/' === $input) {
            $contains = '(' . $contains . " OR resource LIKE '%" . addslashes(addcslashes('/a%20b/100%/', '_%\\')) . "%' ESCAPE 0x5c)";
        }
        $this->assertSame($contains, \wp_slimstat_db::get_single_where_clause('resource', 'contains', $input));
    }

    /** @dataProvider plusFragments */
    public function test_resource_plus_fragments_keep_both_literal_and_space_matches(string $operator, string $input, string $alternate, string $join): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('resource', $operator, $input, 's');
        $negative = 'does_not_contain' === $operator;
        $prefix = in_array($operator, ['contains', 'does_not_contain', 'ends_with'], true) ? '%' : '';
        $suffix = in_array($operator, ['contains', 'does_not_contain', 'starts_with'], true) ? '%' : '';
        $like = $prefix || $suffix;
        $comparison = $like ? ($negative ? 'NOT LIKE' : 'LIKE') : ('is_not_equal_to' === $operator ? '<>' : '=');
        $clause = static function (string $value) use ($prefix, $suffix, $like, $comparison): string {
            $bound = $prefix . ($like ? addcslashes($value, '_%\\') : $value) . $suffix;
            return "s.resource $comparison '" . addslashes($bound) . "'" . ($like ? ' ESCAPE 0x5c' : '');
        };
        $this->assertSame('(' . $clause($input) . $join . $clause($alternate) . ')', $sql);
    }

    public static function plusFragments(): array
    {
        return [
            ['contains', 'hello+world', 'hello%20world', ' OR '],
            ['starts_with', 'hello+', 'hello%20', ' OR '],
            ['ends_with', '+world', '%20world', ' OR '],
            ['contains', 'qa+%26', 'qa%20%26', ' OR '],
            ['does_not_contain', 'hello+world', 'hello%20world', ' AND '],
            ['equals', '/a+b/?s=hello+world', '/a+b/?s=hello%20world', ' OR '],
            ['is_not_equal_to', '/a+b/?s=hello+world', '/a+b/?s=hello%20world', ' AND '],
            ['contains', '/a+b/?s=hello+world', '/a+b/?s=hello%20world', ' OR '],
        ];
    }

    public static function resourceFilterValues(): array
    {
        return [
            'plain permalink' => ['/wordpress/?page_id=3401', '/wordpress/?page_id=3401'],
            'query separators' => ['/?p=12&preview=true', '/?p=12&preview=true'],
            'path plus and percent' => ['/a+b/100%/', '/a+b/100%/'],
            'encoded unicode' => ['/caf%c3%a9/', '/caf%c3%a9/'],
            'decoded unicode' => ['/café/', '/caf%c3%a9/'],
            'space' => ['/a b/', '/a%20b/'],
            'quote' => ["/?s=O'Reilly", "/?s=O'Reilly"],
        ];
    }

    public function test_literal_like_operators_escape_wildcards_and_backslashes(): void
    {
        $literal = 'a%b_c\\d';
        $escaped = 'a\\%b\\_c\\\\d';
        foreach (['contains' => ['LIKE', '%' . $escaped . '%'],
            'does_not_contain' => ['NOT LIKE', '%' . $escaped . '%'],
            'starts_with' => ['LIKE', $escaped . '%'],
            'ends_with' => ['LIKE', '%' . $escaped]] as $operator => [$sqlOperator, $pattern]) {
            $sql = \wp_slimstat_db::get_single_where_clause('browser', $operator, $literal);
            $this->assertSame("browser " . $sqlOperator . " '" . addslashes($pattern) . "' ESCAPE 0x5c", $sql, $operator);
        }
    }

    public function test_regex_operators_preserve_the_explicit_pattern_contract(): void
    {
        foreach (['matches' => 'REGEXP', 'does_not_match' => 'NOT REGEXP'] as $operator => $sqlOperator) {
            $pattern = '^a.*[0-9]_%$';
            $this->assertSame("browser " . $sqlOperator . " '" . $pattern . "'",
                \wp_slimstat_db::get_single_where_clause('browser', $operator, $pattern));
        }
    }

    public function test_leading_case_sensitive_regex_flag_uses_legacy_compatible_sql(): void
    {
        $pattern = '^' . preg_quote('/review-case/?edition=US+') . '$';
        foreach (['matches' => 'REGEXP', 'does_not_match' => 'NOT REGEXP'] as $operator => $sqlOperator) {
            $sql = \wp_slimstat_db::get_single_where_clause('resource', $operator, '(?-i)' . $pattern, 's');
            $this->assertSame("CONVERT(s.resource USING utf8mb4) COLLATE utf8mb4_bin $sqlOperator '" . addslashes($pattern) . "'", $sql);
        }
        $this->assertSame("resource = '(?-i)/literal/'",
            \wp_slimstat_db::get_single_where_clause('resource', 'equals', '(?-i)/literal/'));
    }

    /**
     * @test
     */
    public function test_single_where_escapes_double_quotes(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'equals', 'My"Browser');

        // htmlentities converts " to &quot; so the raw double-quote should not
        // appear in the prepared value.
        $this->assertStringContainsString('browser', $sql);
        $this->assertStringContainsString('&quot;', $sql);
        $this->assertStringNotContainsString('My"Browser', $sql);
    }

    /**
     * @test
     */
    public function test_single_where_handles_underscore_in_like(): void
    {
        // Underscore is a LIKE wildcard in MySQL; it must be escaped to \_
        // so it matches a literal underscore, not any single character.
        $sql = \wp_slimstat_db::get_single_where_clause('resource', 'contains', 'my_page');

        $this->assertStringContainsString('LIKE', $sql);
        $this->assertStringContainsString(addslashes('my\_page'), $sql);
    }

    // ------------------------------------------------------------------
    // Table alias support
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_single_where_with_table_alias(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('browser', 'equals', 'Chrome', 't1');

        $this->assertStringContainsString('t1.browser', $sql);
    }

    // ------------------------------------------------------------------
    // IP dimension special handling
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_single_where_ip_is_empty_uses_zero_ip(): void
    {
        $sql = \wp_slimstat_db::get_single_where_clause('ip', 'is_empty', '');

        $this->assertStringContainsString('0.0.0.0', $sql);
    }

    // ------------------------------------------------------------------
    // _get_sql_where — combining multiple filters with AND
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_get_sql_where_combines_filters_with_and(): void
    {
        $filters = [
            'browser' => ['equals', 'Firefox'],
            'country' => ['equals', 'US'],
        ];

        // _get_sql_where is protected — use Reflection to call it.
        $ref = new \ReflectionMethod(\wp_slimstat_db::class, '_get_sql_where');

        $sql = $ref->invoke(null, $filters, '');

        $this->assertStringContainsString('browser', $sql);
        $this->assertStringContainsString('country', $sql);
        $this->assertStringContainsString(' AND ', $sql);
    }

    /**
     * @test
     */
    public function test_get_sql_where_returns_empty_for_no_filters(): void
    {
        $ref = new \ReflectionMethod(\wp_slimstat_db::class, '_get_sql_where');

        $sql = $ref->invoke(null, [], '');

        $this->assertSame('', $sql);
    }

    /**
     * @test
     */
    public function test_get_sql_where_skips_addon_filters(): void
    {
        $filters = [
            'addon_custom' => ['equals', 'test'],
            'browser'      => ['equals', 'Chrome'],
        ];

        $ref = new \ReflectionMethod(\wp_slimstat_db::class, '_get_sql_where');

        $sql = $ref->invoke(null, $filters, '');

        $this->assertStringContainsString('browser', $sql);
        $this->assertStringNotContainsString('addon_custom', $sql);
        // Only one real filter, so no AND
        $this->assertStringNotContainsString(' AND ', $sql);
    }

    /**
     * @test
     */
    public function test_get_sql_where_with_alias(): void
    {
        $filters = [
            'browser' => ['contains', 'Fire'],
        ];

        $ref = new \ReflectionMethod(\wp_slimstat_db::class, '_get_sql_where');

        $sql = $ref->invoke(null, $filters, 't1');

        $this->assertStringContainsString('t1.browser', $sql);
    }

    // ------------------------------------------------------------------
    // get_combined_where — date range integration
    // ------------------------------------------------------------------

    /**
     * @test
     */
    public function test_get_combined_where_includes_date_range(): void
    {
        $start = 1700000000;
        $end   = 1700086400;

        // Set filters_normalized with a date range via Reflection.
        $ref = new \ReflectionProperty(\wp_slimstat_db::class, 'filters_normalized');
        $ref->setValue(null, [
            'columns' => [
                'browser' => ['equals', 'Firefox'],
            ],
            'utime' => [
                'start' => $start,
                'end'   => $end,
            ],
        ]);

        $sql = \wp_slimstat_db::get_combined_where('', '*', true);

        // Should contain BETWEEN with both timestamps
        $this->assertStringContainsString('BETWEEN', $sql);
        $this->assertStringContainsString((string) $start, $sql);
        $this->assertStringContainsString((string) $end, $sql);
        // Should also contain the browser filter
        $this->assertStringContainsString('browser', $sql);
    }

    /**
     * @test
     */
    public function test_get_combined_where_without_date_filters(): void
    {
        $ref = new \ReflectionProperty(\wp_slimstat_db::class, 'filters_normalized');
        $ref->setValue(null, [
            'columns' => [
                'country' => ['equals', 'DE'],
            ],
            'utime' => [
                'start' => 1700000000,
                'end'   => 1700086400,
            ],
        ]);

        $sql = \wp_slimstat_db::get_combined_where('', '*', false);

        // Date filters disabled — BETWEEN should NOT appear
        $this->assertStringNotContainsString('BETWEEN', $sql);
        // Column filter should still be present
        $this->assertStringContainsString('country', $sql);
    }

    /**
     * @test
     */
    public function test_get_combined_where_falls_back_to_1_equals_1_when_no_column_filters(): void
    {
        $ref = new \ReflectionProperty(\wp_slimstat_db::class, 'filters_normalized');
        $ref->setValue(null, [
            'columns' => [],
            'utime' => [
                'start' => 1700000000,
                'end'   => 1700086400,
            ],
        ]);

        $sql = \wp_slimstat_db::get_combined_where('', '*', true);

        // When no column filters, the WHERE should contain 1=1
        $this->assertStringContainsString('1=1', $sql);
        // And date range should still be present
        $this->assertStringContainsString('BETWEEN', $sql);
    }

    /**
     * @test
     */
    public function test_get_combined_where_appends_to_existing_where(): void
    {
        $ref = new \ReflectionProperty(\wp_slimstat_db::class, 'filters_normalized');
        $ref->setValue(null, [
            'columns' => [
                'language' => ['equals', 'en-us'],
            ],
            'utime' => [
                'start' => 1700000000,
                'end'   => 1700086400,
            ],
        ]);

        $sql = \wp_slimstat_db::get_combined_where('resource IS NOT NULL', '*', true);

        // The pre-existing WHERE should be preserved
        $this->assertStringContainsString('resource IS NOT NULL', $sql);
        // The column filter should be appended with AND
        $this->assertStringContainsString('language', $sql);
        // Date range too
        $this->assertStringContainsString('BETWEEN', $sql);
    }

    // ------------------------------------------------------------------
    // get_top — ORDER BY with expression columns carrying as_column
    // ------------------------------------------------------------------

    /**
     * Run get_top() against the mock connection and return every SQL string it executed.
     *
     * @param array<string,mixed> $args get_top() array arguments
     * @return string[]
     */
    private function captureGetTopSql(array $args): array
    {
        $captured = [];
        $this->wpdb->shouldReceive('get_results')
            ->andReturnUsing(static function ($sql) use (&$captured) {
                $captured[] = (string) $sql;
                return [];
            });

        // get_top() unconditionally allows caching; the lookup must miss so the
        // query actually reaches get_results().
        $this->stubTransientCacheMiss();

        $ref = new \ReflectionProperty(\wp_slimstat_db::class, 'filters_normalized');
        $ref->setValue(null, ['misc' => ['limit_results' => 20]]);

        \wp_slimstat_db::get_top($args + ['use_date_filters' => false]);

        return $captured;
    }

    /**
     * The ORDER BY clause (through to the end of the SQL) of the single query a
     * get_top() call executed — asserting on the way that a query WAS executed and
     * that it carries an ORDER BY at all, so each test keeps only its distinctive
     * assertions and an absent ORDER BY cannot make substr() hand back the whole
     * statement as the "clause".
     */
    public function test_get_top_sql_debug_contains_the_executed_grouping(): void
    {
        Functions\when('esc_html')->alias(static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'));
        \wp_slimstat::$settings['show_sql_debug'] = 'on';
        \wp_slimstat_db::$debug_message = '';
        $sql = $this->captureGetTopSql(['columns' => 'referer']);
        $this->assertNotEmpty($sql);
        $this->assertStringContainsString('GROUP BY', \wp_slimstat_db::$debug_message);
        $this->assertStringContainsString(esc_html($sql[0]), \wp_slimstat_db::$debug_message);
    }

    private function getTopOrderClause(array $args): string
    {
        $captured = $this->captureGetTopSql($args);
        $this->assertNotEmpty($captured, 'get_top() executed no query at all');

        $orderPos = stripos($captured[0], 'ORDER BY');
        $this->assertNotFalse($orderPos, "no ORDER BY in: {$captured[0]}");

        return substr($captured[0], (int) $orderPos);
    }

    /**
     * BUG GUARD — the tie-break must order by the ALIAS, never by the aliased
     * expression. `$_column` is rewritten to "<expr> AS <alias>" before the
     * tie-break block, and appending THAT produced
     *
     *     ORDER BY counthits DESC, REPLACE(...) AS referer ASC
     *
     * which MySQL rejects ("near 'AS referer ASC'") — every as_column report
     * (Top Referring Domains, platform, trailing-slash resource, language)
     * rendered empty while the identical query without the tie-break had worked.
     *
     * @test
     */
    public function test_get_top_tiebreak_orders_by_alias_not_aliased_expression(): void
    {
        $orderClause = $this->getTopOrderClause([
            'columns'   => 'REPLACE( SUBSTRING_INDEX( ( SUBSTRING_INDEX( ( SUBSTRING_INDEX( referer, "://", -1 ) ), "/", 1 ) ), ".", -5 ), "www.", "" )',
            'as_column' => 'referer',
        ]);

        // An aliased expression inside ORDER BY is a syntax error, full stop.
        $this->assertStringNotContainsStringIgnoringCase(
            ' AS ',
            $orderClause,
            "ORDER BY carries an aliased expression — invalid SQL: {$orderClause}"
        );

        // The tie-break itself must still be there, spelled as the bare alias.
        $this->assertMatchesRegularExpression(
            '/ORDER BY\s+counthits DESC,\s*referer ASC/i',
            $orderClause,
            "tie-break on the alias is missing: {$orderClause}"
        );
    }

    /**
     * BUG GUARD (companion) — when the caller already orders by the alias, no
     * tie-break is appended. Under the defect the containment check searched
     * $_order_by for the whole "<expr> AS <alias>" string, which can essentially
     * never match, so a duplicate (and invalid) sort column was appended even
     * when the caller had ordered by the column already.
     *
     * @test
     */
    public function test_get_top_no_duplicate_tiebreak_when_caller_orders_by_alias(): void
    {
        $orderClause = $this->getTopOrderClause([
            'columns'   => 'CONCAT("p-", SUBSTRING(platform, 1, 3))',
            'as_column' => 'platform',
            'order_by'  => 'platform ASC',
        ]);

        $this->assertStringNotContainsStringIgnoringCase(' AS ', $orderClause);
        $this->assertSame(
            1,
            substr_count(strtolower($orderClause), 'platform'),
            "the sort column appears more than once: {$orderClause}"
        );
    }

    // ------------------------------------------------------------------
    // visitor_id_expr — the identity ladder consults the schema IN FRONT OF US
    // ------------------------------------------------------------------
    //
    // The upgrade contract (S7/P1) means an upgraded site legitimately serves v6
    // reports from a v5 table until the admin runs the migration screen: vid_hash
    // (AddVisitIdentity, required-but-deferred) and, on pre-fingerprint installs,
    // fingerprint may be absent for an unbounded window. Naming an absent column
    // is an Unknown-column rejection that get_results() reports identically to
    // "no visitors" — measured live: every goal, funnel and unique-visitor count
    // on this workspace's own upgraded database. The ladder must be built from
    // the tiers the table actually has; on a complete schema it must stay
    // byte-identical to the historical spelling (the parity pin).

    /**
     * A dedicated ANALYTICS-handle mock expecting exactly one SHOW COLUMNS against
     * the prefixed stats table. Deliberately distinct from $GLOBALS['wpdb'] (which
     * carries no get_results expectation, so a probe against the WordPress
     * connection fails the test): C44 external-DB users' stats live on another
     * server, and probing the wrong handle would silently mis-shape the ladder
     * exactly for them. The exact-SQL ->with() pins the probed table and prefix.
     *
     * @param string[]|null $columns Field names the probe reports, or null for
     *                               "probe unreadable" (get_results answers []).
     */
    private function expectSchemaProbe(string $prefix, ?array $columns): void
    {
        $rows = [];
        foreach ((array) $columns as $column) {
            $rows[] = ['Field' => $column, 'Type' => 'varchar(255)'];
        }

        \wp_slimstat::$wpdb->shouldReceive('get_results')
            ->once()
            ->with('SHOW COLUMNS FROM `' . $prefix . 'slim_stats`', Mockery::any())
            ->andReturn($rows);
    }

    private function invokeVisitorIdExpr(): string
    {
        $m = new \ReflectionMethod(\wp_slimstat_db::class, 'visitor_id_expr');
        $m->setAccessible(true);

        return (string) $m->invoke(null, 't1');
    }

    private function armSchemaProbe(?array $columns, string $prefix): void
    {
        $analytics = Mockery::mock('wpdb');
        $analytics->last_error = '';
        $analytics->shouldReceive('suppress_errors')->andReturn(false);
        \wp_slimstat::$wpdb = $analytics;

        $this->expectSchemaProbe($prefix, $columns);
        $GLOBALS['wpdb']->prefix = $prefix;
    }

    private function visitorIdExprWithSchema(?array $columns, string $prefix = 'wp_'): string
    {
        $this->armSchemaProbe($columns, $prefix);

        return $this->invokeVisitorIdExpr();
    }

    private function invokeRecentColumns(): array
    {
        $m = new \ReflectionMethod(\wp_slimstat_db::class, 'recent_columns');
        $m->setAccessible(true);

        return (array) $m->invoke(null);
    }

    private function recentColumnsWithSchema(?array $columns, string $prefix = 'wp_'): array
    {
        $this->armSchemaProbe($columns, $prefix);

        return $this->invokeRecentColumns();
    }

    /**
     * The complete '*' list get_recent() serves — the assertion twin of
     * recent_columns()'s own manifest literal, spelled out here so the pin
     * cannot be satisfied by reading the constant it checks.
     */
    private function recentManifest(): array
    {
        return ['id', 'ip', 'dt', 'username', 'referer', 'resource', 'browser', 'platform', 'country', 'city', 'content_type', 'notes', 'visit_id', 'server_latency', 'page_performance', 'browser_version', 'browser_type', 'language', 'fingerprint', 'user_agent', 'resolution', 'screen_width', 'screen_height', 'category', 'author', 'content_id', 'outbound_resource', 'tz_offset', 'dt_out'];
    }

    /**
     * BUG GUARD — an upgraded table without vid_hash must get a ladder without
     * the vid_hash tier, not a query MySQL rejects.
     *
     * @test
     */
    public function test_visitor_id_ladder_omits_vid_hash_when_the_table_lacks_it(): void
    {
        $expr = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint']);

        $this->assertSame(
            "COALESCE(t1.fingerprint, CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $expr,
            'the ladder must skip the tier whose column the upgraded table does not have'
        );
    }

    /**
     * BUG GUARD (older half of the same window) — a pre-fingerprint table keeps
     * only the universal tiers.
     *
     * @test
     */
    public function test_visitor_id_ladder_on_an_ancient_table_keeps_only_universal_tiers(): void
    {
        $expr = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource']);

        $this->assertSame(
            "COALESCE(CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $expr
        );
    }

    /**
     * PARITY PIN — on a complete schema the ladder is byte-identical to the
     * historical spelling, so goals/funnels answers cannot move on any site
     * whose migration has run (and every fresh install).
     *
     * @test
     */
    public function test_visitor_id_ladder_is_byte_identical_on_a_complete_schema(): void
    {
        $expr = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint', 'vid_hash']);

        $this->assertSame(
            "COALESCE(t1.fingerprint, HEX(t1.vid_hash), CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $expr
        );
    }

    /**
     * FAIL-OPEN PIN — an unreadable probe must not change grouping semantics: the
     * declared (manifest) ladder is emitted, and a genuinely missing column then
     * surfaces exactly as it did before the probe existed.
     *
     * @test
     */
    public function test_visitor_id_ladder_assumes_the_manifest_when_the_probe_cannot_read(): void
    {
        $expr = $this->visitorIdExprWithSchema(null);

        $this->assertSame(
            "COALESCE(t1.fingerprint, HEX(t1.vid_hash), CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $expr
        );
    }

    /**
     * CASE PIN (blind-review finding) — MySQL column identifiers are
     * case-insensitive, so a table whose dump spells `Fingerprint` and `VID_HASH`
     * satisfies the historical SQL and must get the FULL ladder. Reading case as
     * absence silently regrouped every cookieless visitor per-session — different
     * answers, no error anywhere, on a schema the pre-probe code served correctly.
     *
     * @test
     */
    public function test_visitor_id_ladder_matches_columns_case_insensitively(): void
    {
        $expr = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'Fingerprint', 'VID_HASH']);

        $this->assertSame(
            "COALESCE(t1.fingerprint, HEX(t1.vid_hash), CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $expr
        );
    }

    /**
     * COST PIN — one SHOW COLUMNS per request, not one per funnel step: the
     * probe expectation carries ->once(), so a second build hitting the database
     * again fails this test. A silent regression to N probes per funnel chain is
     * exactly the class this performance programme exists to keep out.
     *
     * @test
     */
    public function test_visitor_id_ladder_probes_once_per_request(): void
    {
        $first  = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint', 'vid_hash']);
        $second = $this->invokeVisitorIdExpr();

        $this->assertSame($first, $second);
    }

    /**
     * MULTISITE PIN — switch_to_blog changes the table prefix mid-request, and
     * each prefix must get its OWN probe and its own ladder: blog A migrated and
     * blog B not is a legitimate simultaneous state. A memo keyed on anything
     * but the prefix serves blog A's ladder to blog B's table.
     *
     * @test
     */
    public function test_visitor_id_ladder_probes_per_prefix(): void
    {
        $degraded = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint']);
        $this->assertStringNotContainsString('vid_hash', $degraded);

        // switch_to_blog: new prefix, migrated schema — a SECOND probe (its own
        // ->once() expectation) must fire and answer with the full ladder.
        $this->expectSchemaProbe('site7_', ['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint', 'vid_hash']);
        $GLOBALS['wpdb']->prefix = 'site7_';

        $this->assertSame(
            "COALESCE(t1.fingerprint, HEX(t1.vid_hash), CONCAT('v_', t1.visit_id), CONCAT('ip_', t1.ip))",
            $this->invokeVisitorIdExpr()
        );
    }

    /**
     * BUG GUARD (D74) — v5's own updater added `fingerprint` and `tz_offset` at
     * 4.8.4.1, and the deferred-DDL upgrade contract makes a pre-4.8.4.1 table a
     * legitimate serving state under v6. get_recent('*') naming either one is an
     * Unknown-column rejection that get_results() reports identically to "no
     * visits" — the Access Log renders empty with no error anywhere.
     *
     * @test
     */
    public function test_recent_columns_drop_what_a_pre_4841_table_lacks(): void
    {
        $vintage = array_values(array_diff($this->recentManifest(), ['fingerprint', 'tz_offset']));

        $this->assertSame(
            $vintage,
            $this->recentColumnsWithSchema($vintage)
        );
    }

    /**
     * PARITY PIN — on a complete (migrated) schema the '*' list is byte-identical
     * to the historical spelling, in the historical order, and columns the table
     * has BEYOND the list (vid_hash, ua_id) must not leak into it: the list is a
     * pinned contract, not "whatever the table holds".
     *
     * @test
     */
    public function test_recent_columns_are_byte_identical_on_a_complete_schema(): void
    {
        $migrated = array_merge($this->recentManifest(), ['vid_hash', 'ua_id']);

        $this->assertSame(
            $this->recentManifest(),
            $this->recentColumnsWithSchema($migrated)
        );
    }

    /**
     * FAIL-OPEN PIN — an unreadable probe keeps the full list, exactly the
     * pre-probe behaviour: a genuinely missing column then surfaces as the same
     * SQL error it always was, instead of the probe silently narrowing the
     * Access Log on a transient failure.
     *
     * @test
     */
    public function test_recent_columns_assume_the_manifest_when_the_probe_cannot_read(): void
    {
        $this->assertSame(
            $this->recentManifest(),
            $this->recentColumnsWithSchema(null)
        );
    }

    /**
     * COST PIN — recent_columns() rides the SAME memoised probe as the identity
     * ladder: expectSchemaProbe() carries ->once(), so if the '*' expansion
     * issued its own SHOW COLUMNS after the ladder already probed, Mockery
     * fails this test on the second call.
     *
     * @test
     */
    public function test_recent_columns_share_the_ladder_probe(): void
    {
        $migrated = array_merge($this->recentManifest(), ['vid_hash']);
        $this->visitorIdExprWithSchema($migrated);

        $this->assertSame($this->recentManifest(), $this->invokeRecentColumns());
    }
    public function test_data_size_uses_literal_table_name_on_analytics_handle(): void
    {
        Functions\when('number_format_i18n')->alias(static fn ($value, $decimals) => number_format($value, $decimals));
        $analytics = Mockery::mock('wpdb');
        $analytics->shouldReceive('esc_like')->once()->with('wp_slim_stats')->andReturn('wp\\_slim\\_stats');
        $analytics->shouldReceive('prepare')->once()->with('SHOW TABLE STATUS LIKE %s', 'wp\\_slim\\_stats')->andReturn('prepared-exact-table');
        $analytics->shouldReceive('get_row')->once()->with('prepared-exact-table', 'ARRAY_A', 0)->andReturn(['Data_length' => 1024, 'Index_length' => 1024]);
        \wp_slimstat::$wpdb = $analytics;
        $this->assertSame('2.00 KB', \wp_slimstat_db::get_data_size());
    }

    public function test_same_prefix_on_another_database_uses_its_actual_columns(): void
    {
        $first = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource', 'fingerprint', 'vid_hash']);
        $this->assertStringContainsString('vid_hash', $first);
        $second = $this->visitorIdExprWithSchema(['id', 'ip', 'dt', 'visit_id', 'resource']);
        $this->assertStringNotContainsString('vid_hash', $second);
        $this->assertStringNotContainsString('fingerprint', $second);
        $this->assertSame($second, $this->invokeVisitorIdExpr());
    }

}
