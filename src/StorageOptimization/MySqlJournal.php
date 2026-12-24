<?php
/**
 * MySQL journal and operation mutex.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use RuntimeException;
/** Dedicated analytics connection, never the shared request connection. */
final class MySqlJournal implements Journal, ConnectionBound {

	/** Exception code: another request is doing a piece of work right now. */
	public const BUSY = 3;
	/** Exception code: this server cannot run a conversion at all. */
	public const UNSUPPORTED = 4;

	/**
	 * Dedicated migration database session.
	 *
	 * @var PDO
	 */
	private PDO $db;
	/**
	 * Validated and quoted journal table identifier.
	 *
	 * @var string
	 */
	private $table;
	/**
	 * Unquoted journal table name.
	 *
	 * @var string
	 */
	private $name;
	/**
	 * Database-wide advisory lock name.
	 *
	 * @var string
	 */
	private $lock;
	/**
	 * Whether this instance acquired the operation lock.
	 *
	 * @var bool
	 */
	private $held = false;
	/**
	 * Seconds to wait for the operation lock.
	 *
	 * @var int
	 */
	private $wait;
	/**
	 * The table plan as stored. It is large and hardly changes, so it has its own row.
	 *
	 * @var string|null
	 */
	private $plan = null;
	/**
	 * Bind durable state and the database-wide mutex to one session.
	 *
	 * @param PDO    $db Dedicated migration database session.
	 * @param string $table Table name to inspect or validate.
	 * @param int    $wait Seconds to wait for another request that holds the lock.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( PDO $db, string $table, int $wait = 0 ) {
		$this->db    = $db;
		$this->name  = $table;
		$this->wait  = $wait;
		$this->table = MySqlPrimitives::identifier( $table );
		$this->lock  = 'slimcompact:' . substr( hash( 'sha256', $db->query( 'SELECT DATABASE()' )->fetchColumn() ), 0, 40 );
		$db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}
	/**
	 * Return the dedicated database session.
	 *
	 * @return PDO The dedicated database session.
	 */
	public function connection(): PDO {
		return $this->db;
	}
	/**
	 * Create the journal only after explicit authorized preflight.
	 */
	public function install(): void {
		$this->db->exec( "CREATE TABLE {$this->table} (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, state LONGTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin" );
	}
	/**
	 * Acquire the database-wide migration mutex.
	 *
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function lock(): void {
		if ( $this->held ) {
			throw new RuntimeException( 'Journal lock is not reentrant.' );
		}
		$q = $this->db->prepare( 'SELECT GET_LOCK(?, ' . $this->wait . ')' );
		$q->execute( array( $this->lock ) );
		if ( '1' !== (string) $q->fetchColumn() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'Another migration operation is running.', self::BUSY );
		}
		$this->held = true;
	}
	/**
	 * Release the mutex held by this journal instance.
	 */
	public function unlock(): void {
		if ( $this->held ) {
			$q = $this->db->prepare( 'SELECT RELEASE_LOCK(?)' );
			$q->execute( array( $this->lock ) );
			$this->held = false;
		}
	}
	/**
	 * Read validated durable state without creating a missing journal.
	 *
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function read(): array {
		$exists = $this->db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?' );
		$exists->execute( array( $this->name ) );
		if ( 0 === (int) $exists->fetchColumn() ) {
			return array();
		}
		$rows       = $this->db->query( "SELECT id,state FROM {$this->table}" )->fetchAll( PDO::FETCH_KEY_PAIR );
		$this->plan = $rows[2] ?? null;
		if ( ! isset( $rows[1] ) ) {
			return array();
		}
		$state = json_decode( $rows[1], true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $state ) ) {
			throw new RuntimeException( 'Invalid migration journal.' );
		}
		if ( isset( $state['checkpoint']['plan_hash'], $rows[2] ) ) {
			$state['checkpoint']['plan'] = json_decode( $rows[2], true, 64, JSON_THROW_ON_ERROR );
		}
		return MigrationState::validate( $state );
	}
	/**
	 * Persist validated state while owning the database-wide mutex.
	 *
	 * @param array $state Durable migration state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function write( array $state ): void {
		MigrationState::validate( $state );
		if ( ! $this->held ) {
			throw new RuntimeException( 'Journal write requires exclusive ownership.' );
		}
		$q = $this->db->prepare( 'SELECT IS_USED_LOCK(?) = CONNECTION_ID()' );
		$q->execute( array( $this->lock ) );
		if ( '1' !== (string) $q->fetchColumn() ) {
			throw new RuntimeException( 'Migration connection lost ownership.' );
		}
		$exists = $this->db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?' );
		$exists->execute( array( $this->name ) );
		if ( 0 === (int) $exists->fetchColumn() ) {
			$this->install();
		}
		// Invalid state text must fail instead of being normalized by a JSON fallback.
		$plan = isset( $state['checkpoint']['plan'] ) ? json_encode( $state['checkpoint']['plan'], JSON_THROW_ON_ERROR ) : $this->plan;
		unset( $state['checkpoint']['plan'] );
		$rows = array( json_encode( $state, JSON_THROW_ON_ERROR ) );
		if ( $plan !== $this->plan ) {
			$rows[] = $plan;
		}
		$q = $this->db->prepare( "INSERT INTO {$this->table} (id,state) VALUES (1,?)" . ( isset( $rows[1] ) ? ',(2,?)' : '' ) . ' ON DUPLICATE KEY UPDATE state=VALUES(state)' );
		$q->execute( $rows );
		$this->plan = $plan;
	}
}
