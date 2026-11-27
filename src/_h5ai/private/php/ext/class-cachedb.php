<?php

class CacheDB {
    private $conn = null;
    private $select;
    private $insert;

    public function __construct($setup) {
        if (!extension_loaded('sqlite3') || !$setup->get('HAS_WRITABLE_CACHE_PRV')) {
            return;
        }
        try {
            $db = new SQLite3($setup->get('CACHE_PRV_PATH') . '/thumbs_cache_v2.db');
            $db->enableExceptions(true);
            $db->busyTimeout(100);
            $db->exec('CREATE TABLE IF NOT EXISTS thumbnails (
                cache_key TEXT PRIMARY KEY, type TEXT, made INTEGER NOT NULL, created INTEGER NOT NULL
            ) WITHOUT ROWID');
            $this->select = $db->prepare('SELECT type, made, created FROM thumbnails WHERE cache_key = :key');
            $this->insert = $db->prepare('INSERT OR REPLACE INTO thumbnails VALUES (:key, :type, :made, :created)');
            $this->conn = $db;
        } catch (Exception $e) {
            // Thumbnail generation can still use the filesystem cache.
        }
    }

    public function insert($key, $type, $made) {
        if ($this->conn === null) {
            return;
        }
        try {
            $this->insert->reset();
            $this->insert->bindValue(':key', $key, SQLITE3_TEXT);
            $this->insert->bindValue(':type', $type, $type === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $this->insert->bindValue(':made', (int) $made, SQLITE3_INTEGER);
            $this->insert->bindValue(':created', time(), SQLITE3_INTEGER);
            $this->insert->execute()->finalize();
        } catch (Exception $e) {
            // Concurrent cache writers should not fail the request.
        }
    }

    public function select($key) {
        if ($this->conn === null) {
            return null;
        }
        try {
            $this->select->reset();
            $this->select->bindValue(':key', $key, SQLITE3_TEXT);
            $result = $this->select->execute();
            $row = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize();
            return $row && ($row['made'] || $row['created'] > time() - 300) ? $row : null;
        } catch (Exception $e) {
            return null;
        }
    }
}
