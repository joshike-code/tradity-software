<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../utility/notify.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/WalletService.php';

class PaymentService
{
    public static function recordTransfer(
        int $user_id,
        string $service,
        string $direction,
        float $amount,
        string $tx_ref,
        string $description = '',
        ?mysqli $conn = null
    ): bool {
        $db = $conn ?: Database::getConnection();
        $method = ($direction === 'out') ? 'transfer_out' : 'transfer_in';
        $type   = ($direction === 'out') ? 'debit' : 'credit';
        $status = 'success';
        $date   = gmdate('Y-m-d H:i:s');

        $stmt = $db->prepare(
            "INSERT INTO payments (user_id, account, method, tx_ref, amount, amount_settled, type, status, description, date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("isssddssss", $user_id, $service, $method, $tx_ref, $amount, $amount, $type, $status, $description, $date);
        $ok = $stmt->execute();
        $stmt->close();

        if ($ok && class_exists('HookManager')) {
            HookManager::doAction('payment.recorded', [
                'user_id'     => $user_id,
                'service'     => $service,
                'direction'   => $direction,
                'amount'      => $amount,
                'tx_ref'      => $tx_ref,
                'description' => $description,
            ]);
        }

        return $ok;
    }

    public static function getUserPayments($user_id, $getResult = false)
    {
        $conn = Database::getConnection();

        $balance = WalletService::getBalance((int)$user_id);

        // Return central wallet + user historical payments ordered newest first
        $sql = "SELECT id, tx_ref, account, method, coin, network, amount, type, status, description, date FROM payments WHERE user_id = ? ORDER BY date DESC, id DESC";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            Response::error('Failed to get payments', 500);
        }

        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();

        $payments = [];
        while ($row = $result->fetch_assoc()) {
            $payments[] = $row;
        }

        $stmt->close();

        $response = [
            'balance' => (float)$balance,
            'wallet_balance' => (float)$balance,
            'payments' => $payments
        ];

        return $response;
    }

    public static function searchUserPayments($user_id, $searchTerm)
    {
        $conn = Database::getConnection();

        $likeTerm = "%" . $searchTerm . "%";

        $query = "
            SELECT tx_ref, order_ref, method, coin, stock, plan, amount, type, status, date
            FROM payments
            WHERE user_id = ?
            AND (
                tx_ref LIKE ? OR
                method LIKE ? OR
                status LIKE ?
            )
        ";

        $stmt = $conn->prepare($query);
        if (!$stmt) {
            // Response::error("Prepare failed: " . $conn->error, 500);
            return;
        }

        $stmt->bind_param("isss", $user_id, $likeTerm, $likeTerm, $likeTerm);
        $stmt->execute();

        $result = $stmt->get_result();
        $payments = [];

        while ($row = $result->fetch_assoc()) {
            $payments[] = $row;
        }

        Response::success($payments);
    }


    //Admin methods
    public static function getAllPayments() {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT 
                p.id AS payment_id, p.tx_ref, p.account, p.method, p.amount, p.type, p.status, p.description, p.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                payments p
            INNER JOIN 
                users u ON p.user_id = u.id
        WHERE p.method != 'bot_trade' AND p.method != 'order' ORDER BY p.date DESC, p.id DESC");
        $stmt->execute();
        $result = $stmt->get_result();
        $payments = [];
        
        while ($row = $result->fetch_assoc()) {
            $payments[] = $row;
        }

        // if (empty($payments)) {
        //     Response::error('No payments found', 404);     No need for error when fetching all
        // }

        // Total referral earnings
        $stmtTotal = $conn->query("SELECT COUNT(*) AS total_payments FROM payments WHERE method != 'bot_trade' AND method != 'order'");
        $total_payments_count = intval($stmtTotal->fetch_assoc()['total_payments']);

        Response::success([
            'total_payments'     => $payments,
            'total_payments_count' => $total_payments_count
        ]);
    }

    public static function getPaymentByID($id) {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT 
                p.id AS payment_id, p.tx_ref, p.account, p.method, p.coin, p.network, p.address, p.bank_name, p.account_number, p.upi_id, p.ifsc_code, p.branch, p.amount, p.type, p.status, p.description, p.proof, p.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                payments p
            INNER JOIN 
                users u ON p.user_id = u.id
        WHERE p.method != 'order' AND p.id = ?");
        $stmt->bind_param("s", $id);
        $stmt->execute();
        if (!$stmt) {
            // Not returning here .... remember to check when using to return error abeg (probably no result check)
            Response::error('Could not get payment', 500);
        }

        $result = $stmt->get_result()->fetch_assoc();

        if (!$result) {
            Response::error('Payment not found', 404);
        }

        return $result;
    }

    public static function getPendingDeposits() {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT 
                p.id AS payment_id, p.tx_ref, p.method, p.amount, p.coin, p.network, p.bank_name, p.account_number, p.upi_id, p.proof, p.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                payments p
            INNER JOIN 
                users u ON p.user_id = u.id
            WHERE (p.method = 'crypto' OR p.method = 'bank' OR p.method = 'upi' OR p.method = 'paymento') AND p.status = 'pending' AND p.type = 'credit'
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        $pending_deposits = [];

        while ($row = $result->fetch_assoc()) {
            $pending_deposits[] = $row;
        }

        // Total pending deposits count
        $stmtTotal = $conn->query("SELECT COUNT(*) AS pending_deposits_count FROM payments WHERE (method = 'crypto' OR method = 'bank' OR method = 'upi' OR method = 'paymento') AND status = 'pending' AND type = 'credit'");
        $pending_deposits_count = intval($stmtTotal->fetch_assoc()['pending_deposits_count']);

        Response::success([
            'pending_deposits'     => $pending_deposits,
            'pending_deposits_count' => $pending_deposits_count
        ]);
    }

    public static function deletePayment($id) {
        $conn = Database::getConnection();

        // Check if payment exists
        $stmt = $conn->prepare("SELECT id FROM payments WHERE id = ?");
        $stmt->bind_param("s", $id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();

        if (!$result) {
            Response::error('Payment not found', 404);
        }

        $stmt = $conn->prepare("DELETE FROM payments WHERE id = ?");
        $stmt->bind_param("s", $id);

        if ($stmt->execute()) {
            Response::success("Payment deleted successfully.");
        } else {
            Response::error("Failed to delete payment.", 500);
        }
    }

    public static function editPaymentRecord($id, $input)
    {
        $conn = Database::getConnection();

        $amount = $input['amount'];
        $date = gmdate('Y-m-d H:i:s', strtotime($input['date']));

        $paymentStmt = $conn->prepare("SELECT tx_ref FROM payments WHERE id = ?");
        $paymentStmt->bind_param("s", $id);
        $paymentStmt->execute();
        $paymentResult = $paymentStmt->get_result();
        if(!$paymentResult->fetch_assoc()) {
          Response::error('Payment data not found', 404);
        }


        $stmt = $conn->prepare("UPDATE payments SET date = ?, amount = ? WHERE id = ?");
        $stmt->bind_param("sds", $date, $amount, $id);

        if(!$stmt->execute()) {
          Response::error('Record update failed', 500);
        }

        $paymentData = self::getPaymentByID($id);
        Response::success($paymentData);
    }
    
    public static function searchPaymentsByRef($searchTerm)
    {

    $conn = Database::getConnection();

        $likeTerm = "%" . $searchTerm . "%";

        $query = "
            SELECT 
                p.id AS payment_id, p.tx_ref, p.account, p.method, p.amount, p.type, p.status, p.description, p.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                payments p
            INNER JOIN 
                users u ON p.user_id = u.id
            WHERE (
                p.tx_ref LIKE ? OR
                p.method LIKE ? OR
                p.account LIKE ? OR
                p.status LIKE ?
            )
            AND p.method != 'order'
        ";

        $stmt = $conn->prepare($query);
        if (!$stmt) {
            // Response::error("Prepare failed: " . $conn->error, 500);
            return;
        }

        $stmt->bind_param("ssss", $likeTerm, $likeTerm, $likeTerm, $likeTerm);
        $stmt->execute();

        $result = $stmt->get_result();
        $payments = [];

        while ($row = $result->fetch_assoc()) {
            $payments[] = $row;
        }

        Response::success($payments);
    }

    public static function saveProofFile($user_id, $fileData)
    {
        if (empty($fileData) || !is_string($fileData)) {
            return null;
        }

        // Check if base64 data URI format
        if (!preg_match('/^data:([^;]+);base64,(.+)$/', $fileData, $matches)) {
            return null;
        }

        $mimeType = strtolower(trim($matches[1]));
        $base64Data = $matches[2];

        $allowed_mime_types = [
            'image/jpeg' => 'jpg',
            'image/jpg'  => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf'
        ];

        if (!isset($allowed_mime_types[$mimeType])) {
            return null;
        }

        $extension = $allowed_mime_types[$mimeType];
        $fileContent = base64_decode($base64Data);
        if ($fileContent === false) {
            return null;
        }

        // Limit to 5MB
        if (strlen($fileContent) > 5 * 1024 * 1024) {
            return null;
        }

        $upload_dir = __DIR__ . '/../uploads/proofs/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $filename = 'proof_' . time() . '_' . $user_id . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        $file_path = $upload_dir . $filename;
        $relative_path = 'uploads/proofs/' . $filename;

        if (file_put_contents($file_path, $fileContent)) {
            return $relative_path;
        }

        return null;
    }
}



?>