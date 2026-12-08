<?php

class OptionsMarketScheduleService
{
    private const FINNHUB_INACTIVE_MS = 180000;      // 3 min without symbol trades -> market closed when Finnhub is alive
    private const FINNHUB_GLOBAL_ALIVE_MS = 90000;   // Finnhub considered alive if any symbol ticked within 90s
    private const FINNHUB_STARTUP_GRACE_MS = 45000;  // Wait 45s after first global tick before marking silent symbol closed

    private const PROFILE_SPECS = [
        'forex' => [
            'mode'         => 'continuous_week',
            'timezone'     => 'UTC',
            'open_day'     => 0, // Sunday
            'open_time'    => '22:00',
            'close_day'    => 5, // Friday
            'close_time'   => '22:00',
            'availability' => '24 hours a day (GMT)',
        ],
        'metals' => [
            'mode'         => 'daily_windows',
            'timezone'     => 'UTC',
            'days'         => [1, 2, 3, 4, 5],
            'windows'      => [['00:00', '22:00'], ['23:00', '24:00']],
            'availability' => 'Mon–Fri 00:00–22:00, 23:00–23:59 (GMT)',
        ],
        'us_indices' => [
            'mode'         => 'daily_windows',
            'timezone'     => 'UTC',
            'days'         => [1, 2, 3, 4, 5],
            'windows'      => [['07:00', '21:00']],
            'availability' => 'Mon–Fri 07:00 – 21:00 (GMT)',
        ],
        'eu_indices' => [
            'mode'         => 'daily_windows',
            'timezone'     => 'UTC',
            'days'         => [1, 2, 3, 4, 5],
            'windows'      => [['07:00', '20:30']],
            'availability' => 'Mon–Fri 07:00 – 20:30 (GMT)',
        ],
        'asia_indices' => [
            'mode'         => 'daily_windows',
            'timezone'     => 'UTC',
            'days'         => [1, 2, 3, 4, 5],
            'windows'      => [['00:00', '20:00']],
            'availability' => 'Mon–Fri 00:00 – 20:00 (GMT)',
        ],
    ];

    // Exact per-market GMT schedules matching MarketInfoData availability tooltips
    private const SYMBOL_SPECS = [
        'OTC_SPC'   => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '21:00']], 'availability' => 'Mon–Fri 07:00 – 21:00 (GMT)'],
        'OTC_NDX'   => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '21:00']], 'availability' => 'Mon–Fri 07:00 – 21:00 (GMT)'],
        'OTC_DJI'   => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '21:00']], 'availability' => 'Mon–Fri 07:00 – 21:00 (GMT)'],
        'OTC_HSI'   => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['01:30', '04:00'], ['05:00', '08:00']], 'availability' => 'Mon–Fri 01:30 – 08:00 (GMT)'],
        'OTC_N225'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['00:00', '20:00']], 'availability' => 'Mon–Fri 00:00 – 20:00 (GMT)'],
        'OTC_AS51'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['00:00', '05:30'], ['06:30', '19:00']], 'availability' => 'Mon–Fri 00:00 – 19:00 (GMT)'],
        'OTC_GDAXI' => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '20:30']], 'availability' => 'Mon–Fri 07:00 – 20:30 (GMT)'],
        'OTC_FTSE'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '21:00']], 'availability' => 'Mon–Fri 07:00 – 21:00 (GMT)'],
        'OTC_FCHI'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '20:30']], 'availability' => 'Mon–Fri 07:00 – 20:30 (GMT)'],
        'OTC_AEX'   => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '20:30']], 'availability' => 'Mon–Fri 07:00 – 20:30 (GMT)'],
        'OTC_SSMI'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['08:00', '17:00']], 'availability' => 'Mon–Fri 08:00 – 17:00 (GMT)'],
        'OTC_SX5E'  => ['mode' => 'daily_windows', 'timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5], 'windows' => [['07:00', '20:00']], 'availability' => 'Mon–Fri 07:00 – 20:00 (GMT)'],
    ];

    public static function evaluateMarketStatus(
        array $market,
        array $globalSettings = [],
        ?int $nowSec = null,
        array $feedState = []
    ): array {
        $now = $nowSec ?? time();
        $respectHours = isset($globalSettings['respect_market_hours']) ? ((int)$globalSettings['respect_market_hours'] === 1) : true;
        $optionsEnabled = isset($globalSettings['options_enabled']) ? ((int)$globalSettings['options_enabled'] === 1) : true;

        $isActive = isset($market['is_active']) ? ((int)$market['is_active'] === 1) : true;
        $override = strtolower(trim((string)($market['schedule_override'] ?? 'auto')));
        $is247 = isset($market['is_24_7']) ? ((int)$market['is_24_7'] === 1) : false;
        $profile = strtolower(trim((string)($market['market_hours_profile'] ?? ($is247 ? '24_7' : 'forex'))));
        $feedSource = strtolower(trim((string)($market['feed_source'] ?? 'synthetic')));

        $availabilityText = self::getAvailabilityText($market, $profile, $is247, $market['custom_hours_json'] ?? null);

        if (!$optionsEnabled || !$isActive) {
            return [
                'isClosed'         => true,
                'isOpen'           => false,
                'reopensAtMs'      => null,
                'reopensAtLabel'   => null,
                'remainingSeconds' => 0,
                'availabilityText' => $availabilityText,
                'reason'           => !$optionsEnabled ? 'platform_disabled' : 'market_disabled',
            ];
        }

        if ($override === 'force_closed') {
            $nextOpenSec = self::computeNextOpenTimestamp($market, $profile, $market['custom_hours_json'] ?? null, $now);
            return self::closedResult($nextOpenSec, $now, $availabilityText, 'admin_force_closed');
        }

        if ($override === 'force_open' || !$respectHours || $is247 || $profile === '24_7') {
            return [
                'isClosed'         => false,
                'isOpen'           => true,
                'reopensAtMs'      => null,
                'reopensAtLabel'   => null,
                'remainingSeconds' => 0,
                'availabilityText' => '24 hours a day (GMT)',
                'reason'           => 'open',
            ];
        }

        // Compute regular schedule baseline first
        $scheduleEval = self::evaluateStaticSchedule($market, $profile, $now, $availabilityText);

        // Live Finnhub activity override when Finnhub feed telemetry is supplied
        if ($feedSource === 'finnhub' && !empty($feedState)) {
            $nowMs = isset($feedState['nowMs']) ? (int)$feedState['nowMs'] : ($now * 1000);
            $lastSymMs = (int)($feedState['lastFinnhubTickMs'] ?? 0);
            $globalLastMs = (int)($feedState['finnhubGlobalLastTickMs'] ?? 0);
            $aliveSinceMs = (int)($feedState['finnhubAliveSinceMs'] ?? 0);

            if ($lastSymMs > 0 && ($nowMs - $lastSymMs) <= self::FINNHUB_INACTIVE_MS) {
                $openAvailability = self::computeOpenAvailabilityText($market, $profile, $now, $availabilityText);
                return [
                    'isClosed'         => false,
                    'isOpen'           => true,
                    'reopensAtMs'      => null,
                    'reopensAtLabel'   => null,
                    'remainingSeconds' => 0,
                    'availabilityText' => $openAvailability,
                    'reason'           => 'live_finnhub_feed',
                ];
            }

            if ($globalLastMs > 0 && ($nowMs - $globalLastMs) <= self::FINNHUB_GLOBAL_ALIVE_MS) {
                $isFinnhubInactive = ($lastSymMs > 0 && ($nowMs - $lastSymMs) > self::FINNHUB_INACTIVE_MS);
                $isFinnhubSilentAfterBoot = ($lastSymMs === 0 && $aliveSinceMs > 0 && ($nowMs - $aliveSinceMs) >= self::FINNHUB_STARTUP_GRACE_MS);

                if ($isFinnhubInactive || $isFinnhubSilentAfterBoot) {
                    $nextOpenSec = !empty($scheduleEval['isClosed']) && !empty($scheduleEval['reopensAtMs'])
                        ? (int)floor($scheduleEval['reopensAtMs'] / 1000)
                        : null;
                    $reason = $isFinnhubInactive ? 'finnhub_feed_inactive' : 'finnhub_no_feed';
                    return self::closedResult(
                        $nextOpenSec,
                        $now,
                        $nextOpenSec !== null ? $availabilityText : 'Temporarily paused',
                        $reason,
                        'When market resumes'
                    );
                }
            }
        }

        return $scheduleEval;
    }

    private static function evaluateStaticSchedule(array $market, string $profile, int $now, string $availabilityText): array
    {
        $custom = self::parseCustomHours($market['custom_hours_json'] ?? null);
        if ($custom !== null) {
            $isOpen = self::isInsideDailyWindow(
                $now,
                $custom['timezone'],
                $custom['days'],
                $custom['open_time'],
                $custom['close_time']
            );
            if ($isOpen) {
                return [
                    'isClosed'         => false,
                    'isOpen'           => true,
                    'reopensAtMs'      => null,
                    'reopensAtLabel'   => null,
                    'remainingSeconds' => 0,
                    'availabilityText' => self::computeOpenAvailabilityText($market, $profile, $now, $availabilityText),
                    'reason'           => 'open',
                ];
            }
            $nextOpenSec = self::findNextDailyWindowOpen(
                $now,
                $custom['timezone'],
                $custom['days'],
                $custom['open_time']
            );
            return self::closedResult($nextOpenSec, $now, $availabilityText, 'outside_custom_hours');
        }

        $spec = self::resolveSpec($market, $profile);
        if ($spec['mode'] === 'continuous_week') {
            $isOpen = self::isInsideContinuousWeek($now, $spec);
            if ($isOpen) {
                return [
                    'isClosed'         => false,
                    'isOpen'           => true,
                    'reopensAtMs'      => null,
                    'reopensAtLabel'   => null,
                    'remainingSeconds' => 0,
                    'availabilityText' => self::computeOpenAvailabilityText($market, $profile, $now, $spec['availability']),
                    'reason'           => 'open',
                ];
            }
            $nextOpenSec = self::findNextContinuousWeekOpen($now, $spec);
            return self::closedResult($nextOpenSec, $now, $spec['availability'], 'outside_trading_hours');
        }

        $isOpen = self::isInsideDailyWindows($now, $spec);
        if ($isOpen) {
            return [
                'isClosed'         => false,
                'isOpen'           => true,
                'reopensAtMs'      => null,
                'reopensAtLabel'   => null,
                'remainingSeconds' => 0,
                'availabilityText' => self::computeOpenAvailabilityText($market, $profile, $now, $spec['availability']),
                'reason'           => 'open',
            ];
        }

        $nextOpenSec = self::findNextDailyWindowsOpen($now, $spec);
        return self::closedResult($nextOpenSec, $now, $spec['availability'], 'outside_trading_hours');
    }

    private static function closedResult(
        ?int $nextOpenSec,
        int $now,
        string $availabilityText,
        string $reason,
        string $nullLabel = 'Temporarily paused'
    ): array {
        $reopensAtMs = $nextOpenSec !== null ? ($nextOpenSec * 1000) : null;
        $reopensAtLabel = $nextOpenSec !== null
            ? (gmdate('g:i a', $nextOpenSec) . ' (GMT), ' . gmdate('j M Y', $nextOpenSec))
            : $nullLabel;
        $remaining = $nextOpenSec !== null ? max(0, $nextOpenSec - $now) : 0;

        $computedAvailability = $nextOpenSec !== null
            ? self::formatClosedAvailabilityText($nextOpenSec, $now)
            : $availabilityText;

        return [
            'isClosed'         => true,
            'isOpen'           => false,
            'reopensAtMs'      => $reopensAtMs,
            'reopensAtLabel'   => $reopensAtLabel,
            'remainingSeconds' => $remaining,
            'availabilityText' => $computedAvailability,
            'reason'           => $reason,
        ];
    }

    private static function formatClosedAvailabilityText(int $nextOpenSec, int $now): string
    {
        $hhmm = gmdate('H:i', $nextOpenSec);
        $openDay = gmdate('Y-m-d', $nextOpenSec);
        $today = gmdate('Y-m-d', $now);
        $tomorrow = gmdate('Y-m-d', $now + 86400);

        if ($openDay === $today) {
            return "Opens today at {$hhmm} GMT";
        }
        if ($openDay === $tomorrow) {
            return "Opens tomorrow at {$hhmm} GMT";
        }
        return 'Opens ' . gmdate('D', $nextOpenSec) . " at {$hhmm} GMT";
    }

    private static function resolveSpec(array $market, string $profile): array
    {
        $symbol = strtoupper(trim((string)($market['symbol'] ?? '')));
        if ($symbol !== '' && isset(self::SYMBOL_SPECS[$symbol])) {
            return self::SYMBOL_SPECS[$symbol];
        }
        return self::PROFILE_SPECS[$profile] ?? self::PROFILE_SPECS['forex'];
    }

    private static function computeOpenAvailabilityText(array $market, string $profile, int $now, string $fallbackText): string
    {
        $custom = self::parseCustomHours($market['custom_hours_json'] ?? null);
        if ($custom !== null) {
            $nextCloseSec = self::findCurrentDailyWindowClose($now, $custom['timezone'], $custom['open_time'], $custom['close_time']);
            if ($nextCloseSec !== null && $nextCloseSec > $now) {
                return 'Closes ' . gmdate('H:i', $nextCloseSec) . ' GMT';
            }
            return $fallbackText;
        }

        if ($profile === '24_7') {
            return '24 hours a day (GMT)';
        }

        $spec = self::resolveSpec($market, $profile);
        if ($spec['mode'] === 'continuous_week') {
            $nextCloseSec = self::findNextContinuousWeekClose($now, $spec);
            if ($nextCloseSec !== null && ($nextCloseSec - $now) <= 12 * 3600) {
                return 'Closes ' . gmdate('H:i', $nextCloseSec) . ' GMT';
            }
            return '24 hours a day (GMT)';
        }

        $nextCloseSec = self::findCurrentDailyWindowsClose($now, $spec);
        if ($nextCloseSec !== null && $nextCloseSec > $now) {
            return 'Closes ' . gmdate('H:i', $nextCloseSec) . ' GMT';
        }
        return $fallbackText;
    }

    private static function findNextContinuousWeekClose(int $now, array $spec): ?int
    {
        $tz = new \DateTimeZone($spec['timezone']);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        [$ch, $cm] = array_map('intval', explode(':', $spec['close_time']));

        for ($d = 0; $d <= 10; $d++) {
            $candidate = $dt->modify("+{$d} days")->setTime($ch, $cm, 0);
            if ((int)$candidate->format('w') === (int)$spec['close_day'] && $candidate->getTimestamp() > $now) {
                return $candidate->getTimestamp();
            }
        }
        return null;
    }

    private static function findCurrentDailyWindowClose(int $now, string $timezone, string $openTime, string $closeTime): ?int
    {
        $tz = new \DateTimeZone($timezone);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $openMin = self::toMinutes($openTime);
        $closeMin = self::toMinutes($closeTime);
        [$ch, $cm] = array_map('intval', explode(':', $closeTime));

        $candidate = $dt->setTime($ch, $cm, 0);
        if ($closeMin <= $openMin && ((int)$dt->format('H') * 60 + (int)$dt->format('i')) >= $openMin) {
            $candidate = $candidate->modify('+1 day');
        }
        $ts = $candidate->getTimestamp();
        return $ts > $now ? $ts : null;
    }

    private static function isInsideDailyWindows(int $now, array $spec): bool
    {
        foreach ($spec['windows'] as [$openTime, $closeTime]) {
            if (self::isInsideDailyWindow($now, $spec['timezone'], $spec['days'], $openTime, $closeTime)) {
                return true;
            }
        }
        return false;
    }

    private static function findCurrentDailyWindowsClose(int $now, array $spec): ?int
    {
        foreach ($spec['windows'] as [$openTime, $closeTime]) {
            if (self::isInsideDailyWindow($now, $spec['timezone'], $spec['days'], $openTime, $closeTime)) {
                return self::findCurrentDailyWindowClose($now, $spec['timezone'], $openTime, $closeTime);
            }
        }
        return null;
    }

    private static function findNextDailyWindowsOpen(int $now, array $spec): int
    {
        $tz = new \DateTimeZone($spec['timezone']);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $earliest = null;

        for ($d = 0; $d <= 10; $d++) {
            $dayDt = $dt->modify("+{$d} days");
            if (!in_array((int)$dayDt->format('w'), $spec['days'], true)) {
                continue;
            }
            foreach ($spec['windows'] as [$openTime, $closeTime]) {
                [$oh, $om] = array_map('intval', explode(':', $openTime));
                $candidate = $dayDt->setTime($oh, $om, 0);
                $ts = $candidate->getTimestamp();
                if ($ts > $now && ($earliest === null || $ts < $earliest)) {
                    $earliest = $ts;
                }
            }
            if ($earliest !== null) {
                return $earliest;
            }
        }
        return $now + 3600;
    }

    private static function getAvailabilityText(array $market, string $profile, bool $is247, $customJson): string
    {
        $custom = self::parseCustomHours($customJson);
        if ($custom !== null) {
            return "{$custom['open_time']} – {$custom['close_time']} ({$custom['timezone']})";
        }
        if ($is247 || $profile === '24_7') {
            return '24 hours a day (GMT)';
        }
        $spec = self::resolveSpec($market, $profile);
        return $spec['availability'] ?? '24 hours a day (GMT)';
    }

    private static function parseCustomHours($customJson): ?array
    {
        if (empty($customJson)) {
            return null;
        }
        $decoded = is_array($customJson) ? $customJson : json_decode((string)$customJson, true);
        if (!is_array($decoded) || empty($decoded['openTime']) || empty($decoded['closeTime'])) {
            return null;
        }
        $tz = !empty($decoded['timezone']) ? (string)$decoded['timezone'] : 'UTC';
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable $e) {
            $tz = 'UTC';
        }
        $days = isset($decoded['days']) && is_array($decoded['days']) && !empty($decoded['days'])
            ? array_values(array_map('intval', $decoded['days']))
            : [1, 2, 3, 4, 5];

        return [
            'timezone'   => $tz,
            'days'       => $days,
            'open_time'  => (string)$decoded['openTime'],
            'close_time' => (string)$decoded['closeTime'],
        ];
    }

    private static function toMinutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);
        $h = (int)($parts[0] ?? 0);
        $m = (int)($parts[1] ?? 0);
        return $h * 60 + $m;
    }

    private static function isInsideContinuousWeek(int $now, array $spec): bool
    {
        $tz = new \DateTimeZone($spec['timezone']);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $dow = (int)$dt->format('w'); // 0 Sun .. 6 Sat
        $min = (int)$dt->format('H') * 60 + (int)$dt->format('i');

        $openMin = self::toMinutes($spec['open_time']);
        $closeMin = self::toMinutes($spec['close_time']);

        if ($dow === (int)$spec['open_day']) {
            return $min >= $openMin;
        }
        if ($dow === (int)$spec['close_day']) {
            return $min < $closeMin;
        }
        return ($dow > (int)$spec['open_day'] && $dow < (int)$spec['close_day']);
    }

    private static function findNextContinuousWeekOpen(int $now, array $spec): int
    {
        $tz = new \DateTimeZone($spec['timezone']);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        [$oh, $om] = array_map('intval', explode(':', $spec['open_time']));

        for ($d = 0; $d <= 10; $d++) {
            $candidate = $dt->modify("+{$d} days")->setTime($oh, $om, 0);
            if ((int)$candidate->format('w') === (int)$spec['open_day'] && $candidate->getTimestamp() > $now) {
                return $candidate->getTimestamp();
            }
        }
        return $now + 3600;
    }

    private static function isInsideDailyWindow(int $now, string $timezone, array $days, string $openTime, string $closeTime): bool
    {
        $tz = new \DateTimeZone($timezone);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $dow = (int)$dt->format('w');
        if (!in_array($dow, $days, true)) {
            return false;
        }
        $min = (int)$dt->format('H') * 60 + (int)$dt->format('i');
        $openMin = self::toMinutes($openTime);
        $closeMin = self::toMinutes($closeTime);

        if ($closeMin > $openMin) {
            return $min >= $openMin && $min < $closeMin;
        }
        return $min >= $openMin || $min < $closeMin;
    }

    private static function findNextDailyWindowOpen(int $now, string $timezone, array $days, string $openTime): int
    {
        $tz = new \DateTimeZone($timezone);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        [$oh, $om] = array_map('intval', explode(':', $openTime));

        for ($d = 0; $d <= 10; $d++) {
            $candidate = $dt->modify("+{$d} days")->setTime($oh, $om, 0);
            if (in_array((int)$candidate->format('w'), $days, true) && $candidate->getTimestamp() > $now) {
                return $candidate->getTimestamp();
            }
        }
        return $now + 3600;
    }

    private static function computeNextOpenTimestamp(array $market, string $profile, $customJson, int $now): ?int
    {
        $custom = self::parseCustomHours($customJson);
        if ($custom !== null) {
            return self::findNextDailyWindowOpen($now, $custom['timezone'], $custom['days'], $custom['open_time']);
        }
        if ($profile === '24_7') {
            return null;
        }
        $spec = self::resolveSpec($market, $profile);
        if ($spec['mode'] === 'continuous_week') {
            return self::findNextContinuousWeekOpen($now, $spec);
        }
        return self::findNextDailyWindowsOpen($now, $spec);
    }
}
