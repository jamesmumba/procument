<?php
/**
 * Database connection.
 *
 * One connection is shared per request, so audit entries and notifications
 * written during a transaction are committed or rolled back with it.
 */
class Database {
    private static $shared = null;
    public $conn;

    public function getConnection() {
        if (self::$shared === null) {
            $host = appConfig('DB_HOST', 'localhost');
            $port = appConfig('DB_PORT', '');
            $dsn = 'mysql:host=' . $host . ($port !== '' ? ';port=' . $port : '')
                 . ';dbname=' . appConfig('DB_NAME', 'procurement_platform') . ';charset=utf8mb4';
            try {
                self::$shared = new PDO($dsn, appConfig('DB_USER', 'root'), appConfig('DB_PASS', ''), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                // Keep NOW()/CURDATE() in step with PHP's date().
                self::$shared->exec('SET time_zone = ' . self::$shared->quote(date('P')));
            } catch (PDOException $e) {
                error_log('Connection error: ' . $e->getMessage());
                throw new RuntimeException('Database connection failed');
            }
        }
        return $this->conn = self::$shared;
    }
}
