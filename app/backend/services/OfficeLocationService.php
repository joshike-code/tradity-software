<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class OfficeLocationService
{
    public static function ensureTable($conn): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS office_locations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            country VARCHAR(120) NOT NULL,
            country_code VARCHAR(10) DEFAULT NULL,
            state_province VARCHAR(150) NOT NULL,
            address TEXT NOT NULL,
            map_url TEXT DEFAULT NULL,
            date DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $conn->query($sql);
    }

    public static function buildGoogleMapsUrl($address, $stateProvince, $country): string
    {
        $parts = array_filter([
            trim((string)$address),
            trim((string)$stateProvince),
            trim((string)$country),
        ], function ($v) {
            return $v !== '';
        });

        $query = implode(', ', $parts);
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query);
    }

    private static function formatRow(array $row): array
    {
        $country = trim((string)($row['country'] ?? ''));
        $stateProvince = trim((string)($row['state_province'] ?? ''));
        $address = trim((string)($row['address'] ?? ''));
        $rawCode = trim((string)($row['country_code'] ?? ''));
        $countryCode = $rawCode !== '' ? strtoupper(substr($rawCode, 0, 10)) : null;
        $storedMapUrl = trim((string)($row['map_url'] ?? ''));
        $mapUrl = $storedMapUrl !== '' ? $storedMapUrl : self::buildGoogleMapsUrl($address, $stateProvince, $country);

        return [
            'id' => (int)($row['id'] ?? 0),
            'country' => $country,
            'country_code' => $countryCode,
            'state_province' => $stateProvince,
            'address' => $address,
            'map_url' => $mapUrl,
            'date' => $row['date'] ?? null,
        ];
    }

    public static function getAllLocations($getResult = false, $order = 'DESC')
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $orderDir = strtoupper((string)$order) === 'ASC' ? 'ASC' : 'DESC';
        $sql = "SELECT id, country, country_code, state_province, address, map_url, date
                FROM office_locations ORDER BY id {$orderDir}";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            Response::error('Failed to get office locations', 500);
        }

        $stmt->execute();
        $result = $stmt->get_result();

        $locations = [];
        while ($row = $result->fetch_assoc()) {
            $locations[] = self::formatRow($row);
        }

        $stmt->close();
        if ($getResult === true) {
            return $locations;
        }
        Response::success($locations);
    }

    public static function getLocationById($id)
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $locId = (int)$id;
        $stmt = $conn->prepare("SELECT id, country, country_code, state_province, address, map_url, date
            FROM office_locations
            WHERE id = ?");
        if (!$stmt) {
            Response::error('Could not get office location', 500);
        }

        $stmt->bind_param("i", $locId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$result) {
            Response::error('Office location not found', 404);
        }

        return self::formatRow($result);
    }

    public static function getFirstLocation(): ?array
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $sql = "SELECT id, country, country_code, state_province, address, map_url, date
                FROM office_locations ORDER BY id ASC LIMIT 1";
        $result = $conn->query($sql);
        if (!$result) {
            return null;
        }
        $row = $result->fetch_assoc();
        if (!$row) {
            return null;
        }

        return self::formatRow($row);
    }

    public static function getFirstFormattedAddress(): string
    {
        $loc = self::getFirstLocation();
        if (!$loc) {
            return '';
        }

        $parts = array_filter([
            trim((string)($loc['address'] ?? '')),
            trim((string)($loc['state_province'] ?? '')),
            trim((string)($loc['country'] ?? '')),
        ], function ($v) {
            return $v !== '';
        });

        return implode(', ', $parts);
    }

    public static function insertLocation(array $input): bool
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $country = trim((string)($input['country'] ?? ''));
        $rawCode = trim((string)($input['country_code'] ?? ''));
        $countryCode = $rawCode !== '' ? strtoupper(substr($rawCode, 0, 10)) : null;
        $stateProvince = trim((string)($input['state_province'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $mapUrl = self::buildGoogleMapsUrl($address, $stateProvince, $country);
        $date = gmdate('Y-m-d H:i:s');

        $stmt = $conn->prepare("INSERT INTO office_locations (country, country_code, state_province, address, map_url, date) VALUES (?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param("ssssss", $country, $countryCode, $stateProvince, $address, $mapUrl, $date);
        $ok = $stmt->execute();
        $stmt->close();

        return $ok;
    }

    public static function createLocation($input)
    {
        if (self::insertLocation(is_array($input) ? $input : [])) {
            self::getAllLocations();
        } else {
            Response::error('Failed to create office location', 500);
        }
    }

    public static function updateLocation($id, $input)
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $locId = (int)$id;
        $checkStmt = $conn->prepare("SELECT id FROM office_locations WHERE id = ?");
        if (!$checkStmt) {
            Response::error('Failed to check office location', 500);
        }
        $checkStmt->bind_param("i", $locId);
        $checkStmt->execute();
        $existing = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        if (!$existing) {
            Response::error('Office location not found', 404);
        }

        $country = trim((string)($input['country'] ?? ''));
        $rawCode = trim((string)($input['country_code'] ?? ''));
        $countryCode = $rawCode !== '' ? strtoupper(substr($rawCode, 0, 10)) : null;
        $stateProvince = trim((string)($input['state_province'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $mapUrl = self::buildGoogleMapsUrl($address, $stateProvince, $country);
        $date = gmdate('Y-m-d H:i:s');

        $stmt = $conn->prepare("UPDATE office_locations SET country = ?, country_code = ?, state_province = ?, address = ?, map_url = ?, date = ? WHERE id = ?");
        if (!$stmt) {
            Response::error('Failed to update office location', 500);
        }

        $stmt->bind_param("ssssssi", $country, $countryCode, $stateProvince, $address, $mapUrl, $date, $locId);

        if ($stmt->execute()) {
            $stmt->close();
            self::getAllLocations();
        } else {
            $stmt->close();
            Response::error('Failed to update office location', 500);
        }
    }

    public static function deleteLocation($id)
    {
        $conn = Database::getConnection();
        self::ensureTable($conn);

        $locId = (int)$id;
        $stmt = $conn->prepare("SELECT id FROM office_locations WHERE id = ?");
        if (!$stmt) {
            Response::error('Failed to check office location', 500);
        }
        $stmt->bind_param("i", $locId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$result) {
            Response::error('Office location not found', 404);
        }

        $delStmt = $conn->prepare("DELETE FROM office_locations WHERE id = ?");
        if (!$delStmt) {
            Response::error('Failed to delete office location', 500);
        }
        $delStmt->bind_param("i", $locId);

        if ($delStmt->execute()) {
            $delStmt->close();
            self::getAllLocations();
        } else {
            $delStmt->close();
            Response::error('Failed to delete office location', 500);
        }
    }
}
