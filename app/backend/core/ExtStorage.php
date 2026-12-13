<?php

require_once __DIR__ . '/../config/db.php';

/**
 * Isolated key-value storage for extensions (`ext_storage` table).
 */
class ExtStorage
{
    public static function get(string $slug, string $key, $default = null)
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT storage_value FROM ext_storage WHERE extension_slug = ? AND storage_key = ? LIMIT 1");
            if (!$stmt) {
                return $default;
            }
            $stmt->bind_param("ss", $slug, $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || $row['storage_value'] === null) {
                return $default;
            }

            $decoded = json_decode($row['storage_value'], true);
            return (json_last_error() === JSON_ERROR_NONE) ? $decoded : $row['storage_value'];
        } catch (\Throwable $e) {
            error_log("ExtStorage::get error [$slug/$key]: " . $e->getMessage());
            return $default;
        }
    }

    public static function set(string $slug, string $key, $value): bool
    {
        try {
            $conn = Database::getConnection();
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                return false;
            }
            $stmt = $conn->prepare(
                "INSERT INTO ext_storage (extension_slug, storage_key, storage_value) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE storage_value = VALUES(storage_value), updated_at = CURRENT_TIMESTAMP"
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param("sss", $slug, $key, $encoded);
            $ok = $stmt->execute();
            $stmt->close();
            return (bool)$ok;
        } catch (\Throwable $e) {
            error_log("ExtStorage::set error [$slug/$key]: " . $e->getMessage());
            return false;
        }
    }

    public static function delete(string $slug, string $key): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("DELETE FROM ext_storage WHERE extension_slug = ? AND storage_key = ?");
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param("ss", $slug, $key);
            $ok = $stmt->execute();
            $stmt->close();
            return (bool)$ok;
        } catch (\Throwable $e) {
            error_log("ExtStorage::delete error [$slug/$key]: " . $e->getMessage());
            return false;
        }
    }

    public static function all(string $slug): array
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT storage_key, storage_value FROM ext_storage WHERE extension_slug = ?");
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param("s", $slug);
            $stmt->execute();
            $res = $stmt->get_result();
            $out = [];
            while ($row = $res->fetch_assoc()) {
                $decoded = json_decode((string)$row['storage_value'], true);
                $out[$row['storage_key']] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $row['storage_value'];
            }
            $stmt->close();
            return $out;
        } catch (\Throwable $e) {
            error_log("ExtStorage::all error [$slug]: " . $e->getMessage());
            return [];
        }
    }
}
