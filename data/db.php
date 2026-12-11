<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';

function pg_get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dbPath = defined('PG_DB_PATH') && is_string(PG_DB_PATH) && PG_DB_PATH !== ''
        ? PG_DB_PATH
        : __DIR__ . '/lessons.sqlite';

    $dir = dirname($dbPath);
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS nodes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parent_id INTEGER NULL DEFAULT 0,
            type TEXT NOT NULL CHECK (type IN ('folder', 'script')),
            title TEXT NOT NULL,
            code TEXT NOT NULL DEFAULT '',
            explanation TEXT NOT NULL DEFAULT '',
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_enabled INTEGER NOT NULL DEFAULT 0 CHECK (is_enabled IN (0, 1)),
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE INDEX IF NOT EXISTS idx_nodes_parent_sort
            ON nodes(parent_id, sort_order, id);

        CREATE TABLE IF NOT EXISTS login_attempts (
            ip_hash TEXT PRIMARY KEY,
            attempts INTEGER NOT NULL DEFAULT 0,
            first_attempt_at INTEGER NOT NULL,
            locked_until INTEGER NOT NULL DEFAULT 0
        );
    ");

    // Non-destructive upgrade for existing v2 databases
    $cols = $pdo->query('PRAGMA table_info(nodes)')->fetchAll();
    if (!in_array('explanation', array_column($cols, 'name'), true)) {
        $pdo->exec("ALTER TABLE nodes ADD COLUMN explanation TEXT NOT NULL DEFAULT '';");
    }

    return $pdo;
}
