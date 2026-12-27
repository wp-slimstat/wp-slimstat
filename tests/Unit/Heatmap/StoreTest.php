<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Heatmap;

use Brain\Monkey\Functions;
use SlimStat\Heatmap\Store;
use SlimStat\StorageOptimization\SiteStorage;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class StoreTest extends WpSlimstatTestCase
{
	/** @var string[] */
	private array $queries = [];

	/** @var mixed What the next write reports. */
	private $result = 1;

	private array $settings = [];

	/** @var array|null The pageview row ingest looks up. */
	private $view = ['resource' => '/about?ref=nav', 'dt' => 1700000000];

	protected function setUp(): void
	{
		parent::setUp();
		$this->queries  = [];
		$this->result   = 1;
		$this->settings = \wp_slimstat::$settings;
		\wp_slimstat::$degradations = [];
		Functions\stubTranslationFunctions();
		Functions\when('update_option')->alias(static function ($name, $value) {
			$GLOBALS['slimstat_test_options'][$name] = $value;
			return true;
		});
		Functions\when('wp_cache_delete')->justReturn(true);

		$db          = \Mockery::mock(\wpdb::class);
		$db->prefix  = 'wp_';
		$db->options = 'wp_options';
		$db->last_error = '';
		$db->users   = 'wp_users';
		$db->shouldReceive('suppress_errors')->andReturn(false);
		$db->shouldReceive('get_var')->andReturn('utf8mb4_unicode_ci');
		$db->shouldReceive('get_row')->andReturnUsing(fn() => $this->view);
		$db->shouldReceive('prepare')->andReturnUsing(static fn($sql, ...$args) => vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), is_array($args[0] ?? null) ? $args[0] : $args));
		$db->shouldReceive('query')->andReturnUsing(function ($sql) {
			$this->queries[] = $sql;
			return 0 === strpos($sql, 'INSERT INTO `wp_options`') || 0 === strpos($sql, 'DELETE FROM `wp_options`') ? 1 : $this->result;
		});
		$GLOBALS['wpdb']  = $db;
		\wp_slimstat::$wpdb = $db;
	}

	protected function tearDown(): void
	{
		\wp_slimstat::$settings = $this->settings;
		\wp_slimstat::$wpdb     = null;
		$GLOBALS['slimstat_test_options'] = [];
		unset($_SERVER['HTTP_DNT']);
		parent::tearDown();
	}

	private function heatmapQueries(): array
	{
		return array_values(array_filter($this->queries, static fn($q) => false !== strpos($q, 'slim_heatmap')));
	}

	public function test_unknown_level_reads_as_off_and_capture_needs_a_viewer(): void
	{
		\wp_slimstat::$settings['heatmap_capture'] = 'everything';
		self::assertSame('off', Store::level());

		\wp_slimstat::$settings['heatmap_capture'] = 'main';
		Functions\when('has_filter')->justReturn(false);
		self::assertFalse(Store::capturing(), 'Free-only sites collect nothing: no viewer');
		Functions\when('has_filter')->justReturn(true);
		self::assertTrue(Store::capturing());
	}

	/** DDL only for an admin, on a page load, with capture on and no recorded failure. */
	public function test_setup_runs_only_from_an_admin_page_load(): void
	{
		\wp_slimstat::$settings['heatmap_capture'] = 'full';
		Functions\when('has_filter')->justReturn(true);
		Functions\when('wp_doing_cron')->justReturn(false);

		$cases = [
			'ajax'           => [true, true, []],
			'non-admin'      => [false, false, []],
			'failed before'  => [false, true, ['error' => 'Could not create wp_slim_heatmap']],
			'already ready'  => [false, true, ['schema' => Store::SCHEMA, 'error' => '']],
		];
		foreach ($cases as $label => [$ajax, $admin, $state]) {
			$this->queries = [];
			$GLOBALS['slimstat_test_options'] = [Store::STATE => $state];
			Functions\when('wp_doing_ajax')->justReturn($ajax);
			Functions\when('current_user_can')->justReturn($admin);
			Store::maybeSetup();
			self::assertSame([], $this->heatmapQueries(), $label);
		}
	}

	/** A new table would stop an open storage change, so setup waits and later runs without a click. */
	public function test_setup_waits_while_a_storage_change_is_open(): void
	{
		\wp_slimstat::$settings['heatmap_capture'] = 'full';
		Functions\when('has_filter')->justReturn(true);
		Functions\when('wp_doing_cron')->justReturn(false);
		Functions\when('wp_doing_ajax')->justReturn(false);
		Functions\when('current_user_can')->justReturn(true);
		$GLOBALS['slimstat_test_options'] = [SiteStorage::OPTION => ['phase' => 'active']];

		Store::maybeSetup();
		self::assertSame([], $this->queries);
		self::assertArrayNotHasKey(Store::STATE, $GLOBALS['slimstat_test_options'], 'waiting is not a failure');

		unset($GLOBALS['slimstat_test_options'][SiteStorage::OPTION]);
		$this->result = false;
		Store::maybeSetup();
		self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS', $this->heatmapQueries()[0] ?? '', 'setup runs once the change is closed');
	}

	/** A failed CREATE is recorded for the Retry card, capture stays off, the claim is released. */
	public function test_failed_create_is_recorded_and_releases_the_claim(): void
	{
		$this->result = false;
		$GLOBALS['wpdb']->last_error = 'CREATE command denied';
		$GLOBALS['slimstat_test_options'] = [];

		try {
			Store::setup();
			self::fail('setup() must throw when CREATE fails');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('CREATE command denied', $e->getMessage());
		}

		self::assertFalse(Store::ready());
		self::assertStringContainsString('CREATE command denied', $GLOBALS['slimstat_test_options'][Store::STATE]['error']);
		self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS `wp_slim_heatmap_elements`', $this->heatmapQueries()[0]);
		self::assertStringStartsWith('DELETE FROM `wp_options`', end($this->queries), 'claim released');
	}

	public function test_purge_uses_the_retention_cutoff_and_reports_failure(): void
	{
		\wp_slimstat::$settings['auto_purge'] = 30;
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];

		Store::purge();
		self::assertCount(2, $this->heatmapQueries());
		self::assertMatchesRegularExpression('/^DELETE FROM wp_slim_heatmap WHERE kind IN \(0, 1\) AND dt < \d+ LIMIT 50000$/', $this->heatmapQueries()[0]);

		$this->result = false;
		Store::purge();
		self::assertArrayHasKey('purge (heatmap rows)', \wp_slimstat::$degradations);

		$this->queries = [];
		\wp_slimstat::$settings['auto_purge'] = 0;
		Store::purge();
		self::assertSame([], $this->heatmapQueries(), 'retention off purges nothing');
	}

	public function test_full_batch_continues_with_capture_off_and_stops_when_empty(): void
	{
		\wp_slimstat::$settings['auto_purge'] = 30;
		\wp_slimstat::$settings['heatmap_capture'] = 'off';
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];
		$this->result = 50000;
		Functions\expect('wp_next_scheduled')->once()->with(Store::PURGE_HOOK)->andReturn(false);
		Functions\expect('wp_schedule_single_event')->once()->with(\Mockery::type('int'), Store::PURGE_HOOK, [], true)->andReturn(true);
		Functions\when('is_wp_error')->justReturn(false);
		Store::purge();
		self::assertTrue($GLOBALS['slimstat_test_options'][Store::PURGE_PENDING]);
		self::assertCount(2, $this->heatmapQueries());
		$this->result = 0;
		Store::purge();
		self::assertFalse($GLOBALS['slimstat_test_options'][Store::PURGE_PENDING]);
		self::assertCount(4, $this->heatmapQueries());
		self::assertStringStartsWith('DELETE FROM `wp_options`', end($this->queries));
	}

	public function test_another_workers_live_lease_prevents_duplicate_cleanup(): void
	{
		\wp_slimstat::$settings['auto_purge'] = 30;
		$GLOBALS['slimstat_test_options'] = [
			Store::STATE => ['schema' => Store::SCHEMA],
			Store::PURGE_CLAIM => (time() + 900) . ':other-worker',
		];
		Functions\expect('wp_schedule_single_event')->never();
		Store::purge();
		self::assertSame([], $this->queries);
	}

	public function test_existing_continuation_is_not_scheduled_twice(): void
	{
		\wp_slimstat::$settings['auto_purge'] = 30;
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];
		$this->result = 50000;
		Functions\expect('wp_next_scheduled')->once()->with(Store::PURGE_HOOK)->andReturn(time() + 60);
		Functions\expect('wp_schedule_single_event')->never();
		Store::purge();
		self::assertTrue($GLOBALS['slimstat_test_options'][Store::PURGE_PENDING]);
		self::assertCount(2, $this->heatmapQueries());
	}

	/** Heatmap rows reach a person only through the pageview, so they are erased first. */
	public function test_eraser_runs_before_pageviews_and_only_once_tables_exist(): void
	{
		Functions\expect('is_email')->once()->with("o'neil@example.com")->andReturn("o'neil@example.com");
		$existing = ['slimstat-events' => [], 'slimstat-pageviews' => []];
		self::assertSame($existing, Store::erasers($existing));

		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];
		self::assertSame(['slimstat-heatmap', 'slimstat-events', 'slimstat-pageviews'], array_keys(Store::erasers($existing)));

		\wp_slimstat::$wpdb->shouldReceive('get_col')->andReturnUsing(function ($sql) {
			$this->queries[] = $sql;
			return ['7', '9'];
		});
		$result = Store::erase("o'neil@example.com");
		// A plain read finds the parents; only the delete takes locks, on those parents' clicks.
		self::assertSame("SELECT DISTINCT h.id FROM wp_slim_heatmap h INNER JOIN wp_slim_stats s ON s.id = h.id WHERE s.email = 'o'neil@example.com' LIMIT 500", $this->heatmapQueries()[0]);
		self::assertSame('DELETE h, e FROM wp_slim_heatmap h LEFT JOIN wp_slim_heatmap_elements e ON e.sel = h.sel WHERE h.id IN (7,9)', $this->heatmapQueries()[1]);
		self::assertTrue($result['items_removed']);
		self::assertTrue($result['done']);

		// Pageview erasure passes the parents it has locked, so nothing searches by email.
		$this->queries = [];
		Functions\expect('is_email')->once()->andReturn(true);
		$result = Store::erase("o'neil@example.com", 1, ['12']);
		self::assertSame('DELETE h, e FROM wp_slim_heatmap h LEFT JOIN wp_slim_heatmap_elements e ON e.sel = h.sel WHERE h.id IN (12)', $this->heatmapQueries()[0]);
		self::assertStringNotContainsString('email', implode("\n", $this->queries));
		self::assertTrue($result['done']);
	}

	/** Without the optional email index each call erases 500 parents, and the next call continues. */
	public function test_standalone_erasure_pages_through_500_parents(): void
	{
		Functions\expect('is_email')->once()->andReturn(true);
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];
		\wp_slimstat::$wpdb->shouldReceive('get_col')->andReturn(array_map('strval', range(1, 500)));
		self::assertFalse(Store::erase('person@example.com')['done']);
	}

	private function readyToIngest(string $level = 'full'): void
	{
		$this->stubCommonWpFunctions();
		Functions\when('has_filter')->justReturn(true);
		\wp_slimstat::$settings = array_merge(\wp_slimstat::$settings, [
			'heatmap_capture' => $level,
			'heatmap_rate'    => 10000,
			'heatmap_pages'   => '',
			'gdpr_enabled'    => 'off',
			'do_not_track'    => 'on',
		]);
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['schema' => Store::SCHEMA]];
	}

	private function batch(array $rows, array $selectors = [], ?array $scroll = null): string
	{
		return json_encode(['v' => 1, 'vw' => 1280, 'vh' => 720, 's' => $selectors, 'r' => $rows] + (null === $scroll ? [] : ['sc' => $scroll]));
	}

	/** @dataProvider pageListCases */
	public function test_page_lists_gate_both_tracker_params_and_ingestion(string $pages, string $page, bool $matches, ?string $requestUri = null): void
	{
		$this->readyToIngest();
		\wp_slimstat::$settings['heatmap_pages'] = $pages;
		$this->view = ['resource' => $page, 'dt' => 1700000000];
		self::assertSame($matches ? ['l' => 'full', 'r' => 10000] : null, Store::params($requestUri ?? $page));
		self::assertSame($matches ? 1 : 0, Store::ingest(42, $this->batch([[0, 1, 0, 1, 1, 1, 1]])));
		if (!$matches) {
			self::assertSame([], $this->heatmapQueries(), 'excluded pages must not write heatmap data');
		}
	}

	public static function pageListCases(): array
	{
		$cases = [];
		foreach (["\n", "\r\n", "\r", ', ', ' ', "\t", " ,\r\n\t, "] as $separator) {
			$pages = '/product-range-1/*' . $separator . '/product-range-2/*';
			foreach (['/product-range-1/song/', '/product-range-2/song/'] as $page) {
				$cases[json_encode($separator) . $page] = [$pages, $page, true];
			}
			$cases[json_encode($separator) . 'excluded'] = [$pages, '/members/', false];
		}
		return $cases + [
			'empty means all pages' => ['', '/members/', true],
			'blank lines mean all pages' => [" \r\n\t ", '/members/', true],
			'separators alone do not enable all pages' => [",\n,", '/members/', false],
			'wildcard includes section root' => ['/section/*', '/section/', true],
			'wildcard requires slash' => ['/section/*', '/section', false],
			'wildcard includes descendants' => ['/section/*', '/section/one/two/', true],
			'case insensitive, query and fragment ignored' => ['/SECTION/*', '/section/?ref=nav#top', true],
			'plain permalink' => ["/?p=12\n/?page_id=34", '/?page_id=34&ref=nav', true],
			'plain permalink excluded' => ["/?p=12\n/?page_id=34", '/?p=56', false],
			'pasted URL counts as its path' => ['https://example.com/section/*', '/section/', true],
			'pasted URL, other page' => ['https://example.com/section/*', '/members/', false],
			'pasted URLs, one per line' => ["https://example.com/a/\nHTTP://example.com/b/", '/b/', true],
			'pasted URLs collapsed into spaces' => ['https://example.com/a/ https://example.com/b/', '/b/', true],
			'bare origin is the home page' => ['https://example.com', '/', true],
			'bare origin is only the home page' => ['https://example.com', '/members/', false],
			'pasted plain permalink' => ['https://example.com?p=12', '/?p=12', true],
			'entry query and fragment ignored' => ['https://example.com/pricing/?ref=nav#plans', '/pricing/', true],
			'encoded entry matches stored path' => ['/my%20page/', '/my page/', true],
			// 6.1.2 matched these; splitting on every space lost them.
			'space inside a path, single entry' => ['/my page/', '/my page/', true],
			'space inside a path, comma list' => ['/shop/, /my page/', '/my page/', true],
			'space inside a path, line list' => ["/shop/\n/search/big sale/*", '/search/big sale/now/', true],
			'space inside a path is not a separator' => ['/my page/', '/my', false],
			'a URL inside a path is not an origin' => ['/go/https://example.com/x', '/go/https://example.com/x', true],
			// A star after a space belongs to its entry; only explicit separators may split it.
			'lone star after a space is not match-all' => ['/report *', '/members/', false],
			'lone star after a space stays in its entry' => ['/report *', '/report 2026', true],
			'ambiguous star-led entry never broadens capture' => ['/one/* *checkout*', '/my-checkout-page/', false],
			'explicit star-led entry' => ['/one/*, *checkout*', '/my-checkout-page/', true],
			'space before wildcard suffix stays in its path' => ['/report *2026*, /shop/*', '/report 2026', true],
			'wildcard suffix never captures an unlisted path' => ['/report *2026*, /shop/*', '/private/2026/', false],
			'single wildcard suffix never broadens capture' => ['/report *2026*', '/private/2026/', false],
			'explicit entry keeps space before slash' => ["/report /private/*\n/shop/*", '/private/item/', false],
			'literal plus path' => ['/c++/', '/c++/', true, '/c%2B%2B/'],
			'unescaped plus path' => ['/c++/', '/c++/', true],
			'literal plus is not a space' => ['/c++/', '/c /', false, '/c%20/'],
			'encoded plus URL' => ['https://example.com/c%2B%2B/', '/c++/', true, '/c%2B%2B/'],
			'encoded non-ASCII URL' => ['https://example.com/caf%C3%A9/', '/caf%c3%a9/', true, '/caf%C3%A9/'],
			'encoded URL is not a truncated path' => ['https://example.com/caf%C3%A9/', '/caf/', false],
			'encoded comma stays in its path' => ['/report%2C*', '/report,2026', true, '/report%2C2026'],
			'encoded comma never creates match-all' => ['/report%2C*', '/members/', false],
			'encoded fragment cannot select a shorter path' => ['/pricing%23draft/', '/pricing', false],
			'encoded query cannot select a shorter path' => ['/pricing%3Fdraft/', '/pricing', false],
			'pasted encoded delimiter is rejected' => ['https://example.com/pricing%3fdraft/', '/pricing', false],
			'encoded delimiter cannot select home' => ['/%23draft/', '/', false],
			'repeated encoding of a delimiter is rejected' => ['/pricing%2523draft/', '/pricingdraft/', false],
			'rejected entry does not disable another entry' => ["/pricing%23draft/\n/shop/", '/shop/', true],
			'encoded delimiters in query values do not affect the path' => ['/pricing/?ref=%23draft%3F', '/pricing/', true],
			// 6.1.2 matched a wildcard post id; keyed like a visited page it became the home page.
			'wildcard plain permalink' => ['/?p=*', '/?p=12&ref=nav', true],
			'wildcard plain permalink is not the home page' => ['/?p=*', '/', false],
			'wildcard plain permalink, other parameter' => ["/?page_id=1*\n/shop/", '/?p=12', false],
			'pasted wildcard plain permalink' => ['https://example.com/?page_id=*', '/?page_id=34', true],
			'single-character post wildcard' => ['/?p=!', '/?p=7', true],
			'encoded wildcard post ID' => ['/?p=%2A', '/?p=12', true],
			'48 paths' => [implode("\n", array_map(static fn($n) => '/page-' . $n . '/', range(1, 48))), '/page-48/', true],
		];
	}

	/** Each gate the tracker applies is applied again here: a cached page can carry a stale hm. */
	public function test_new_sampling_spreads_visits_and_keeps_cached_v1_trackers_compatible(): void
	{
		$this->readyToIngest();
		\wp_slimstat::$settings['heatmap_rate'] = 2500;
		$old = $this->batch([[0, 1, 0, 5000, 5000, 100, 200]], [['#buy', 'Buy']]);
		$new = str_replace('"v":1', '"v":2', $old);
		self::assertGreaterThan(0, Store::ingest(1, $old), 'cached old bundle keeps its original sample');
		self::assertSame(0, Store::ingest(1, $new));
		self::assertSame(0, Store::ingest(2503, $old));
		self::assertGreaterThan(0, Store::ingest(2503, $new), 'new sample is spread across the block');
	}

	public function test_ingest_refuses_batches_the_site_would_not_record(): void
	{
		$good  = $this->batch([[0, 1, 0, 5000, 5000, 100, 200]], [['#buy', 'Buy']]);
		$cases = [
			'viewer removed'  => [static fn() => Functions\when('has_filter')->justReturn(false), 42, $good],
			'capture off'     => [static fn() => \wp_slimstat::$settings['heatmap_capture'] = 'off', 42, $good],
			'tables missing'  => [static fn() => $GLOBALS['slimstat_test_options'] = [], 42, $good],
			'no pageview id'  => [static fn() => null, 0, $good],
			'oversized'       => [static fn() => null, 42, json_encode(['r' => [], 'pad' => str_repeat('x', Store::MAX_BYTES)])],
			'not json'        => [static fn() => null, 42, '{"r":'],
			'too deep'        => [static fn() => null, 42, '{"r":[[[1]]]}'],
			'sampled out'     => [static fn() => \wp_slimstat::$settings['heatmap_rate'] = 42, 42, $good],
			'do not track'    => [static fn() => $_SERVER['HTTP_DNT'] = '1', 42, $good],
			'page not listed' => [static fn() => \wp_slimstat::$settings['heatmap_pages'] = '/pricing*, /shop', 42, $good],
			'pageview gone'   => [fn() => $this->view = null, 42, $good],
		];
		foreach ($cases as $label => [$arrange, $id, $raw]) {
			$this->readyToIngest();
			$this->view    = ['resource' => '/about?ref=nav', 'dt' => 1700000000];
			$this->queries = [];
			unset($_SERVER['HTTP_DNT']);
			$arrange();
			self::assertSame(0, Store::ingest($id, $raw), $label);
			self::assertSame([], $this->heatmapQueries(), $label);
		}

		// The same batch with every gate open is stored, so each refusal above is the gate's doing.
		$this->readyToIngest();
		$this->view = ['resource' => '/about?ref=nav', 'dt' => 1700000000];
		\wp_slimstat::$settings['heatmap_pages'] = '/pricing*, /about';
		self::assertSame(1, Store::ingest(42, $good));
	}

	/** Page, date and device are the server's; the client's numbers are clamped; bad selectors drop. */
	public function test_ingest_writes_server_facts_and_clamps_client_numbers(): void
	{
		$this->readyToIngest();
		$raw = $this->batch(
			[
				[0, Store::FLAG_INTERACTIVE, 0, 2500, 9999999, 100, 200],
				[999, 255, 1, -4, 5000, 'x', 99999999],
				[2, 0, 7, 1, 1, 1, 1],
				['bad row'],
			],
			[['div.cta > a#buy', 'Buy now'], ['a[href="x"]', 'Bad']],
			[3000, 99999999]
		);

		self::assertSame(4, Store::ingest(42, $raw));
		[$insert, $elements] = $this->heatmapQueries();

		$page = bin2hex(substr(md5('/about', true), 0, 8));
		$sel  = bin2hex(substr(md5('div.cta > a#buy', true), 0, 8));
        $head = "SELECT 42 id, %d kind, %d seq, UNHEX('$page') page, 1700000000 dt, 1 device, 1280 vw, 720 vh, ";
        $rows = [
            sprintf($head, 0, 0) . "0 dh, 100 x, 200 y, UNHEX('$sel') sel, 2500 rx, 10000 ry, 1 flags",
            sprintf($head, 0, 199) . '0 dh, 0 x, 16777215 y, NULL sel, 0 rx, 5000 ry, 7 flags',
            sprintf($head, 0, 2) . '0 dh, 1 x, 1 y, NULL sel, 1 rx, 1 ry, 0 flags',
            sprintf($head, 1, 0) . '16777215 dh, 0 x, 3000 y, NULL sel, 0 rx, 0 ry, 0 flags',
        ];
        self::assertSame(
            'INSERT INTO wp_slim_heatmap (id, kind, seq, page, dt, device, vw, vh, dh, x, y, sel, rx, ry, flags) SELECT incoming.* FROM ('
            . implode(' UNION ALL ', $rows)
            . ') incoming WHERE EXISTS (SELECT 1 FROM wp_slim_stats WHERE id = 42 FOR UPDATE) ON DUPLICATE KEY UPDATE y = GREATEST(wp_slim_heatmap.y, VALUES(y)), dh = GREATEST(wp_slim_heatmap.dh, VALUES(dh))',
            $insert
        );
		self::assertSame("INSERT IGNORE INTO wp_slim_heatmap_elements (sel, selector, label) SELECT UNHEX('$sel'), 'div.cta > a#buy', 'Buy now' FROM DUAL WHERE EXISTS (SELECT 1 FROM wp_slim_heatmap WHERE id = 42 AND sel = UNHEX('$sel') FOR UPDATE)", $elements);
	}

	/** Main level keeps clicks on interactive elements only, no scroll, no labels from plain text. */
	public function test_main_level_keeps_interactive_clicks_only(): void
	{
		$this->readyToIngest('main');
		$raw = $this->batch([[0, Store::FLAG_INTERACTIVE, 0, 1, 1, 1, 1], [1, Store::FLAG_DEAD, 1, 1, 1, 1, 1]], [['#buy', 'Buy'], ['p', 'Private text']], [100, 900]);

		self::assertSame(1, Store::ingest(42, $raw));
		[$insert, $elements] = $this->heatmapQueries();
		self::assertSame(1, substr_count($insert, 'SELECT 42 id, '), 'one click row, no scroll row');
		self::assertStringNotContainsString('Private text', $elements);

		// Full level stores the dead click, but its element keeps no label.
		$this->readyToIngest('full');
		$this->queries = [];
		self::assertSame(3, Store::ingest(42, $raw));
		self::assertStringContainsString("'p', '' FROM DUAL", $this->heatmapQueries()[1]);
	}

	public function test_each_click_keeps_its_viewport_after_a_resize(): void
	{
		$this->readyToIngest();
		Store::ingest(42, $this->batch([
			[0, 1, 0, 2500, 2500, 50, 10, 1280, 720],
			[1, 1, 0, 4000, 5000, 80, 20, 390, 844],
		], [['#buy', 'Buy']]));
		$sql = $this->heatmapQueries()[0];
		self::assertStringContainsString('1700000000 dt, 1 device, 1280 vw, 720 vh, 0 dh, 50 x, 10 y', $sql);
		self::assertStringContainsString('1700000000 dt, 3 device, 390 vw, 844 vh, 0 dh, 80 x, 20 y', $sql);
	}

	/** Form posts arrive slashed by WordPress; the batch still decodes. A write failure throws. */
	public function test_slashed_batch_decodes_and_write_failure_throws(): void
	{
		$this->readyToIngest();
		self::assertSame(1, Store::ingest(42, addslashes($this->batch([[0, 1, 0, 1, 1, 1, 1]], [['#buy', 'Say "hi"']]))));
		self::assertStringContainsString("'Say \"hi\"'", $this->heatmapQueries()[1]);

		$this->result = false;
		$GLOBALS['wpdb']->last_error = 'Cannot add or update a child row';
		$this->expectExceptionMessage('Cannot add or update a child row');
		Store::ingest(42, $this->batch([[0, 1, 0, 1, 1, 1, 1]]));
	}

	/** The tracker gets hm only where capture would be stored; a preview frame gets nothing. */
	public function test_tracker_params_only_where_capture_is_stored(): void
	{
		$this->readyToIngest('main');
		Functions\when('has_filter')->justReturn(true);
		\wp_slimstat::$settings['heatmap_rate']  = 2500;
		\wp_slimstat::$settings['heatmap_pages'] = '/pricing*, /about';
		self::assertSame(['l' => 'main', 'r' => 2500], Store::params('/about?ref=nav#team'));

		$cases = [
			'page not listed' => static fn() => \wp_slimstat::$settings['heatmap_pages'] = '/pricing*',
			'rate zero'       => static fn() => \wp_slimstat::$settings['heatmap_rate'] = 0,
			'no viewer'       => static fn() => Functions\when('has_filter')->justReturn(false),
			'tables missing'  => static fn() => $GLOBALS['slimstat_test_options'] = [],
			'preview frame'   => static fn() => $_GET['slimstat_heatmap'] = 'nonce',
		];
		foreach ($cases as $label => $arrange) {
			$this->readyToIngest('main');
			Functions\when('has_filter')->justReturn(true);
			$arrange();
			self::assertNull(Store::params('/about'), $label);
			unset($_GET['slimstat_heatmap']);
		}
		self::assertFalse(Store::isPreview());
	}

	/** Delete and Retry need the nonce first, then manage_options; a refusal changes nothing. */
	public function test_admin_actions_refuse_without_nonce_or_capability(): void
	{
		$GLOBALS['slimstat_test_options'][Store::STATE] = ['schema' => Store::SCHEMA, 'error' => 'x'];
		$nonces = [];
		$caps   = [];
		$valid  = false;
		Functions\when('wp_die')->alias(static function ($message, $code) {
			throw new \RuntimeException('die ' . $code);
		});
		Functions\when('check_admin_referer')->alias(static function ($action) use (&$nonces, &$valid) {
			$nonces[] = $action;
			if (!$valid) {
				throw new \RuntimeException('nonce');
			}
			return 1;
		});
		Functions\when('current_user_can')->alias(static function ($cap) use (&$caps) {
			$caps[] = $cap;
			return false;
		});
		foreach (['handleDelete' => ['slimstat_heatmap_delete', 'nonce'], 'handleRetry' => ['slimstat_heatmap_retry', 'nonce'], 'handleDelete ' => ['slimstat_heatmap_delete', 'die 403'], 'handleRetry ' => ['slimstat_heatmap_retry', 'die 403']] as $handler => [$action, $refusal]) {
			$valid = 'die 403' === $refusal;
			try {
				Store::{trim($handler)}();
				self::fail("{$handler} ran: {$refusal}");
			} catch (\RuntimeException $e) {
				self::assertSame($refusal, $e->getMessage());
			}
			self::assertSame($action, end($nonces));
		}
		self::assertSame(['manage_options', 'manage_options'], $caps, 'capability is checked only after a valid nonce');
		self::assertSame([], $this->heatmapQueries());
		self::assertSame('x', $GLOBALS['slimstat_test_options'][Store::STATE]['error'], 'the failure is still on record');
	}

	public function test_delete_all_empties_both_tables_or_reports_failure(): void
	{
		self::assertTrue(Store::deleteAll());
		self::assertSame(['TRUNCATE TABLE wp_slim_heatmap', 'TRUNCATE TABLE wp_slim_heatmap_elements'], $this->heatmapQueries());
		self::assertArrayHasKey(Store::GENERATION, $GLOBALS['slimstat_test_options'], 'cached lists are invalidated');

		$this->queries = [];
		$GLOBALS['slimstat_test_options']['slimstat_storage_operation'] = ['phase' => 'active'];
		self::assertTrue(Store::deleteAll());
		self::assertSame(['DELETE FROM wp_slim_heatmap', 'DELETE FROM wp_slim_heatmap_elements'], $this->heatmapQueries(), 'triggers of a storage conversion must see the erased rows');
		unset($GLOBALS['slimstat_test_options']['slimstat_storage_operation']);

		$this->queries = [];
		unset($GLOBALS['slimstat_test_options'][Store::GENERATION]);
		$this->result = false;
		self::assertFalse(Store::deleteAll());
		self::assertCount(1, $this->heatmapQueries(), 'stops at the first failure');
		self::assertArrayHasKey('heatmap delete', \wp_slimstat::$degradations);
		self::assertArrayNotHasKey(Store::GENERATION, $GLOBALS['slimstat_test_options']);
	}
}
