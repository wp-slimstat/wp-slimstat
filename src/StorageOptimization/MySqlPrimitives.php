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
	 * ordinary accounts do not have. Refusal is only a problem when a server switched it off.
	 */
	public function strict(): void {
		if ( 1 !== (int) $this->db->query( 'SELECT @@SESSION.innodb_strict_mode' )->fetchColumn() ) {
			$this->db->exec( 'SET SESSION innodb_strict_mode=ON' );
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
	 * Try every kind of statement a conversion needs on new, empty tables of our own.
	 *
	 * Granted privileges alone do not answer this: binary logging can refuse triggers, and
	 * the disk decides whether compression works.
	 *
	 * @return string Empty when everything works, else the reason code.
	 */
	public function probe(): string {
		$version = (string) $this->db->query( 'SELECT VERSION()' )->fetchColumn();
		if ( false !== stripos( $version, 'mariadb' ) || version_compare( $version, '8.0.13', '<' ) ) {
			return 'version';
		}
		$prefix  = 'slimcompact_probe_' . bin2hex( random_bytes( 6 ) );
		$a       = self::identifier( $prefix . '_a' );
		$b       = self::identifier( $prefix . '_b' );
		$c       = self::identifier( $prefix . '_c' );
		$trigger = self::identifier( $prefix . '_tr' );
		$columns = '(id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, value VARBINARY(100) NULL)';
		$reason  = 'permissions';
		try {
			$this->strict();
			$reason = 'compression';
			$this->db->exec( "CREATE TABLE {$a} {$columns} ENGINE=InnoDB ROW_FORMAT=DYNAMIC COMPRESSION='zlib'" );
			$ignored = $this->formatIgnored();
			$this->db->exec( "CREATE TABLE {$b} {$columns} ENGINE=InnoDB ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4" );
			if ( $ignored || $this->formatIgnored() ) {
				return $reason;
			}
			$reason = 'permissions';
			$this->db->exec( "CREATE TRIGGER {$trigger} AFTER INSERT ON {$a} FOR EACH ROW INSERT INTO {$b} VALUES (NEW.id,NEW.value)" );
			$this->db->exec( "INSERT INTO {$a} (value) VALUES ('probe')" );
			$this->db->exec( "UPDATE {$a} SET value='updated' WHERE id=1" );
			$this->db->exec( "DELETE FROM {$a} WHERE id=1" );
			if ( 1 !== (int) $this->db->query( "SELECT COUNT(*) FROM {$b} WHERE value='probe'" )->fetchColumn() ) {
				return $reason;
			}
			$this->db->exec( "LOCK TABLES {$a} WRITE, {$b} WRITE" );
			$this->db->exec( "ALTER TABLE {$b} AUTO_INCREMENT=9" );
			$this->db->exec( "RENAME TABLE {$a} TO {$c}, {$b} TO {$a}" );
			return '';
		} catch ( PDOException $error ) {
			return in_array( (int) ( $error->errorInfo[1] ?? 0 ), array( 1044, 1142, 1227, 1370, 1419 ), true ) ? 'permissions' : $reason;
		} finally {
			// Random names created above without IF NOT EXISTS are ours and hold nothing.
			$this->db->exec( 'UNLOCK TABLES' );
			foreach ( array( $a, $b, $c ) as $table ) {
				try {
					$this->db->exec( "DROP TABLE IF EXISTS {$table}" );
				} catch ( PDOException $error ) {
					break; // An account that may create but not drop was already refused above.
				}
			}
		}
	}
}
