<?php

use Phinx\Migration\AbstractMigration;

class AddAdminConfigPlatformKeys extends AbstractMigration
{
    private function readLegacyEnvValues(): array
    {
        $values = [
            'PLATFORM_SUPPORT_MAIL' => '',
            'PLATFORM_WHATSAPP_NUMBER' => '',
            'PLATFORM_ADDRESS' => '',
        ];

        $envPath = __DIR__ . '/../../.env';
        if (!is_file($envPath)) {
            return $values;
        }

        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return $values;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $val = trim($val);
            if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
                $quote = $val[0];
                $endPos = strpos($val, $quote, 1);
                $val = $endPos !== false ? substr($val, 1, $endPos - 1) : trim($val, "\"'");
            } else {
                $val = trim((string)preg_replace('/\s+#.*$/', '', $val));
            }
            $values[$key] = $val;
        }

        return $values;
    }

    public function up()
    {
        $this->execute("CREATE TABLE IF NOT EXISTS office_locations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            country VARCHAR(120) NOT NULL,
            country_code VARCHAR(10) DEFAULT NULL,
            state_province VARCHAR(150) NOT NULL,
            address TEXT NOT NULL,
            map_url TEXT DEFAULT NULL,
            date DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $legacy = $this->readLegacyEnvValues();

        $defaults = [
            'support_email' => $legacy['PLATFORM_SUPPORT_MAIL'],
            'whatsapp_number' => $legacy['PLATFORM_WHATSAPP_NUMBER'],
            'telegram_number' => '',
        ];

        $pdo = $this->getAdapter()->getConnection();
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM platform WHERE `key` = ?");
        $insertStmt = $pdo->prepare("INSERT INTO platform (`key`, `value`) VALUES (?, ?)");

        foreach ($defaults as $key => $value) {
            $checkStmt->execute([$key]);
            $exists = (int)$checkStmt->fetchColumn() > 0;
            if (!$exists) {
                $insertStmt->execute([$key, $value]);
            }
        }

        $legacyAddress = trim((string)$legacy['PLATFORM_ADDRESS']);
        if ($legacyAddress !== '') {
            $countRow = $this->fetchRow("SELECT COUNT(*) AS c FROM office_locations");
            $existingCount = (int)($countRow['c'] ?? 0);
            if ($existingCount === 0) {
                $mapUrl = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($legacyAddress);
                $date = gmdate('Y-m-d H:i:s');
                $locStmt = $pdo->prepare(
                    "INSERT INTO office_locations (country, country_code, state_province, address, map_url, date) VALUES (?, ?, ?, ?, ?, ?)"
                );
                $locStmt->execute(['', null, '', $legacyAddress, $mapUrl, $date]);
            }
        }
    }

    public function down()
    {
        $this->execute(
            "DELETE FROM platform WHERE `key` IN ('support_email', 'whatsapp_number', 'telegram_number')"
        );
    }
}
