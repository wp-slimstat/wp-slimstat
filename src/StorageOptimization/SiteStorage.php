<?php
/**
 * Runs the optional storage conversion on this site's own tables.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use RuntimeException;
use SlimStat\Migration\MigrationService;
use SlimStat\Schema\Schema;
use Throwable;
/**
 * Connects the conversion engine to WordPress.
 *
 * Nothing here starts by itself. After a person pressed Start, the open page and a scheduled
 * event each do short pieces of the work; either one is enough to finish it.
 */
final class SiteStorage {

	/** Scheduled event that does the next piece. Exists only while there is work left. */
	public const HOOK = 'slimstat_storage_optimization_continue';
	/** Small copy of the current phase for notices. Exists only while a conversion is open. */
	public const OPTION = 'slimstat_storage_operation';
	/** Phases in which the next piece can run without a person. */
	public const WORKING = array( 'preparing', 'copying', 'verifying', 'cutting_over', 'rolling_back', 'cancelling', 'cleaning' );

	/**
	 * Engine of this request.
	 *
	 * @var MigrationEngine|null
	 */
	private $engine;
	/**
	 * Whether a site may move to the smaller layout. Off in this release: some search reports are slower there.
	 *
	 * A site that already uses it can always return to the standard layout. The constant is for tests.
	 *
	 * @return bool
	 */
	public static function offered(): bool {
		return defined( 'SLIMSTAT_COMPACT_STORAGE' ) && true === SLIMSTAT_COMPACT_STORAGE;
	}
	/**
	 * Accept another engine for tests.
	 *
	 * @param MigrationEngine|null $engine Engine, or null to connect to the analytics database when needed.
	 */
	public function __construct( ?MigrationEngine $engine = null ) {
		$this->engine = $engine;
	}
	/**
	 * Scheduled event: do some work, then plan the next event if there is more.
	 */
	public static function cron(): void {
		if ( MigrationService::migrationsDisabled() || ! get_option( self::OPTION ) ) {
			return;
		}
		$limit = (int) ini_get( 'max_execution_time' );
		try {
			( new self() )->run( $limit > 0 ? min( 10, $limit / 3 ) : 10 );
		} catch ( Throwable $error ) {
			wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::HOOK ); // The database is away.
		}
	}
	/**
	 * Give open work a scheduled event again when it lost one (deactivation clears it, so does a cut-off run).
	 */
	public static function wake(): void {
		$open = get_option( self::OPTION );
		if ( is_array( $open ) && empty( $open['stopped'] ) && in_array( $open['phase'] ?? '', self::WORKING, true ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::HOOK );
		}
	}
	/**
	 * Read the current state. Never writes.
	 *
	 * @return array Engine status, or an empty array when nothing was ever started.
	 */
	public function status(): array {
		return $this->engine()->status();
	}
	/**
	 * Whether the next piece can run without a person.
	 *
	 * @param array $state Engine status.
	 * @return bool
	 */
	public static function running( array $state ): bool {
		return in_array( $state['phase'] ?? '', self::WORKING, true ) && ! self::stopped( $state );
	}
	/**
	 * Whether automatic work gave up and a person has to decide.
	 *
	 * @param array $state Engine status.
	 * @return bool
	 */
	public static function stopped( array $state ): bool {
		return null !== ( $state['intent'] ?? null ) && $state['attempts'] >= MigrationEngine::ATTEMPTS;
	}
	/**
	 * Do pieces of work for a short time.
	 *
	 * @param float $seconds Time after which no new piece starts.
	 * @return array Engine status.
	 */
	public function run( float $seconds ): array {
		ignore_user_abort( true );
		$end    = microtime( true ) + $seconds;
		$engine = $this->engine( 0 ); // Another request is already doing the work.
		$delay  = 10;
		do {
			try {
				$state = $engine->advance();
			} catch ( Throwable $error ) {
				$delay = 60; // The engine recorded why. Another request may also be doing this step.
				break;
			}
		} while ( self::running( $state ) && microtime( true ) < $end );
		return $this->note( $engine->status(), $delay );
	}
	/**
	 * Do what a person asked for.
	 *
	 * @param string $action retry, pause, resume, cancel, rollback, cleanup or forceCleanup.
	 * @return array Engine status.
	 */
	public function act( string $action ): array {
		$engine = $this->engine();
		if ( 'forceCleanup' !== $action ) {
			$engine->repair(); // Changes nothing unless a step was cut off.
		}
		if ( 'retry' !== $action ) {
			$engine->$action();
		}
		return $this->note( $engine->status() );
	}
	/**
	 * Check whether this site can be converted. SlimStat's own tables are only read.
	 *
	 * @param array $answers What the person chose: standard, rollback_days, backup_confirmed, space_confirmed.
	 * @return array Preflight result of the driver.
	 */
	public function check( array $answers ): array {
		$check = $this->engine()->preflight( $answers + array( 'available_bytes' => $this->freeSpace() ) );
		if ( $this->updatesPending() ) {
			$check['ready']     = false;
			$check['reasons'][] = 'updates';
		}
		return $check;
	}
	/**
	 * Start a conversion. The engine repeats every check while it holds the lock.
	 *
	 * @param array $answers What the person chose; see check().
	 * @return array Engine status.
	 * @throws RuntimeException When a SlimStat database update has to run first, or this release does not offer the layout.
	 */
	public function start( array $answers ): array {
		if ( $this->updatesPending() ) {
			throw new RuntimeException( 'Database updates must run first.' );
		}
		if ( empty( $answers['standard'] ) && ! self::offered() ) {
			throw new RuntimeException( 'The smaller layout is not available in this version.' );
		}
		$engine = $this->engine();
		$engine->start( $answers + array( 'available_bytes' => $this->freeSpace() ) );
		return $this->note( $engine->status() );
	}
	/**
	 * Whether the main table is stored in the smaller layout.
	 *
	 * @return bool
	 */
	public function compact(): bool {
		$db = MigrationService::analyticsConnection();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads this table's current storage format.
		$options = $db->get_var( $db->prepare( 'SELECT CREATE_OPTIONS FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $GLOBALS['wpdb']->prefix . 'slim_stats' ) );
		return false !== stripos( (string) $options, 'COMPRESSION=' );
	}
	/**
	 * Space the database reports for SlimStat's tables. It cannot see what compression saves.
	 *
	 * @return int Bytes.
	 */
	public function size(): int {
		$db    = MigrationService::analyticsConnection();
		$names = Schema::tableNames( $GLOBALS['wpdb']->prefix );
		$quiet = $db->suppress_errors( true );
		$db->query( 'SET SESSION information_schema_stats_expiry=0' ); // MySQL 8 otherwise repeats sizes up to a day old. Others lack it.
		$db->suppress_errors( $quiet );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each of SlimStat's own table names.
		return (int) $db->get_var( $db->prepare( 'SELECT SUM(DATA_LENGTH+INDEX_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ) );
	}
	/**
	 * Remember the phase for notices and plan or remove the scheduled event.
	 *
	 * Writes the option when the phase changes, not for every piece of work.
	 *
	 * @param array $state Engine status.
	 * @param int   $delay Seconds until the scheduled event.
	 * @return array The same status.
	 */
	private function note( array $state, int $delay = 10 ): array {
		$phase = $state['phase'] ?? 'cancelled';
		if ( in_array( $phase, array( 'cancelled', 'complete' ), true ) ) {
			delete_option( self::OPTION );
			wp_clear_scheduled_hook( self::HOOK );
			return $state;
		}
		$before = get_option( self::OPTION );
		update_option(
			self::OPTION,
			array(
				'phase'   => $phase,
				'until'   => $state['rollback_until'] ?? 0,
				'stopped' => self::stopped( $state ),
			),
			false
		);
		if ( ! self::running( $state ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
		if ( in_array( $phase, array( 'active', 'rolled_back' ), true ) && ( $before['phase'] ?? '' ) !== $phase ) {
			// The optional indexes may have been switched on or off while the copy was made.
			Schema::ensure(
				MigrationService::analyticsConnection(),
				$GLOBALS['wpdb']->prefix,
				static function (): string {
					return Schema::targetCollation( $GLOBALS['wpdb'] );
				},
				self::disabledIndexes()
			);
		}
		return $state;
	}
	/**
	 * Index groups this site switched off.
	 *
	 * @return string[]
	 */
	private static function disabledIndexes(): array {
		return 'no' === ( \wp_slimstat::$settings['db_indexes'] ?? 'on' ) ? array( 'db_indexes' ) : array();
	}
	/**
	 * Whether SlimStat's own database updates still have to run. They change columns.
	 *
	 * @return bool
	 */
	private function updatesPending(): bool {
		$manager = MigrationService::manager();
		return ( null !== $manager && $manager->needsMigration() ) || SLIMSTAT_ANALYTICS_VERSION !== ( \wp_slimstat::$settings['version'] ?? '' );
	}
	/**
	 * Free bytes on the database's disk, when the database runs on this server.
	 *
	 * @return int|null Null when it cannot be measured.
	 */
	private function freeSpace(): ?int {
		$db   = MigrationService::analyticsConnection();
		$host = $db->parse_db_host( (string) $db->__get( 'dbhost' ) );
		if ( ! $host || ! ( $host[2] || in_array( $host[0], array( '', 'localhost', '127.0.0.1', '::1' ), true ) ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.PHP.NoSilencedErrors.Discouraged -- One server variable; PHP may not be allowed to look at that folder.
		$free = @disk_free_space( (string) $db->get_var( 'SELECT @@datadir' ) );
		return false === $free ? null : (int) $free;
	}
	/**
	 * Connect the engine to the analytics database, on a connection of its own.
	 *
	 * @param int $wait Seconds to wait for a piece of work another request is doing. The first call decides.
	 * @return MigrationEngine
	 */
	private function engine( int $wait = 10 ): MigrationEngine {
		if ( null === $this->engine ) {
			$prefix = $GLOBALS['wpdb']->prefix;
			$pdo    = self::connect( MigrationService::analyticsConnection() );
			$tables = array();
			foreach ( Schema::compactTables() as $suffix ) {
				$tables[ $prefix . $suffix ] = $suffix;
			}
			$layout       = static function ( string $table, string $ddl, bool $standard ) use ( $tables, $prefix ): string {
				return $standard
					? Schema::standardTableSql( $tables[ $table ], $prefix, $ddl, self::disabledIndexes() )
					: Schema::compactTableSql( $tables[ $table ], $prefix, $ddl );
			};
			$this->engine = new MigrationEngine( new MySqlGroupDriver( $pdo, array_keys( $tables ), $layout ), new MySqlJournal( $pdo, $prefix . Schema::STORAGE_JOURNAL, $wait ), null, fn(): ?int => $this->freeSpace() );
		}
		return $this->engine;
	}
	/**
	 * Open a second connection to the server the plugin already uses.
	 *
	 * WordPress's own connection may be shared, filtered or change its settings. This one must
	 * reach the same server and database, and be encrypted when WordPress's is.
	 *
	 * @param \wpdb $db Connection that holds SlimStat's tables.
	 * @return PDO
	 * @throws RuntimeException When that cannot be confirmed.
	 */
	private static function connect( \wpdb $db ): PDO {
		$quiet = $db->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Properties of the connection itself.
		$here   = $db->get_row( 'SELECT @@server_uuid, DATABASE()', ARRAY_N ); // MariaDB has no such variable.
		$cipher = $db->get_row( "SHOW SESSION STATUS LIKE 'Ssl_cipher'", ARRAY_N );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$db->suppress_errors( $quiet );
		if ( ! $here ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'This database server is not supported.', MySqlJournal::UNSUPPORTED );
		}
		$host = $db->parse_db_host( (string) $db->__get( 'dbhost' ) );
		if ( ! $host || ! extension_loaded( 'pdo_mysql' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'PDO for MySQL is not available.', MySqlJournal::UNSUPPORTED );
		}
		[ $name, $port, $socket, $ipv6 ] = $host;
		if ( ! $socket && in_array( $name, array( '', 'localhost' ), true ) ) {
			$socket = ini_get( 'mysqli.default_socket' ); // PDO has a default of its own.
		}
		$options = array(
			PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_TIMEOUT          => 5,
		);
		if ( ! empty( $cipher[1] ) ) {
			$options[ self::attribute( 'SSL_CA' ) ]                 = ABSPATH . 'wp-includes/certificates/ca-bundle.crt';
			$options[ self::attribute( 'SSL_VERIFY_SERVER_CERT' ) ] = false; // As WordPress does; the check below refuses clear text.
		}
		$pdo   = new PDO(
			'mysql:charset=utf8mb4;dbname=' . $db->__get( 'dbname' ) . ';' . ( $socket ? 'unix_socket=' . $socket : 'host=' . ( $ipv6 ? "[$name]" : $name ) . ( $port ? ';port=' . $port : '' ) ),
			$db->__get( 'dbuser' ),
			$db->__get( 'dbpassword' ),
			$options
		);
		$there = $pdo->query( 'SELECT @@server_uuid, DATABASE()' )->fetch( PDO::FETCH_NUM );
		if ( $there !== $here || ( ! empty( $cipher[1] ) && '' === (string) $pdo->query( "SHOW SESSION STATUS LIKE 'Ssl_cipher'" )->fetchColumn( 1 ) ) ) {
			throw new RuntimeException( 'The second connection does not match the first.' );
		}
		return $pdo;
	}
	/**
	 * PDO's MySQL attributes have a new name since PHP 8.4, and the old one is deprecated.
	 *
	 * @param string $name Attribute without its prefix.
	 * @return int
	 */
	private static function attribute( string $name ): int {
		return constant( defined( 'Pdo\\Mysql::ATTR_' . $name ) ? 'Pdo\\Mysql::ATTR_' . $name : 'PDO::MYSQL_ATTR_' . $name );
	}
}
