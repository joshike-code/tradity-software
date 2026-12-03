<?php

require_once __DIR__ . '/../config/db.php';

class CryptoRateService
{
    private static string $cacheFile = __DIR__ . '/../cache/crypto_rates.json';
    private static int $cacheTtl = 60;

    private static array $coinGeckoIds = [
        'BTC'  => 'bitcoin',
        'ETH'  => 'ethereum',
        'LTC'  => 'litecoin',
        'SOL'  => 'solana',
        'TRX'  => 'tron',
        'BNB'  => 'binancecoin',
        'DOGE' => 'dogecoin',
        'ADA'  => 'cardano',
        'AVAX' => 'avalanche-2',
        'POL'  => 'polygon-ecosystem-token',
    ];

    private static array $precisionMap = [
        'BTC'  => 8,
        'ETH'  => 6,
        'LTC'  => 6,
        'SOL'  => 4,
        'BNB'  => 4,
        'AVAX' => 4,
        'DOGE' => 2,
        'ADA'  => 2,
        'TRX'  => 2,
        'POL'  => 2,
        'USDT' => 2,
        'USDC' => 2,
    ];

    /**
     * Returns live USD price for a single coin, formatted USD -> crypto conversion.
     */
    public static function convertUsdToCrypto(float $usdAmount, string $coin): array
    {
        $upper = strtoupper(trim($coin));
        $rate = self::getUsdRate($upper);
        $decimals = self::$precisionMap[$upper] ?? 6;

        $cryptoAmount = ($rate > 0 && $usdAmount > 0)
            ? number_format($usdAmount / $rate, $decimals, '.', '')
            : '';

        return [
            'coin'          => $upper,
            'rate_usd'      => $rate,
            'crypto_amount' => $cryptoAmount,
            'decimals'      => $decimals,
        ];
    }

    public static function getUsdRate(string $coin): float
    {
        $coin = strtoupper(trim($coin));
        if ($coin === 'USDT' || $coin === 'USDC') {
            return 1.00;
        }

        $cache = self::readCache();
        if (isset($cache[$coin]['rate']) && isset($cache[$coin]['ts']) && (time() - (int)$cache[$coin]['ts']) < self::$cacheTtl) {
            return (float)$cache[$coin]['rate'];
        }

        // 1. Binance public spot ticker
        $rate = self::fetchFromBinance($coin);

        // 2. CoinGecko fallback
        if ($rate <= 0) {
            $rate = self::fetchFromCoinGecko($coin);
        }

        // 3. DB pairs.last_price fallback
        if ($rate <= 0) {
            $rate = self::fetchFromDbPairs($coin);
        }

        if ($rate > 0) {
            $cache[$coin] = ['rate' => $rate, 'ts' => time()];
            self::writeCache($cache);
            return $rate;
        }

        // Return stale cache if external feeds are temporarily unreachable
        if (isset($cache[$coin]['rate']) && (float)$cache[$coin]['rate'] > 0) {
            return (float)$cache[$coin]['rate'];
        }

        return 0.0;
    }

    private static function fetchFromBinance(string $coin): float
    {
        $symbols = [$coin . 'USDT'];
        if ($coin === 'POL') {
            $symbols[] = 'MATICUSDT';
        }

        foreach ($symbols as $symbol) {
            $raw = self::curlGet('https://api.binance.com/api/v3/ticker/price?symbol=' . urlencode($symbol));
            if ($raw) {
                $data = json_decode($raw, true);
                if (!empty($data['price']) && floatval($data['price']) > 0) {
                    return floatval($data['price']);
                }
            }
        }
        return 0.0;
    }

    private static function fetchFromCoinGecko(string $coin): float
    {
        $id = self::$coinGeckoIds[$coin] ?? null;
        if (!$id) {
            return 0.0;
        }

        $raw = self::curlGet('https://api.coingecko.com/api/v3/simple/price?ids=' . urlencode($id) . '&vs_currencies=usd');
        if ($raw) {
            $data = json_decode($raw, true);
            if (!empty($data[$id]['usd']) && floatval($data[$id]['usd']) > 0) {
                return floatval($data[$id]['usd']);
            }
        }
        return 0.0;
    }

    private static function fetchFromDbPairs(string $coin): float
    {
        try {
            $conn = Database::getConnection();
            $likeName = $coin . '/USD%';
            $stmt = $conn->prepare("SELECT last_price FROM pairs WHERE ((pair1 = ? AND pair2 IN ('USD', 'USDT')) OR name LIKE ?) AND last_price IS NOT NULL AND last_price > 0 LIMIT 1");
            if (!$stmt) {
                return 0.0;
            }
            $stmt->bind_param("ss", $coin, $likeName);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && floatval($row['last_price']) > 0) {
                return floatval($row['last_price']);
            }
        } catch (Throwable $e) {
            error_log("CryptoRateService::fetchFromDbPairs - " . $e->getMessage());
        }
        return 0.0;
    }

    private static function curlGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: TraditiBackend/2.0'],
        ]);
        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!$raw || $httpCode >= 400) {
            return null;
        }
        return $raw;
    }

    private static function readCache(): array
    {
        if (!file_exists(self::$cacheFile)) {
            return [];
        }
        $decoded = json_decode((string)@file_get_contents(self::$cacheFile), true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function writeCache(array $data): void
    {
        $dir = dirname(self::$cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(self::$cacheFile, json_encode($data));
    }
}
