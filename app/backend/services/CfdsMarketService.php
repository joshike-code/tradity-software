<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CfdsMarketScheduleService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class CfdsMarketService
{
    private const LIVE_SNAPSHOT_FILE = __DIR__ . '/../cache/cfds_live_snapshot.json';

    public static function getGlobalSettings(): array
    {
        $conn = Database::ensureConnection();
        $res = $conn->query("SELECT * FROM cfds_settings WHERE id = 1 LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            return [
                'id'                         => 1,
                'cfds_enabled'               => 1,
                'default_leverage'           => 100,
                'default_min_volume'         => 0.01,
                'default_max_volume'         => 100.00,
                'max_open_positions_per_user'=> 50,
                'respect_market_hours'       => 1,
                'global_volatility_multiplier'=> 1.0,
                'tick_speed_multiplier'      => 1.0,
            ];
        }

        return [
            'id'                          => (int)$row['id'],
            'cfds_enabled'                => (int)$row['cfds_enabled'],
            'default_leverage'            => (int)$row['default_leverage'],
            'default_min_volume'          => round((float)$row['default_min_volume'], 2),
            'default_max_volume'          => round((float)$row['default_max_volume'], 2),
            'max_open_positions_per_user' => (int)$row['max_open_positions_per_user'],
            'respect_market_hours'        => (int)$row['respect_market_hours'],
            'global_volatility_multiplier'=> round((float)$row['global_volatility_multiplier'], 4),
            'tick_speed_multiplier'       => round((float)$row['tick_speed_multiplier'], 4),
            'updated_at'                  => $row['updated_at'] ?? null,
        ];
    }

    public static function updateGlobalSettings(array $input): array
    {
        $conn = Database::ensureConnection();
        $current = self::getGlobalSettings();

        $cfdsEnabled = isset($input['cfds_enabled']) ? ((int)$input['cfds_enabled'] ? 1 : 0) : $current['cfds_enabled'];
        $defaultLev = isset($input['default_leverage']) ? max(1, min(2000, (int)$input['default_leverage'])) : $current['default_leverage'];
        $defaultMinVol = isset($input['default_min_volume']) ? max(0.01, (float)$input['default_min_volume']) : $current['default_min_volume'];
        $defaultMaxVol = isset($input['default_max_volume']) ? max($defaultMinVol, (float)$input['default_max_volume']) : $current['default_max_volume'];
        $maxOpen = isset($input['max_open_positions_per_user']) ? max(1, min(500, (int)$input['max_open_positions_per_user'])) : $current['max_open_positions_per_user'];
        $respectHours = isset($input['respect_market_hours']) ? ((int)$input['respect_market_hours'] ? 1 : 0) : $current['respect_market_hours'];
        $volMult = isset($input['global_volatility_multiplier']) ? max(0.05, min(10.0, (float)$input['global_volatility_multiplier'])) : $current['global_volatility_multiplier'];
        $tickSpeedMult = isset($input['tick_speed_multiplier']) ? max(0.25, min(5.0, (float)$input['tick_speed_multiplier'])) : $current['tick_speed_multiplier'];

        $stmt = $conn->prepare(
            "UPDATE cfds_settings SET
                cfds_enabled = ?,
                default_leverage = ?,
                default_min_volume = ?,
                default_max_volume = ?,
                max_open_positions_per_user = ?,
                respect_market_hours = ?,
                global_volatility_multiplier = ?,
                tick_speed_multiplier = ?
             WHERE id = 1"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare cfds_settings update.');
        }

        $stmt->bind_param(
            "iiddiidd",
            $cfdsEnabled,
            $defaultLev,
            $defaultMinVol,
            $defaultMaxVol,
            $maxOpen,
            $respectHours,
            $volMult,
            $tickSpeedMult
        );
        $stmt->execute();
        $stmt->close();

        // Keep legacy platform.cfds_enabled flag synchronized for router/featureFlags
        $flagStr = $cfdsEnabled === 1 ? '1' : '0';
        $pStmt = $conn->prepare("INSERT INTO platform (`key`, `value`) VALUES ('cfds_enabled', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        if ($pStmt) {
            $pStmt->bind_param("s", $flagStr);
            $pStmt->execute();
            $pStmt->close();
        }

        if (!empty($input['apply_defaults_to_all_markets'])) {
            $syncStmt = $conn->prepare(
                "UPDATE cfds_markets SET min_volume = ?, max_volume = ?"
            );
            if ($syncStmt) {
                $syncStmt->bind_param("dd", $defaultMinVol, $defaultMaxVol);
                $syncStmt->execute();
                $syncStmt->close();
            }
        }

        WebSocketNotificationQueue::queueCfdsConfigReload();
        return self::getGlobalSettings();
    }

    public static function syncCfdsEnabledFlagFromPlatform(int $enabled): void
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE cfds_settings SET cfds_enabled = ? WHERE id = 1");
        if ($stmt) {
            $val = $enabled ? 1 : 0;
            $stmt->bind_param("i", $val);
            $stmt->execute();
            $stmt->close();
        }
        WebSocketNotificationQueue::queueCfdsConfigReload();
    }

    public static function getAllMarkets(bool $includeInactive = false): array
    {
        $conn = Database::ensureConnection();
        $sql = $includeInactive
            ? "SELECT * FROM cfds_markets ORDER BY sort_order ASC, id ASC"
            : "SELECT * FROM cfds_markets WHERE is_active = 1 ORDER BY sort_order ASC, id ASC";
        $res = $conn->query($sql);
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = self::normalizeMarketRow($row);
            }
        }
        return $rows;
    }

    public static function getMarketBySymbol(string $symbolOrName): ?array
    {
        $conn = Database::ensureConnection();
        $target = trim($symbolOrName);
        if ($target === '') {
            return null;
        }

        $stmt = $conn->prepare(
            "SELECT * FROM cfds_markets WHERE LOWER(symbol) = LOWER(?) OR LOWER(name) = LOWER(?) LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("ss", $target, $target);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::normalizeMarketRow($row) : null;
    }

    public static function getMarketById(int $id): ?array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM cfds_markets WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::normalizeMarketRow($row) : null;
    }

    public static function getLiveSnapshotCache(): array
    {
        if (!file_exists(self::LIVE_SNAPSHOT_FILE)) {
            return [];
        }
        $raw = @file_get_contents(self::LIVE_SNAPSHOT_FILE);
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['markets'])) {
            return [];
        }
        return $decoded['markets'];
    }

    public static function getLiveSnapshotMeta(): array
    {
        if (!file_exists(self::LIVE_SNAPSHOT_FILE)) {
            return [];
        }
        $raw = @file_get_contents(self::LIVE_SNAPSHOT_FILE);
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $ts = (int)($decoded['timestamp'] ?? 0);
        if ($ts <= 0 || (time() - $ts) > 60) {
            return [];
        }
        return is_array($decoded['finnhubMeta'] ?? null) ? $decoded['finnhubMeta'] : [];
    }

    public static function buildQuote(array $market, float $mid, ?array $planLimits = null): array
    {
        $digits = max(0, (int)($market['digits'] ?? 2));
        $category = (string)($market['category'] ?? 'Forex');
        $pipSize = max(0.00001, (float)($market['pip_size'] ?? (1 / pow(10, $digits))));
        $rawSpread = max($pipSize, (float)($market['spread'] ?? ($pipSize * 2)));

        if ($planLimits !== null && isset($planLimits['min_spread'])) {
            $planMinSpreadVal = (float)$planLimits['min_spread'];
            if ($planMinSpreadVal > 0) {
                $minPlanSpreadPrice = $category === 'Forex'
                    ? ($planMinSpreadVal * ($digits === 3 ? 0.01 : 0.0001))
                    : ($planMinSpreadVal * $pipSize);
                if ($minPlanSpreadPrice > $rawSpread) {
                    $rawSpread = $minPlanSpreadPrice;
                }
            }
        }

        $half = $rawSpread / 2.0;
        $bid = round($mid - $half, $digits);
        $ask = round($mid + $half, $digits);
        $spread = round(max($pipSize, $ask - $bid), $digits);

        if ($category === 'Forex') {
            $pipUnit = $digits === 3 ? 0.01 : 0.0001;
            $pips = $spread / $pipUnit;
            $spreadLabel = number_format($pips, 1, '.', '') . ' pips';
        } else {
            $quoteCurrency = strtoupper(trim((string)($market['quote_currency'] ?? 'USD'))) ?: 'USD';
            $spreadLabel = number_format($spread, $digits, '.', '') . ' ' . $quoteCurrency;
        }

        $quote = [
            'bid'         => $bid,
            'ask'         => $ask,
            'mid'         => round($mid, $digits),
            'spread'      => $spread,
            'spreadLabel' => $spreadLabel,
            'digits'      => $digits,
            'pipSize'     => $pipSize,
        ];
        $quote['minStopDistance'] = self::getMinStopDistance($market, $quote);

        return $quote;
    }

    public static function getMinStopDistance(array $market, array $quote): float
    {
        $digits = max(0, (int)($quote['digits'] ?? ($market['digits'] ?? 2)));
        $pipSize = max(0.00001, (float)($quote['pipSize'] ?? (1 / pow(10, $digits))));
        $spread = max($pipSize, (float)($quote['spread'] ?? $pipSize));

        return round(max($pipSize, $spread * 0.25), $digits);
    }

    public static function getMarketsGrouped(
        bool $includeInactive = false,
        ?array $liveSummaries = null,
        ?int $nowSec = null,
        ?array $finnhubMeta = null
    ): array {
        $globalSettings = self::getGlobalSettings();
        $markets = self::getAllMarkets($includeInactive);
        $summaries = $liveSummaries !== null ? $liveSummaries : self::getLiveSnapshotCache();
        $meta = $finnhubMeta !== null ? $finnhubMeta : self::getLiveSnapshotMeta();
        $now = $nowSec ?? time();

        $posCounts = [];
        $conn = Database::ensureConnection();
        $cntRes = $conn->query("SELECT symbol, COUNT(*) AS cnt FROM cfds_positions GROUP BY symbol");
        if ($cntRes) {
            while ($cntRow = $cntRes->fetch_assoc()) {
                $posCounts[(string)$cntRow['symbol']] = (int)$cntRow['cnt'];
            }
        }

        $groupsMap = [];
        $flat = [];

        foreach ($markets as $m) {
            $sym = $m['symbol'];
            $summary = $summaries[$sym] ?? [];
            $feedState = [
                'lastFinnhubTickMs'       => (int)($summary['lastFinnhubTickMs'] ?? 0),
                'finnhubGlobalLastTickMs' => (int)($meta['finnhubGlobalLastTickMs'] ?? 0),
                'finnhubAliveSinceMs'     => (int)($meta['finnhubAliveSinceMs'] ?? 0),
            ];
            $schedule = CfdsMarketScheduleService::evaluateMarketStatus($m, $globalSettings, $now, $feedState);

            $livePrice = isset($summary['price']) ? (float)$summary['price'] : (float)$m['last_price'];
            $digits = (int)$m['digits'];
            $formattedPrice = round($livePrice, $digits);

            $enriched = array_merge($m, [
                'id'                     => $sym,
                'dbId'                   => (int)$m['id'],
                'price'                  => $formattedPrice,
                'currentPrice'           => $formattedPrice,
                'open'                   => isset($summary['open']) ? round((float)$summary['open'], $digits) : $formattedPrice,
                'high'                   => isset($summary['high']) ? round((float)$summary['high'], $digits) : $formattedPrice,
                'low'                    => isset($summary['low']) ? round((float)$summary['low'], $digits) : $formattedPrice,
                'change'                 => isset($summary['change5m']) ? round((float)$summary['change5m'], 2) : 0.0,
                'change1m'               => isset($summary['change1m']) ? round((float)$summary['change1m'], 2) : 0.0,
                'change5m'               => isset($summary['change5m']) ? round((float)$summary['change5m'], 2) : 0.0,
                'change15m'              => isset($summary['change15m']) ? round((float)$summary['change15m'], 2) : 0.0,
                'change1h'               => isset($summary['change1h']) ? round((float)$summary['change1h'], 2) : 0.0,
                'sparkline'              => isset($summary['sparkline']) && is_array($summary['sparkline']) ? $summary['sparkline'] : [],
                'hasLiveFeed'            => !empty($summary['hasLiveFeed']),
                'tradeCount'             => $posCounts[$sym] ?? 0,
                'isClosed'               => $schedule['isClosed'],
                'isOpen'                 => $schedule['isOpen'],
                'reopensAtMs'            => $schedule['reopensAtMs'],
                'reopensAtLabel'         => $schedule['reopensAtLabel'],
                'remainingSecondsToOpen' => $schedule['remainingSeconds'],
                'availabilityText'       => $schedule['availabilityText'],
                'closeReason'            => $schedule['reason'],
            ]);

            $flat[] = $enriched;

            $gKey = $m['category'] . '||' . $m['group_name'];
            if (!isset($groupsMap[$gKey])) {
                $groupsMap[$gKey] = [
                    'groupName' => $m['group_name'],
                    'category'  => $m['category'],
                    'items'     => [],
                ];
            }
            $groupsMap[$gKey]['items'][] = $enriched;
        }

        return [
            'groups'         => array_values($groupsMap),
            'markets'        => $flat,
            'globalSettings' => $globalSettings,
            'serverTimeMs'   => (int)round(microtime(true) * 1000),
        ];
    }

    public static function createMarket(array $input): array
    {
        $conn = Database::ensureConnection();
        $settings = self::getGlobalSettings();

        $symbol = trim((string)($input['symbol'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $groupName = trim((string)($input['group_name'] ?? 'Major pairs'));
        $category = trim((string)($input['category'] ?? 'Forex'));

        if ($symbol === '' || $name === '') {
            throw new \InvalidArgumentException('Market symbol and name are required.');
        }

        $feedSource = in_array(($input['feed_source'] ?? 'finnhub'), ['binance', 'finnhub', 'synthetic'], true)
            ? (string)$input['feed_source']
            : 'finnhub';
        $providerSymbol = !empty($input['provider_symbol']) ? trim((string)$input['provider_symbol']) : null;
        $quoteCurrency = strtoupper(trim((string)($input['quote_currency'] ?? 'USD'))) ?: 'USD';
        $basePrice = max(0.0001, (float)($input['base_price'] ?? 1.0000));
        $lastPrice = isset($input['last_price']) ? max(0.0001, (float)$input['last_price']) : $basePrice;
        $digits = max(0, min(6, (int)($input['digits'] ?? 2)));
        $pipSize = max(0.00001, (float)($input['pip_size'] ?? (1 / pow(10, $digits))));
        $contractSize = max(1, (int)($input['contract_size'] ?? ($category === 'Forex' ? 100000 : 1)));
        $spread = max($pipSize, (float)($input['spread'] ?? ($pipSize * 2)));
        $leverage = max(1, min(2000, (int)($input['leverage'] ?? $settings['default_leverage'])));
        $commissionRate = max(0.0, (float)($input['commission_rate'] ?? 0.15));
        $swapLong = (float)($input['swap_long'] ?? 0.0);
        $swapShort = (float)($input['swap_short'] ?? 0.0);
        $minVol = isset($input['min_volume']) ? max(0.01, (float)$input['min_volume']) : $settings['default_min_volume'];
        $maxVol = isset($input['max_volume']) ? max($minVol, (float)$input['max_volume']) : $settings['default_max_volume'];
        $volatility = max(0.00001, (float)($input['volatility'] ?? 0.25));
        $annualizedVol = max(0.001, (float)($input['annualized_vol'] ?? 0.25));
        $tickIntervalMs = max(250, min(60000, (int)($input['tick_interval_ms'] ?? 1000)));
        $is247 = isset($input['is_24_7']) ? ((int)$input['is_24_7'] ? 1 : 0) : ($feedSource === 'finnhub' ? 0 : 1);
        $profile = !empty($input['market_hours_profile']) ? trim((string)$input['market_hours_profile']) : ($is247 ? '24_7' : 'forex');
        $customHours = !empty($input['custom_hours_json'])
            ? (is_string($input['custom_hours_json']) ? $input['custom_hours_json'] : json_encode($input['custom_hours_json']))
            : null;
        $scheduleOverride = in_array(($input['schedule_override'] ?? 'auto'), ['auto', 'force_open', 'force_closed'], true)
            ? (string)$input['schedule_override']
            : 'auto';
        $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1;
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : 100;

        $stmt = $conn->prepare(
            "INSERT INTO cfds_markets
                (symbol, name, group_name, category, feed_source, provider_symbol, quote_currency, base_price, last_price, digits, pip_size, contract_size, spread, leverage, commission_rate, swap_long, swap_short, min_volume, max_volume, volatility, annualized_vol, tick_interval_ms, is_24_7, market_hours_profile, custom_hours_json, schedule_override, is_active, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare CFD market insert: ' . $conn->error);
        }

        $stmt->bind_param(
            "sssssssddidididddddddiisssii",
            $symbol,
            $name,
            $groupName,
            $category,
            $feedSource,
            $providerSymbol,
            $quoteCurrency,
            $basePrice,
            $lastPrice,
            $digits,
            $pipSize,
            $contractSize,
            $spread,
            $leverage,
            $commissionRate,
            $swapLong,
            $swapShort,
            $minVol,
            $maxVol,
            $volatility,
            $annualizedVol,
            $tickIntervalMs,
            $is247,
            $profile,
            $customHours,
            $scheduleOverride,
            $isActive,
            $sortOrder
        );

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('Failed to create CFD market: ' . $err);
        }
        $newId = (int)$conn->insert_id;
        $stmt->close();

        WebSocketNotificationQueue::queueCfdsConfigReload();
        return self::getMarketById($newId);
    }

    public static function updateMarket(int $id, array $input): array
    {
        $conn = Database::ensureConnection();
        $existing = self::getMarketById($id);
        if (!$existing) {
            throw new \RuntimeException('CFD market not found.', 404);
        }

        $name = isset($input['name']) && trim((string)$input['name']) !== '' ? trim((string)$input['name']) : $existing['name'];
        $groupName = isset($input['group_name']) && trim((string)$input['group_name']) !== '' ? trim((string)$input['group_name']) : $existing['group_name'];
        $category = isset($input['category']) && trim((string)$input['category']) !== '' ? trim((string)$input['category']) : $existing['category'];
        $feedSource = isset($input['feed_source']) && in_array($input['feed_source'], ['binance', 'finnhub', 'synthetic'], true)
            ? (string)$input['feed_source']
            : $existing['feed_source'];
        $providerSymbol = array_key_exists('provider_symbol', $input)
            ? (!empty($input['provider_symbol']) ? trim((string)$input['provider_symbol']) : null)
            : $existing['provider_symbol'];
        $quoteCurrency = isset($input['quote_currency']) && trim((string)$input['quote_currency']) !== ''
            ? strtoupper(trim((string)$input['quote_currency']))
            : $existing['quote_currency'];
        $basePrice = isset($input['base_price']) ? max(0.0001, (float)$input['base_price']) : (float)$existing['base_price'];
        $digits = isset($input['digits']) ? max(0, min(6, (int)$input['digits'])) : (int)$existing['digits'];
        $pipSize = isset($input['pip_size']) ? max(0.00001, (float)$input['pip_size']) : (float)$existing['pip_size'];
        $contractSize = isset($input['contract_size']) ? max(1, (int)$input['contract_size']) : (int)$existing['contract_size'];
        $spread = isset($input['spread']) ? max($pipSize, (float)$input['spread']) : (float)$existing['spread'];
        $leverage = isset($input['leverage']) ? max(1, min(2000, (int)$input['leverage'])) : (int)$existing['leverage'];
        $commissionRate = isset($input['commission_rate']) ? max(0.0, (float)$input['commission_rate']) : (float)$existing['commission_rate'];
        $swapLong = isset($input['swap_long']) ? (float)$input['swap_long'] : (float)$existing['swap_long'];
        $swapShort = isset($input['swap_short']) ? (float)$input['swap_short'] : (float)$existing['swap_short'];
        $minVol = isset($input['min_volume']) ? max(0.01, (float)$input['min_volume']) : (float)$existing['min_volume'];
        $maxVol = isset($input['max_volume']) ? max($minVol, (float)$input['max_volume']) : (float)$existing['max_volume'];
        $volatility = isset($input['volatility']) ? max(0.00001, (float)$input['volatility']) : (float)$existing['volatility'];
        $annualizedVol = isset($input['annualized_vol']) ? max(0.001, (float)$input['annualized_vol']) : (float)$existing['annualized_vol'];
        $tickIntervalMs = isset($input['tick_interval_ms']) ? max(250, min(60000, (int)$input['tick_interval_ms'])) : (int)$existing['tick_interval_ms'];
        $is247 = isset($input['is_24_7']) ? ((int)$input['is_24_7'] ? 1 : 0) : ((int)$existing['is_24_7']);
        $profile = isset($input['market_hours_profile']) && trim((string)$input['market_hours_profile']) !== ''
            ? trim((string)$input['market_hours_profile'])
            : $existing['market_hours_profile'];
        $customHours = array_key_exists('custom_hours_json', $input)
            ? (!empty($input['custom_hours_json']) ? (is_string($input['custom_hours_json']) ? $input['custom_hours_json'] : json_encode($input['custom_hours_json'])) : null)
            : ($existing['custom_hours_json'] ? json_encode($existing['custom_hours_json']) : null);
        $scheduleOverride = isset($input['schedule_override']) && in_array($input['schedule_override'], ['auto', 'force_open', 'force_closed'], true)
            ? (string)$input['schedule_override']
            : $existing['schedule_override'];
        $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : ((int)$existing['is_active']);
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : (int)$existing['sort_order'];

        $stmt = $conn->prepare(
            "UPDATE cfds_markets SET
                name = ?,
                group_name = ?,
                category = ?,
                feed_source = ?,
                provider_symbol = ?,
                quote_currency = ?,
                base_price = ?,
                digits = ?,
                pip_size = ?,
                contract_size = ?,
                spread = ?,
                leverage = ?,
                commission_rate = ?,
                swap_long = ?,
                swap_short = ?,
                min_volume = ?,
                max_volume = ?,
                volatility = ?,
                annualized_vol = ?,
                tick_interval_ms = ?,
                is_24_7 = ?,
                market_hours_profile = ?,
                custom_hours_json = ?,
                schedule_override = ?,
                is_active = ?,
                sort_order = ?
             WHERE id = ?"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare CFD market update.');
        }

        $stmt->bind_param(
            "ssssssdidididddddddiisssiii",
            $name,
            $groupName,
            $category,
            $feedSource,
            $providerSymbol,
            $quoteCurrency,
            $basePrice,
            $digits,
            $pipSize,
            $contractSize,
            $spread,
            $leverage,
            $commissionRate,
            $swapLong,
            $swapShort,
            $minVol,
            $maxVol,
            $volatility,
            $annualizedVol,
            $tickIntervalMs,
            $is247,
            $profile,
            $customHours,
            $scheduleOverride,
            $isActive,
            $sortOrder,
            $id
        );
        $stmt->execute();
        $stmt->close();

        WebSocketNotificationQueue::queueCfdsConfigReload();
        return self::getMarketById($id);
    }

    public static function deleteMarket(int $id): bool
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("DELETE FROM cfds_markets WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $ok = $stmt->affected_rows > 0;
        $stmt->close();

        if ($ok) {
            WebSocketNotificationQueue::queueCfdsConfigReload();
        }
        return $ok;
    }

    public static function normalizeMarketRow(array $row): array
    {
        $customHours = null;
        if (!empty($row['custom_hours_json'])) {
            $decodedCustom = json_decode((string)$row['custom_hours_json'], true);
            if (is_array($decodedCustom)) {
                $customHours = $decodedCustom;
            }
        }

        return [
            'id'                   => (int)$row['id'],
            'symbol'               => (string)$row['symbol'],
            'name'                 => (string)$row['name'],
            'group_name'           => (string)$row['group_name'],
            'category'             => (string)$row['category'],
            'feed_source'          => (string)$row['feed_source'],
            'provider_symbol'      => $row['provider_symbol'] ? (string)$row['provider_symbol'] : null,
            'quote_currency'       => (string)($row['quote_currency'] ?? 'USD'),
            'base_price'           => (float)$row['base_price'],
            'basePrice'            => (float)$row['base_price'],
            'last_price'           => (float)$row['last_price'],
            'digits'               => (int)$row['digits'],
            'pip_size'             => (float)$row['pip_size'],
            'pipSize'              => (float)$row['pip_size'],
            'contract_size'        => (int)$row['contract_size'],
            'contractSize'         => (int)$row['contract_size'],
            'spread'               => (float)$row['spread'],
            'leverage'             => (int)$row['leverage'],
            'commission_rate'      => (float)$row['commission_rate'],
            'commissionRate'       => (float)$row['commission_rate'],
            'swap_long'            => (float)$row['swap_long'],
            'swapLong'             => (float)$row['swap_long'],
            'swap_short'           => (float)$row['swap_short'],
            'swapShort'            => (float)$row['swap_short'],
            'min_volume'           => (float)$row['min_volume'],
            'minVolume'            => (float)$row['min_volume'],
            'max_volume'           => (float)$row['max_volume'],
            'maxVolume'            => (float)$row['max_volume'],
            'volatility'           => (float)$row['volatility'],
            'annualized_vol'       => (float)$row['annualized_vol'],
            'tick_interval_ms'     => (int)$row['tick_interval_ms'],
            'tickIntervalMs'       => (int)$row['tick_interval_ms'],
            'is_24_7'              => (int)$row['is_24_7'],
            'market_hours_profile' => (string)$row['market_hours_profile'],
            'custom_hours_json'    => $customHours,
            'schedule_override'    => (string)$row['schedule_override'],
            'is_active'            => (int)$row['is_active'],
            'sort_order'           => (int)$row['sort_order'],
            'updated_at'           => $row['updated_at'] ?? null,
        ];
    }
}
