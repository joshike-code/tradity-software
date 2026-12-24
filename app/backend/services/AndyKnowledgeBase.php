<?php
/**
 * AndyKnowledgeBase.php
 * Single source of truth for Andy AI's v2 platform knowledge, allowlisted navigation routes,
 * and live diagnostic card generation.
 */

class AndyKnowledgeBase {

    private static function resolvePlatformName(string $platformName = ''): string {
        $trimmed = trim($platformName);
        if ($trimmed !== '') {
            return $trimmed;
        }
        try {
            $keysPath = __DIR__ . '/../config/keys.php';
            if (is_file($keysPath)) {
                $keys = require $keysPath;
                $name = trim((string)($keys['platform']['name'] ?? ''));
                if ($name !== '') {
                    return $name;
                }
            }
        } catch (\Throwable $e) {
            // fall through to env
        }
        $envName = trim((string)($_ENV['PLATFORM_NAME'] ?? getenv('PLATFORM_NAME') ?: ''));
        return $envName !== '' ? $envName : 'Platform';
    }

    public static function getAllowedRoutes(bool $isGuest = false, bool $cfdsEnabled = false, bool $optionsEnabled = true): array {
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
            'home'                         => 'Dashboard Home',
            'portfolio'                    => 'Unified Wallet & Portfolio Overview',
            'free-plan'                    => 'Free Plan Details',
            'basic-plan'                   => 'Basic Plan Details',
            'premium-plan'                 => 'Premium Plan Details',
            'vip-plan'                     => 'VIP Plan Details',
            'deposit-usd'                  => 'Deposit USD (Bank, Card & E-Wallets)',
            'select-crypto?action=deposit' => 'Deposit Crypto',
            'withdraw-usd'                 => 'Withdraw USD',
            'select-crypto?action=withdraw'=> 'Withdraw Crypto',
            'transfer'                     => 'Internal Funds Transfer (Wallet <-> Accounts & Plans)',
            'kyc'                          => 'Basic KYC Onboarding Wizard',
            'proof-of-identity'            => 'Proof of Identity (ID & Selfie)',
            'proof-of-address'             => 'Proof of Address (Location Verification)',
            'financial-assessment'         => 'Financial Assessment Questionnaire',
            'tax-info'                     => 'Tax Information (TIN)',
            'personal-details'             => 'Personal Details',
            'home-address'                 => 'Home Address Details',
            'additional-info'              => 'Additional Profile Information',
            'profile'                      => 'Profile & Account Settings',
            'phone-number'                 => 'Phone Number Management',
            'passkeys'                     => 'Passkeys & Biometric Login',
            'language'                     => 'App Language Settings',
            'two-factor-auth'              => 'Two-Factor Authentication',
            'change-password'              => 'Change Password',
            'change-mail'                  => 'Change Email Address',
            'close-account'                => 'Close Account',
            'unified-wallet'               => 'About Unified Central Wallet',
            'simplified-transfers'         => 'About Simplified Internal Transfers',
            'new'                          => "What's New in V2",
            'mobile-app'                   => 'Mobile App Guide',
        ];

        if ($optionsEnabled) {
            $routes['options'] = 'Options Trading Hub';
            $routes['options-trade'] = 'Options Trading Terminal';
            $routes['automate'] = 'Options Automation Bot';
            $routes['positions'] = 'Open Options Positions';
            $routes['reports'] = 'Options Reports';
            $routes['reports?tab=positions'] = 'Open Options Positions Report';
            $routes['reports?tab=profit'] = 'Options Profit Table';
            $routes['reports?tab=statement'] = 'Options Account Statement';
        }

        if ($cfdsEnabled) {
            $routes['cfds'] = 'CFDs Account Hub & Leverage Setup';
            $routes['cfds-trade'] = 'Real-Time CFDs Trading Terminal';
        }

        return $routes;
    }

    public static function getPublicGuestKnowledge(string $platformName = '', bool $cfdsEnabled = false, bool $optionsEnabled = true): string {
        $platformName = self::resolvePlatformName($platformName);
        $features = [];
        $idx = 1;
        $features[] = "  {$idx}. Central Unified USD Wallet: Deposit via USD methods (Bank Transfer, Cards, PayPal, UPI, Skrill, Neteller, Jeton, AirTM, Paystack, POL, etc.) or 12 Cryptocurrencies (USDT, USDC, BTC, ETH, LTC, SOL, TRX, BNB, DOGE, ADA, AVAX, POL). All withdrawals come from the Central Wallet and require admin approval.";
        $idx++;

        if ($optionsEnabled) {
            $features[] = "  {$idx}. Options Trading: Rise/Fall options across Derived Volatility Indices (10/15/30/50/75 1s and 25/50/75/100), Derived Forex Baskets, Major & Minor Forex pairs, US/Asia/EU Stock Indices, and Commodities (Metals). Supports ticks/seconds/minutes/hours, Allow Equals, Early Sell, Real, Demo, and Plan accounts.";
            $idx++;
        }

        if ($cfdsEnabled) {
            $features[] = "  {$idx}. Real-Time CFDs Trading: Live Forex (Majors & Minors), Cryptocurrencies (BTC/USD, ETH/USD 24/7), Stock Indices (US/Asia/EU), and Commodities (Gold, Silver, Platinum, Palladium) with configurable account leverage (1:50 up to 1:2000 based on active plan), Market/Limit/Stop orders, real-time TP/SL, Partial Close, Close By, and Real & Demo accounts.";
            $idx++;
        }

        if ($optionsEnabled && $cfdsEnabled) {
            $features[] = "  {$idx}. Trading Plans (Basic, Premium, VIP; Free is the default unpurchased tier on signup): Paid plans start from Basic and unlock higher maximum leverage and tighter spreads automatically inside the user's Real CFDs account (no plan account switch needed), AND unlock AI Options Automation on a dedicated Plan Account (`PLN...`).";
        } elseif ($cfdsEnabled) {
            $features[] = "  {$idx}. Trading Plans (Basic, Premium, VIP; Free is the default unpurchased tier on signup): Paid plans start from Basic and grant higher maximum leverage limits and tighter minimum spreads automatically on the user's Real CFDs account without needing to switch accounts.";
        } elseif ($optionsEnabled) {
            $features[] = "  {$idx}. Automated Trading Plans: Every user starts on the default Free tier (no purchase required, manual only). Paid plans start from Basic (\$200 min, bot cap \$100), Premium (\$3,000 min, bot cap \$1,000), and VIP (\$10,000 min, bot cap \$5,000) with AI volatility automation on Options.";
        } else {
            $features[] = "  {$idx}. Account Plans (Basic, Premium, VIP; Free is the default unpurchased tier on signup): Tiered paid membership levels managed from the Portfolio and Wallet hub.";
        }

        $featuresBlock = implode("\n", $features);

        $exclusionRules = [];
        if (!$cfdsEnabled) {
            $exclusionRules[] = "- IMPORTANT FEATURE AVAILABILITY RULE (CFDs): {$platformName} does NOT offer CFDs trading at all — CFDs do not exist on this platform. Never mention CFDs trading as an available feature.";
        }
        if (!$optionsEnabled) {
            $exclusionRules[] = "- IMPORTANT FEATURE AVAILABILITY RULE (OPTIONS): {$platformName} does NOT offer Options trading or Options Automation at all — Options do not exist on this platform. Never mention Options trading or automated options bots as available features.";
        }
        $exclusionBlock = !empty($exclusionRules) ? "\n" . implode("\n", $exclusionRules) : "";

        return <<<KNOWLEDGE
PLATFORM OVERVIEW ({$platformName} v2):
- {$platformName} is a modern trading & financial platform featuring:
{$featuresBlock}{$exclusionBlock}

AUTH & REGISTRATION FLOW:
- Register (`/register` -> `/register-email` -> `/verify?from=register` -> `/new-password`): Select Country/Region, enter Email (or Google/Facebook/Apple Social Sign-up), confirm 6-digit email OTP, then set password.
- Login (`/login` -> `/login-password`): Enter Email -> Password, OR click "Try another verification method" to sign in using "Get a one-time code" (6-digit email OTP) or "Log in with Passkey" (biometric/WebAuthn).
- IMPORTANT FORGOT PASSWORD RULE: There is NO standalone "Forgot password" form on `/login` in v2. If a visitor forgot their password, instruct them to enter their email on `/login`, continue to `/login-password`, click "Try another verification method" -> "Get a one-time code" (email OTP), log in, and then update their password under Profile -> Change password.
- Strictly refuse to guess or reveal any private account data when user is logged out. Invite them to log in for tailored help or provide their name & email so a human specialist can follow up.
KNOWLEDGE;
    }

    public static function getFullAppKnowledge(
        string $platformName = '',
        array $plansFromDb = [],
        bool $cfdsEnabled = false,
        bool $optionsEnabled = true
    ): string {
        $platformName = self::resolvePlatformName($platformName);
        $planSummaryLines = [];
        if (!empty($plansFromDb)) {
            foreach ($plansFromDb as $pl) {
                $slugLower = strtolower(trim((string)($pl['slug'] ?? '')));
                $isFreeTier = ($slugLower === 'free');
                $min = number_format((float)($pl['min_amount'] ?? 0), 0);
                $days = (int)($pl['duration_days'] ?? 30);
                $parts = $isFreeTier
                    ? ["Included automatically at registration — NOT a purchasable plan (means no paid plan purchased yet)", "No expiry"]
                    : ["Min \${$min}", ($days > 0 ? "{$days} days" : "No expiry")];
                if ($cfdsEnabled) {
                    $maxLev = (int)($pl['max_leverage'] ?? 100);
                    $minSpread = rtrim(rtrim(number_format((float)($pl['min_spread'] ?? 0), 2, '.', ''), '0'), '.');
                    if ($minSpread === '') {
                        $minSpread = '0';
                    }
                    $parts[] = "Max CFDs Leverage 1:{$maxLev}";
                    $parts[] = "Min Spread {$minSpread} pips";
                }
                if ($optionsEnabled) {
                    $pmin = $pl['daily_profit_min'] ?? 0;
                    $pmax = $pl['daily_profit_max'] ?? 0;
                    $auto = !empty($pl['ai_auto_trading']) ? "Options Auto Bot Enabled (est. {$pmin}%-{$pmax}% daily)" : 'Options Manual Only';
                    $parts[] = $auto;
                }
                $planSummaryLines[] = "  * {$pl['name']} (`{$pl['slug']}-plan`): " . implode(', ', $parts);
            }
        }

        if (empty($planSummaryLines)) {
            $fallbackLines = [];
            if ($cfdsEnabled && $optionsEnabled) {
                $fallbackLines[] = "  * Free (`free-plan` — Default tier on registration, NOT purchasable): No purchase required, Max CFDs Leverage 1:100, Min Spread 2.5 pips, Options Manual Only";
                $fallbackLines[] = "  * Basic (`basic-plan`): Min \$200, 30 days, Max CFDs Leverage 1:500, Min Spread 0 pips, Options Auto Bot (\$100 max stake)";
                $fallbackLines[] = "  * Premium (`premium-plan`): Min \$3,000, 30 days, Max CFDs Leverage 1:800, Min Spread 0 pips, Options Auto Bot (\$1,000 max stake)";
                $fallbackLines[] = "  * VIP (`vip-plan`): Min \$10,000, 30 days, Max CFDs Leverage 1:1000, Min Spread 0 pips, Options Auto Bot (\$5,000 max stake)";
            } elseif ($cfdsEnabled) {
                $fallbackLines[] = "  * Free (`free-plan` — Default tier on registration, NOT purchasable): No purchase required, Max CFDs Leverage 1:100, Min Spread 2.5 pips";
                $fallbackLines[] = "  * Basic (`basic-plan`): Min \$200, 30 days, Max CFDs Leverage 1:500, Min Spread 0 pips";
                $fallbackLines[] = "  * Premium (`premium-plan`): Min \$3,000, 30 days, Max CFDs Leverage 1:800, Min Spread 0 pips";
                $fallbackLines[] = "  * VIP (`vip-plan`): Min \$10,000, 30 days, Max CFDs Leverage 1:1000, Min Spread 0 pips";
            } elseif ($optionsEnabled) {
                $fallbackLines[] = "  * Free (`free-plan` — Default tier on registration, NOT purchasable): No purchase required, Manual only";
                $fallbackLines[] = "  * Basic (`basic-plan`): \$200 min, \$100 bot max stake, 30 days";
                $fallbackLines[] = "  * Premium (`premium-plan`): \$3,000 min, \$1,000 bot max stake, 30 days";
                $fallbackLines[] = "  * VIP (`vip-plan`): \$10,000 min, \$5,000 bot max stake, 30 days";
            } else {
                $fallbackLines[] = "  * Free (`free-plan` — Default tier on registration, NOT purchasable): No purchase required";
                $fallbackLines[] = "  * Basic (`basic-plan`): Min \$200, 30 days";
                $fallbackLines[] = "  * Premium (`premium-plan`): Min \$3,000, 30 days";
                $fallbackLines[] = "  * VIP (`vip-plan`): Min \$10,000, 30 days";
            }
            $dynamicPlansBlock = implode("\n", $fallbackLines);
        } else {
            $dynamicPlansBlock = implode("\n", $planSummaryLines);
        }

        $withdrawSources = [];
        if ($optionsEnabled) $withdrawSources[] = 'Options Real';
        if ($cfdsEnabled) $withdrawSources[] = 'CFDs Real';
        $withdrawSources[] = 'an expired Plan';
        $withdrawAccountList = implode(', ', $withdrawSources);

        $transferAccounts = ['`wallet`'];
        if ($optionsEnabled) $transferAccounts[] = '`options`';
        if ($cfdsEnabled) $transferAccounts[] = '`cfds`';
        $transferAccounts[] = '`basic`';
        $transferAccounts[] = '`premium`';
        $transferAccounts[] = '`vip`';
        $transferTargetsList = implode(', ', $transferAccounts);

        if ($optionsEnabled) {
            $section3 = <<<OPTSEC
3. OPTIONS TRADING SYSTEM (`/options`, `/options-trade`, `/positions`, `/reports`):
- Active Contract Type: **Rise / Fall** with optional **Allow equals** toggle (wins on tie; enabled on Derived Volatility & Forex; disabled on Stock Indices, Commodities Metals, and during Auto Bot mode).
- Payout & Stake: Configurable stake (`\$1`–`\$5,000` default limits), default ~95% payout (`stake * (1 + payout_rate)`), supports **Early Sell** (`postOptionsSell`) while open.
- Interactive Chart: Multiple chart styles, 20+ technical indicators, drawing tools, separate Options favorites list, and open/closed tabs.
- 5 Market Categories:
  1) Derived Volatility Indices: Volatility 10/15/30/50/75 `(1s)` & 25/50/75/100 (`1-10 ticks`, `15-60 sec`, `1-60 min`, `1-24 hr`)
  2) Derived Forex Basket (`USD/EUR/GBP/AUD Basket`, `15m-24h`)
  3) Forex Major (14 pairs) & Minor (11 pairs, `15m-24h`)
  4) Stock Indices: American (3), Asian (3), European (6) (`15m-24h`, Allow equals off)
  5) Commodities: Gold, Silver, Platinum, Palladium (`5m-24h`, Allow equals off)
- Accounts Switcher (`/options-trade`): Switch between **Real** (funded via `/transfer` from Wallet), **Demo** (virtual, resettable anytime), and **Plan Account (`PLN...`)** (appears when an active Basic/Premium/VIP plan exists).
- Reports (`/reports?tab=positions|profit|statement`): View Open Positions, Profit Table, and Account Statement with date filtering.
OPTSEC;
        } else {
            $section3 = <<<NOOPTSEC
3. OPTIONS TRADING IS NOT AVAILABLE:
- {$platformName} does NOT offer Options trading or Options Automation at all — Options do not exist on this platform.
- Never suggest Options routes or describe Options trading as an available feature. If asked about Options, state clearly that {$platformName} does not have Options trading.
NOOPTSEC;
        }

        if ($optionsEnabled && $cfdsEnabled) {
            $section4 = <<<PLANS_BOTH
4. TRADING PLANS & AUTOMATION BOT (`/automate`, `/*-plan`):
{$dynamicPlansBlock}
- **How Plans Work With CFDs (Automatic on Real CFDs Account)**:
  * Unlike Options (where you must switch to your separate **Plan Account (`PLN...`)** to run or view automated Options trades), **for CFDs you do NOT switch to any plan account**.
  * Simply purchasing/activating a plan (Basic, Premium, or VIP) **automatically activates its higher `max_leverage` limit and tighter `min_spread` (pips) advantage directly inside your Real CFDs account**.
  * Once purchased, visit `/cfds` -> **Leverage** button to raise your Real CFDs leverage up to your new plan's maximum limit, and enjoy tighter spreads immediately when trading on `/cfds-trade`. (Plan funded funds stay locked in the plan until expiry as usual while boosting your Real CFDs trading conditions!)
  * NOTE: The **Average daily profit %** listed on plans applies ONLY to **Options Automation** — manual CFDs trading has no fixed daily profit return; profits/losses depend on market price action and trade management.
- **How Plans Work With Options Automation (`/automate`)**:
  1) User MUST have an active **Basic**, **Premium**, or **VIP** plan (`Free` plan has no Options Automation bot).
  2) Inside `/options-trade` or `/automate`, the active Options account switcher MUST be set to the **Plan account (`PLN...`)** (not Demo or Standard Real).
  3) Bot parameters: Only **Max. stake (\$)** (`\$0.35` up to Plan cap: `\$100` Basic / `\$1,000` Premium / `\$5,000` VIP) is editable; locked while running. Profit/Loss thresholds are Auto (Premium/VIP) or `-` (Basic). Bot auto-selects Volatility Indices and turns Allow Equals off. Controls: **Run**, **Pause**, **Resume**, **Stop**.
PLANS_BOTH;
        } elseif ($cfdsEnabled && !$optionsEnabled) {
            $section4 = <<<PLANS_CFDS_ONLY
4. TRADING PLANS & CFDs ADVANTAGES (`/*-plan`):
{$dynamicPlansBlock}
- **How Purchased Plans Work With CFDs**:
  * Every account starts with **Free Plan** baseline CFDs limits (lower max leverage & wider minimum spread).
  * Purchasing/activating a **Basic**, **Premium**, or **VIP** plan via `/transfer` **automatically activates that plan's higher `max_leverage` cap and tighter `min_spread` (in pips) directly on your Real CFDs account** — there is NO separate plan trading account to switch into!
  * There is **NO "Average daily profit"** or automated daily percentage return on plans because automated trading is not enabled on this platform — plans solely provide Real CFDs leverage and minimum spread benefits.
  * Once a plan is active, open `/cfds` and click **Leverage** to increase your Real CFDs leverage up to the new plan cap, then trade directly on `/cfds-trade` with reduced spreads.
  * Plan lock rule still applies to the plan principal itself (locked until `expires_at`; withdrawable to Wallet via `/transfer` after expiry).
PLANS_CFDS_ONLY;
        } elseif ($optionsEnabled && !$cfdsEnabled) {
            $section4 = <<<PLANS_OPT_ONLY
4. AUTOMATION BOT & PLANS (`/automate`, `/*-plan`):
{$dynamicPlansBlock}
- Rules to run the Auto Bot (`/automate`):
  1) User MUST have an active **Basic**, **Premium**, or **VIP** plan (`Free` plan is manual trading only).
  2) Inside `/options-trade` or `/automate`, the active Options account switcher MUST be set to the **Plan account (`PLN...`)** (not Demo or Standard Real).
  3) Bot parameters: Only **Max. stake (\$)** (`\$0.35` up to Plan cap: `\$100` Basic / `\$1,000` Premium / `\$5,000` VIP) is editable; locked while running. Profit/Loss thresholds are Auto (Premium/VIP) or `-` (Basic). Bot auto-selects Volatility Indices and turns Allow Equals off. Controls: **Run**, **Pause**, **Resume**, **Stop**.
PLANS_OPT_ONLY;
        } else {
            $section4 = <<<PLANS_BASE
4. ACCOUNT PLANS (`/*-plan`):
{$dynamicPlansBlock}
- There is **NO "Average daily profit"** or automated daily percentage return on plans because automated trading is not enabled on this platform.
- Users can fund a plan from Central Wallet via `/transfer`. Funds stay locked until `expires_at` and can be transferred back to Wallet upon expiry.
PLANS_BASE;
        }

        if ($cfdsEnabled) {
            $section5 = <<<CFDSEC
5. CFDs TRADING SYSTEM V2 (`/cfds`, `/cfds-trade`):
- **CFDs Hub (`/cfds`)**:
  * Switch between **Real** (funded via `/transfer` from Central USD Wallet) and **Demo** (virtual funds, resettable anytime via Reset).
  * Action buttons: **Leverage** (configure/change account leverage anytime), **Trade** (opens `/cfds-trade`), and **Transfer** (Real) / **Reset** (Demo).
- **Mandatory First-Time Leverage Setup**:
  * Newly created CFDs accounts start with leverage **unset (`NULL`)** — there is NO automatic default leverage assigned at account creation.
  * Clicking **Trade** on `/cfds` for the first time (when leverage is unset) opens the **Configure account leverage** modal with popular steps from **`1:50` up to `1:2000`** (`1:50, 1:100, 1:200, 1:300, 1:400, 1:500, 1:600, 1:800, 1:1000, 1:2000`), and then takes the user straight into `/cfds-trade`.
  * Real account leverage choices are capped by the user's active plan `max_leverage` (or Free plan limit if no paid plan is active); Demo accounts can select up to `1:2000`.
  * Visiting `/cfds-trade` directly by URL before configuring leverage prompts the user to configure leverage on `/cfds` first (this check takes precedence over KYC or zero-balance popups).
- **v2 CFDs Terminal (`/cfds-trade`, Desktop & Mobile)**:
  * Real-time candlestick/line charts with sub-second live price updates, natural price movement, multiple timeframes, indicators, drawing tools, and a dedicated CFDs Favorites list (kept separate from other favorites).
  * Header displays the active Real/Demo account ID, live Balance, Equity, Used Margin, Free Margin, Margin Level %, and account switcher.
- **4 Market Categories & Live Price Feeds (41+ Instruments)**:
  1) **Forex**: 14 Major pairs (EUR/USD, GBP/USD, USD/JPY, USD/CHF, AUD/USD, USD/CAD, EUR/GBP, etc.) + 11 Minor pairs (GBP/CHF, USD/MXN, NZD/USD, EUR/NZD, etc.) via Finnhub OANDA live feed (respects standard Forex market hours).
  2) **Cryptocurrencies**: BTC/USD & ETH/USD via Binance 24/7 WebSocket live feed.
  3) **Stocks & Indices**: US (US Tech 100, Wall Street 30, US 500), Asian (Japan 225, Hong Kong 50, Australia 200), European (Germany 40, UK 100, Euro 50, Swiss 20, France 40, Netherlands 25) via Finnhub.
  4) **Commodities (Metals)**: Gold (XAU/USD), Silver (XAG/USD), Platinum (XPT/USD), Palladium (XPD/USD) via Finnhub.
- **Order Types, TP/SL & Position Management**:
  * **Market Orders**: Instant **Buy** (at Ask) / **Sell** (at Bid) execution.
  * **Pending Orders**: **Limit** and **Stop** orders with trigger price (margin reserved and refunded in full if canceled before trigger).
  * **Take Profit (TP) & Stop Loss (SL)**: Configurable by Price, Pips, USD amount, or % of equity/balance with live real-time readout while placing orders or modifying existing positions.
  * **Position Controls**: **Modify** (edit TP/SL anytime), **Partial Close** (close a fraction of lots and realize partial P/L), **Close By** (cancel out two hedged opposite Buy/Sell orders on the same symbol — shows "No opposite orders" when none exist), **Close**, and **Close All**.
  * **Margin Formula**: `Required Margin = (Entry Price * Volume Lots * Contract Size) / Account Leverage`. Volume ranges (`min_volume`–`max_volume`, default `0.01–100` lots) and spread fees (`min_spread` improved by paid plans) apply on Real accounts.
CFDSEC;
        } else {
            $section5 = <<<NOCFDSEC
5. NO CFDs FEATURE ON PLATFORM:
- {$platformName} does NOT have a CFDs feature at all — CFDs trading, Forex leverage, lot sizes, pips, and spreads do not exist on this platform.
- Never mention CFDs, `/cfds`, `/cfds-trade`, leverage ratios, or CFD markets as available features.
NOCFDSEC;
        }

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
- USD Deposits (`/deposit-usd`): Methods include Bank Transfer (`\$10-\$50,000`, displays company bank info and requires uploading receipt proof JPG/PNG/WEBP/PDF up to 5MB for admin review), Card (`\$10-\$10,000`), PayPal, UPI, AirTM, Skrill, Skrill 1-Tap (deposit-only), Neteller, Jeton, POL, iCashOne, Voucherry, Paystack. External gateway checkouts return to `/payment/callback`.
- Crypto Deposits (`/select-crypto?action=deposit` -> `/select-network` -> `/crypto-address`): 12 supported coins (USDT & USDC are multi-network; plus LTC, BTC, SOL, TRX, ETH, BNB, DOGE, ADA, AVAX, POL). Two backend modes:
  * `paymento`: Instant non-custodial gateway; auto-credits wallet after blockchain confirmation.
  * `manual`: Displays QR & address; user must enter USD amount and upload proof before admin approval.
- Withdrawals (`/withdraw-usd` & `/select-crypto?action=withdraw` -> `/crypto-withdrawal`):
  * ONLY withdraws from Central USD Wallet (`wallet_balance`). If funds are in {$withdrawAccountList}, user must first transfer them to Wallet via `/transfer`.
  * Cannot withdraw if wallet balance is `\$0` or while funds are inside an active Plan.
  * ALL withdrawals (USD & Crypto) require admin approval (`pending_withdrawals`).
- Internal Transfers (`/transfer`): Move money between {$transferTargetsList}.
  * STRICT PLAN LOCK RULES: Once funded into an active plan, funds are locked until `expires_at` (`Locked (Active)`). While active, user can only Top-Up that same plan (cannot buy a second plan). After expiry, user MUST withdraw/transfer out the expired plan's full balance back to Wallet before purchasing a new plan.

{$section3}

{$section4}

{$section5}

6. SECURITY & AUTHENTICATION:
- Profile -> Security includes **Passkeys** (`/passkeys`, WebAuthn biometric sign-in verified via email OTP — works fully and recommended!), **Phone Number** (`/phone-number`), **Change Password** (`/change-password`), **Change Email** (`/change-mail`).
- Note on 2FA (`/two-factor-auth`): TOTP authenticator 2FA UI is currently a placeholder/coming soon in v2—do not tell users they can scan a QR code yet; recommend **Passkeys** and **Email OTP** instead.
- Note on Login Password Recovery: No standalone "Forgot password" link exists on `/login`; users log in via `"Try another verification method"` -> `"Get a one-time code"` (or Passkey), then change their password inside `/change-password`.
KNOWLEDGE;
    }

    public static function buildDiagnosticCard(array $ctx, string $text, bool $cfdsEnabled = false, bool $optionsEnabled = true): ?array {
        $lower = strtolower($text);

        if (strpos($lower, 'withdraw') !== false || strpos($lower, 'payout') !== false || strpos($lower, 'cashout') !== false || strpos($lower, 'cash out') !== false) {
            $wallet = (float)($ctx['wallet_balance'] ?? 0);
            $optionsBal = $optionsEnabled ? (float)($ctx['options_balance'] ?? 0) : 0.0;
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

        if ($cfdsEnabled && (
            strpos($lower, 'cfd') !== false ||
            strpos($lower, 'leverage') !== false ||
            strpos($lower, 'spread') !== false ||
            strpos($lower, 'margin') !== false ||
            strpos($lower, 'lot') !== false
        )) {
            $cfdBal = (float)($ctx['cfd_balance'] ?? 0);
            $cfdDemoBal = (float)($ctx['cfd_demo_balance'] ?? 0);
            $realLev = $ctx['cfd_real_leverage'] ?? null;
            $limits = is_array($ctx['cfd_limits'] ?? null) ? $ctx['cfd_limits'] : [];
            $maxLev = (int)($limits['max_leverage'] ?? 100);
            $minSpread = number_format((float)($limits['min_spread'] ?? 2.5), 2);
            $limitPlan = (string)($limits['plan_name'] ?? 'Free');
            $openCfd = (int)($ctx['open_cfd_count'] ?? 0);
            $pendCfd = (int)($ctx['pending_cfd_count'] ?? 0);

            $items = [
                [
                    'label'  => 'CFDs Real / Demo Balance',
                    'status' => $cfdBal > 0 ? 'ok' : 'warn',
                    'detail' => 'Real: $' . number_format($cfdBal, 2) . ' · Demo: $' . number_format($cfdDemoBal, 2),
                    'route'  => $cfdBal > 0 ? 'cfds' : 'transfer',
                ],
                [
                    'label'  => 'Real CFDs Leverage',
                    'status' => !empty($realLev) ? 'ok' : 'error',
                    'detail' => !empty($realLev)
                        ? "Configured: 1:{$realLev} (Plan cap: 1:{$maxLev})"
                        : 'Not configured yet — open CFDs and set leverage before trading',
                    'route'  => 'cfds',
                ],
                [
                    'label'  => 'Active Plan CFDs Conditions',
                    'status' => 'ok',
                    'detail' => "{$limitPlan}: Max 1:{$maxLev} leverage · Min {$minSpread} pips spread (active directly in Real CFDs)",
                    'route'  => 'cfds-trade',
                ],
                [
                    'label'  => 'CFDs Positions',
                    'status' => 'ok',
                    'detail' => "Open: {$openCfd} · Pending: {$pendCfd}",
                    'route'  => 'cfds-trade',
                ],
            ];

            return [
                'type'  => 'cfd_check',
                'title' => 'CFDs Account & Leverage Snapshot',
                'items' => $items,
            ];
        }

        if (strpos($lower, 'plan') !== false || ($optionsEnabled && (strpos($lower, 'bot') !== false || strpos($lower, 'automate') !== false))) {
            $activePlan = $ctx['active_plan_detail'] ?? null;
            $expiredPlan = $ctx['expired_plan_detail'] ?? null;
            $autoStatus = $optionsEnabled ? (string)($ctx['automation_status'] ?? 'none') : 'none';
            $wallet = (float)($ctx['wallet_balance'] ?? 0);
            $limits = is_array($ctx['cfd_limits'] ?? null) ? $ctx['cfd_limits'] : [];

            $items = [];
            if ($activePlan) {
                $items[] = [
                    'label'  => 'Active Plan',
                    'status' => 'ok',
                    'detail' => ucfirst((string)$activePlan['plan_slug']) . ' · $' . number_format((float)$activePlan['balance'], 2)
                        . (!empty($activePlan['days_remaining']) ? " · {$activePlan['days_remaining']}d left" : ''),
                    'route'  => strtolower((string)$activePlan['plan_slug']) . '-plan',
                ];
                if ($cfdsEnabled) {
                    $maxLev = (int)($limits['max_leverage'] ?? 100);
                    $minSpread = number_format((float)($limits['min_spread'] ?? 0), 2);
                    $items[] = [
                        'label'  => 'Real CFDs Benefits Active',
                        'status' => 'ok',
                        'detail' => "Up to 1:{$maxLev} leverage & {$minSpread} pip min spread applied automatically to Real CFDs",
                        'route'  => 'cfds',
                    ];
                }
                if ($optionsEnabled) {
                    $items[] = [
                        'label'  => 'Auto Bot Status',
                        'status' => $autoStatus === 'running' ? 'ok' : 'warn',
                        'detail' => $autoStatus === 'none'
                            ? 'Not started yet — open Automate & select your Plan account to run'
                            : ucfirst($autoStatus) . (!empty($ctx['automation_symbol']) ? " ({$ctx['automation_symbol']})" : ''),
                        'route'  => 'automate',
                    ];
                }
            } elseif ($expiredPlan && (float)$expiredPlan['balance'] > 0) {
                $items[] = [
                    'label'  => 'Expired Plan Ready for Transfer',
                    'status' => 'warn',
                    'detail' => ucfirst((string)$expiredPlan['plan_slug']) . ' has $' . number_format((float)$expiredPlan['balance'], 2) . ' to withdraw to Wallet before starting a new plan',
                    'route'  => 'transfer',
                ];
            } else {
                $planDetail = $wallet >= 200
                    ? 'No active plan yet ($' . number_format($wallet, 2) . ' available in Wallet)'
                    : 'No active plan yet — Basic starts at $200';
                $items[] = [
                    'label'  => $optionsEnabled ? 'Active Plan' : 'Active Trading Plan',
                    'status' => 'warn',
                    'detail' => $planDetail,
                    'route'  => $wallet >= 200 ? 'basic-plan' : 'deposit-usd',
                ];
                if ($cfdsEnabled) {
                    $maxLev = (int)($limits['max_leverage'] ?? 100);
                    $minSpread = number_format((float)($limits['min_spread'] ?? 2.5), 2);
                    $items[] = [
                        'label'  => 'Current Default Free Tier CFDs Limits (No Plan Purchased)',
                        'status' => 'warn',
                        'detail' => "Max 1:{$maxLev} leverage · Min {$minSpread} pips spread (upgrade starting from Basic to boost Real CFDs)",
                        'route'  => 'basic-plan',
                    ];
                }
            }

            $cardTitle = ($optionsEnabled && $cfdsEnabled)
                ? 'Plans, CFDs Perks & Automation Snapshot'
                : ($cfdsEnabled ? 'Plans & CFDs Benefits Snapshot' : ($optionsEnabled ? 'Plans & Automation Snapshot' : 'Account Plan Snapshot'));

            return [
                'type'  => 'plan_bot_check',
                'title' => $cardTitle,
                'items' => $items,
            ];
        }

        return null;
    }
}
