<?php
/**
 * Moves SlimStat's tables to another storage layout while the site keeps tracking.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use LogicException;
use PDO;
use RuntimeException;
use SlimStat\Schema\Schema;
/**
 * Copies a group of tables into a new layout, keeps both sides equal with triggers, compares
 * every row, then swaps all names in one statement. The old tables stay until cleanup.
 *
 * Needs its own database connection. Tables are given parents first, and every foreign key
 * between them must stay inside the group.
 */
final class MySqlGroupDriver implements MigrationDriver, ConnectionBound {

	/** A table does not use InnoDB. */
	private const ENGINE = 3;
	/** Another plugin has triggers on a table. */
	private const TRIGGERS = 4;
	/** What a checkpoint holds while there is no table plan. */
	private const UNPLANNED = array(
		'standard'       => true,
		'texts'          => true,
		'back'           => true,
		'completed_rows' => true,
		'total_rows'     => true,
	);
	/** What stays known from before the plan until after it. */
	private const KEPT = array(
		'standard' => true,
		'texts'    => true,
	);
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
	 * Every table that may take part, parents first. Missing ones are skipped.
	 *
	 * @var string[]
	 */
	private array $tables;
	/**
	 * Makes the new CREATE TABLE statement: fn( string $table, string $ddl, bool $standard ): string.
	 *
	 * @var callable
	 */
	private $layout;
	/**
	 * Moves browser texts out of the rows, or back; null when the tables hold none.
	 *
	 * @var callable|null
	 */
	private $texts;
	/**
	 * Start of the names of this site's copies, so sites can share one database.
	 *
	 * @var string
	 */
	private string $site;
	/**
	 * Bind a parent-first table group to one dedicated session.
	 *
	 * @param PDO      $db Dedicated migration database session.
	 * @param array    $tables Tables that may take part, parents first; the first must exist.
	 * @param callable $layout Makes the new CREATE TABLE statement of one table.
	 * @param callable $texts Moves some browser texts out of the rows, or back: Agents::move() without the prefix.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( PDO $db, array $tables, callable $layout, ?callable $texts = null ) {
		if ( ! $tables || count( $tables ) !== count( array_unique( $tables ) ) || count( $tables ) > 16 ) {
			throw new RuntimeException( 'Invalid table group.' );
		}
		foreach ( $tables as $table ) {
			MySqlPrimitives::identifier( $table );
		}
		$this->db     = $db;
		$this->sql    = new MySqlPrimitives( $db );
		$this->tables = array_values( $tables );
		$this->layout = $layout;
		$this->texts  = $texts;
		$this->site   = Schema::storageSite( $this->tables[0] );
		$db->exec( 'SET SESSION lock_wait_timeout=2' );
		$db->exec( 'SET SESSION innodb_lock_wait_timeout=2' );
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
	 * Check this server, these tables and what the person confirmed. SlimStat's tables are only read.
	 *
	 * Free disk space is the one thing a database account cannot measure. When the caller could
	 * measure it, too little blocks the start, but enough never replaces the person's own
	 * confirmation, because a hosting quota can be smaller than the disk.
	 *
	 * @param array $evidence backup_confirmed bool, space_confirmed int bytes, available_bytes int|null, standard bool.
	 * @return array Keys ready, reasons (short codes), required_bytes, current_bytes, available_bytes.
	 */
	public function preflight( array $evidence ): array {
		$standard = ! empty( $evidence['standard'] );
		$reasons  = array_filter( array( $this->sql->probe() ) );
		$bytes    = 0;
		$data     = 0;
		$required = 0;
		if ( array( 'version' ) !== $reasons ) {
			try {
				$changes = 0;
				foreach ( $this->present() as $table ) {
					$schema = $this->sql->describe( $table );
					$this->checkSchema( $table, $schema );
					$ddl      = $this->ddl( $table );
					$changes += (int) ( ( $this->layout )( $table, $ddl, $standard ) !== $ddl );
					$data    += (int) $schema['table'][0]['DATA_LENGTH'];
					$bytes   += (int) $schema['table'][0]['DATA_LENGTH'] + (int) $schema['table'][0]['INDEX_LENGTH'];
				}
				if ( 0 === $changes ) {
					$reasons[] = 'already';
				}
			} catch ( LogicException | RuntimeException $error ) { // The first comes from a layout that cannot read a table.
				$reasons[] = array(
					self::ENGINE   => 'engine',
					self::TRIGGERS => 'triggers',
				)[ $error->getCode() ] ?? 'structure';
			}
			if ( $this->db->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME REGEXP '^scm_{$this->site}[a-f0-9]{6}_[0-9]+_[sb]\$'" )->fetchColumn() > 0 ) {
				$reasons[] = 'leftovers';
			}
			// ponytail: factors measured on 2 million pageviews (0.64 there), not a formula per site.
			$required = MigrationEngine::RESERVE + (int) ( $bytes * ( $standard ? 2.5 : 0.8 ) );
			if ( 1 === (int) $this->db->query( 'SELECT @@log_bin' )->fetchColumn() ) {
				$required += $data * 3; // Measured 1.7 there and 2.1 back: the copied rows, and each row whose browser text moves.
			}
			$available = $evidence['available_bytes'] ?? null;
			if ( null !== $available && $available < $required ) {
				$reasons[] = 'space_low';
			} elseif ( (int) ( $evidence['space_confirmed'] ?? 0 ) < $required * 0.9 ) {
				$reasons[] = 'space_unconfirmed'; // The estimate may move a little between the page and the click.
			}
			if ( true !== ( $evidence['backup_confirmed'] ?? false ) ) {
				$reasons[] = 'backup';
			}
		}
		return array(
			'ready'           => ! $reasons,
			'reasons'         => array_values( $reasons ),
			'required_bytes'  => $required,
			'current_bytes'   => $bytes,
			'available_bytes' => $evidence['available_bytes'] ?? null,
		);
	}
	/**
	 * The tables of the group this site has.
	 *
	 * @return string[] Existing tables, parents first; the main table is always included.
	 */
	private function present(): array {
		return array_values(
			array_filter(
				$this->tables,
				function ( string $table ): bool {
					return $table === $this->tables[0] || $this->exists( $table );
				}
			)
		);
	}
	/**
	 * Read a table's own CREATE TABLE statement.
	 *
	 * @param string $table Table name.
	 * @return string The statement.
	 */
	private function ddl( string $table ): string {
		return (string) $this->db->query( 'SHOW CREATE TABLE ' . $this->q( $table ) )->fetch( PDO::FETCH_NUM )[1];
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'All group tables must use InnoDB.', self::ENGINE );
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'Existing triggers require separate qualification.', self::TRIGGERS );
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
		$planned = $this->planned( $cp );
		if ( $planned ) {
			$this->validatePlan( $cp );
		}
		if ( 'prepare' === $operation ) {
			if ( ! $planned && $this->texts && empty( $cp['texts']['done'] ) ) {
				return array(
					'done'       => false,
					'checkpoint' => $this->moveTexts( $cp, empty( $cp['standard'] ), $rowLimit ),
				);
			}
			return $this->prepare( $cp );
		}
		if ( ! $planned ) {
			if ( ! empty( $cp['texts'] ) && in_array( $operation, array( 'cancel', 'cleanup' ), true ) ) {
				return $this->returnTexts( $cp, $rowLimit );
			}
			if ( 'cancel' === $operation ) {
				return array(
					'done'       => true,
					'checkpoint' => array(),
				);
			}
			throw new RuntimeException( 'Missing durable group plan.' );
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
				return $this->giveUp( $cp );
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
				return 'shadow' === $other ? $this->giveUp( $cp ) : $this->discard( $cp, $other );
		}
		throw new RuntimeException( 'Unknown group operation.' );
	}
	/**
	 * Is there a table plan? Before it, and after giving up, only the direction and the texts are known.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return bool Whether the checkpoint has to hold a valid plan.
	 */
	private function planned( array $cp ): bool {
		return array() !== array_diff_key( $cp, self::UNPLANNED );
	}
	/**
	 * Move some browser texts in the tables visitors use. Reports read both places.
	 *
	 * @param array $cp Checkpoint without a plan.
	 * @param bool  $store Into their own table, or back into the rows.
	 * @param int   $row_limit Maximum rows permitted for this step.
	 * @return array The checkpoint with new progress.
	 */
	private function moveTexts( array $cp, bool $store, int $row_limit ): array {
		$cp['texts']          = ( $this->texts )( $this->db, $store, $cp['texts'] ?? array(), $row_limit );
		$cp['completed_rows'] = $cp['texts']['rows'];
		$cp['total_rows']     = $cp['texts']['total'];
		return $cp;
	}
	/**
	 * Undo the first step of a change that was cancelled or switched back.
	 *
	 * @param array $cp Checkpoint without a plan.
	 * @param int   $row_limit Maximum rows permitted for this step.
	 * @return array Operation result.
	 */
	private function returnTexts( array $cp, int $row_limit ): array {
		if ( empty( $cp['back'] ) ) {
			$cp['back']  = true;
			$cp['texts'] = array();
		}
		$cp = $this->moveTexts( $cp, ! empty( $cp['standard'] ), $row_limit );
		return array(
			'done'       => $cp['texts']['done'],
			'checkpoint' => $cp,
		);
	}
	/**
	 * Remove the copy that did not become the site's own, then let the texts return.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Operation result.
	 */
	private function giveUp( array $cp ): array {
		$result = $this->discard( $cp, 'shadow' );
		if ( empty( $cp['texts'] ) ) {
			return $result;
		}
		return array(
			'done'       => false,
			'checkpoint' => array_intersect_key( $cp, self::KEPT ),
		);
	}
	/**
	 * Persist a table plan before creating shadow storage and capture.
	 *
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	private function prepare( array $cp ): array {
		if ( empty( $cp['plan'] ) ) {
			$run   = $this->site . bin2hex( random_bytes( 3 ) );
			$plan  = array();
			$total = 0;
			foreach ( $this->present() as $i => $table ) {
				$schema = $this->sql->describe( $table );
				$this->checkSchema( $table, $schema );
				$total         += (int) $schema['table'][0]['TABLE_ROWS'];
				$plan[ $table ] = array(
					'shadow'  => 'scm_' . $run . '_' . $i . '_s',
					'backup'  => 'scm_' . $run . '_' . $i . '_b',
					'schema'  => $schema,
					'ddl'     => ( $this->layout )( $table, $this->ddl( $table ), ! empty( $cp['standard'] ) ),
					'keys'    => $this->keys( $schema ),
					'columns' => array_column( $schema['columns'], 'COLUMN_NAME' ),
				);
			}
			// Return plan without DDL: the engine persists it before the first CREATE.
			return array(
				'done'       => false,
				'checkpoint' => array_intersect_key( $cp, self::KEPT ) + array(
					'run'            => $run,
					'plan'           => $plan,
					'plan_hash'      => $this->planHash( $plan ),
					'created'        => 0,
					'triggers'       => 0,
					'completed_rows' => $total, // Of this phase; the copy starts at 0.
					'total_rows'     => $total, // An estimate, good enough for a progress bar.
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
			if ( 0 !== strcasecmp( 'InnoDB', (string) $actual['table'][0]['ENGINE'] ) || $this->columns( $actual ) !== $this->columns( $p['schema'] ) || $this->keys( $actual ) !== $p['keys'] ) {
				throw new RuntimeException( 'Shadow column/primary-key mismatch.' );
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
		$cp['completed_rows'] = 0;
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
					$insert  = 'INSERT INTO ' . $this->q( $to ) . ' (' . $columns . ') VALUES (' . $values . ') ON DUPLICATE KEY UPDATE ' . $assign . ';';
					if ( 'DELETE' === $event ) {
						$body .= 'DELETE FROM ' . $this->q( $to ) . ' WHERE ' . $where . ';';
					} elseif ( 'INSERT' === $event ) {
						$body .= $insert;
					} else {
						// A row that is not copied yet is left to the copy, which reads its newest values. Adding
						// it here would make two visitors wait for each other's gap: a deadlock. Only a row that
						// moves to another key can land in the part that was already copied.
						$body .= 'UPDATE ' . $this->q( $to ) . ' SET ' . $assign . ' WHERE ' . $where . '; IF NOT (NEW.' . str_replace( ' AND ', ' AND NEW.', $where ) . ') THEN ' . $insert . ' END IF;';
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
		if ( null === $position['after'] ) {
			$this->assertLive( $table, $cp ); // Found here, not after hours of copying.
			if ( $verify && 0 === $position['table'] ) {
				$cp['verified_rows'] = 0;
			}
		}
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
				// MySQL cannot seek to a comparison of several columns: alone, it reads from the first
				// row again for every batch. The first column on its own is a range it can seek.
				$where = $this->q( $p['keys'][0] ) . ' >= ' . $position['after'][0]
					. ' AND (' . $keys . ') > (' . implode( ',', $position['after'] ) . ')';
			}
			// Always walk the primary key: these locks must cover the gaps between its values.
			$limit   = max( 1, min( 1000, $limit ) );
			$from    = ' FORCE INDEX (PRIMARY) WHERE ' . $where . ' ORDER BY ' . $keys . ' LIMIT ' . $limit;
			$columns = implode( ',', array_map( array( $this, 'q' ), $p['columns'] ) );
			$rows    = $this->db->query( 'SELECT ' . ( $verify ? $columns : $keys ) . ' FROM ' . $this->q( $table ) . $from . ' FOR UPDATE' )->fetchAll( PDO::FETCH_ASSOC );
			if ( $verify ) {
				if ( $rows !== $this->db->query( 'SELECT ' . $columns . ' FROM ' . $this->q( $target ) . $from . ' FOR UPDATE' )->fetchAll( PDO::FETCH_ASSOC ) ) {
					throw new RuntimeException( 'Exact bidirectional verification failed.', self::MISMATCH );
				}
				$cp['verified_rows'] = ( $cp['verified_rows'] ?? 0 ) + count( $rows );
			} else {
				$assign = implode(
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
				$this->db->exec( 'INSERT INTO ' . $this->q( $target ) . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $this->q( $table ) . $from . ' ON DUPLICATE KEY UPDATE ' . $assign );
				$cp['completed_rows'] += count( $rows );
			}
			if ( count( $rows ) < $limit ) {
				// The end was inside these locks, and capture handles later rows. Waiting for a step
				// without any row would never end while visitors add rows faster than one step takes.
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
				$actual   = $this->assertLive( $table, $cp );
				$expected = $rollback ? $p['schema'] : $p['target_schema'];
				if ( $this->logical( $this->sql->describe( $p[ $other ] ), $cp ) !== $this->logical( $expected, $cp ) ) {
					throw new RuntimeException( 'Destination schema changed during migration.', self::CHANGED );
				}
				$next = $actual['table'][0]['AUTO_INCREMENT'];
				if ( null !== $next ) {
					if ( ! preg_match( '/^[0-9]+$/D', (string) $next ) ) {
						throw new RuntimeException( 'Unknown sequence state.' );
					}
					$this->db->exec( 'ALTER TABLE ' . $this->q( $p[ $other ] ) . ' AUTO_INCREMENT=' . $next );
					$now = $this->sql->describe( $p[ $other ] );
					// A live counter below its own highest id, as after a restore from raw files, cannot be copied; a higher one never reuses an id.
					if ( (int) $now['table'][0]['AUTO_INCREMENT'] < (int) $next ) {
						throw new RuntimeException( 'Sequence verification failed: expected at least ' . $next . ', observed ' . ( $now['table'][0]['AUTO_INCREMENT'] ?? 'unknown' ) . '.' );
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
	 * Inspect physical objects after an interrupted step.
	 *
	 * Rows already compared stay equal: the triggers carry every later change, and each step
	 * and the swap itself refuse when one is missing. Starting over after a lock timeout would
	 * keep a busy site from ever finishing. Only when a step did find a difference is that
	 * promise broken, and then everything is compared again before any switch.
	 *
	 * @param array $state Durable migration state.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function recover( array $state ): array {
		$cp = $state['checkpoint'];
		if ( $this->planned( $cp ) ) {
			$this->validatePlan( $cp );
		}
		if ( empty( $cp['plan'] ) ) {
			return array(
				'phase'      => $state['phase'],
				'checkpoint' => $cp,
			);
		}
		$broken = in_array( $state['last_error'], array( 'changed', 'mismatch' ), true );
		if ( $broken ) {
			unset( $cp['verify_shadow'], $cp['verify_backup'], $cp['rollback_verified'], $cp['cleanup_progress'] );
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
					'checkpoint' => $cp,
				);
			}
			if ( count( $cp['plan'] ) === $original ) {
				$phase = $broken ? 'verifying' : 'cutting_over';
				return array(
					'phase'      => 'rollback' === $state['intent'] ? 'rolled_back' : $phase,
					'checkpoint' => $cp,
				);
			}
			throw new RuntimeException( 'Group rename outcome is ambiguous; preserve all objects.' );
		}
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'Migration capture is incomplete.', self::CHANGED );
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
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
				throw new RuntimeException( 'Migration capture definition changed.', self::CHANGED );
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
		if ( ! is_string( $cp['run'] ?? null ) || ! preg_match( '/^' . $this->site . '[a-f0-9]{6}$/D', $cp['run'] ) || ! is_array( $cp['plan'] ?? null ) || ! $cp['plan'] || array_diff( array_keys( $cp['plan'] ), $this->tables ) || ! is_string( $cp['plan_hash'] ?? null ) || $cp['plan_hash'] !== $this->planHash( $cp['plan'] ) ) {
			throw new RuntimeException( 'Corrupt migration plan; preserve all objects.' );
		}
		foreach ( array_values( $cp['plan'] ) as $i => $p ) {
			if ( 'scm_' . $cp['run'] . '_' . $i . '_s' !== $p['shadow'] || 'scm_' . $cp['run'] . '_' . $i . '_b' !== $p['backup'] ) {
				throw new RuntimeException( 'Migration object names do not belong to this operation.' );
			}
		}
		if ( ( $cp['server_id'] ?? null ) !== (string) $this->db->query( 'SELECT @@server_uuid' )->fetchColumn() || ( $cp['database'] ?? null ) !== (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn() ) {
			throw new RuntimeException( 'Migration plan belongs to a different server/database.' );
		}
	}
	/**
	 * Column definitions by name. Their position is part of the layout, not of the data.
	 *
	 * @param array $schema Exact table metadata.
	 * @return array Definitions keyed and sorted by column name.
	 */
	private function columns( array $schema ): array {
		$columns = array();
		foreach ( $schema['columns'] as $column ) {
			unset( $column['ORDINAL_POSITION'] );
			$columns[ $column['COLUMN_NAME'] ] = $column;
		}
		ksort( $columns );
		return $columns;
	}
	/**
	 * Everything about a table that decides which rows and values it can hold.
	 *
	 * @param array $schema Exact table metadata.
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Comparable across the physical names of one group.
	 */
	private function structure( array $schema, array $cp ): array {
		$out = array(
			'columns' => $this->columns( $schema ),
			'keys'    => $this->keys( $schema ),
		);
		$map = array();
		foreach ( $cp['plan'] as $name => $p ) {
			$map[ $p['shadow'] ] = $name;
			$map[ $p['backup'] ] = $name;
		}
		foreach ( array(
			'foreign_keys' => 'REFERENCED_TABLE_NAME',
			'incoming'     => 'TABLE_NAME',
		) as $kind => $name ) {
			$out[ $kind ] = array();
			foreach ( $schema[ $kind ] as $fk ) {
				unset( $fk['CONSTRAINT_NAME'] );
				$fk[ $name ]    = $map[ $fk[ $name ] ] ?? $fk[ $name ];
				$out[ $kind ][] = json_encode( $fk, JSON_THROW_ON_ERROR );
			}
			sort( $out[ $kind ] );
		}
		return $out;
	}
	/**
	 * Require that a live table still holds what the copy was planned for.
	 *
	 * An index someone added or removed since then is not a reason to stop: it never changes
	 * rows, and SlimStat's own schema check settles the indexes after the switch.
	 *
	 * @param string $table Live table name.
	 * @param array  $cp Persisted physical-operation checkpoint.
	 * @return array Its current metadata.
	 * @throws RuntimeException When its columns or keys changed.
	 */
	private function assertLive( string $table, array $cp ): array {
		$actual = $this->sql->describe( $table );
		if ( $this->structure( $actual, $cp ) !== $this->structure( $cp['plan'][ $table ]['schema'], $cp ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'Live schema changed during migration.', self::CHANGED );
		}
		return $actual;
	}
	/**
	 * The full definition of a copy, indexes and storage format included.
	 *
	 * @param array $schema Exact table metadata.
	 * @param array $cp Persisted physical-operation checkpoint.
	 * @return array Comparable across the physical names of one group.
	 */
	private function logical( array $schema, array $cp ): array {
		return array(
			'structure' => $this->structure( $schema, $cp ),
			'indexes'   => $schema['indexes'],
			'physical'  => array_intersect_key( $schema['table'][0], array_flip( array( 'ENGINE', 'ROW_FORMAT', 'TABLE_COLLATION', 'CREATE_OPTIONS' ) ) ),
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
