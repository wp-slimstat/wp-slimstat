<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Tracker;

use Brain\Monkey\Functions;
use SlimStat\Tracker\Utils;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Regression (D43): Utils::isNewVisitor() must use a LIMIT 1 existence lookup (not COUNT),
 * touch zero transients, and short-circuit under hash_ip / anonymize_ip privacy modes.
 */
class IsNewVisitorBoundedTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $savedWpdb;
    /** @var array<string, mixed> */
    private array $savedSettings = [];
    /** @var list<string> */
    private array $transientReads = [];
    /** @var list<string> */
    private array $transientWrites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedWpdb       = \wp_slimstat::$wpdb;
        $this->savedSettings   = \wp_slimstat::$settings;
        $this->transientReads  = [];
        $this->transientWrites = [];

        \wp_slimstat::$settings = ['hash_ip' => 'off', 'anonymize_ip' => 'off'];

        Functions\stubs([
            'get_transient' => function (string $key) {
                $this->transientReads[] = $key;
                return false;
            },
            'set_transient' => function (string $key, $value, $ttl = 0): bool {
                $this->transientWrites[] = $key;
                return true;
            },
            'wp_json_encode'            => static fn($data, $flags = 0) => json_encode($data, $flags),
            'wp_using_ext_object_cache' => false,
            'apply_filters'             => static fn($tag, $value) => $value,
        ]);
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$wpdb     = $this->savedWpdb;
        \wp_slimstat::$settings = $this->savedSettings;
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    private function makeDb(): object
    {
        return new class {
            public string $prefix           = 'wp_';
            public int $rowsForFingerprint  = 0;
            public int $rowsRead            = 0;
            /** @var list<string> */
            public array $queries = [];

            public function prepare($sql, ...$args)
            {
                foreach ($args as $v) {
                    $sql = (string) preg_replace('/%[dsf]/', is_int($v) ? (string) $v : "'" . $v . "'", (string) $sql, 1);
                }
                return $sql;
            }

            public function get_var($sql)
            {
                $this->queries[] = trim((string) preg_replace('/\s+/', ' ', (string) $sql));
                if (preg_match('/LIMIT\s+(\d+)/i', (string) $sql, $m)) {
                    $this->rowsRead += min($this->rowsForFingerprint, (int) $m[1]);
                    return $this->rowsForFingerprint > 0 ? 1 : null;
                }
                $this->rowsRead += $this->rowsForFingerprint;
                return (string) $this->rowsForFingerprint;
            }
        };
    }

    public function testExistenceProbeIsBoundedAndNeverTouchesTransients(): void
    {
        $db                 = $this->makeDb();
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        foreach ([
            'no history is new'     => [0, true],
            'one prior row'         => [1, false],
            'heavy visitor history' => [2787, false],
        ] as $label => [$rows, $expected]) {
            $db->rowsForFingerprint = $rows;
            $db->queries            = [];
            $db->rowsRead           = 0;
            $this->transientReads   = [];
            $this->transientWrites  = [];

            $this->assertSame($expected, Utils::isNewVisitor('fingerprint-under-test'), $label);
            $this->assertLessThanOrEqual(1, $db->rowsRead, "At most 1 row read ({$label})");

            $sql = $db->queries[0] ?? '';
            $this->assertMatchesRegularExpression('/\bLIMIT\s+1\b/i', $sql);
            $this->assertDoesNotMatchRegularExpression('/\bCOUNT\s*\(/i', $sql);
            $this->assertSame([], $this->transientReads, 'Must not read transients');
            $this->assertSame([], $this->transientWrites, 'Must not write transients');
        }
    }

    public function testPrivacyModesIssueZeroQueries(): void
    {
        $db                 = $this->makeDb();
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        foreach (['hash_ip', 'anonymize_ip'] as $setting) {
            \wp_slimstat::$settings           = ['hash_ip' => 'off', 'anonymize_ip' => 'off'];
            \wp_slimstat::$settings[$setting] = 'on';
            $db->queries                      = [];

            $this->assertFalse(Utils::isNewVisitor('fingerprint-under-test'));
            $this->assertSame([], $db->queries, "{$setting}=on must issue no query");
        }
    }
}
