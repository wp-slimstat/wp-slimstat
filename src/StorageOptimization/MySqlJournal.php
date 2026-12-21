<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
use RuntimeException;
/** Dedicated analytics connection, never the shared request connection. */
/** @license GPL-2.0-or-later */
final class MySqlJournal implements Journal, ConnectionBound
{
    private PDO $db;
    private $table;
    private $name;
    private $lock;
    private $held = false;
    public function __construct(PDO $db, string $table)
    {
        if ($table === 'slimstat_compact_owner') {
            throw new RuntimeException('The ownership registry cannot also be a journal.');
        }
        $this->db = $db;
        $this->name = $table;
        $this->table = MySqlPrimitives::identifier($table);
        $this->lock = 'slimcompact:' . substr(hash('sha256', $db->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public function connection(): PDO
    {
        return $this->db;
    }
    /** Explicit installation only, after preflight; constructor/status never creates tables. */
    public function install(): void
    {
        $this->db->exec("CREATE TABLE {$this->table} (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, state LONGTEXT NOT NULL) ENGINE=InnoDB");
    }
    public function lock(): void
    {
        if ($this->held) {
            throw new RuntimeException('Journal lock is not reentrant.');
        }
        $q = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $q->execute([$this->lock]);
        if ((string) $q->fetchColumn() !== '1') {
            throw new RuntimeException('Another migration operation is running.');
        }
        $this->held = true;
    }
    public function unlock(): void
    {
        if ($this->held) {
            $q = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$this->lock]);
            $this->held = false;
        }
    }
    public function read(): array
    {
        $exists = $this->db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $exists->execute([$this->name]);
        if ((int) $exists->fetchColumn() === 0) {
            return [];
        }
        $raw = $this->db->query("SELECT state FROM {$this->table} WHERE id=1")->fetchColumn();
        if ($raw === false) {
            return [];
        }
        $state = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($state)) {
            throw new RuntimeException('Invalid migration journal.');
        }
        return MigrationState::validate($state);
    }
    public function write(array $state): void
    {
        MigrationState::validate($state);
        if (!$this->held) {
            throw new RuntimeException('Journal write requires exclusive ownership.');
        }
        $q = $this->db->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $q->execute([$this->lock]);
        if ((string) $q->fetchColumn() !== '1') {
            throw new RuntimeException('Migration connection lost ownership.');
        }
        $this->claimOwner();
        $exists = $this->db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $exists->execute([$this->name]);
        if ((int) $exists->fetchColumn() === 0) {
            $this->install();
        }
        $q = $this->db->prepare("INSERT INTO {$this->table} (id,state) VALUES (1,?) ON DUPLICATE KEY UPDATE state=VALUES(state)");
        $q->execute([json_encode($state, JSON_THROW_ON_ERROR)]);
        if (in_array($state['phase'], ['cancelled', 'complete'], true)) {
            $q = $this->db->prepare('DELETE FROM slimstat_compact_owner WHERE id=1 AND journal_name=?');
            $q->execute([$this->name]);
        }
    }
    private function claimOwner(): void
    {
        $comment = $this->db->query("SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='slimstat_compact_owner'")->fetchColumn();
        if ($comment === false) {
            $this->db->exec("CREATE TABLE slimstat_compact_owner (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, journal_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL) ENGINE=InnoDB COMMENT='slimcompact:owner:v1'");
            $comment = 'slimcompact:owner:v1';
        }
        if ($comment !== 'slimcompact:owner:v1') {
            throw new RuntimeException('Migration ownership table is not recognized.');
        }
        $owner = $this->db->query('SELECT journal_name FROM slimstat_compact_owner WHERE id=1')->fetchColumn();
        if ($owner !== false && $owner !== $this->name) {
            $table = MySqlPrimitives::identifier((string) $owner);
            // A missing/corrupt previous journal never grants ownership of its physical tables.
            $raw = $this->db->query("SELECT state FROM {$table} WHERE id=1")->fetchColumn();
            if ($raw === false) {
                throw new RuntimeException('Previous migration ownership requires manual recovery.');
            }
            $old = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($old)) {
                throw new RuntimeException('Previous migration journal is corrupt.');
            }
            MigrationState::validate($old);
            if (!in_array($old['phase'], ['cancelled', 'complete'], true)) {
                throw new RuntimeException('Another journal owns the database migration; recover or complete it first.');
            }
        }
        $q = $this->db->prepare('INSERT INTO slimstat_compact_owner (id,journal_name) VALUES (1,?) ON DUPLICATE KEY UPDATE journal_name=VALUES(journal_name)');
        $q->execute([$this->name]);
    }
}
