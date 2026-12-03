<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class OptionsStatementService
{
    public static function createEntry(
        int $user_id,
        string $account_hash,
        string $ref_id,
        string $type,
        float $amount,
        float $balance,
        ?string $market_name = null,
        ?string $market_type = null,
        ?mysqli $conn = null
    ): bool {
        $db = $conn ?: Database::ensureConnection();
        $date = gmdate('Y-m-d H:i:s');

        $stmt = $db->prepare(
            "INSERT INTO options_transactions (user_id, account, ref_id, type, market_name, market_type, amount, balance, date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param(
            "isssssdds",
            $user_id,
            $account_hash,
            $ref_id,
            $type,
            $market_name,
            $market_type,
            $amount,
            $balance,
            $date
        );

        $ok = $stmt->execute();
        $stmt->close();

        return $ok;
    }

    public static function resolveTargetAccountHash(int $user_id, ?string $accountFilter = null): ?string
    {
        $conn = Database::ensureConnection();
        $filter = $accountFilter !== null ? trim($accountFilter) : '';
        $filterLower = strtolower($filter);

        if (in_array($filterLower, ['plan', 'basic', 'premium', 'vip'], true) || stripos($filter, 'PLN') === 0) {
            require_once __DIR__ . '/OptionsTradeService.php';
            $planAcc = OptionsTradeService::resolveUserPlanAccount($conn, $user_id, $filter);
            return $planAcc ? (string)$planAcc['id_hash'] : null;
        }

        if ($filter === 'real' || $filter === 'demo') {
            $stmt = $conn->prepare(
                "SELECT id_hash FROM accounts WHERE user_id = ? AND service = 'options' AND type = ? ORDER BY date DESC LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param("is", $user_id, $filter);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) {
                    return (string)$row['id_hash'];
                }
            }
            return null;
        }

        if ($filter !== '') {
            $stmt = $conn->prepare(
                "SELECT id_hash FROM accounts WHERE user_id = ? AND id_hash = ? AND service = 'options' LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param("is", $user_id, $filter);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) {
                    return (string)$row['id_hash'];
                }
            }
            return null;
        }

        $targetHash = null;
        $uStmt = $conn->prepare("SELECT current_options_account FROM users WHERE id = ? LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("i", $user_id);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
            if ($uRow && !empty($uRow['current_options_account'])) {
                $targetHash = (string)$uRow['current_options_account'];
            }
        }

        if ($targetHash) {
            if (stripos($targetHash, 'PLN') === 0) {
                require_once __DIR__ . '/OptionsTradeService.php';
                $planAcc = OptionsTradeService::resolveUserPlanAccount($conn, $user_id, $targetHash);
                if ($planAcc) {
                    return (string)$planAcc['id_hash'];
                }
                $targetHash = null;
            }
        }

        if (!$targetHash) {
            $fallbackStmt = $conn->prepare(
                "SELECT id_hash FROM accounts WHERE user_id = ? AND service = 'options' ORDER BY FIELD(type, 'real', 'demo'), date DESC LIMIT 1"
            );
            if ($fallbackStmt) {
                $fallbackStmt->bind_param("i", $user_id);
                $fallbackStmt->execute();
                $fRow = $fallbackStmt->get_result()->fetch_assoc();
                $fallbackStmt->close();
                if ($fRow) {
                    $targetHash = (string)$fRow['id_hash'];
                }
            }
        }

        return $targetHash;
    }

    public static function getUserStatement(int $user_id, ?string $accountFilter = null, array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $targetHash = self::resolveTargetAccountHash($user_id, $accountFilter);

        if (!$targetHash) {
            return [
                'account'   => null,
                'statement' => [],
                'hasMore'   => false,
            ];
        }

        $where = "user_id = ? AND account = ?";
        $types = "is";
        $params = [$user_id, $targetHash];

        $txType = strtolower(trim((string)($filters['type'] ?? 'all')));
        if ($txType !== '' && $txType !== 'all') {
            $map = [
                'buy'        => 'Buy',
                'sell'       => 'Sell',
                'deposit'    => 'Deposit',
                'withdrawal' => 'Withdrawal',
            ];
            if (isset($map[$txType])) {
                $where .= " AND type = ?";
                $types .= "s";
                $params[] = $map[$txType];
            }
        }

        if (!empty($filters['from'])) {
            $from = trim((string)$filters['from']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                $from .= ' 00:00:00';
            }
            $where .= " AND date >= ?";
            $types .= "s";
            $params[] = $from;
        }

        if (!empty($filters['to'])) {
            $to = trim((string)$filters['to']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                $to .= ' 23:59:59';
            }
            $where .= " AND date <= ?";
            $types .= "s";
            $params[] = $to;
        }

        $limit = isset($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 250;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
        $fetchLimit = $limit + 1;

        $sql = "SELECT id, account, ref_id, type, market_name, market_type, amount, balance, date
                FROM options_transactions
                WHERE {$where}
                ORDER BY date DESC, id DESC
                LIMIT {$fetchLimit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [
                'account'   => $targetHash,
                'statement' => [],
                'hasMore'   => false,
            ];
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        $statement = [];
        $count = 0;
        $hasMore = false;
        while ($row = $res->fetch_assoc()) {
            $count++;
            if ($count > $limit) {
                $hasMore = true;
                break;
            }
            $statement[] = [
                'id'         => (int)$row['id'],
                'refId'      => (string)$row['ref_id'],
                'account'    => (string)$row['account'],
                'type'       => (string)$row['type'],
                'name'       => $row['market_name'] ?? '',
                'marketType' => $row['market_type'] ?? '',
                'amount'     => round((float)$row['amount'], 2),
                'balance'    => round((float)$row['balance'], 2),
                'date'       => str_replace(' ', 'T', (string)$row['date']) . 'Z',
            ];
        }
        $stmt->close();

        return [
            'account'   => $targetHash,
            'statement' => $statement,
            'hasMore'   => $hasMore,
        ];
    }
}
