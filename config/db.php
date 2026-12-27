<?php
/**
 * PDO Database Connection
 * Uses prepared statements by default (ATTR_EMULATE_PREPARES => false).
 */

require_once __DIR__ . '/config.php';

function get_db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_PORT,
            DB_NAME,
            DB_CHARSET
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            booknest_ensure_schema($pdo);
        } catch (PDOException $e) {
            http_response_code(500);
            exit('Database connection failed. Please check MySQL server status and database environment variables (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS).');
        }
    }

    return $pdo;
}

/**
 * Automatically initialize schema + seed data once when connected to an empty database.
 * Uses a temp flag + lock file so normal requests incur zero database overhead.
 */
function booknest_ensure_schema(PDO $pdo): void
{
    $flagFile = rtrim(sys_get_temp_dir(), '/\\') . '/booknest_schema_ready_' . md5(DB_HOST . ':' . DB_PORT . '/' . DB_NAME) . '.flag';
    if (is_file($flagFile)) {
        return;
    }

    $lockFile = $flagFile . '.lock';
    $fh = @fopen($lockFile, 'c');
    if ($fh) {
        @flock($fh, LOCK_EX);
    }

    try {
        clearstatcache(true, $flagFile);
        if (is_file($flagFile)) {
            return;
        }

        $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if ($hasUsers !== false) {
            @file_put_contents($flagFile, '1');
            return;
        }

        $sqlFile = dirname(__DIR__) . '/database/booknest.sql';
        if (!is_file($sqlFile) || !is_readable($sqlFile)) {
            return;
        }

        $rawSql = file_get_contents($sqlFile);
        if ($rawSql === false) {
            return;
        }
        $rawSql = preg_replace('/^\xEF\xBB\xBF/', '', $rawSql);

        // Remove SQL line comments and DB creation/switching lines so any managed cloud DB name works
        $lines = preg_split('/\r?\n/', $rawSql);
        $cleanLines = [];
        $skipCreateDb = false;
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strpos($trimmed, '--') === 0) {
                continue;
            }
            if (stripos($trimmed, 'CREATE DATABASE') === 0) {
                $skipCreateDb = true;
            }
            if ($skipCreateDb) {
                if (strpos($trimmed, ';') !== false) {
                    $skipCreateDb = false;
                }
                continue;
            }
            if (stripos($trimmed, 'USE ') === 0) {
                continue;
            }
            $cleanLines[] = $line;
        }

        $cleanSql = implode("\n", $cleanLines);
        $statements = preg_split('/;\s*(?:\r?\n|$)/', $cleanSql);
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }

        @file_put_contents($flagFile, '1');
    } finally {
        if ($fh) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }
}
