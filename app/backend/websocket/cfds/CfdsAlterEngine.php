<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/CfdsAlterService.php';

class CfdsAlterEngine
{
    private $candleStore;

    /** @var array<string, array<int, array>> symbol => list of active/holding/reverting alter rows */
    private $altersBySymbol = [];

    /** @var array<string, float> alter_id => baseline live price recorded at activation (for live_overlay) */
    private $liveOriginByAlter = [];

    /** @var array<string, array{price:float, wick:float, lastMs:int, rng:int, regime:string, regimeEndsAtMs:int, phase:string}> */
    private $realisticState = [];

    public function __construct(CfdsCandleStore $candleStore)
    {
        $this->candleStore = $candleStore;
        $this->reloadFromDb();
    }

    public function reloadFromDb(): void
    {
        $rows = CfdsAlterService::getActiveAlters();
        $grouped = [];
        $activeIds = [];
        foreach ($rows as $row) {
            $sym = (string)$row['symbol'];
            if (!isset($grouped[$sym])) {
                $grouped[$sym] = [];
            }
            $grouped[$sym][] = $row;
            $aid = (string)$row['alter_id'];
            $activeIds[$aid] = true;
            if (!isset($this->liveOriginByAlter[$aid])) {
                $this->liveOriginByAlter[$aid] = (float)$row['start_price'];
            }
        }
        foreach (array_keys($this->realisticState) as $existingAid) {
            if (!isset($activeIds[$existingAid])) {
                unset($this->realisticState[$existingAid]);
            }
        }
        $this->altersBySymbol = $grouped;
    }

    public function getActiveAltersForSymbol(string $symbol): array
    {
        return $this->altersBySymbol[$symbol] ?? [];
    }

    public function hasActiveAlters(): bool
    {
        return !empty($this->altersBySymbol);
    }

    /**
     * Evaluate and step all active/holding/reverting alters for a symbol on a tick.
     * Records scoped altered candles when alter_chart is enabled, updates DB phase transitions,
     * and returns array of per-scope evaluated prices for connected clients and position monitor.
     *
     * @return array{
     *   byScopeKey: array<string, array{price:float, alterChart:bool, alter:array}>,
     *   positionsToClose: array<int, array{alter:array, closePrice:float}>
     * }
     */
    public function evaluateSymbolTick(
        string $symbol,
        float $liveMid,
        array $market,
        int $nowMs,
        bool $recordCandles = true,
        bool $readOnly = false
    ): array {
        $alters = $this->altersBySymbol[$symbol] ?? [];
        if (empty($alters)) {
            return ['byScopeKey' => [], 'positionsToClose' => []];
        }

        $digits = max(0, (int)($market['digits'] ?? 2));
        $pipSize = max(0.00001, (float)($market['pip_size'] ?? (1 / pow(10, $digits))));
        $marketVol = max($pipSize, (float)($market['volatility'] ?? $pipSize));

        $byScopeKey = [];
        $positionsToClose = [];
        $remaining = [];
        $conn = null;

        foreach ($alters as $alter) {
            $aid = (string)$alter['alter_id'];
            $phase = (string)$alter['phase'];
            $startPrice = (float)$alter['start_price'];
            $targetPrice = (float)$alter['target_price'];
            $durMs = max(1000, ((int)$alter['duration_sec']) * 1000);
            $holdMs = max(0, ((int)$alter['hold_sec']) * 1000);
            $revMs = max(1000, ((int)$alter['revert_sec']) * 1000);
            $curveStyle = (string)($alter['curve_style'] ?? 'realistic');
            $pullbackIntensity = (string)($alter['pullback_intensity'] ?? 'natural');
            $volScale = max(0.0, (float)($alter['volatility_scale'] ?? 1.0));
            $postAction = (string)($alter['post_action'] ?? 'hold_and_revert');
            $startedAtMs = (int)$alter['started_at_ms'];
            $changedAtMs = (int)($alter['phase_changed_at_ms'] ?? $startedAtMs);
            $seed = (int)($alter['seed'] ?? 12345);

            $evaluated = $liveMid;
            $phaseTransitioned = false;

            if ($phase === 'active') {
                $elapsed = max(0, $nowMs - $startedAtMs);
                $t = min(1.0, $elapsed / $durMs);
                if ($curveStyle === 'realistic') {
                    if ($t >= 1.0) {
                        $evaluated = $targetPrice;
                    } else {
                        $evaluated = $this->stepRealisticActive(
                            $aid,
                            $alter,
                            $t,
                            $elapsed,
                            $durMs,
                            $startPrice,
                            $targetPrice,
                            $marketVol,
                            $pipSize,
                            $volScale,
                            $pullbackIntensity,
                            $seed,
                            $nowMs,
                            $readOnly
                        );
                    }
                } else {
                    $evaluated = $this->computeCurvePrice(
                        $t,
                        $startPrice,
                        $targetPrice,
                        $liveMid,
                        $this->liveOriginByAlter[$aid] ?? $startPrice,
                        $curveStyle,
                        $marketVol * $volScale,
                        $seed,
                        $elapsed
                    );
                }

                if ($t >= 1.0) {
                    $evaluated = $targetPrice;
                    $phaseTransitioned = true;
                    if ($postAction === 'close_and_revert') {
                        $positionsToClose[] = ['alter' => $alter, 'closePrice' => $targetPrice];
                        $alter['phase'] = 'reverting';
                        $alter['phase_changed_at_ms'] = $nowMs;
                        $alter['revert_from_price'] = $targetPrice;
                    } elseif ($postAction === 'revert_immediately') {
                        $alter['phase'] = 'reverting';
                        $alter['phase_changed_at_ms'] = $nowMs;
                        $alter['revert_from_price'] = $targetPrice;
                    } else {
                        // hold_and_revert
                        $alter['phase'] = 'holding';
                        $alter['phase_changed_at_ms'] = $nowMs;
                    }
                }
            } elseif ($phase === 'holding') {
                $heldElapsed = max(0, $nowMs - $changedAtMs);
                if ($curveStyle === 'realistic') {
                    $evaluated = $this->stepRealisticHold(
                        $aid,
                        $alter,
                        $startPrice,
                        $targetPrice,
                        $marketVol,
                        $pipSize,
                        $volScale,
                        $pullbackIntensity,
                        $seed,
                        $nowMs,
                        $readOnly
                    );
                } else {
                    $breathAmp = ($curveStyle !== 'smooth' && $volScale > 0) ? ($marketVol * $volScale * 0.15) : 0.0;
                    $evaluated = $targetPrice + ($breathAmp * sin($heldElapsed / 2300.0 + ($seed % 37)));
                }

                if ($holdMs > 0 && $heldElapsed >= $holdMs) {
                    $phaseTransitioned = true;
                    $alter['phase'] = 'reverting';
                    $alter['phase_changed_at_ms'] = $nowMs;
                    $alter['revert_from_price'] = $evaluated;
                }
            } elseif ($phase === 'reverting') {
                $revElapsed = max(0, $nowMs - $changedAtMs);
                $rt = min(1.0, $revElapsed / $revMs);
                $fromPrice = (float)($alter['revert_from_price'] ?? $targetPrice);
                if ($curveStyle === 'realistic') {
                    if ($rt >= 1.0) {
                        $evaluated = $liveMid;
                    } else {
                        $evaluated = $this->stepRealisticRevert(
                            $aid,
                            $alter,
                            $rt,
                            $revElapsed,
                            $revMs,
                            $fromPrice,
                            $liveMid,
                            $marketVol,
                            $pipSize,
                            $volScale,
                            $pullbackIntensity,
                            $seed,
                            $nowMs,
                            $readOnly
                        );
                    }
                } else {
                    $eased = $this->smoothstep($rt);
                    $noise = ($curveStyle !== 'smooth' && $volScale > 0)
                        ? sin(M_PI * $rt) * ($marketVol * $volScale * 0.4) * sin($revElapsed / 1700.0 + ($seed % 29))
                        : 0.0;
                    $evaluated = $fromPrice + (($liveMid - $fromPrice) * $eased) + $noise;
                }

                if ($rt >= 1.0) {
                    $evaluated = $liveMid;
                    $phaseTransitioned = true;
                    $alter['phase'] = 'completed';
                    $alter['phase_changed_at_ms'] = $nowMs;
                }
            }

            $evaluated = round(max($pipSize, $evaluated), $digits);
            $alter['current_price'] = $evaluated;

            if ($phaseTransitioned && !$readOnly) {
                if ($conn === null) $conn = Database::ensureConnection();
                $this->persistAlterPhase($conn, $alter);
            }

            if (!$readOnly && ($alter['phase'] === 'completed' || $alter['phase'] === 'cancelled')) {
                unset($this->liveOriginByAlter[$aid], $this->realisticState[$aid]);
                continue;
            }

            $scopeKey = CfdsAlterService::scopeKeyForAlter($alter);
            $alterChart = !empty($alter['alter_chart']);
            if (!$readOnly && $recordCandles && $alterChart) {
                $this->candleStore->recordAlteredTick($scopeKey, $symbol, $evaluated, $nowMs, $digits);
            }

            $byScopeKey[$scopeKey] = [
                'price'      => $evaluated,
                'alterChart' => $alterChart,
                'alter'      => $alter,
            ];
            $remaining[] = $alter;
        }

        if (!$readOnly) {
            if (empty($remaining)) {
                unset($this->altersBySymbol[$symbol]);
            } else {
                $this->altersBySymbol[$symbol] = $remaining;
            }
        }

        return [
            'byScopeKey'       => $byScopeKey,
            'positionsToClose' => $positionsToClose,
        ];
    }

    /**
     * Resolve effective mid price for a connection or position given precomputed $byScopeKey.
     */
    public function resolveEffectiveMidForTarget(
        string $symbol,
        float $liveMid,
        ?string $accountHash,
        ?string $accountType,
        ?array $byScopeKey = null,
        ?string $positionId = null,
        bool $requireAlterChart = false
    ): float {
        if ($byScopeKey === null) {
            return $liveMid;
        }

        // Priority: specific position -> specific account -> all accounts of same type
        if ($positionId !== null && $positionId !== '' && isset($byScopeKey['pos:' . $positionId])) {
            $entry = $byScopeKey['pos:' . $positionId];
            if (!$requireAlterChart || !empty($entry['alterChart'])) {
                return (float)$entry['price'];
            }
        }
        if ($accountHash !== null && $accountHash !== '' && isset($byScopeKey['acc:' . $accountHash])) {
            $entry = $byScopeKey['acc:' . $accountHash];
            if (!$requireAlterChart || !empty($entry['alterChart'])) {
                return (float)$entry['price'];
            }
        }
        if ($accountType !== null && in_array($accountType, ['real', 'demo'], true) && isset($byScopeKey['all:' . $accountType])) {
            $entry = $byScopeKey['all:' . $accountType];
            if (!$requireAlterChart || !empty($entry['alterChart'])) {
                return (float)$entry['price'];
            }
        }

        // Check if this account owns any open position currently targeted with alterChart on this symbol
        if ($accountHash !== null && $accountHash !== '') {
            foreach ($byScopeKey as $sk => $entry) {
                if (strpos($sk, 'pos:') === 0 && (string)($entry['alter']['account'] ?? '') === $accountHash) {
                    if (!$requireAlterChart || !empty($entry['alterChart'])) {
                        return (float)$entry['price'];
                    }
                }
            }
        }

        return $liveMid;
    }

    public function getMatchingScopeKeysForConnection(string $symbol, ?string $accountHash, ?string $accountType): array
    {
        $alters = $this->altersBySymbol[$symbol] ?? [];
        if (empty($alters)) {
            return [];
        }
        $keys = [];
        foreach ($alters as $alter) {
            if (empty($alter['alter_chart'])) continue;
            $scope = (string)$alter['scope'];
            if ($scope === 'all_real' && $accountType === 'real') {
                $keys[] = 'all:real';
            } elseif ($scope === 'all_demo' && $accountType === 'demo') {
                $keys[] = 'all:demo';
            } elseif (($scope === 'account_real' || $scope === 'account_demo') && $accountHash && (string)$alter['account'] === $accountHash) {
                $keys[] = 'acc:' . $accountHash;
            } elseif ($scope === 'position' && $accountHash && (string)$alter['account'] === $accountHash) {
                $keys[] = 'pos:' . (string)$alter['position_id'];
            }
        }
        return array_values(array_unique($keys));
    }

    private function computeCurvePrice(
        float $t,
        float $start,
        float $target,
        float $liveMid,
        float $liveOrigin,
        string $curveStyle,
        float $volUnit,
        int $seed,
        int $elapsedMs
    ): float {
        $eased = $this->smoothstep($t);
        $base = $start + (($target - $start) * $eased);

        if ($curveStyle === 'smooth') {
            return $base;
        }

        if ($curveStyle === 'live_overlay') {
            $liveDelta = $liveMid - $liveOrigin;
            // Blend real market ticks with diminishing pull as price locks onto target
            return $base + ($liveDelta * (1.0 - (0.85 * $eased)));
        }

        // 'organic': Brownian-bridge harmonic oscillation pinned at t=0 and t=1
        $bridgeEnvelope = sin(M_PI * $t);
        $diff = abs($target - $start);
        $amplitude = max($volUnit * 2.2, $diff * 0.14 * max(0.25, min(2.0, $volUnit / max(1e-6, $diff * 0.02 + $volUnit))));
        $sec = $elapsedMs / 1000.0;
        $p1 = (($seed % 997) / 997.0) * 6.283;
        $p2 = (($seed % 503) / 503.0) * 6.283;
        $p3 = (($seed % 251) / 251.0) * 6.283;

        $wave = 0.55 * sin($sec * 0.35 + $p1)
              + 0.30 * sin($sec * 0.95 + $p2)
              + 0.15 * sin($sec * 2.15 + $p3);

        return $base + ($bridgeEnvelope * $amplitude * $wave);
    }

    private function getPullbackPreset(string $intensity): array
    {
        switch ($intensity) {
            case 'calm':
                return [
                    'impulseProb'      => 0.62,
                    'pullbackProb'     => 0.23,
                    'pullbackStrength' => 0.55,
                    'noiseMult'        => 0.72,
                    'wickProb'         => 0.13,
                    'wickMult'         => 1.55,
                    'minLegSec'        => 4.0,
                    'maxLegSec'        => 11.0,
                ];
            case 'choppy':
                return [
                    'impulseProb'      => 0.44,
                    'pullbackProb'     => 0.38,
                    'pullbackStrength' => 1.28,
                    'noiseMult'        => 1.45,
                    'wickProb'         => 0.26,
                    'wickMult'         => 2.85,
                    'minLegSec'        => 2.0,
                    'maxLegSec'        => 7.0,
                ];
            case 'natural':
            default:
                return [
                    'impulseProb'      => 0.52,
                    'pullbackProb'     => 0.30,
                    'pullbackStrength' => 0.88,
                    'noiseMult'        => 1.05,
                    'wickProb'         => 0.19,
                    'wickMult'         => 2.15,
                    'minLegSec'        => 3.0,
                    'maxLegSec'        => 9.0,
                ];
        }
    }

    private function nextUniform(int &$rng): float
    {
        $rng = (int)(($rng * 1103515245 + 12345) & 0x7fffffff);
        return max(0.00001, min(0.99999, ($rng % 100000) / 100000.0));
    }

    private function nextGaussian(int &$rng): float
    {
        $u1 = $this->nextUniform($rng);
        $u2 = $this->nextUniform($rng);
        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
        return max(-2.8, min(2.8, $z));
    }

    private function ensureRealisticState(string $aid, string $phase, float $initPrice, int $seed, int $nowMs): array
    {
        if (!isset($this->realisticState[$aid])) {
            $rngSeed = abs($seed) ?: 12345;
            if ($rngSeed <= 1) $rngSeed = 54321;
            $this->realisticState[$aid] = [
                'price'          => $initPrice,
                'wick'           => 0.0,
                'lastMs'         => $nowMs,
                'rng'            => $rngSeed,
                'regime'         => 'impulse',
                'regimeEndsAtMs' => $nowMs + 3500,
                'phase'          => $phase,
            ];
        } elseif ($this->realisticState[$aid]['phase'] !== $phase) {
            $this->realisticState[$aid]['phase'] = $phase;
            $this->realisticState[$aid]['wick'] = 0.0;
            $this->realisticState[$aid]['lastMs'] = $nowMs;
            $this->realisticState[$aid]['regime'] = $phase === 'holding' ? 'chop' : 'impulse';
            $this->realisticState[$aid]['regimeEndsAtMs'] = $nowMs + 2500;
            if ($phase === 'reverting') {
                $this->realisticState[$aid]['price'] = $initPrice;
            }
        }
        return $this->realisticState[$aid];
    }

    private function pickNextRegime(array $st, array $preset, float $t, float $progressFrac, float $durSec, int $nowMs): array
    {
        if ($nowMs < $st['regimeEndsAtMs']) {
            if ($t >= 0.86 && $st['regime'] !== 'impulse') {
                $st['regime'] = 'impulse';
                $st['regimeEndsAtMs'] = $nowMs + 5000;
            }
            return $st;
        }

        $minLeg = max(1.2, min($preset['minLegSec'], $durSec * 0.10));
        $maxLeg = max($minLeg + 0.5, min($preset['maxLegSec'], $durSec * 0.24));
        $rng = $st['rng'];
        $uDur = $this->nextUniform($rng);
        $legMs = (int)round(($minLeg + (($maxLeg - $minLeg) * $uDur)) * 1000.0);

        if ($t >= 0.86) {
            $nextRegime = 'impulse';
        } else {
            $u = $this->nextUniform($rng);
            if ($st['regime'] === 'pullback' || $progressFrac < ($t * 0.45)) {
                $nextRegime = ($u < 0.72) ? 'impulse' : 'chop';
            } else {
                if ($u < $preset['impulseProb']) {
                    $nextRegime = 'impulse';
                } elseif ($u < ($preset['impulseProb'] + $preset['pullbackProb'])) {
                    $nextRegime = 'pullback';
                } else {
                    $nextRegime = 'chop';
                }
            }
        }

        $st['rng'] = $rng;
        $st['regime'] = $nextRegime;
        $st['regimeEndsAtMs'] = $nowMs + $legMs;
        return $st;
    }

    private function stepRealisticActive(
        string $aid,
        array $alter,
        float $t,
        int $elapsedMs,
        int $durMs,
        float $start,
        float $target,
        float $marketVol,
        float $pipSize,
        float $volScale,
        string $pullbackIntensity,
        int $seed,
        int $nowMs,
        bool $readOnly
    ): float {
        $fallbackInit = isset($alter['current_price']) && (float)$alter['current_price'] > 0
            ? (float)$alter['current_price']
            : $start;
        if ($readOnly) {
            if (isset($this->realisticState[$aid])) {
                return max($pipSize, $this->realisticState[$aid]['price'] + $this->realisticState[$aid]['wick']);
            }
            return max($pipSize, $fallbackInit);
        }

        $st = $this->ensureRealisticState($aid, 'active', $fallbackInit, $seed, $nowMs);
        $preset = $this->getPullbackPreset($pullbackIntensity);

        $dir = ($target >= $start) ? 1.0 : -1.0;
        $totalDist = abs($target - $start);
        $durSec = max(3.0, $durMs / 1000.0);
        $dt = max(0.05, min(1.0, ($nowMs - $st['lastMs']) / 1000.0));
        $st['lastMs'] = $nowMs;

        $avgSpeed = $totalDist / $durSec;
        $volEff = ($volScale <= 0.0) ? 0.0 : max(0.2, min(5.0, $volScale));
        $sigmaSec = max($marketVol * 1.15, $avgSpeed * 1.65) * $preset['noiseMult'] * $volEff;

        $progressDist = ($st['price'] - $start) * $dir;
        $progressFrac = $totalDist > 0 ? ($progressDist / $totalDist) : $t;
        $st = $this->pickNextRegime($st, $preset, $t, $progressFrac, $durSec, $nowMs);

        $remSec = max(0.25, ($durMs - $elapsedMs) / 1000.0);
        $neededRate = ($target - $st['price']) / $remSec;

        if ($st['regime'] === 'impulse') {
            $drift = $neededRate * (1.25 + 0.45 * $t);
        } elseif ($st['regime'] === 'pullback' && $t < 0.85) {
            $pbRate = max(abs($neededRate) * $preset['pullbackStrength'], $sigmaSec * 0.42 * $preset['pullbackStrength']);
            $drift = -$dir * $pbRate * (1.0 - 0.65 * $t);
        } else {
            $drift = $neededRate * 0.15;
        }

        if ($t > 0.72) {
            $blend = $this->smoothstep(($t - 0.72) / 0.28);
            $drift = $drift + ((($neededRate * 1.12) - $drift) * $blend);
        }

        $rng = $st['rng'];
        $gauss = $this->nextGaussian($rng);
        $taper = sqrt(max(0.02, 1.0 - $t));
        $stepNoise = ($volEff > 0.0) ? ($gauss * $sigmaSec * sqrt($dt) * $taper) : 0.0;
        $st['price'] += ($drift * $dt) + $stepNoise;

        // Decaying transient intra-candle wicks
        $st['wick'] *= 0.35;
        if ($volEff > 0.0 && $this->nextUniform($rng) < ($preset['wickProb'] * ($dt / 0.20))) {
            $wickDir = ($this->nextUniform($rng) < 0.5) ? 1.0 : -1.0;
            $wickSize = $sigmaSec * sqrt($dt) * $preset['wickMult'] * $taper * (0.6 + 0.8 * $this->nextUniform($rng));
            $st['wick'] += ($wickDir * $wickSize);
        }
        $st['rng'] = $rng;

        // Strict No-Premature-Target-Touch guard while t < 1.0
        $guardBuf = max($pipSize, min($totalDist * 0.015, $sigmaSec * 0.15) * (1.0 - 0.85 * $t));
        $evaluated = $st['price'] + $st['wick'];

        if ($totalDist > $pipSize * 2) {
            $maxReverse = max($totalDist * 0.35, $sigmaSec * 4.0);
            if ($dir > 0) {
                $floor = max($pipSize, $start - $maxReverse);
                $cap = max($floor, $target - $guardBuf);
                $st['price'] = max($floor, min($st['price'], $cap));
                $evaluated = max($floor, min($evaluated, $cap));
                $st['wick'] = $evaluated - $st['price'];
            } else {
                $ceil = $start + $maxReverse;
                $floorCap = min($ceil, $target + $guardBuf);
                $st['price'] = min($ceil, max($st['price'], $floorCap));
                $evaluated = min($ceil, max($evaluated, $floorCap));
                $st['wick'] = $evaluated - $st['price'];
            }
        }

        $this->realisticState[$aid] = $st;
        return max($pipSize, $evaluated);
    }

    private function stepRealisticHold(
        string $aid,
        array $alter,
        float $start,
        float $target,
        float $marketVol,
        float $pipSize,
        float $volScale,
        string $pullbackIntensity,
        int $seed,
        int $nowMs,
        bool $readOnly
    ): float {
        if ($readOnly) {
            if (isset($this->realisticState[$aid])) {
                return max($pipSize, $this->realisticState[$aid]['price'] + $this->realisticState[$aid]['wick']);
            }
            return max($pipSize, (float)($alter['current_price'] ?? $target));
        }

        $st = $this->ensureRealisticState($aid, 'holding', $target, $seed, $nowMs);
        $preset = $this->getPullbackPreset($pullbackIntensity);
        $dt = max(0.05, min(1.0, ($nowMs - $st['lastMs']) / 1000.0));
        $st['lastMs'] = $nowMs;

        $volEff = ($volScale <= 0.0) ? 0.0 : max(0.2, min(5.0, $volScale));
        $totalDist = abs($target - $start);
        $holdSigma = max($marketVol * 0.9, $totalDist * 0.03) * $preset['noiseMult'] * $volEff;

        if ($volEff <= 0.0) {
            $st['price'] = $target;
            $st['wick'] = 0.0;
            $this->realisticState[$aid] = $st;
            return max($pipSize, $target);
        }

        $rng = $st['rng'];
        $gauss = $this->nextGaussian($rng);
        $pull = ($target - $st['price']) * 0.70 * $dt;
        $st['price'] += $pull + ($gauss * $holdSigma * sqrt($dt));

        $st['wick'] *= 0.35;
        if ($this->nextUniform($rng) < ($preset['wickProb'] * 0.75 * ($dt / 0.20))) {
            $wickDir = ($this->nextUniform($rng) < 0.5) ? 1.0 : -1.0;
            $st['wick'] += $wickDir * $holdSigma * sqrt($dt) * ($preset['wickMult'] * 0.55) * (0.5 + 0.7 * $this->nextUniform($rng));
        }
        $st['rng'] = $rng;

        $band = max($pipSize * 4.0, $holdSigma * 2.5);
        $st['price'] = max($target - $band, min($target + $band, $st['price']));
        $evaluated = max($target - $band, min($target + $band, $st['price'] + $st['wick']));
        $st['wick'] = $evaluated - $st['price'];

        $this->realisticState[$aid] = $st;
        return max($pipSize, $evaluated);
    }

    private function stepRealisticRevert(
        string $aid,
        array $alter,
        float $rt,
        int $revElapsedMs,
        int $revMs,
        float $fromPrice,
        float $liveMid,
        float $marketVol,
        float $pipSize,
        float $volScale,
        string $pullbackIntensity,
        int $seed,
        int $nowMs,
        bool $readOnly
    ): float {
        if ($readOnly) {
            if (isset($this->realisticState[$aid])) {
                return max($pipSize, $this->realisticState[$aid]['price'] + $this->realisticState[$aid]['wick']);
            }
            return max($pipSize, (float)($alter['current_price'] ?? $fromPrice));
        }

        $st = $this->ensureRealisticState($aid, 'reverting', $fromPrice, $seed, $nowMs);
        $preset = $this->getPullbackPreset($pullbackIntensity);

        $dir = ($liveMid >= $fromPrice) ? 1.0 : -1.0;
        $totalDist = abs($liveMid - $fromPrice);
        $revSec = max(1.0, $revMs / 1000.0);
        $dt = max(0.05, min(1.0, ($nowMs - $st['lastMs']) / 1000.0));
        $st['lastMs'] = $nowMs;

        $avgSpeed = $totalDist / $revSec;
        $volEff = ($volScale <= 0.0) ? 0.0 : max(0.2, min(5.0, $volScale));
        $sigmaSec = max($marketVol * 1.1, $avgSpeed * 1.45) * $preset['noiseMult'] * $volEff;

        $progressDist = ($st['price'] - $fromPrice) * $dir;
        $progressFrac = $totalDist > 0 ? ($progressDist / $totalDist) : $rt;
        $st = $this->pickNextRegime($st, $preset, $rt, $progressFrac, $revSec, $nowMs);

        $remSec = max(0.20, ($revMs - $revElapsedMs) / 1000.0);
        $neededRate = ($liveMid - $st['price']) / $remSec;

        if ($st['regime'] === 'impulse') {
            $drift = $neededRate * (1.20 + 0.45 * $rt);
        } elseif ($st['regime'] === 'pullback' && $rt < 0.80) {
            $pbRate = max(abs($neededRate) * ($preset['pullbackStrength'] * 0.85), $sigmaSec * 0.35 * $preset['pullbackStrength']);
            $drift = -$dir * $pbRate * (1.0 - 0.70 * $rt);
        } else {
            $drift = $neededRate * 0.25;
        }

        if ($rt > 0.70) {
            $blend = $this->smoothstep(($rt - 0.70) / 0.30);
            $drift = $drift + ((($neededRate * 1.15) - $drift) * $blend);
        }

        $rng = $st['rng'];
        $gauss = $this->nextGaussian($rng);
        $taper = sqrt(max(0.01, 1.0 - $rt));
        $stepNoise = ($volEff > 0.0) ? ($gauss * $sigmaSec * sqrt($dt) * $taper) : 0.0;
        $st['price'] += ($drift * $dt) + $stepNoise;

        $st['wick'] *= 0.35;
        if ($volEff > 0.0 && $this->nextUniform($rng) < ($preset['wickProb'] * 0.85 * ($dt / 0.20))) {
            $wickDir = ($this->nextUniform($rng) < 0.5) ? 1.0 : -1.0;
            $st['wick'] += $wickDir * $sigmaSec * sqrt($dt) * ($preset['wickMult'] * 0.85) * $taper * (0.55 + 0.75 * $this->nextUniform($rng));
        }
        $st['rng'] = $rng;

        $evaluated = $st['price'] + $st['wick'];
        $this->realisticState[$aid] = $st;
        return max($pipSize, $evaluated);
    }

    private function smoothstep(float $t): float
    {
        $x = max(0.0, min(1.0, $t));
        return $x * $x * (3.0 - 2.0 * $x);
    }

    private function persistAlterPhase(mysqli $conn, array $alter): void
    {
        $phase = (string)$alter['phase'];
        $changedMs = (int)($alter['phase_changed_at_ms'] ?? round(microtime(true) * 1000));
        $revFrom = isset($alter['revert_from_price']) ? (float)$alter['revert_from_price'] : null;
        $cur = (float)($alter['current_price'] ?? $alter['target_price']);
        $aid = (string)$alter['alter_id'];

        if ($phase === 'completed') {
            $completedAt = gmdate('Y-m-d H:i:s');
            $stmt = $conn->prepare(
                "UPDATE cfds_alters SET phase = 'completed', phase_changed_at_ms = ?, current_price = ?, completed_at = ? WHERE alter_id = ?"
            );
            if ($stmt) {
                $stmt->bind_param("idss", $changedMs, $cur, $completedAt, $aid);
                $stmt->execute();
                $stmt->close();
            }
            return;
        }

        $stmt = $conn->prepare(
            "UPDATE cfds_alters SET phase = ?, phase_changed_at_ms = ?, revert_from_price = ?, current_price = ? WHERE alter_id = ?"
        );
        if ($stmt) {
            $stmt->bind_param("sidds", $phase, $changedMs, $revFrom, $cur, $aid);
            $stmt->execute();
            $stmt->close();
        }
    }
}
