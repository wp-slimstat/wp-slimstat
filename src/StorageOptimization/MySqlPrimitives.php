<?php
/**
 * Isolated MySQL metadata, capability and bounded-copy primitives.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use RuntimeException;
/**
 * Isolated qualification primitives, NOT an online migration driver.
 * Copying a range without continuous change capture does not authorize cutover.
 */
final class MySqlPrimitives {

	/**
	 * Dedicated session for metadata and capability operations.
	 *
	 * @var PDO
	 */
	private PDO $db;
	/**
	 * Prepare a dedicated connection for exact database inspection.
	 *
	 * @param PDO $db Dedicated migration database session.
	 */
	public function __construct( PDO $db ) {
		$this->db = $db;
		$db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$db->setAttribute( PDO::ATTR_EMULATE_PREPARES, false );
		$db->exec( 'SET SESSION information_schema_stats_expiry=0' );
	}
	/**
	 * Validate and quote a bounded SQL identifier.
	 *
	 * @param string $value Value to validate.
	 * @return string Validated or constructed text.
	 * @throws RuntimeException When validation or the database operation cannot be verified.
	 */
	public static function identifier( string $value ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $value ) ) {
			throw new RuntimeException( 'Unsafe SQL identifier.' );
		}
		return '`' . $value . '`';
	}
	/**
	 * Inspect exact table metadata, including incoming foreign keys.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When validation or the database operation cannot be verified.
	 */
	public function describe( string $table ): array {
		self::identifier( $table );
		$queries = array(
			'table'        => 'SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION, AUTO_INCREMENT, CREATE_OPTIONS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
			'columns'      => 'SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION',
			'indexes'      => 'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, COLLATION, SUB_PART, NULLABLE, INDEX_TYPE, IS_VISIBLE, EXPRESSION FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			'foreign_keys' => 'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION',
			'incoming'     => 'SELECT TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=? ORDER BY TABLE_SCHEMA,TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION',
		);
		$out     = array();
		foreach ( $queries as $name => $sql ) {
			$q = $this->db->prepare( $sql );
			$q->execute( array( $table ) );
			$out[ $name ] = $q->fetchAll( PDO::FETCH_ASSOC );
		}
		if ( 1 !== count( $out['table'] ) || ! $out['columns'] ) {
			throw new RuntimeException( 'Source table cannot be inspected.' );
		}
		return $out;
	}
	/**
	 * Require fresh server-bound capacity and verified backup evidence.
	 *
	 * @param array  $e Server-derived capacity and backup evidence.
	 * @param string $database Expected database name.
	 * @param int    $requiredBytes Minimum additional capacity in bytes.
	 * @param int    $now Current Unix timestamp.
	 * @param string $serverId Expected database server identifier.
	 * @return array Operation result or validated state.
	 */
	public static function validateEvidence( array $e, string $database, int $requiredBytes, int $now, string $serverId = '' ): array {
		$reasons = array();
		foreach ( array( 'capacity', 'backup' ) as $name ) {
			$v = $e[ $name ] ?? array();
			if ( '' === $serverId || ( $v['server_id'] ?? null ) !== $serverId || ( $v['database'] ?? null ) !== $database || ! is_int( $v['checked_at'] ?? null ) || $v['checked_at'] > $now || $now - $v['checked_at'] > 300 ) {
				$reasons[] = 'Fresh database-bound ' . $name . ' evidence is required.';
			}
		}
		$free = $e['capacity']['available_bytes'] ?? null;
		if ( ! is_int( $free ) || $free < $requiredBytes || $requiredBytes <= 0 ) {
			$reasons[] = 'Verified server disk headroom is insufficient or unknown.';
		}
		if ( true !== ( $e['backup']['restore_verified'] ?? false ) || empty( $e['backup']['reference'] ) ) {
			$reasons[] = 'A verified restorable backup is required.';
		}
		return $reasons;
	}
	/**
	 * Probe actual DDL and DML permissions using uniquely named empty objects.
	 *
	 * Actual DDL/DML capability probe on fresh empty objects, never customer tables.
	 * Caller must first verify capacity/backup and explicitly authorize preflight writes.
	 * Failure preserves any unremoved uniquely named probe objects for operator inspection.
	 *
	 * @param string $prefix Unique name prefix for disposable probe objects.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When validation or the database operation cannot be verified.
	 */
	public function probe( string $prefix ): array {
		if ( ! preg_match( '/^slimcompact_probe_[a-f0-9]{12}$/D', $prefix ) ) {
			throw new RuntimeException( 'A unique probe name is required.' );
		}
		$version = (string) $this->db->query( 'SELECT VERSION()' )->fetchColumn();
		if ( false !== stripos( $version, 'mariadb' ) || version_compare( $version, '8.0.13', '<' ) ) {
			throw new RuntimeException( 'Atomic locked rename requires qualified MySQL >= 8.0.13.' );
		}
		$a       = self::identifier( $prefix . '_a' );
		$b       = self::identifier( $prefix . '_b' );
		$c       = self::identifier( $prefix . '_c' );
		$trigger = self::identifier( $prefix . '_tr' );
		$this->db->exec( 'SET SESSION innodb_strict_mode=ON' );
		$this->db->exec( 'SET SESSION lock_wait_timeout=2' );
		$this->db->exec( 'SET SESSION innodb_lock_wait_timeout=2' );
		// CREATE without IF NOT EXISTS never adopts or deletes an existing object.
		$this->db->exec( "CREATE TABLE {$a} (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, value VARBINARY(100) NULL) ENGINE=InnoDB ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4" );
		$this->db->exec( "CREATE TABLE {$b} LIKE {$a}" );
		$this->db->exec( "CREATE TRIGGER {$trigger} AFTER INSERT ON {$a} FOR EACH ROW INSERT INTO {$b} VALUES (NEW.id,NEW.value)" );
		$this->db->exec( "INSERT INTO {$a} (value) VALUES ('probe')" );
		$this->db->exec( "UPDATE {$a} SET value='updated' WHERE id=1" );
		$this->db->exec( "DELETE FROM {$a} WHERE id=1" );
		$this->db->exec( "DROP TRIGGER {$trigger}" );
		$q = $this->db->prepare( 'SELECT t.ROW_FORMAT, s.ZIP_PAGE_SIZE FROM information_schema.TABLES t JOIN information_schema.INNODB_TABLESPACES s ON s.NAME=CONCAT(t.TABLE_SCHEMA,\'/\',t.TABLE_NAME) WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=?' );
		$q->execute( array( $prefix . '_a' ) );
		$compression = $q->fetch( PDO::FETCH_ASSOC );
		if ( ! $compression || 'Compressed' !== $compression['ROW_FORMAT'] || 4096 !== (int) $compression['ZIP_PAGE_SIZE'] ) {
			throw new RuntimeException( 'Actual 4 KiB compression was not verified.' );
		}
		$this->db->exec( "LOCK TABLES {$a} WRITE, {$b} WRITE" );
		try {
			$this->db->exec( "RENAME TABLE {$a} TO {$c}, {$b} TO {$a}" );
		} finally {
			$this->db->exec( 'UNLOCK TABLES' );
		}
		$this->db->exec( "ALTER TABLE {$a} ROW_FORMAT=DYNAMIC KEY_BLOCK_SIZE=0" );
		$this->db->exec( "DROP TABLE {$a}, {$c}" );
		return array(
			'passed'       => true,
			'server_id'    => (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn(),
			'database'     => (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn(),
			'checked_at'   => time(),
			'version'      => $version,
			'compression'  => $compression,
			'capabilities' => array( 'SELECT', 'CREATE', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER', 'LOCK TABLES', 'RENAME', 'ALTER', 'DROP' ),
		);
	}
	/**
	 * Copy and exactly verify one bounded range in isolated FK-free tables.
	 *
	 * Copy one key range with an actual write fence; idempotently replaces that range.
	 * Strictly limited to identical, FK-free InnoDB tables with one unsigned integer PK.
	 * Caller persists the returned high-water mark AFTER this succeeds. Never a cutover proof.
	 *
	 * @param string $source Authoritative source table name.
	 * @param string $target Non-authoritative destination table name.
	 * @param string $pk Single primary-key column name.
	 * @param int    $after Last completed primary-key value.
	 * @param int    $limit Maximum number of rows in this batch.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When validation or the database operation cannot be verified.
	 */
	public function copyRange( string $source, string $target, string $pk, int $after, int $limit ): array {
		if ( $source === $target || $after < 0 || $limit < 1 || $limit > 1000 ) {
			throw new RuntimeException( 'Invalid copy range.' );
		}
		$a = $this->describe( $source );
		$b = $this->describe( $target );
		if ( $a['columns'] !== $b['columns'] ) {
			throw new RuntimeException( 'Column definitions differ.' );
		}
		foreach ( array( $a, $b ) as $schema ) {
			if ( 'InnoDB' !== $schema['table'][0]['ENGINE'] || $schema['foreign_keys'] || $schema['incoming'] ) {
				throw new RuntimeException( 'Range primitive requires FK-free InnoDB tables.' );
			}
			$primary = array_values(
				array_filter(
					$schema['indexes'],
					static function ( array $i ): bool {
						return 'PRIMARY' === $i['INDEX_NAME'];
					}
				)
			);
			if ( 1 !== count( $primary ) || $primary[0]['COLUMN_NAME'] !== $pk ) {
				throw new RuntimeException( 'Single-column primary key required.' );
			}
			foreach ( $schema['columns'] as $column ) {
				if ( '' !== $column['GENERATION_EXPRESSION'] ) {
					throw new RuntimeException( 'Generated columns are unsupported.' );
				}
				if ( $column['COLUMN_NAME'] === $pk && ! preg_match( '/^(tinyint|smallint|mediumint|int) unsigned$/D', $column['COLUMN_TYPE'] ) ) {
					throw new RuntimeException( 'Bounded unsigned integer primary key required.' );
				}
			}
		}
		$s       = self::identifier( $source );
		$t       = self::identifier( $target );
		$key     = self::identifier( $pk );
		$columns = implode( ',', array_map( array( self::class, 'identifier' ), array_column( $a['columns'], 'COLUMN_NAME' ) ) );
		$this->db->exec( 'SET SESSION lock_wait_timeout=2' );
		$this->db->exec( "LOCK TABLES {$s} WRITE, {$t} WRITE" );
		try {
			// Avoid aliasing: explicit table locks require aliases to be locked separately.
			$ids = $this->db->query( "SELECT {$key} FROM {$s} WHERE {$key} > {$after} ORDER BY {$key} LIMIT {$limit}" )->fetchAll( PDO::FETCH_COLUMN );
			if ( ! $ids ) {
				return array(
					'after' => $after,
					'rows'  => 0,
					'done'  => true,
				);
			}
			$high = (int) end( $ids );
			// Failure between delete/insert is safe only because target is non-authoritative.
			$this->db->exec( "DELETE FROM {$t} WHERE {$key} > {$after} AND {$key} <= {$high}" );
			$this->db->exec( "INSERT INTO {$t} ({$columns}) SELECT {$columns} FROM {$s} WHERE {$key} > {$after} AND {$key} <= {$high} ORDER BY {$key}" );
			$compare = array();
			foreach ( $a['columns'] as $column ) {
				$c         = self::identifier( $column['COLUMN_NAME'] );
				$compare[] = "(CAST({$s}.{$c} AS BINARY) <=> CAST({$t}.{$c} AS BINARY))";
			}
			$equal = implode( ' AND ', $compare );
			$bad   = $this->db->query( "SELECT COUNT(*) FROM {$s} LEFT JOIN {$t} ON {$s}.{$key}={$t}.{$key} WHERE {$s}.{$key} > {$after} AND {$s}.{$key} <= {$high} AND ({$t}.{$key} IS NULL OR NOT ({$equal}))" )->fetchColumn();
			if ( 0 !== (int) $bad ) {
				throw new RuntimeException( 'Exact range verification failed.' );
			}
			return array(
				'after' => $high,
				'rows'  => count( $ids ),
				'done'  => false,
			);
		} finally {
			$this->db->exec( 'UNLOCK TABLES' );
		}
	}
}
