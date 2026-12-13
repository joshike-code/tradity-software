<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../services/TransactionService.php';

class WalletService
{
    public static function getBalance(int $user_id): float
    {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return 0.0;
        }
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? round((float)$row['wallet_balance'], 2) : 0.0;
    }

    /**
     * Atomically credit user's central wallet (uses caller transaction if $inTransaction = true).
     */
    public static function credit(
        int $user_id,
        float $amount,
        string $ref,
        string $trx = 'deposit',
        bool $inTransaction = false,
        bool $logTransaction = false
    ): float {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Credit amount must be positive.');
        }

        $conn = Database::getConnection();
        $startedTx = false;
        if (!$inTransaction) {
            $conn->begin_transaction();
            $startedTx = true;
        }

        try {
            $lockStmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            if (!$lockStmt) {
                throw new \RuntimeException('Failed to lock user wallet.');
            }
            $lockStmt->bind_param("i", $user_id);
            $lockStmt->execute();
            $row = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$row) {
                throw new \RuntimeException('User not found.');
            }

            $currentBalance = (float)$row['wallet_balance'];
            $newBalance = round($currentBalance + $amount, 2);

            $isDepositCredit = ($trx === 'deposit' && substr($ref, -7) !== '_refund');
            if ($isDepositCredit) {
                $updStmt = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance + ?, first_deposit = 'yes' WHERE id = ?");
            } else {
                $updStmt = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?");
            }
            if (!$updStmt) {
                throw new \RuntimeException('Failed to update user wallet.');
            }
            $updStmt->bind_param("di", $amount, $user_id);
            if (!$updStmt->execute()) {
                $updStmt->close();
                throw new \RuntimeException('Wallet credit failed.');
            }
            $updStmt->close();

            if ($logTransaction) {
                TransactionService::createTransaction(
                    $user_id,
                    'wallet',
                    'wallet',
                    $trx,
                    $ref,
                    "+" . number_format($amount, 2, '.', ''),
                    $newBalance
                );
            }

            if ($startedTx) {
                $conn->commit();
            }

            if (class_exists('HookManager')) {
                HookManager::doAction('wallet.credited', [
                    'user_id'     => $user_id,
                    'amount'      => $amount,
                    'ref'         => $ref,
                    'trx'         => $trx,
                    'new_balance' => $newBalance,
                ]);
            }

            return $newBalance;
        } catch (\Throwable $e) {
            if ($startedTx) {
                $conn->rollback();
            }
            throw $e;
        }
    }

    /**
     * Atomically debit user's central wallet (uses caller transaction if $inTransaction = true).
     * Throws RuntimeException('INSUFFICIENT_BALANCE', 402) if funds are insufficient.
     */
    public static function debit(
        int $user_id,
        float $amount,
        string $ref,
        string $trx = 'withdraw',
        bool $inTransaction = false,
        bool $logTransaction = false
    ): float {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Debit amount must be positive.');
        }

        $conn = Database::getConnection();
        $startedTx = false;
        if (!$inTransaction) {
            $conn->begin_transaction();
            $startedTx = true;
        }

        try {
            $lockStmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            if (!$lockStmt) {
                throw new \RuntimeException('Failed to lock user wallet.');
            }
            $lockStmt->bind_param("i", $user_id);
            $lockStmt->execute();
            $row = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$row) {
                throw new \RuntimeException('User not found.');
            }

            $currentBalance = (float)$row['wallet_balance'];
            if ($currentBalance < $amount) {
                throw new \RuntimeException('INSUFFICIENT_BALANCE', 402);
            }

            $newBalance = round($currentBalance - $amount, 2);

            $updStmt = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?");
            if (!$updStmt) {
                throw new \RuntimeException('Failed to update user wallet.');
            }
            $updStmt->bind_param("di", $amount, $user_id);
            if (!$updStmt->execute()) {
                $updStmt->close();
                throw new \RuntimeException('Wallet debit failed.');
            }
            $updStmt->close();

            if ($logTransaction) {
                TransactionService::createTransaction(
                    $user_id,
                    'wallet',
                    'wallet',
                    $trx,
                    $ref,
                    "-" . number_format($amount, 2, '.', ''),
                    $newBalance
                );
            }

            if ($startedTx) {
                $conn->commit();
            }

            if (class_exists('HookManager')) {
                HookManager::doAction('wallet.debited', [
                    'user_id'     => $user_id,
                    'amount'      => $amount,
                    'ref'         => $ref,
                    'trx'         => $trx,
                    'new_balance' => $newBalance,
                ]);
            }

            return $newBalance;
        } catch (\Throwable $e) {
            if ($startedTx) {
                $conn->rollback();
            }
            throw $e;
        }
    }
}
