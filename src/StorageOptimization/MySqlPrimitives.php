<?php
/**
 * MySQL metadata and capability checks for the storage conversion.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use PDOException;
use RuntimeException;
/** Reads exact table definitions and tests what this database account can really do. */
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
		try {
			$db->exec( 'SET SESSION information_schema_stats_expiry=0' );
		} catch ( PDOException $error ) {
			if ( 1193 !== (int) ( $error->errorInfo[1] ?? 0 ) ) {
				throw $error;
			}
			// MySQL 5.7 and MariaDB lack it, and the renames under LOCK TABLES this needs.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text and an integer error code, not HTML output.
			throw new RuntimeException( 'This database server is not supported.', MySqlJournal::UNSUPPORTED );
		}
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
			'table'        => 'SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION, AUTO_INCREMENT, CREATE_OPTIONS, DATA_LENGTH, INDEX_LENGTH, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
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
	 * Turn on strict table options so an unsupported format fails instead of being ignored.
	 *
	 * The setting is on by default, and since MySQL 8.0.26 changing it needs a privilege that
	 * ordinary accounts do not have. When a server switched it off and the account may not
	 * switch it on, formatIgnored() and formatHeld() still find a format the server dropped,
	 * and the standard layout, which asks for no format, is not held back.
	 */
	public function strict(): void {
		if ( 1 !== (int) $this->db->query( 'SELECT @@SESSION.innodb_strict_mode' )->fetchColumn() ) {
			try {
				$this->db->exec( 'SET SESSION innodb_strict_mode=ON' );
			} catch ( PDOException $error ) {
				return; // Access denied (1227): checked after each CREATE instead.
			}
		}
	}
	/**
	 * Whether the CREATE TABLE just executed on this connection lost its storage format.
	 *
	 * MySQL accepts page compression on a disk that cannot store it, keeps the attribute on
	 * the table and only says so in a warning. Deprecation warnings do not count.
	 *
	 * @return bool Whether the requested format is not really in use.
	 */
	public function formatIgnored(): bool {
		foreach ( $this->db->query( 'SHOW WARNINGS' )->fetchAll( PDO::FETCH_ASSOC ) as $warning ) {
			if ( in_array( (int) $warning['Code'], array( 138, 140, 1478 ), true ) ) {
				return true;
			}
		}
		return false;
	}
	/**
	 * Whether a table just created really has the engine and format its statement asked for.
	 *
	 * With strict mode off, MySQL replaces a format it cannot store, for example
	 * ROW_FORMAT=COMPRESSED on 32 or 64 KB pages, and keeps the request in CREATE_OPTIONS.
	 *
	 * @param string $table Table name.
	 * @param string $ddl   The CREATE TABLE statement it was made with.
	 * @return bool
	 */
	public function formatHeld( string $table, string $ddl ): bool {
		$q = $this->db->prepare( 'SELECT ENGINE, ROW_FORMAT, CREATE_OPTIONS FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?' );
		$q->execute( array( $table ) );
		$row = $q->fetch( PDO::FETCH_ASSOC );
		if ( ! $row || 0 !== strcasecmp( 'InnoDB', (string) $row['ENGINE'] ) ) {
			return false; // Another engine was substituted.
		}
		if ( preg_match( '/\bROW_FORMAT\s*=\s*(\w+)/i', $ddl, $format ) && 0 !== strcasecmp( $format[1], (string) $row['ROW_FORMAT'] ) ) {
			return false;
		}
		return ! preg_match( "/\bCOMPRESSION\s*=\s*'(\w+)'/i", $ddl, $compression ) || false !== stripos( (string) $row['CREATE_OPTIONS'], 'COMPRESSION="' . $compression[1] . '"' );
	}
	/**
	 * Try every kind of statement a conversion needs on new, empty tables of our own.
	 *
	 * Granted privileges alone do not answer this: binary logging can refuse triggers, and
	 * the disk decides whether compression works. The way back to the standard layout asks
	 * for no compression, so a server that cannot hold compressed tables can still return.
	 *
	 * @param bool $standard Whether the tables would go to the standard layout.
	 * @return string Empty when everything works, else the reason code.
	 */
	public function probe( bool $standard = false ): string {
		$version = (string) $this->db->query( 'SELECT VERSION()' )->fetchColumn();
		if ( false !== stripos( $version, 'mariadb' ) || version_compare( $version, '8.0.13', '<' ) ) {
			return 'version'; // The switch renames a group of tables under LOCK TABLES, new in MySQL 8.0.13.
		}
		if ( ! in_array( strtoupper( (string) $this->db->query( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE='InnoDB'" )->fetchColumn() ), array( 'YES', 'DEFAULT' ), true ) ) {
			return 'innodb';
		}
		if ( ! $standard && (int) $this->db->query( 'SELECT @@innodb_page_size' )->fetchColumn() > 16384 ) {
			return 'page_size'; // ROW_FORMAT=COMPRESSED needs pages of 16 KB or less.
		}
		$prefix  = 'slimcompact_probe_' . bin2hex( random_bytes( 6 ) );
		$a       = self::identifier( $prefix . '_a' );
		$b       = self::identifier( $prefix . '_b' );
		$c       = self::identifier( $prefix . '_c' );
		$trigger = self::identifier( $prefix . '_tr' );
		$columns = '(id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, value VARBINARY(100) NULL';
		$parent  = "CREATE TABLE {$a} {$columns}) ENGINE=InnoDB" . ( $standard ? '' : " ROW_FORMAT=DYNAMIC COMPRESSION='zlib'" );
		$child   = "CREATE TABLE {$b} {$columns}, FOREIGN KEY (id) REFERENCES {$a} (id) ON DELETE CASCADE) ENGINE=InnoDB" . ( $standard ? '' : ' ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4' );
		// Named in PHP: MySQL 9.7 has no SHA1() in SQL.
		$lock    = array( 'slimcompact_probe_' . substr( sha1( (string) $this->db->query( 'SELECT DATABASE()' )->fetchColumn() ), 0, 16 ) );
		$reason  = 'permissions';
		try {
			// Probes cut off before their cleanup left empty tables. Each probe holds this lock
			// while its tables exist, so with it none of them is in use. A refused DROP ends
			// here, before more tables are made.
			$q = $this->db->prepare( 'SELECT GET_LOCK(?, 10)' );
			$q->execute( $lock );
			if ( 1 === (int) $q->fetchColumn() ) {
				foreach ( $this->db->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME REGEXP '^slimcompact_probe_[a-f0-9]{12}_[abc]\$' ORDER BY FIELD(RIGHT(TABLE_NAME, 1), 'b', 'a', 'c')" )->fetchAll( PDO::FETCH_COLUMN ) as $old ) {
					$this->db->exec( 'DROP TABLE IF EXISTS ' . self::identifier( $old ) ); // Children first, as below.
				}
			}
			$this->strict();
			$reason = $standard ? 'innodb' : 'compression';
			$this->db->exec( $parent );
			$ignored = $this->formatIgnored() || ! $this->formatHeld( $prefix . '_a', $parent );
			$this->db->exec( $child );
			if ( $ignored || $this->formatIgnored() || ! $this->formatHeld( $prefix . '_b', $child ) ) {
				return $reason;
			}
			$reason = 'permissions';
			$this->db->exec( "CREATE TRIGGER {$trigger} AFTER INSERT ON {$a} FOR EACH ROW INSERT INTO {$b} VALUES (NEW.id,NEW.value)" );
			$this->db->exec( "INSERT INTO {$a} (value) VALUES ('probe')" );
			$this->db->exec( "UPDATE {$a} SET value='updated' WHERE id=1" );
			if ( 'updated' !== $this->db->query( "SELECT value FROM {$a} WHERE id=1" )->fetchColumn() || 1 !== (int) $this->db->query( "SELECT COUNT(*) FROM {$b} WHERE value='probe'" )->fetchColumn() ) {
				return $reason;
			}
			$this->db->exec( "DELETE FROM {$a} WHERE id=1" );
			$this->db->exec( "LOCK TABLES {$a} WRITE, {$b} WRITE" );
			$this->db->exec( "ALTER TABLE {$b} AUTO_INCREMENT=9" );
			$this->db->exec( "RENAME TABLE {$a} TO {$c}, {$b} TO {$a}" );
			return '';
		} catch ( PDOException $error ) {
			return in_array( (int) ( $error->errorInfo[1] ?? 0 ), array( 1044, 1142, 1143, 1227, 1370, 1419 ), true ) ? 'permissions' : $reason;
		} finally {
			// Random names created above without IF NOT EXISTS are ours and hold nothing.
			$this->db->exec( 'UNLOCK TABLES' );
			foreach ( array( $b, $a, $c ) as $table ) { // Children first: after the rename, a is the child of c.
				try {
					$this->db->exec( "DROP TABLE IF EXISTS {$table}" );
				} catch ( PDOException $error ) {
					break; // An account that may create but not drop was already refused above.
				}
			}
			$this->db->prepare( 'SELECT RELEASE_LOCK(?)' )->execute( $lock );
		}
	}
}
