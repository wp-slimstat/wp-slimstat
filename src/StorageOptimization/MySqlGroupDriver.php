<?php
/**
 * Experimental foreign-key-complete MySQL migration driver.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use RuntimeException;
/**
 * Experimental FK-complete group driver. No application hooks instantiate this class.
 * Requires a dedicated connection, server-derived evidence, and explicit qualification.
 * Tables are supplied in parent-first order; all incoming/outgoing FK edges must be included.
 * Preserves all existing indexes: compression alone is not the measured compact index profile.
 */
final class MySqlGroupDriver implements MigrationDriver, ConnectionBound {

	/**
	 * Dedicated migration database session.
	 *
	 * @var PDO
	 */
	private PDO $db;
	/**
	 * Exact metadata and capability primitives.
	 *
	 * @var MySqlPrimitives
	 */
	private MySqlPrimitives $sql;
	/**
	 * Complete group in parent-first order.
	 *
	 * @var string[]
	 */
	private array $tables;
	/**
	 * Group tables selected for compression.
	 *
	 * @var string[]
	 */
	private array $compress;
	/**
	 * Whether this protocol is qualified for the deployment.
	 *
	 * @var bool
	 */
	private bool $qualified;
	/**
	 * Bind a qualified parent-first table group to one dedicated session.
	 *
	 * @param PDO   $db Dedicated migration database session.
	 * @param array $tables Complete table group in parent-first order.
	 * @param array $compress Subset of group tables selected for compression.
	 * @param bool  $qualified Whether the deployment has qualified this integration.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( PDO $db, array $tables, array $compress, bool $qualified = false ) {
		if ( ! $tables || count( $tables ) !== count( array_unique( $tables ) ) || count( $tables ) > 16 ) {
			throw new RuntimeException( 'Invalid table group.' );
		}
		foreach ( $tables as $table ) {
			MySqlPrimitives::identifier( $table );
		}
		if ( array_diff( $compress, $tables ) ) {
			throw new RuntimeException( 'Compression table is outside the group.' );
		}
		$this->db        = $db;
		$this->sql       = new MySqlPrimitives( $db );
		$this->tables    = $tables;
		$this->compress  = $compress;
		$this->qualified = $qualified;
		$db->exec( 'SET SESSION lock_wait_timeout=2' );
		$db->exec( 'SET SESSION innodb_lock_wait_timeout=2' );
		$db->exec( 'SET SESSION innodb_strict_mode=ON' );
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
	 * Validate the group, server capabilities and verified backup capacity.
	 *
	 * @param array $evidence Verified server-derived capacity, backup and capability evidence.
	 * @return array Operation result or validated state.
	 */
	public function preflight( array $evidence ): array {
		$reasons = array();
		if ( ! $this->qualified ) {
			$reasons[] = 'Live group migration has not been qualified for this deployment.';
		}
		$version = (string) $this->db->query( 'SELECT VERSION()' )->fetchColumn();
		if ( false !== stripos( $version, 'mariadb' ) || version_compare( $version, '8.0.13', '<' ) ) {
			$reasons[] = 'Qualified MySQL >=8.0.13 is required.';
		}
		$database = (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn();
		$server   = (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn();
		$bytes    = 0;
		try {
			foreach ( $this->tables as $table ) {
				$schema = $this->sql->describe( $table );
				$this->checkSchema( $table, $schema );
				$bytes += (int) $schema['table'][0]['DATA_LENGTH'] + (int) $schema['table'][0]['INDEX_LENGTH'];
			}
		} catch ( RuntimeException $e ) {
			$reasons[] = $e->getMessage();
		}
		// Conservative floor, not a portable peak-space guarantee. Host evidence must reserve
		// additional undo/redo/temp and growth headroom outside this operation's allocation.
		$required = max( 67108864, $bytes * 3 );
		$reasons  = array_merge( $reasons, MySqlPrimitives::validateEvidence( $evidence, $database, $required, time(), $server ) );
		$q        = $this->db->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,4)='scm_'" );
		if ( 0 !== (int) $q->fetchColumn() ) {
			$reasons[] = 'Reserved migration objects already exist; inspect/recover them first.';
		}
		if ( ( $evidence['capabilities']['server_id'] ?? null ) !== $server || ( $evidence['capabilities']['database'] ?? null ) !== $database || ! is_int( $evidence['capabilities']['checked_at'] ?? null ) || time() - $evidence['capabilities']['checked_at'] > 300 || $evidence['capabilities']['checked_at'] > time() || true !== ( $evidence['capabilities']['passed'] ?? false ) ) {
			$reasons[] = 'Fresh actual DDL/trigger/lock/compression probe evidence is required.';
		}
		return array(
			'ready'           => ! $reasons,
			'reasons'         => $reasons,
			'required_bytes'  => $required,
			'available_bytes' => $evidence['capacity']['available_bytes'] ?? null,
		);
	}
	/**
	 * Reject table definitions outside the qualified migration protocol.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @param array  $s State or schema being validated.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function checkSchema( string $table, array $s ): void {
		if ( 'InnoDB' !== $s['table'][0]['ENGINE'] ) {
			throw new RuntimeException( 'All group tables must use InnoDB.' );
		}
		$primary = array();
		foreach ( $s['indexes'] as $index ) {
			if ( 'PRIMARY' === $index['INDEX_NAME'] ) {
				$primary[] = $index['COLUMN_NAME'];
			} elseif ( 0 === (int) $index['NON_UNIQUE'] ) {
				throw new RuntimeException( 'Additional unique keys require separate qualification.' );
			}
		}
		if ( ! $primary ) {
			throw new RuntimeException( 'Every group table requires a primary key.' );
		}
		foreach ( $s['columns'] as $column ) {
			if ( '' !== $column['GENERATION_EXPRESSION'] || false !== strpos( $column['EXTRA'], 'GENERATED' ) ) {
				throw new RuntimeException( 'Generated columns require separate qualification.' );
			}
			if ( in_array( $column['COLUMN_NAME'], $primary, true ) && ! preg_match( '/^(tinyint|smallint|mediumint|int|bigint)(\([0-9]+\))?( unsigned)?$/D', $column['COLUMN_TYPE'] ) ) {
				throw new RuntimeException( 'Only integer primary keys are qualified by this driver.' );
			}
		}
		$database = (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn();
		foreach ( $s['incoming'] as $fk ) {
			if ( $fk['TABLE_SCHEMA'] !== $database || ! in_array( $fk['TABLE_NAME'], $this->tables, true ) ) {
				throw new RuntimeException( 'All incoming FK tables must be in the migration group.' );
			}
		}
		// PDO may return metadata ordinals as integers or numeric strings.
		foreach ( $s['foreign_keys'] as $fk ) {
			if ( $fk['REFERENCED_TABLE_SCHEMA'] !== $database || ! in_array( $fk['REFERENCED_TABLE_NAME'], $this->tables, true ) || 1 != $fk['ORDINAL_POSITION'] || array_search( $fk['REFERENCED_TABLE_NAME'], $this->tables, true ) >= array_search( $table, $this->tables, true ) ) {
				throw new RuntimeException( 'Only acyclic parent-first, single-column group foreign keys are supported.' );
			}
		}
		foreach ( $s['foreign_keys'] as $fk ) {
			if ( $this->sql->describe( $fk['REFERENCED_TABLE_NAME'] )['foreign_keys'] ) {
				throw new RuntimeException( 'Foreign-key chains deeper than one parent level require separate qualification.' );
			}
		}
		$q = $this->db->prepare( 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=?' );
		$q->execute( array( $table ) );
		if ( 0 !== (int) $q->fetchColumn() ) {
			throw new RuntimeException( 'Existing triggers require separate qualification.' );
		}
	}
	/**
	 * Execute one bounded and recoverable physical migration operation.
	 *
	 * @param string $operation Physical operation name.
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @param int    $rowLimit Maximum rows permitted for this step.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function step( string $operation, array $cp, int $rowLimit ): array {
		if ( ! $this->qualified ) {
			throw new RuntimeException( 'Unqualified driver remains inactive.' );
		}
		if ( $cp ) {
			$this->validatePlan( $cp );
		}
		if ( 'prepare' === $operation ) {
			return $this->prepare( $cp );
		}
		if ( 'cancel' === $operation && ! $cp ) {
			return array(
				'done'       => true,
				'checkpoint' => array(),
			);
		}
		if ( ! $cp || ! isset( $cp['plan'], $cp['run'] ) ) {
			throw new RuntimeException( 'Missing durable group plan.' );
		}
		if ( ( $cp['server_id'] ?? null ) !== (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn() || ( $cp['database'] ?? null ) !== (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn() ) {
			throw new RuntimeException( 'Migration checkpoint belongs to a different server/database.' );
		}
		switch ( $operation ) {
			case 'copy':
				return $this->scan( $cp, $rowLimit, false, 'shadow' );
			case 'verify':
				return $this->scan( $cp, $rowLimit, true, 'shadow' );
			case 'cutover':
				return $this->swap( $cp, false );
			case 'rollback':
				if ( empty( $cp['rollback_verified'] ) ) {
					$result = $this->scan( $cp, $rowLimit, true, 'backup' );
					if ( $result['done'] ) {
						$result['checkpoint']['rollback_verified'] = true;
						$result['done']                            = false;
					}
					return $result;
				}
				return $this->swap( $cp, true );
			case 'cancel':
				return $this->discard( $cp, 'shadow' );
			case 'cleanup':
				$other = empty( $cp['cleanup_after_rollback'] ) ? 'backup' : 'shadow';
				if ( empty( $cp['cleanup_verified'] ) ) {
					unset( $cp[ 'verify_' . $other ] );
					$cp[ 'verify_' . $other ]                 = $cp['cleanup_progress'] ?? array(
						'table' => 0,
						'after' => null,
					);
					$result                                   = $this->scan( $cp, $rowLimit, true, $other );
					$result['checkpoint']['cleanup_progress'] = $result['checkpoint'][ 'verify_' . $other ];
					if ( $result['done'] ) {
						$result['checkpoint']['cleanup_verified'] = true;
						$result['done']                           = false;
					}
					return $result;
				}
				return $this->discard( $cp, $other );
		}
		throw new RuntimeException( 'Unknown group operation.' );
	}
	/**
	 * Persist a table plan before creating shadow storage and capture.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function prepare( array $cp ): array {
		if ( ! $cp ) {
			$run  = bin2hex( random_bytes( 6 ) );
			$plan = array();
			foreach ( $this->tables as $i => $table ) {
				$schema = $this->sql->describe( $table );
				$this->checkSchema( $table, $schema );
				$ddl            = $this->db->query( 'SHOW CREATE TABLE ' . $this->q( $table ) )->fetch( PDO::FETCH_NUM )[1];
				$plan[ $table ] = array(
					'shadow'  => 'scm_' . $run . '_' . $i . '_s',
					'backup'  => 'scm_' . $run . '_' . $i . '_b',
					'schema'  => $schema,
					'ddl'     => $ddl,
					'keys'    => $this->keys( $schema ),
					'columns' => array_column( $schema['columns'], 'COLUMN_NAME' ),
				);
			}
			// Return plan without DDL: the engine persists it before the first CREATE.
			return array(
				'done'       => false,
				'checkpoint' => array(
					'run'            => $run,
					'plan'           => $plan,
					'plan_hash'      => $this->planHash( $plan ),
					'created'        => 0,
					'triggers'       => 0,
					'completed_rows' => 0,
					'server_id'      => (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn(),
					'database'       => (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn(),
				),
			);
		}
		$names = array_keys( $cp['plan'] );
		if ( $cp['created'] < count( $names ) ) {
			$table = $names[ $cp['created'] ];
			$p     = $cp['plan'][ $table ];
			if ( ! $this->exists( $p['shadow'] ) ) {
				$this->db->exec( $this->shadowDdl( $table, $cp ) );
			}
			$this->assertOwner( $p['shadow'], $cp['run'] );
			$actual = $this->sql->describe( $p['shadow'] );
			if ( $actual['columns'] !== $p['schema']['columns'] || $this->keys( $actual ) !== $p['keys'] ) {
				throw new RuntimeException( 'Shadow column/primary-key mismatch.' );
			}
			if ( in_array( $table, $this->compress, true ) ) {
				$probe = $this->db->prepare( "SELECT ZIP_PAGE_SIZE FROM information_schema.INNODB_TABLESPACES WHERE NAME=CONCAT(DATABASE(),'/',?)" );
				$probe->execute( array( $p['shadow'] ) );
				if ( 'Compressed' !== $actual['table'][0]['ROW_FORMAT'] || 4096 !== (int) $probe->fetchColumn() ) {
					throw new RuntimeException( 'Shadow physical compression does not match the requested layout.' );
				}
			}
			$cp['plan'][ $table ]['target_schema'] = $actual;
			++$cp['created'];
			return array(
				'done'       => false,
				'checkpoint' => $cp,
			);
		}
		if ( 0 === $cp['triggers'] ) {
			foreach ( $cp['plan'] as $name => $p ) {
				$cp['plan'][ $name ]['target_schema'] = $this->sql->describe( $p['shadow'] );
			}
		}
		$triggers = $this->triggerPlan( $cp );
		if ( $cp['triggers'] < count( $triggers ) ) {
			[$name, $ddl] = $triggers[ $cp['triggers'] ];
			$q            = $this->db->prepare( 'SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?' );
			$q->execute( array( $name ) );
			$existing = $q->fetchColumn();
			if ( false === $existing ) {
				$this->db->exec( $ddl );
			} elseif ( false === strpos( $ddl, (string) $existing ) ) {
				throw new RuntimeException( 'Migration trigger definition differs.' );
			}
			++$cp['triggers'];
			return array(
				'done'       => false,
				'checkpoint' => $cp,
			);
		}
		return array(
			'done'       => true,
			'checkpoint' => $cp,
		);
	}
	/**
	 * Build a shadow table definition with group-local foreign keys.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @return string Validated or constructed text.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function shadowDdl( string $table, array $cp ): string {
		$p   = $cp['plan'][ $table ];
		$ddl = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . $this->q( $p['shadow'] ), $p['ddl'] );
		$ddl = preg_replace( '/CONSTRAINT `([^`]+)`/', 'CONSTRAINT `scm_' . $cp['run'] . '_' . $cp['created'] . '_$1`', $ddl );
		// Constraint identifiers may already approach MySQL's limit.
		$ddl = preg_replace_callback(
			'/CONSTRAINT `([^`]+)`/',
			static function ( array $m ): string {
				return 'CONSTRAINT `scm_' . substr( hash( 'sha256', $m[1] ), 0, 40 ) . '`';
			},
			$ddl
		);
		foreach ( $cp['plan'] as $source => $target ) {
			$ddl = str_replace( 'REFERENCES ' . $this->q( $source ) . ' (', 'REFERENCES ' . $this->q( $target['shadow'] ) . ' (', $ddl );
		}
		$ddl   = preg_replace( '/ AUTO_INCREMENT=\d+/', '', $ddl );
		$split = strrpos( $ddl, ') ENGINE=' );
		if ( false === $split ) {
			throw new RuntimeException( 'Unrecognized SHOW CREATE TABLE format.' );
		}
		$ddl = substr( $ddl, 0, $split ) . preg_replace( "/ COMMENT='(?:[^'\\\\]|\\\\.)*'/", '', substr( $ddl, $split ) );
		if ( in_array( $table, $this->compress, true ) ) {
			$ddl  = preg_replace( '/ ROW_FORMAT=\w+| KEY_BLOCK_SIZE=\d+/', '', $ddl );
			$ddl .= ' ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4';
		}
		return $ddl . " COMMENT='slimcompact:" . $cp['run'] . "'";
	}
	/**
	 * Build symmetric capture triggers in deletion-safe installation order.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Operation result or validated state.
	 */
	private function triggerPlan( array $cp ): array {
		$out = array();
		foreach ( array( 'forward', 'reverse' ) as $direction ) {
			foreach ( $cp['plan'] as $table => $p ) {
				$from = 'forward' === $direction ? $table : $p['shadow'];
				$to   = 'forward' === $direction ? $p['shadow'] : $p['backup'];
				foreach ( array( 'DELETE', 'UPDATE', 'INSERT' ) as $event ) {
					$name = 'scm_' . $cp['run'] . '_' . count( $out );
					$body = '';
					if ( 'DELETE' !== $event ) {
						foreach ( $p['schema']['foreign_keys'] as $fk ) {
							$parent      = $fk['REFERENCED_TABLE_NAME'];
							$destination = $cp['plan'][ $parent ][ 'forward' === $direction ? 'shadow' : 'backup' ];
							$cols        = implode( ',', array_map( array( $this, 'q' ), $cp['plan'][ $parent ]['columns'] ) );
							$body       .= 'INSERT IGNORE INTO ' . $this->q( $destination ) . ' (' . $cols . ') SELECT ' . $cols . ' FROM ' . $this->q( $parent ) . ' WHERE ' . $this->q( $fk['REFERENCED_COLUMN_NAME'] ) . '=NEW.' . $this->q( $fk['COLUMN_NAME'] ) . '; ';
						}
					}
					$where   = implode(
						' AND ',
						array_map(
							function ( string $key ): string {
								return $this->q( $key ) . '=OLD.' . $this->q( $key );
							},
							$p['keys']
						)
					);
					$columns = implode( ',', array_map( array( $this, 'q' ), $p['columns'] ) );
					$values  = implode(
						',',
						array_map(
							function ( string $c ): string {
								return 'NEW.' . $this->q( $c );
							},
							$p['columns']
						)
					);
					$assign  = implode(
						',',
						array_map(
							function ( string $c ): string {
								return $this->q( $c ) . '=NEW.' . $this->q( $c );
							},
							$p['columns']
						)
					);
					if ( 'DELETE' === $event ) {
						$body .= 'DELETE FROM ' . $this->q( $to ) . ' WHERE ' . $where . ';';
					} else {
						if ( 'UPDATE' === $event ) {
							$body .= 'UPDATE ' . $this->q( $to ) . ' SET ' . $assign . ' WHERE ' . $where . '; ';
						}
						$body .= 'INSERT INTO ' . $this->q( $to ) . ' (' . $columns . ') VALUES (' . $values . ') ON DUPLICATE KEY UPDATE ' . $assign . ';';
					}
					$ddl   = 'CREATE TRIGGER ' . $this->q( $name ) . ' AFTER ' . $event . ' ON ' . $this->q( $from ) . ' FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=' . $this->db->quote( $to ) . ') THEN ' . $body . ' END IF; END';
					$out[] = array( $name, $ddl );
				}
			}
		}
		return $out;
	}
	/**
	 * Copy or verify one bounded key range under a transaction.
	 *
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @param int    $limit Maximum number of rows in this batch.
	 * @param bool   $verify Whether to compare the range instead of copying it.
	 * @param string $other Recovery-copy key within the table plan.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 * @throws \Throwable When a failed database step is rethrown after transaction rollback.
	 */
	private function scan( array $cp, int $limit, bool $verify, string $other ): array {
		$this->assertCapture( $cp );
		$slot     = ( $verify ? 'verify_' : 'copy_' ) . $other;
		$position = $cp[ $slot ] ?? array(
			'table' => 0,
			'after' => null,
		);
		$tables   = array_keys( $cp['plan'] );
		if ( $position['table'] >= count( $tables ) ) {
			return array(
				'done'       => true,
				'checkpoint' => $cp,
			);
		}
		$table  = $tables[ $position['table'] ];
		$p      = $cp['plan'][ $table ];
		$target = $p[ $other ];
		$this->db->exec( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$this->db->beginTransaction();
		try {
			$keys  = implode( ',', array_map( array( $this, 'q' ), $p['keys'] ) );
			$where = '1=1';
			if ( null !== $position['after'] ) {
				foreach ( $position['after'] as $value ) {
					if ( ! preg_match( '/^-?[0-9]+$/D', (string) $value ) ) {
						throw new RuntimeException( 'Invalid numeric checkpoint.' );
					}
				}
				$where = '(' . $keys . ') > (' . implode( ',', $position['after'] ) . ')';
			}
			$tail    = ' WHERE ' . $where . ' ORDER BY ' . $keys . ' LIMIT ' . max( 1, min( 250, $limit ) );
			$columns = implode( ',', array_map( array( $this, 'q' ), $p['columns'] ) );
			$rows    = $this->db->query( 'SELECT ' . $columns . ' FROM ' . $this->q( $table ) . $tail . ' FOR UPDATE' )->fetchAll( PDO::FETCH_ASSOC );
			if ( $verify ) {
				$other_rows = $this->db->query( 'SELECT ' . $columns . ' FROM ' . $this->q( $target ) . $tail . ' FOR UPDATE' )->fetchAll( PDO::FETCH_ASSOC );
				if ( $rows !== $other_rows ) {
					throw new RuntimeException( 'Exact bidirectional verification failed.' );
				}
			} else {
				$columns = implode( ',', array_map( array( $this, 'q' ), $p['columns'] ) );
				$assign  = implode(
					',',
					array_map(
						function ( string $c ): string {
							return $this->q( $c ) . '=VALUES(' . $this->q( $c ) . ')';
						},
						$p['columns']
					)
				);
				// Source row/gap locks prevent stale overwrite; target writes and capture
				// commit together. Explicit table locks cannot resolve inactive trigger targets.
				$this->db->exec( 'INSERT INTO ' . $this->q( $target ) . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $this->q( $table ) . $tail . ' ON DUPLICATE KEY UPDATE ' . $assign );
				$cp['completed_rows'] += count( $rows );
			}
			if ( ! $rows ) {
				++$position['table'];
				$position['after'] = null;
			} else {
				$last              = end( $rows );
				$position['after'] = array_map(
					static function ( string $key ) use ( $last ) {
						return $last[ $key ];
					},
					$p['keys']
				);
			}
			$cp[ $slot ] = $position;
			$this->db->commit();
			return array(
				'done'       => $position['table'] >= count( $tables ),
				'checkpoint' => $cp,
			);
		} catch ( \Throwable $e ) {
			if ( $this->db->inTransaction() ) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}
	/**
	 * Audit capture and schemas before atomically renaming the whole group.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @param bool  $rollback Whether the atomic switch restores standard storage.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function swap( array $cp, bool $rollback ): array {
		$other = $rollback ? 'backup' : 'shadow';
		$this->lockGroup( $cp, $other );
		try {
			$this->assertCapture( $cp );
			foreach ( $cp['plan'] as $table => $p ) {
				$actual   = $this->sql->describe( $table );
				$target   = $this->sql->describe( $p[ $other ] );
				$original = $rollback ? $p['target_schema'] : $p['schema'];
				if ( $this->logical( $actual, $cp ) !== $this->logical( $original, $cp ) ) {
					throw new RuntimeException( 'Live schema changed during migration.' );
				}
				$expected = $rollback ? $p['schema'] : $p['target_schema'];
				if ( $this->logical( $target, $cp ) !== $this->logical( $expected, $cp ) ) {
					throw new RuntimeException( 'Destination schema changed during migration.' );
				}
				$next = $actual['table'][0]['AUTO_INCREMENT'];
				if ( null !== $next ) {
					if ( ! preg_match( '/^[0-9]+$/D', (string) $next ) ) {
						throw new RuntimeException( 'Unknown sequence state.' );
					}
					$this->db->exec( 'ALTER TABLE ' . $this->q( $p[ $other ] ) . ' AUTO_INCREMENT=' . $next );
					$now = $this->sql->describe( $p[ $other ] );
					if ( (string) $now['table'][0]['AUTO_INCREMENT'] !== (string) $next ) {
						throw new RuntimeException( 'Sequence verification failed: expected ' . $next . ', observed ' . ( $now['table'][0]['AUTO_INCREMENT'] ?? 'unknown' ) . '.' );
					}
				}
			}
			$renames = array();
			foreach ( $cp['plan'] as $table => $p ) {
				$renames[] = $this->q( $table ) . ' TO ' . $this->q( $p[ $rollback ? 'shadow' : 'backup' ] );
				$renames[] = $this->q( $p[ $other ] ) . ' TO ' . $this->q( $table );
			}
			$this->db->exec( 'RENAME TABLE ' . implode( ',', $renames ) );
			return array(
				'done'       => true,
				'checkpoint' => $cp,
			);
		} finally {
			$this->db->exec( 'UNLOCK TABLES' );
		}
	}
	/**
	 * Remove only redundant group objects while maintaining live capture.
	 *
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @param string $other Recovery-copy key within the table plan.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function discard( array $cp, string $other ): array {
		$locks = array();
		foreach ( $cp['plan'] as $table => $p ) {
			if ( ! $this->exists( $table ) ) {
				throw new RuntimeException( 'Authoritative table is missing; never remove a recovery copy.' );
			}
			if ( 'backup' === $other ) {
				$this->assertOwner( $table, $cp['run'] );
			}
			if ( 'shadow' === $other && 'slimcompact:' . $cp['run'] === $this->owner( $table ) ) {
				throw new RuntimeException( 'Cutover already occurred; cancel is unsafe.' );
			}
			$locks[] = $this->q( $table ) . ' WRITE';
			if ( $this->exists( $p[ $other ] ) ) {
				$locks[] = $this->q( $p[ $other ] ) . ' WRITE';
			}
		}
		$this->db->exec( 'LOCK TABLES ' . implode( ',', $locks ) );
		try {
			// Remove child recovery copies first. Capture remains attached until its target
			// is gone, so interruption cannot retain an unmaintained privacy-sensitive copy.
			foreach ( array_reverse( $cp['plan'], true ) as $p ) {
				if ( $this->exists( $p[ $other ] ) ) {
					if ( 'shadow' === $other ) {
						$this->assertOwner( $p[ $other ], $cp['run'] );
					}
					$this->db->exec( 'DROP TABLE ' . $this->q( $p[ $other ] ) );
				}
			}
		} finally {
			$this->db->exec( 'UNLOCK TABLES' );
		}
		// Every remaining capture branch is now inactive; dropping those triggers is retryable.
		foreach ( $this->triggerPlan( $cp ) as $trigger ) {
			$this->db->exec( 'DROP TRIGGER IF EXISTS ' . $this->q( $trigger[0] ) );
		}
		return array(
			'done'       => true,
			'checkpoint' => $cp,
		);
	}
	/**
	 * Inspect physical objects and invalidate stale verification checkpoints.
	 *
	 * @param array $state Durable migration state.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function recover( array $state ): array {
		$cp = $state['checkpoint'];
		if ( $cp ) {
			$this->validatePlan( $cp );
		}
		if ( empty( $cp['plan'] ) ) {
			return array(
				'phase'      => $state['phase'],
				'checkpoint' => $cp,
			);
		}
		if ( in_array( $state['intent'], array( 'cutover', 'rollback' ), true ) ) {
			$active   = 0;
			$original = 0;
			foreach ( $cp['plan'] as $table => $p ) {
				if ( 'slimcompact:' . $cp['run'] === $this->owner( $table ) && $this->exists( $p['backup'] ) && ! $this->exists( $p['shadow'] ) ) {
					++$active;
				} elseif ( 'slimcompact:' . $cp['run'] === $this->owner( $p['shadow'] ) && $this->exists( $table ) && ! $this->exists( $p['backup'] ) ) {
					++$original;
				}
			}
			if ( count( $cp['plan'] ) === $active ) {
				return array(
					'phase'      => 'cutover' === $state['intent'] ? 'active' : 'rolling_back',
					'checkpoint' => 'rollback' === $state['intent'] ? array_diff_key(
						$cp,
						array(
							'rollback_verified' => true,
							'verify_backup'     => true,
						)
					) : $cp,
				);
			}
			if ( count( $cp['plan'] ) === $original ) {
				return array(
					'phase'      => 'rollback' === $state['intent'] ? 'rolled_back' : 'verifying',
					'checkpoint' => array_diff_key( $cp, array( 'verify_shadow' => true ) ),
				);
			}
			throw new RuntimeException( 'Group rename outcome is ambiguous; preserve all objects.' );
		}
		// A failed capture audit can invalidate any previously verified range.
		if ( 'verify' === $state['intent'] ) {
			unset( $cp['verify_shadow'] );
		} elseif ( 'cleanup' === $state['intent'] && empty( $cp['cleanup_verified'] ) ) {
			unset( $cp['cleanup_progress'], $cp['verify_backup'], $cp['verify_shadow'] );
		}
		// Once cleanup starts dropping tables, keep its physical recovery checkpoint.
		return array(
			'phase'      => $state['phase'],
			'checkpoint' => $cp,
		);
	}
	/**
	 * Verify every capture trigger definition and physical attachment.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function assertCapture( array $cp ): void {
		$q = $this->db->prepare( 'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND LEFT(TRIGGER_NAME,17)=?' );
		$q->execute( array( 'scm_' . $cp['run'] . '_' ) );
		$actual = array();
		foreach ( $q->fetchAll( PDO::FETCH_ASSOC ) as $trigger ) {
			$actual[ $trigger['TRIGGER_NAME'] ] = $trigger;
		}
		$expected = $this->triggerPlan( $cp );
		if ( count( $expected ) !== count( $actual ) ) {
			throw new RuntimeException( 'Migration capture is incomplete.' );
		}
		$tables = array_keys( $cp['plan'] );
		$active = 'slimcompact:' . $cp['run'] === $this->owner( $tables[0] );
		foreach ( $expected as $i => $trigger ) {
			[$name, $ddl] = $trigger;
			$table        = $tables[ (int) floor( $i / 3 ) % count( $tables ) ];
			$forward      = $i < count( $tables ) * 3;
			$physical     = $forward ? $active ? $cp['plan'][ $table ]['backup'] : $table : ( $active ? $table : $cp['plan'][ $table ]['shadow'] );
			$event        = array( 'DELETE', 'UPDATE', 'INSERT' )[ $i % 3 ];
			$body         = explode( ' FOR EACH ROW ', $ddl, 2 )[1];
			if ( ! isset( $actual[ $name ] ) || $actual[ $name ]['EVENT_OBJECT_TABLE'] !== $physical
				|| $actual[ $name ]['EVENT_MANIPULATION'] !== $event || 'AFTER' !== $actual[ $name ]['ACTION_TIMING']
				|| $actual[ $name ]['ACTION_STATEMENT'] !== $body ) {
				throw new RuntimeException( 'Migration capture definition changed.' );
			}
		}
	}
	/**
	 * Calculate the stable plan checksum without destination observations.
	 *
	 * @param array $plan Persisted table plan.
	 * @return string Validated or constructed text.
	 */
	private function planHash( array $plan ): string {
		foreach ( $plan as &$table ) {
			unset( $table['target_schema'] );
		}
		unset( $table );
		// Preserve native JSON failure semantics; never normalize invalid plan text.
		return hash( 'sha256', json_encode( $plan, JSON_THROW_ON_ERROR ) );
	}
	/**
	 * Reject a plan with unexpected ownership, names or server identity.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function validatePlan( array $cp ): void {
		if ( ! is_string( $cp['run'] ?? null ) || ! preg_match( '/^[a-f0-9]{12}$/D', $cp['run'] ) || ! is_array( $cp['plan'] ?? null ) || array_keys( $cp['plan'] ) !== $this->tables || ! is_string( $cp['plan_hash'] ?? null ) || $cp['plan_hash'] !== $this->planHash( $cp['plan'] ) ) {
			throw new RuntimeException( 'Corrupt migration plan; preserve all objects.' );
		}
		foreach ( $this->tables as $i => $name ) {
			$p = $cp['plan'][ $name ];
			if ( 'scm_' . $cp['run'] . '_' . $i . '_s' !== $p['shadow'] || 'scm_' . $cp['run'] . '_' . $i . '_b' !== $p['backup'] ) {
				throw new RuntimeException( 'Migration object names do not belong to this operation.' );
			}
		}
		if ( ( $cp['server_id'] ?? null ) !== (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn() || ( $cp['database'] ?? null ) !== (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn() ) {
			throw new RuntimeException( 'Migration plan belongs to a different server/database.' );
		}
	}
	/**
	 * Normalize table metadata for comparison across physical names.
	 *
	 * @param array $schema Exact table metadata.
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Operation result or validated state.
	 */
	private function logical( array $schema, array $cp ): array {
		$foreign  = array();
		$incoming = array();
		$map      = array();
		foreach ( $cp['plan'] as $name => $p ) {
			$map[ $p['shadow'] ] = $name;
			$map[ $p['backup'] ] = $name;
		}
		foreach ( $schema['foreign_keys'] as $fk ) {
			unset( $fk['CONSTRAINT_NAME'] );
			$fk['REFERENCED_TABLE_NAME'] = $map[ $fk['REFERENCED_TABLE_NAME'] ] ?? $fk['REFERENCED_TABLE_NAME'];
			$foreign[]                   = json_encode( $fk, JSON_THROW_ON_ERROR );
		}
		foreach ( $schema['incoming'] as $fk ) {
			unset( $fk['CONSTRAINT_NAME'] );
			$fk['TABLE_NAME'] = $map[ $fk['TABLE_NAME'] ] ?? $fk['TABLE_NAME'];
			$incoming[]       = json_encode( $fk, JSON_THROW_ON_ERROR );
		}
		sort( $foreign );
		sort( $incoming );
		return array(
			'columns'  => $schema['columns'],
			'indexes'  => $schema['indexes'],
			'foreign'  => $foreign,
			'incoming' => $incoming,
			'physical' => array_intersect_key( $schema['table'][0], array_flip( array( 'ENGINE', 'ROW_FORMAT', 'TABLE_COLLATION', 'CREATE_OPTIONS' ) ) ),
		);
	}
	/**
	 * Fence both physical copies of every group table.
	 *
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @param string $other Recovery-copy key within the table plan.
	 */
	private function lockGroup( array $cp, string $other ): void {
		$locks = array();
		foreach ( $cp['plan'] as $table => $p ) {
			$locks[] = $this->q( $table ) . ' WRITE';
			$locks[] = $this->q( $p[ $other ] ) . ' WRITE';
		}
		$this->db->exec( 'LOCK TABLES ' . implode( ',', $locks ) );
	}
	/**
	 * Return primary-key column names in index order.
	 *
	 * @param array $schema Exact table metadata.
	 * @return array Operation result or validated state.
	 */
	private function keys( array $schema ): array {
		return array_column(
			array_values(
				array_filter(
					$schema['indexes'],
					static function ( array $i ): bool {
						return 'PRIMARY' === $i['INDEX_NAME'];
					}
				)
			),
			'COLUMN_NAME'
		);
	}
	/**
	 * Validate and quote a SQL identifier.
	 *
	 * @param string $name SQL identifier to validate.
	 * @return string Validated or constructed text.
	 */
	public function q( string $name ): string {
		return MySqlPrimitives::identifier( $name );
	}
	/**
	 * Determine whether the named table can be observed.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @return bool Whether the requested condition holds.
	 */
	private function exists( string $table ): bool {
		return null !== $this->owner( $table );
	}
	/**
	 * Read the table ownership marker without changing metadata.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @return string|null Table marker, or null when the table is absent.
	 */
	private function owner( string $table ): ?string {
		$q = $this->db->prepare( 'SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?' );
		$q->execute( array( $table ) );
		$comment = $q->fetchColumn();
		return false === $comment ? null : (string) $comment;
	}
	/**
	 * Require the expected operation marker before using a reserved table.
	 *
	 * @param string $table Table name to inspect or validate.
	 * @param string $run Expected operation identifier.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function assertOwner( string $table, string $run ): void {
		if ( 'slimcompact:' . $run !== $this->owner( $table ) ) {
			throw new RuntimeException( 'Reserved table ownership is ambiguous.' );
		}
	}
}
