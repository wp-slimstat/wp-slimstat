<?php
/**
 * MySQL journal, operation mutex and persistent ownership lease.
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
	 * Bind durable state and the database-wide mutex to one session.
	 *
	 * @param PDO    $db Dedicated migration database session.
	 * @param string $table Table name to inspect or validate.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( PDO $db, string $table ) {
		if ( 'slimstat_compact_owner' === $table ) {
			throw new RuntimeException( 'The ownership registry cannot also be a journal.' );
		}
		$this->db    = $db;
		$this->name  = $table;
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
		$this->db->exec( "CREATE TABLE {$this->table} (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, state LONGTEXT NOT NULL) ENGINE=InnoDB" );
	}
	/**
	 * Acquire the database-wide migration mutex without waiting.
	 *
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function lock(): void {
		if ( $this->held ) {
			throw new RuntimeException( 'Journal lock is not reentrant.' );
		}
		$q = $this->db->prepare( 'SELECT GET_LOCK(?, 0)' );
		$q->execute( array( $this->lock ) );
		if ( '1' !== (string) $q->fetchColumn() ) {
			throw new RuntimeException( 'Another migration operation is running.' );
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
		$raw = $this->db->query( "SELECT state FROM {$this->table} WHERE id=1" )->fetchColumn();
		if ( false === $raw ) {
			return array();
		}
		$state = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $state ) ) {
			throw new RuntimeException( 'Invalid migration journal.' );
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
		$this->claimOwner();
		$exists = $this->db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?' );
		$exists->execute( array( $this->name ) );
		if ( 0 === (int) $exists->fetchColumn() ) {
			$this->install();
		}
		$q = $this->db->prepare( "INSERT INTO {$this->table} (id,state) VALUES (1,?) ON DUPLICATE KEY UPDATE state=VALUES(state)" );
		// Invalid state text must fail instead of being normalized by a JSON fallback.
		$q->execute( array( json_encode( $state, JSON_THROW_ON_ERROR ) ) );
		if ( in_array( $state['phase'], array( 'cancelled', 'complete' ), true ) ) {
			$q = $this->db->prepare( 'DELETE FROM slimstat_compact_owner WHERE id=1 AND journal_name=?' );
			$q->execute( array( $this->name ) );
		}
	}
	/**
	 * Claim the persistent database lease without adopting an active journal.
	 *
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function claimOwner(): void {
		$comment = $this->db->query( "SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='slimstat_compact_owner'" )->fetchColumn();
		if ( false === $comment ) {
			$this->db->exec( "CREATE TABLE slimstat_compact_owner (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, journal_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL) ENGINE=InnoDB COMMENT='slimcompact:owner:v1'" );
			$comment = 'slimcompact:owner:v1';
		}
		if ( 'slimcompact:owner:v1' !== $comment ) {
			throw new RuntimeException( 'Migration ownership table is not recognized.' );
		}
		$owner = $this->db->query( 'SELECT journal_name FROM slimstat_compact_owner WHERE id=1' )->fetchColumn();
		if ( false !== $owner && $owner !== $this->name ) {
			$table = MySqlPrimitives::identifier( (string) $owner );
			// A missing/corrupt previous journal never grants ownership of its physical tables.
			$raw = $this->db->query( "SELECT state FROM {$table} WHERE id=1" )->fetchColumn();
			if ( false === $raw ) {
				throw new RuntimeException( 'Previous migration ownership requires manual recovery.' );
			}
			$old = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $old ) ) {
				throw new RuntimeException( 'Previous migration journal is corrupt.' );
			}
			MigrationState::validate( $old );
			if ( ! in_array( $old['phase'], array( 'cancelled', 'complete' ), true ) ) {
				throw new RuntimeException( 'Another journal owns the database migration; recover or complete it first.' );
			}
		}
		$q = $this->db->prepare( 'INSERT INTO slimstat_compact_owner (id,journal_name) VALUES (1,?) ON DUPLICATE KEY UPDATE journal_name=VALUES(journal_name)' );
		$q->execute( array( $this->name ) );
	}
}
