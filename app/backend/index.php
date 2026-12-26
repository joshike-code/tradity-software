<?php
// SoftWare repo: https://github.com/joshike-code/tradity-software
// Author: Joshike-code


// CORS headers - allow cross-origin requests
header("Access-Control-Allow-Origin:*");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

// Cache-Control headers - prevent browser caching of API responses
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error/server_errors.log');
error_reporting(E_ALL);

require_once __DIR__ . '/core/response.php';

// Global error handler
set_error_handler(function($severity, $message, $file, $line) {
    error_log("ERROR [$severity]: $message in $file on line $line");
    Response::error("A server error occurred.", 500);
});

// Global exception handler
set_exception_handler(function($exception) {
    error_log("UNCAUGHT EXCEPTION: " . $exception->getMessage() . " in " . $exception->getFile() . " on line " . $exception->getLine());
    Response::error("A server exception occurred.", 500);
});

$request = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if($method === 'OPTIONS') {
    http_response_code(200);
    exit;
}
if(preg_match('#/api/install/?$#', (string)$request)) {
    require 'routes/install.php';
    exit;
}

$keys = require __DIR__ . '/config/keys.php';
$host = $keys['system']['host_link'];

require_once __DIR__ . '/core/HookManager.php';
if ($request !== $host.'api/admin/extensions' && $request !== $host.'api/extensions/manifest') {
    HookManager::loadEnabledBackendExtensions();
}


switch($request) {

    case $host.'api/login':
        require 'routes/login.php';
        break;

    case $host.'api/platform':
        require 'routes/platform.php';
        break;

    case $host.'api/public/payment_methods':
        require 'routes/public/paymentMethods.php';
        break;

    case $host.'api/public/plans':
        require 'routes/public/plans.php';
        break;

    case $host.'api/public/office_locations':
        require 'routes/public/officeLocations.php';
        break;

    case $host.'api/public/support_contact':
        require 'routes/public/supportContact.php';
        break;

    case $host.'api/public/security_challenge':
        require 'routes/public/securityChallenge.php';
        break;

    case $host.'api/register':
        require 'routes/register.php';
        break;

    case $host.'api/social_auth':
        require 'routes/socialAuth.php';
        break;

    case $host.'api/user':
        require 'routes/user.php';
        break;

    case $host.'api/profile':
        require 'routes/profile.php';
        break;

    case $host.'api/credentials':
        require 'routes/credentials.php';
        break;

    case $host.'api/change_credential':
        require 'routes/credentialChange.php';
        break;

    case $host.'api/password':
        require 'routes/password.php';
        break;

    case $host.'api/passkeys':
        require 'routes/passkeys.php';
        break;

    case $host.'api/online_activity':
        require 'routes/onlineActivity.php';
        break;

    case $host.'api/forgot_password':
        require 'routes/forgotPassword.php';
        break;

    case $host.'api/trade_accounts':
        require 'routes/tradeAccounts.php';
        break;

    case $host.'api/trades':
        require 'routes/trades.php';
        break;

    case $host.'api/pending_trades':
        require 'routes/pendingTrades.php';
        break;

    case $host.'api/bot_trades':
        require 'routes/botTrades.php';
        break;

    case $host.'api/transactions':
        require 'routes/transactions.php';
        break;

    case $host.'api/activity':
        require 'routes/activity.php';
        break;

    case $host.'api/notifications':
        require 'routes/notifications.php';
        break;

    case $host.'api/pairs':
        require 'routes/pairs.php';
        break;

    case $host.'api/chart_data':
        require 'routes/chartData.php';
        break;

    case $host.'api/usd-exchange':
        require 'routes/exchange.php';
        break;

    case $host.'api/payment_wallets':
        require 'routes/paymentWallets.php';
        break;

    case $host.'api/bank_accounts':
        require 'routes/bankAccounts.php';
        break;

    case $host.'api/withdraw':
        require 'routes/withdraw.php';
        break;

    case $host.'api/transfer':
        require 'routes/transfer.php';
        break;

    case $host.'api/plans':
        require 'routes/plans.php';
        break;

    case $host.'api/options/statement':
        require 'routes/optionsStatement.php';
        break;

    case $host.'api/options/markets':
        require 'routes/optionsMarkets.php';
        break;

    case $host.'api/options/history':
        require 'routes/optionsHistory.php';
        break;

    case $host.'api/options/positions':
        require 'routes/optionsPositions.php';
        break;

    case $host.'api/options/buy':
        require 'routes/optionsBuy.php';
        break;

    case $host.'api/options/sell':
        require 'routes/optionsSell.php';
        break;

    case $host.'api/options/automation/status':
    case $host.'api/options/automation/start':
    case $host.'api/options/automation/pause':
    case $host.'api/options/automation/resume':
    case $host.'api/options/automation/stop':
        require 'routes/optionsAutomation.php';
        break;

    case $host.'api/cfds/markets':
        require 'routes/cfdsMarkets.php';
        break;

    case $host.'api/cfds/history':
        require 'routes/cfdsHistory.php';
        break;

    case $host.'api/cfds/positions':
        require 'routes/cfdsPositions.php';
        break;

    case $host.'api/cfds/order':
        require 'routes/cfdsOrder.php';
        break;

    case $host.'api/cfds/close':
        require 'routes/cfdsClose.php';
        break;

    case $host.'api/cfds/modify':
        require 'routes/cfdsModify.php';
        break;

    case $host.'api/cfds/cancel':
        require 'routes/cfdsCancel.php';
        break;

    case $host.'api/crypto-deposit-info':
        require 'routes/cryptoDepositInfo.php';
        break;

    case $host.'api/payment':
        require 'routes/payment.php';
        break;

    case $host.'api/upi-checkout':
        require 'routes/upiCheckout.php';
        break;

    case $host.'api/payment-verify':
        require 'routes/paymentVerify.php';
        break;

    case $host.'api/flutterwavewebhook':
        require 'routes/flutterwaveWebhook.php';
        break;

    case $host.'api/paystackwebhook':
    case $host.'api/webhook/paystack':
        require 'routes/paystackWebhook.php';
        break;

    case $host.'api/opaywebhook':
        require 'routes/opayWebhook.php';
        break;

    case $host.'api/safehavenwebhook':
        require 'routes/safehavenWebhook.php';
        break;

    case $host.'api/webhook/paypal':
    case $host.'api/paypalwebhook':
        require 'routes/paypalWebhook.php';
        break;

    case $host.'api/webhook/paymento':
        require 'routes/paymentoWebhook.php';
        break;

    case $host.'api/webhook/telegram':
        require 'routes/telegramWebhook.php';
        break;

    case $host.'api/webhook/stripe':
        require 'routes/stripeWebhook.php';
        break;

    case $host.'api/webhook/razorpay':
        require 'routes/razorpayWebhook.php';
        break;

    case $host.'api/webhook/skrill':
        require 'routes/skrillWebhook.php';
        break;

    case $host.'api/webhook/airtm':
        require 'routes/airtmWebhook.php';
        break;

    case $host.'api/webhook/neteller':
        require 'routes/netellerWebhook.php';
        break;

    case $host.'api/webhook/jeton':
        require 'routes/jetonWebhook.php';
        break;

    case $host.'api/config':
        require 'routes/config.php';
        break;

    case $host.'api/update':
        require 'routes/update.php';
        break;

    case $host.'api/websocket':
        require 'routes/websocket.php';
        break;

    case $host.'api/manage_server_for_demo':
        require 'routes/manageServerForDemo.php';
        break;

    case $host.'api/admin/manage_server':
        require 'routes/admin/manageServer.php';
        break;

    case $host.'api/admin/login_as_user':
        require 'routes/admin/loginAsUser.php';
        break;

    case $host.'api/admin/user':
        require 'routes/admin/user.php';
        break;

    case $host.'api/admin/trade_accounts':
        require 'routes/admin/tradeAccounts.php';
        break;

    case $host.'api/admin/profile':
        require 'routes/admin/profile.php';
        break;

    case $host.'api/admin/balance':
        require 'routes/admin/balance.php';
        break;

    case $host.'api/admin/pairs':
        require 'routes/admin/pairs.php';
        break;

    case $host.'api/admin/trades':
        require 'routes/admin/trades.php';
        break;

    case $host.'api/admin/bot_trades':
        require 'routes/admin/botTrades.php';
        break;

    case $host.'api/admin/trade_alter':
        require 'routes/admin/tradeAlter.php';
        break;

    case $host.'api/admin/payments':
        require 'routes/admin/payments.php';
        break;

    case $host.'api/admin/withdraw':
        require 'routes/admin/withdraw.php';
        break;

    case $host.'api/admin/deposit':
        require 'routes/admin/deposit.php';
        break;

    case $host.'api/admin/online_activity':
        require 'routes/admin/onlineActivity.php';
        break;

    case $host.'api/admin/payment_wallets':
        require 'routes/admin/paymentWallets.php';
        break;

    case $host.'api/admin/usd_payments':
        require 'routes/admin/usdPayments.php';
        break;

    case $host.'api/admin/bank_accounts':
        require 'routes/admin/bankAccounts.php';
        break;

    case $host.'api/admin/office_locations':
        require 'routes/admin/officeLocations.php';
        break;

    case $host.'api/admin/platform':
        require 'routes/admin/platform.php';
        break;

    case $host.'api/admin/kyc_config':
        require 'routes/admin/kycConfig.php';
        break;

    case $host.'api/admin/mail-manager':
        require 'routes/admin/mailManager.php';
        break;

    case $host.'api/admin/api-keys':
        require 'routes/admin/apiKeys.php';
        break;

    case $host.'api/admin/paymento':
        require 'routes/admin/paymento.php';
        break;

    case $host.'api/admin/telegram':
        require 'routes/admin/telegram.php';
        break;

    case $host.'api/admin/support-mail':
        require 'routes/admin/supportMail.php';
        break;

    case $host.'api/admin/plans':
        require 'routes/admin/plans.php';
        break;

    case $host.'api/admin/options/settings':
        require 'routes/admin/optionsSettings.php';
        break;

    case $host.'api/admin/options/markets':
        require 'routes/admin/optionsMarkets.php';
        break;

    case $host.'api/admin/options/contracts':
        require 'routes/admin/optionsContracts.php';
        break;

    case $host.'api/admin/options/statement':
        require 'routes/admin/optionsStatement.php';
        break;

    case $host.'api/admin/options/automations':
        require 'routes/admin/optionsAutomations.php';
        break;

    case $host.'api/admin/cfds/settings':
        require 'routes/admin/cfdsSettings.php';
        break;

    case $host.'api/admin/cfds/markets':
        require 'routes/admin/cfdsMarkets.php';
        break;

    case $host.'api/admin/cfds/positions':
        require 'routes/admin/cfdsPositions.php';
        break;

    case $host.'api/admin/cfds/alters':
        require 'routes/admin/cfdsAlters.php';
        break;

    case $host.'api/admin/account_trade_stats':
        require 'routes/admin/accountTradeStats.php';
        break;

    case $host.'api/admin/users/settings':
        require 'routes/admin/users/settings.php';
        break;

    // AI & CRM Routes
    case $host.'api/ai':
        require 'routes/ai.php';
        break;

    case $host.'api/crm':
        require 'routes/crm.php';
        break;

    case $host.'api/crm/track':
        require 'routes/crmTrack.php';
        break;

    case $host.'api/admin/crm':
        require 'routes/admin/crm.php';
        break;

    case $host.'api/admin/crm-360':
        require 'routes/admin/crm360.php';
        break;

    case $host.'api/admin/activity':
        require 'routes/admin/activity.php';
        break;

    case $host.'api/admin/user_stats':
        require 'routes/admin/userStats.php';
        break;

    case $host.'api/admin/trade_stats':
        require 'routes/admin/tradeStats.php';
        break;

    case $host.'api/admin/admin':
        require 'routes/admin/admin.php';
        break;

    case $host.'api/admin/permission':
        require 'routes/admin/permission.php';
        break;

    case $host.'api/admin/chat/personas':
        require 'routes/admin/chat.php';
        break;

    case $host.'api/chat/history':
        require 'routes/chat.php';
        break;

    case $host.'api/chat/guest':
        require 'routes/chat_guest.php';
        break;

    case $host.'api/chat/personas':
        require 'routes/chat_personas.php';
        break;

    case $host.'api/contact_us':
        require 'routes/contactUs.php';
        break;

    case $host.'api/log-client-error':
        require 'routes/logClientError.php';
        break;

    case $host.'api/admin/extensions':
        require 'routes/admin/extensions.php';
        break;

    case $host.'api/extensions/manifest':
        require 'routes/extensions.php';
        break;

    default:
        if (preg_match('#^' . preg_quote($host, '#') . 'api/ext/([a-z0-9_-]+)/([a-z0-9_-]+)$#i', $request, $extMatches)) {
            require_once __DIR__ . '/services/ExtensionService.php';
            ExtensionService::dispatchCustomEndpoint($extMatches[1], $extMatches[2]);
            break;
        }
        Response::error('Route not found', 404);
        break;
}

?>