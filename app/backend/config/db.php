<?php
require_once __DIR__ . '/../core/response.php';

class Database {
    private static $connection = null;

    private static function openFreshConnection(): mysqli
    {
        $keys = require __DIR__ . '/../config/keys.php';

        $host = $keys['db']['host'];
        $port = !empty($keys['db']['port']) ? (int)$keys['db']['port'] : 3306;
        $db_name = $keys['db']['name'];
        $username = $keys['db']['username'];
        $password = $keys['db']['password'];

        try {
            $conn = new mysqli($host, $username, $password, $db_name, $port);
            if ($conn->connect_errno) {
                throw new Exception($conn->connect_error);
            }
            $conn->set_charset('utf8mb4');
            self::$connection = $conn;
            return self::$connection;
        } catch (Throwable $e) {
            error_log("DB Error: {$e->getMessage()}");
            Response::error('Database connection failed', 500);
            throw new RuntimeException('Database connection failed', 500);
        }
    }

    /**
     * Ensure the active MySQL connection is alive (critical for long-running CLI daemons like Ratchet).
     */
    public static function ensureConnection(): mysqli
    {
        if (self::$connection === null) {
            return self::openFreshConnection();
        }

        try {
            $alive = @self::$connection->ping();
            if ($alive) {
                return self::$connection;
            }
        } catch (Throwable $e) {
            // Fall through to reconnect
        }

        try {
            @self::$connection->close();
        } catch (Throwable $e) {
            // Ignore close failures on dead handle
        }
        self::$connection = null;
        return self::openFreshConnection();
    }

    public static function resetConnection(): mysqli
    {
        if (self::$connection !== null) {
            try {
                @self::$connection->close();
            } catch (Throwable $e) {
                // Ignore
            }
            self::$connection = null;
        }
        return self::openFreshConnection();
    }

    public static function getConnection()
    {
        return self::ensureConnection();
    }
}
