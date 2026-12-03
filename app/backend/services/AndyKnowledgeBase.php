<?php
/**
 * AndyKnowledgeBase.php
 * Single source of truth for Andy AI's v2 platform knowledge, allowlisted navigation routes,
 * and live diagnostic card generation.
 */

class AndyKnowledgeBase {

    public static function getAllowedRoutes(bool $isGuest = false, bool $cfdsEnabled = false): array {
        if ($isGuest) {
            return [
                'login'          => 'Sign in to your account',
                'login-password' => 'Sign in with password, OTP, or passkey',
                'register'       => 'Create a new account',
                'register-email' => 'Register with your email address',
                'verify'         => 'Verify email with 6-digit code',
            ];
        }

        $routes = [
            'home'                      => 'Dashboard Home',
            'portfolio'                 => 'Unified Wallet & Portfolio Overview',
            'options'                   => 'Options Trading Hub',
            'options-trade'             => 'Options Trading Terminal',
            'automate'                  => 'Options Automation Bot',
            'positions'                 => 'Open Options Positions',
            'reports'                   => 'Options Reports',
            'reports?tab=positions'     => 'Open Options Positions Report',
            'reports?tab=profit'        => 'Options Profit Table',
            'reports?tab=statement'     => 'Options Account Statement',
            'free-plan'                 => 'Free Plan Details',
            'basic-plan'                => 'Basic Automation Plan',
            'premium-plan'              => 'Premium Automation Plan',
            'vip-plan'                  => 'VIP Automation Plan',
            'deposit-usd'               => 'Deposit USD (Bank, Card & E-Wallets)',
            'select-crypto?action=deposit'  => 'Deposit Crypto',
            'withdraw-usd'              => 'Withdraw USD',
            'select-crypto?action=withdraw' => 'Withdraw Crypto',
            'transfer'                  => 'Internal Funds Transfer (Wallet <-> Accounts & Plans)',
            'kyc'                       => 'Basic KYC Onboarding Wizard',
            'proof-of-identity'         => 'Proof of Identity (ID & Selfie)',
            'proof-of-address'          => 'Proof of Address (Location Verification)',
            'financial-assessment'      => 'Financial Assessment Questionnaire',
            'tax-info'                  => 'Tax Information (TIN)',
            'personal-details'          => 'Personal Details',
            'home-address'              => 'Home Address Details',
            'additional-info'           => 'Additional Profile Information',
            'profile'                   => 'Profile & Account Settings',
            'phone-number'              => 'Phone Number Management',
            'passkeys'                  => 'Passkeys & Biometric Login',
            'language'                  => 'App Language Settings',
            'two-factor-auth'           => 'Two-Factor Authentication',
            'change-password'           => 'Change Password',
            'change-mail'               => 'Change Email Address',
            'close-account'             => 'Close Account',
            'unified-wallet'            => 'About Unified Central Wallet',
            'simplified-transfers'      => 'About Simplified Internal Transfers',
            'new'                       => "What's New in V2",
            'mobile-app'                => 'Mobile App Guide',
        ];

        if ($cfdsEnabled) {
            $routes['cfds'] = 'CFDs (Legacy v1 Account Hub)';
        }

        return $routes;
    }

    public static function getPublicGuestKnowledge(string $platformName = 'Traditi', bool $cfdsEnabled = false): string {
        $cfdOverviewLine = $cfdsEnabled
            ? "\n  4. CFDs (Legacy v1): Still accessible under CFDs for legacy traders, though CFDs are being phased out in upcoming v2 releases in favor of Options Trading and Automated Plans."
            : "\n- IMPORTANT FEATURE AVAILABILITY RULE: {$platformName} does NOT offer CFDs trading at all — CFDs do not exist on this platform. If anyone asks about CFDs, explicitly tell them that {$platformName} does not have a CFDs feature and guide them to **Options Trading** and **Automated Trading Plans** instead.";

        return <<<KNOWLEDGE
PLATFORM OVERVIEW ({$platformName} v2):
- {$platformName} is a modern trading & automated investment platform featuring:
  1. Central Unified USD Wallet: Deposit via USD methods (Bank Transfer, Cards, PayPal, UPI, Skrill, Neteller, Jeton, AirTM, Paystack, POL, etc.) or 12 Cryptocurrencies (USDT, USDC, BTC, ETH, LTC, SOL, TRX, BNB, DOGE, ADA, AVAX, POL). All withdrawals come from the Central Wallet and require admin approval.
  2. Options Trading (Flagship v2): Rise/Fall options across Derived Volatility Indices (10/15/30/50/75 1s and 25/50/75/100), Derived Forex Baskets, Major & Minor Forex pairs, US/Asia/EU Stock Indices, and Commodities (Metals). Supports ticks/seconds/minutes/hours, Allow Equals, Early Sell, Real, Demo, and Plan accounts.
  3. Automated Trading Plans: Free (manual only), Basic (\$200 min, bot cap \$100), Premium (\$3,000 min, bot cap \$1,000), VIP (\$10,000 min, bot cap \$5,000), 30-day cycles with AI volatility automation on Options.{$cfdOverviewLine}

AUTH & REGISTRATION FLOW:
- Register (`/register` -> `/register-email` -> `/verify?from=register` -> `/new-password`): Select Country/Region, enter Email (or Google/Facebook/Apple Social Sign-up), confirm 6-digit email OTP, then set password.
- Login (`/login` -> `/login-password`): Enter Email -> Password, OR click "Try another verification method" to sign in using "Get a one-time code" (6-digit email OTP) or "Log in with Passkey" (biometric/WebAuthn).
- IMPORTANT FORGOT PASSWORD RULE: There is NO standalone "Forgot password" form on `/login` in v2. If a visitor forgot their password, instruct them to enter their email on `/login`, continue to `/login-password`, click "Try another verification method" -> "Get a one-time code" (email OTP), log in, and then update their password under Profile -> Change password.
- Strictly refuse to guess or reveal any private account data when user is logged out. Invite them to log in for tailored help or provide their name & email so a human specialist can follow up.
KNOWLEDGE;
    }

    public static function getFullAppKnowledge(string $platformName = 'Traditi', array $plansFromDb = [], bool $cfdsEnabled = false): string {
        $planSummaryLines = [];
        if (!empty($plansFromDb)) {
            foreach ($plansFromDb as $pl) {
                $slug = strtoupper((string)($pl['slug'] ?? ''));
                $min = number_format((float)($pl['min_amount'] ?? 0), 0);
                $days = (int)($pl['duration_days'] ?? 30);
                $pmin = $pl['daily_profit_min'] ?? 0;
                $pmax = $pl['daily_profit_max'] ?? 0;
                $auto = !empty($pl['ai_auto_trading']) ? 'Auto Bot Enabled' : 'Manual Trading Only';
                $planSummaryLines[] = "  * {$pl['name']} (`{$pl['slug']}-plan`): Min \${$min}, {$days} days, est. {$pmin}%-{$pmax}% daily, {$auto}";
            }
        }
        $dynamicPlansBlock = !empty($planSummaryLines)
            ? implode("\n", $planSummaryLines)
            : "  * Free (`free-plan`): Manual only (\$1 min)\n  * Basic (`basic-plan`): \$200 min, \$100 bot max stake, 30 days\n  * Premium (`premium-plan`): \$3,000 min, \$1,000 bot max stake, 30 days\n  * VIP (`vip-plan`): \$10,000 min, \$5,000 bot max stake, 30 days";

        $withdrawAccountList = $cfdsEnabled
            ? "Options Real, CFDs Real, or an expired Plan"
            : "Options Real or an expired Plan";
        $transferTargetsList = $cfdsEnabled
            ? "`wallet` and `options`, `cfds`, `basic`, `premium`, or `vip`"
            : "`wallet` and `options`, `basic`, `premium`, or `vip`";

        $section5 = $cfdsEnabled
            ? <<<CFDSEC
5. CFDs (LEGACY V1 FEATURE BEING PHASED OUT):
- `/cfds` displays `CFDs | Standard` which redirects into the legacy v1 `/trade` terminal.
- Answer CFD balance/transfer/close-position questions accurately, AND politely educate users that CFDs are a legacy v1 feature slated to be phased out in later v2 versions—encouraging them to try **Options Trading** (`/options-trade`) and **Automated Plans** (`/automate`) for modern charts, faster execution, and AI automation.
CFDSEC
            : <<<NOCFDSEC
5. NO CFDs FEATURE ON PLATFORM:
- {$platformName} does NOT have a CFDs feature at all — CFDs trading does not exist on this platform.
- Never mention CFD accounts, legacy CFD terminals, or any CFD route as available features. If a user explicitly asks about CFDs, clearly tell them that CFDs do not exist on {$platformName} and guide them to **Options Trading** (`/options-trade`) and **Automated Plans** (`/automate`) instead.
NOCFDSEC;

        return <<<KNOWLEDGE
COMPLETE {$platformName} V2 PLATFORM KNOWLEDGE BASE:

1. KYC & VERIFICATION SYSTEM:
- Basic KYC (`/kyc` 6-step wizard): `personal-details` -> `verify-contact` (phone) -> `poi` (optional skip "Do it later" in wizard) -> `poa` / `poa-manual` -> `account-opening-reason` -> `terms-of-use`.
- CRITICAL PROFILE RULE: On `/profile`, the **Verification** (`proof-of-identity`, `proof-of-address`) and **Assessment** (`financial-assessment`) sections remain **hidden** until Basic KYC is completed!
- Full KYC Milestones:
  a) Basic KYC completed
  b) Proof of Identity (`/proof-of-identity`): Country + ID type (Passport, Driver's Licence, or National Identity Number / NIN Slip) -> camera capture & selfie via AiPrise. Once POI is `verified`, `/personal-details` locks from editing (users must ask Support to edit).
  c) Proof of Address (`/proof-of-address`): Uses GPS location verification on Profile (manual entry is only shown inside `/kyc`). Once POA is `verified`, `/home-address` locks from editing.
  d) Financial Assessment (`/financial-assessment`): 8-step suitability questionnaire.
  e) Tax Information (`/tax-info`): Required if `tax_info_required` is flagged by compliance.
- POI/POA Statuses: `unverified` -> `pending` (under review) -> `verified` OR `reverification` (rejected with reject reason; user must re-submit). Admin configures gates (`kyc_data`: basic/full KYC required for deposit, trade, withdrawal).

2. UNIFIED WALLET, DEPOSITS, WITHDRAWALS & INTERNAL TRANSFERS:
- Central USD Wallet (`users.wallet_balance`) is the hub for all external deposits and withdrawals (`/portfolio`, `/home`).
- USD Deposits (`/deposit-usd`): Methods include Bank Transfer (`$10-\$50,000`, displays company bank info and requires uploading receipt proof JPG/PNG/WEBP/PDF up to 5MB for admin review), Card (`$10-\$10,000`), PayPal, UPI, AirTM, Skrill, Skrill 1-Tap (deposit-only), Neteller, Jeton, POL, iCashOne, Voucherry, Paystack. External gateway checkouts return to `/payment/callback`.
- Crypto Deposits (`/select-crypto?action=deposit` -> `/select-network` -> `/crypto-address`): 12 supported coins (USDT & USDC are multi-network; plus LTC, BTC, SOL, TRX, ETH, BNB, DOGE, ADA, AVAX, POL). Two backend modes:
  * `paymento`: Instant non-custodial gateway; auto-credits wallet after blockchain confirmation.
  * `manual`: Displays QR & address; user must enter USD amount and upload proof before admin approval.
- Withdrawals (`/withdraw-usd` & `/select-crypto?action=withdraw` -> `/crypto-withdrawal`):
  * ONLY withdraws from Central USD Wallet (`wallet_balance`). If funds are in {$withdrawAccountList}, user must first transfer them to Wallet via `/transfer`.
  * Cannot withdraw if wallet balance is `$0` or while funds are inside an active Plan.
  * ALL withdrawals (USD & Crypto) require admin approval (`pending_withdrawals`).
- Internal Transfers (`/transfer`): Move money between {$transferTargetsList}.
  * STRICT PLAN LOCK RULES: Once funded into an active plan, funds are locked until `expires_at` (`Locked (Active)`). While active, user can only Top-Up that same plan (cannot buy a second plan). After expiry, user MUST withdraw/transfer out the expired plan's full balance back to Wallet before purchasing a new plan.

3. OPTIONS TRADING SYSTEM (`/options`, `/options-trade`, `/positions`, `/reports`):
- Active Contract Type: **Rise / Fall** with optional **Allow equals** toggle (wins on tie; enabled on Derived Volatility & Forex; disabled on Stock Indices, Commodities Metals, and during Auto Bot mode).
- Payout & Stake: Configurable stake (`$1`–`\$5,000` default limits), default ~95% payout (`stake * (1 + payout_rate)`), supports **Early Sell** (`postOptionsSell`) while open.
- Interactive Chart: Multiple chart styles, 20+ technical indicators, drawing tools, favorites, and open/closed tabs.
- 5 Market Categories:
  1) Derived Volatility Indices: Volatility 10/15/30/50/75 `(1s)` & 25/50/75/100 (`1-10 ticks`, `15-60 sec`, `1-60 min`, `1-24 hr`)
  2) Derived Forex Basket (`USD/EUR/GBP/AUD Basket`, `15m-24h`)
  3) Forex Major (14 pairs) & Minor (11 pairs, `15m-24h`)
  4) Stock Indices: American (3), Asian (3), European (6) (`15m-24h`, Allow equals off)
  5) Commodities: Gold, Silver, Platinum, Palladium (`5m-24h`, Allow equals off)
- Accounts Switcher (`options-trade`): Switch between **Real** (funded via `/transfer` from Wallet), **Demo** (virtual, resettable anytime), and **Plan Account (`PLN...`)** (appears when an active Basic/Premium/VIP plan exists).
- Reports (`/reports?tab=positions|profit|statement`): View Open Positions, Profit Table, and Account Statement with date filtering.

4. AUTOMATION BOT & PLANS (`/automate`, `/*-plan`):
{$dynamicPlansBlock}
- Rules to run the Auto Bot (`/automate`):
  1) User MUST have an active **Basic**, **Premium**, or **VIP** plan (`Free` plan is manual trading only).
  2) Inside `/options-trade` or `/automate`, the active Options account switcher MUST be set to the **Plan account (`PLN...`)** (not Demo or Standard Real).
  3) Bot parameters: Only **Max. stake (\$)** (`\$0.35` up to Plan cap: `\$100` Basic / `\$1,000` Premium / `\$5,000` VIP) is editable; locked while running. Profit/Loss thresholds are Auto (Premium/VIP) or `-` (Basic). Bot auto-selects Volatility Indices and turns Allow Equals off. Controls: **Run**, **Pause**, **Resume**, **Stop**.

{$section5}

6. SECURITY & AUTHENTICATION:
- Profile -> Security includes **Passkeys** (`/passkeys`, WebAuthn biometric sign-in verified via email OTP — works fully and recommended!), **Phone Number** (`/phone-number`), **Change Password** (`/change-password`), **Change Email** (`/change-mail`).
- Note on 2FA (`/two-factor-auth`): TOTP authenticator 2FA UI is currently a placeholder/coming soon in v2—do not tell users they can scan a QR code yet; recommend **Passkeys** and **Email OTP** instead.
- Note on Login Password Recovery: No standalone "Forgot password" link exists on `/login`; users log in via `"Try another verification method"` -> `"Get a one-time code"` (or Passkey), then change their password inside `/change-password`.
KNOWLEDGE;
    }

    public static function buildDiagnosticCard(array $ctx, string $text, bool $cfdsEnabled = false): ?array {
        $lower = strtolower($text);

        if (strpos($lower, 'withdraw') !== false || strpos($lower, 'payout') !== false || strpos($lower, 'cashout') !== false || strpos($lower, 'cash out') !== false) {
            $wallet = (float)($ctx['wallet_balance'] ?? 0);
            $optionsBal = (float)($ctx['options_balance'] ?? 0);
            $cfdBal = $cfdsEnabled ? (float)($ctx['cfd_balance'] ?? 0) : 0.0;
            $basicDone = !empty($ctx['basic_kyc_completed']);
            $poi = (string)($ctx['poi_status'] ?? 'unverified');
            $poa = (string)($ctx['poa_status'] ?? 'unverified');
            $pendingWd = (int)($ctx['pending_withdrawals'] ?? 0);
            $activePlan = $ctx['active_plan_detail'] ?? null;
            $expiredPlan = $ctx['expired_plan_detail'] ?? null;

            $items = [];
            if ($wallet > 0) {
                $items[] = [
                    'label'  => 'Central Wallet Balance',
                    'status' => 'ok',
                    'detail' => '$' . number_format($wallet, 2) . ' ready to withdraw',
                    'route'  => 'withdraw-usd',
                ];
            } else {
                $moveNote = ($optionsBal > 0 || $cfdBal > 0)
                    ? 'You have funds in Trading accounts — transfer to Wallet first.'
                    : 'Your Central Wallet balance is $0.00.';
                $items[] = [
                    'label'  => 'Central Wallet Balance',
                    'status' => 'error',
                    'detail' => $moveNote,
                    'route'  => ($optionsBal > 0 || $cfdBal > 0) ? 'transfer' : 'deposit-usd',
                ];
            }

            if ($expiredPlan && (float)$expiredPlan['balance'] > 0) {
                $items[] = [
                    'label'  => 'Expired Plan Funds Available',
                    'status' => 'warn',
                    'detail' => ucfirst((string)$expiredPlan['plan_slug']) . ' ($' . number_format((float)$expiredPlan['balance'], 2) . ') can be transferred out to Wallet.',
                    'route'  => 'transfer',
                ];
            } elseif ($activePlan) {
                $items[] = [
                    'label'  => 'Active Plan Lock',
                    'status' => 'warn',
                    'detail' => ucfirst((string)$activePlan['plan_slug']) . ' ($' . number_format((float)$activePlan['balance'], 2) . ') is locked until ' . substr((string)($activePlan['expires_at'] ?? ''), 0, 10) . '.',
                    'route'  => 'portfolio',
                ];
            }

            $items[] = [
                'label'  => 'Basic KYC',
                'status' => $basicDone ? 'ok' : 'error',
                'detail' => $basicDone ? 'Completed' : 'Required before full profile & payouts',
                'route'  => $basicDone ? null : 'kyc',
            ];

            $fullVerified = ($poi === 'verified' && $poa === 'verified');
            $items[] = [
                'label'  => 'Identity & Address (POI / POA)',
                'status' => $fullVerified ? 'ok' : (($poi === 'reverification' || $poa === 'reverification') ? 'error' : 'warn'),
                'detail' => "POI: {$poi} · POA: {$poa}",
                'route'  => $poi !== 'verified' ? 'proof-of-identity' : ($poa !== 'verified' ? 'proof-of-address' : null),
            ];

            if ($pendingWd > 0) {
                $items[] = [
                    'label'  => 'Pending Withdrawal Queue',
                    'status' => 'warn',
                    'detail' => "{$pendingWd} withdrawal request(s) currently awaiting admin review",
                    'route'  => null,
                ];
            }

            return [
                'type'  => 'withdrawal_check',
                'title' => 'Withdrawal Readiness Diagnostic',
                'items' => $items,
            ];
        }

        if (strpos($lower, 'kyc') !== false || strpos($lower, 'verif') !== false || strpos($lower, 'identity') !== false || strpos($lower, 'address') !== false || strpos($lower, 'tax') !== false) {
            $basicDone = !empty($ctx['basic_kyc_completed']);
            $poi = (string)($ctx['poi_status'] ?? 'unverified');
            $poa = (string)($ctx['poa_status'] ?? 'unverified');
            $finDone = !empty($ctx['financial_assessment_completed']);
            $taxReq = !empty($ctx['tax_info_required']) && empty($ctx['tax_info_filled']);

            $items = [
                [
                    'label'  => 'Basic KYC Onboarding',
                    'status' => $basicDone ? 'ok' : 'error',
                    'detail' => $basicDone ? 'Completed' : 'Complete Basic KYC to unlock POI/POA & Assessment',
                    'route'  => $basicDone ? null : 'kyc',
                ],
                [
                    'label'  => 'Proof of Identity (POI)',
                    'status' => $poi === 'verified' ? 'ok' : ($poi === 'reverification' ? 'error' : 'warn'),
                    'detail' => $poi === 'reverification' && !empty($ctx['poi_reject_reason'])
                        ? 'Action needed: ' . $ctx['poi_reject_reason']
                        : 'Status: ' . $poi,
                    'route'  => $poi === 'verified' ? null : 'proof-of-identity',
                ],
                [
                    'label'  => 'Proof of Address (POA)',
                    'status' => $poa === 'verified' ? 'ok' : ($poa === 'reverification' ? 'error' : 'warn'),
                    'detail' => $poa === 'reverification' && !empty($ctx['poa_reject_reason'])
                        ? 'Action needed: ' . $ctx['poa_reject_reason']
                        : 'Status: ' . $poa,
                    'route'  => $poa === 'verified' ? null : 'proof-of-address',
                ],
                [
                    'label'  => 'Financial Assessment',
                    'status' => $finDone ? 'ok' : 'warn',
                    'detail' => $finDone ? 'Completed' : 'Pending completion',
                    'route'  => $finDone ? null : 'financial-assessment',
                ],
            ];
            if ($taxReq) {
                $items[] = [
                    'label'  => 'Tax Information',
                    'status' => 'error',
                    'detail' => 'Tax info submission requested by compliance',
                    'route'  => 'tax-info',
                ];
            }

            return [
                'type'  => 'kyc_check',
                'title' => 'KYC Verification Checklist',
                'items' => $items,
            ];
        }

        if (strpos($lower, 'plan') !== false || strpos($lower, 'bot') !== false || strpos($lower, 'automate') !== false) {
            $activePlan = $ctx['active_plan_detail'] ?? null;
            $expiredPlan = $ctx['expired_plan_detail'] ?? null;
            $autoStatus = (string)($ctx['automation_status'] ?? 'none');
            $wallet = (float)($ctx['wallet_balance'] ?? 0);

            $items = [];
            if ($activePlan) {
                $items[] = [
                    'label'  => 'Active Plan',
                    'status' => 'ok',
                    'detail' => ucfirst((string)$activePlan['plan_slug']) . ' · $' . number_format((float)$activePlan['balance'], 2)
                        . (!empty($activePlan['days_remaining']) ? " · {$activePlan['days_remaining']}d left" : ''),
                    'route'  => strtolower((string)$activePlan['plan_slug']) . '-plan',
                ];
                $items[] = [
                    'label'  => 'Auto Bot Status',
                    'status' => $autoStatus === 'running' ? 'ok' : ($autoStatus === 'paused' ? 'warn' : 'warn'),
                    'detail' => $autoStatus === 'none'
                        ? 'Not started yet — open Automate & select your Plan account to run'
                        : ucfirst($autoStatus) . (!empty($ctx['automation_symbol']) ? " ({$ctx['automation_symbol']})" : ''),
                    'route'  => 'automate',
                ];
            } elseif ($expiredPlan && (float)$expiredPlan['balance'] > 0) {
                $items[] = [
                    'label'  => 'Expired Plan Ready for Transfer',
                    'status' => 'warn',
                    'detail' => ucfirst((string)$expiredPlan['plan_slug']) . ' has $' . number_format((float)$expiredPlan['balance'], 2) . ' to withdraw to Wallet before starting a new plan',
                    'route'  => 'transfer',
                ];
            } else {
                $items[] = [
                    'label'  => 'Active Automation Plan',
                    'status' => 'warn',
                    'detail' => $wallet >= 200
                        ? 'No active plan yet ($' . number_format($wallet, 2) . ' available in Wallet)'
                        : 'No active plan yet — Basic starts at $200',
                    'route'  => $wallet >= 200 ? 'basic-plan' : 'deposit-usd',
                ];
            }

            return [
                'type'  => 'plan_bot_check',
                'title' => 'Plans & Automation Snapshot',
                'items' => $items,
            ];
        }

        return null;
    }
}
