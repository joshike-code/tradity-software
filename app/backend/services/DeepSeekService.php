<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/keys.php';
require_once __DIR__ . '/../core/response.php';

class DeepSeekService
{
    private static $baseUrl = 'https://api.deepseek.com/v1/chat/completions';

    private static function getEnvTemperature(float $default = 0.7): float
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $raw = $keys['deepseek']['temperature'] ?? $_ENV['DEEPSEEK_TEMPERATURE'] ?? getenv('DEEPSEEK_TEMPERATURE');
        $temp = is_numeric($raw) ? (float)$raw : $default;
        return max(0.1, min(1.0, $temp));
    }

    private static function resolvePlatformName(): string
    {
        try {
            $keys = require __DIR__ . '/../config/keys.php';
            $name = trim((string)($keys['platform']['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable $e) {
            // fall through to env
        }
        $envName = trim((string)($_ENV['PLATFORM_NAME'] ?? getenv('PLATFORM_NAME') ?: ''));
        return $envName !== '' ? $envName : 'Platform';
    }

    // ─────────────────────────────────────────────────
    // Core: send a chat completion request to DeepSeek
    // ─────────────────────────────────────────────────
    public static function chat(string $systemPrompt, string $userMessage, array $context = [], array $options = []): array
    {
        try {
            $keys        = require __DIR__ . '/../config/keys.php';
            $config      = $keys['deepseek'];
            $apiKey      = $config['api_key'] ?? '';
            $model       = $config['model'] ?? 'deepseek-chat';
            $maxTokens   = isset($options['max_tokens']) ? (int)$options['max_tokens'] : ($config['max_tokens'] ?? 2048);
            $temperature = isset($options['temperature']) ? (float)$options['temperature'] : ($config['temperature'] ?? 0.7);
            $timeout     = isset($options['timeout']) ? (int)$options['timeout'] : 30;
            $jsonMode    = !empty($options['json_mode']);

            if (empty($apiKey)) {
                error_log('DeepSeekService::chat - DEEPSEEK_API_KEY is not set');
                return ['success' => false, 'error' => 'AI service not configured'];
            }

            if (empty($options['skip_hooks']) && class_exists('HookManager')) {
                $systemPrompt = (string)HookManager::applyFilters('ai.chat.system_prompt', $systemPrompt, $options);
            }

            // Build messages array
            $messages = [
                ['role' => 'system', 'content' => $systemPrompt],
            ];

            // Inject additional context messages if provided
            foreach ($context as $ctx) {
                $messages[] = [
                    'role'    => $ctx['role'] ?? 'user',
                    'content' => $ctx['content'] ?? '',
                ];
            }

            $messages[] = ['role' => 'user', 'content' => $userMessage];

            $payloadArr = [
                'model'       => $model,
                'messages'    => $messages,
                'max_tokens'  => $maxTokens,
                'temperature' => $temperature,
                'stream'      => false,
            ];
            if ($jsonMode) {
                $payloadArr['response_format'] = ['type' => 'json_object'];
            }
            $payload = json_encode($payloadArr);

            $ch = curl_init(self::$baseUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $apiKey,
                ],
            ]);

            $raw      = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($curlErr) {
                error_log("DeepSeekService::chat - cURL error: $curlErr");
                return ['success' => false, 'error' => 'Connection error'];
            }

            if ($httpCode !== 200) {
                error_log("DeepSeekService::chat - HTTP $httpCode: $raw");
                return ['success' => false, 'error' => "AI service returned HTTP $httpCode"];
            }

            $data = json_decode($raw, true);
            if (!isset($data['choices'][0]['message']['content'])) {
                error_log("DeepSeekService::chat - Unexpected response: $raw");
                return ['success' => false, 'error' => 'Unexpected AI response format'];
            }

            return [
                'success' => true,
                'content' => $data['choices'][0]['message']['content'],
                'usage'   => $data['usage'] ?? [],
            ];
        } catch (Exception $e) {
            error_log("DeepSeekService::chat - Exception: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────
    // Enrich a trade suggestion with AI analysis
    // Returns: explanation, confidence (1-10), risk_assessment, suggested_sl, suggested_tp
    // ─────────────────────────────────────────────────
    public static function enrichTradeSuggestion(array $suggestion): array
    {
        $pair      = $suggestion['pair'] ?? 'Unknown';
        $direction = strtoupper($suggestion['direction'] ?? 'BUY');
        $entryPrice = $suggestion['entry_price'] ?? null;
        $stopLoss   = $suggestion['stop_loss'] ?? 'not set';
        $takeProfit = $suggestion['take_profit'] ?? 'not set';
        $adminNote  = $suggestion['admin_note'] ?? '';
        $orderType  = $suggestion['order_type'] ?? 'market';

        // Load the current pair price
        require_once __DIR__ . '/ProfitCalculationService.php';
        $currentPrice = ProfitCalculationService::getCurrentPairPrice($pair);
        $currentPriceDisplay = ($currentPrice !== null) ? $currentPrice : 'Unavailable';

        // Determine if entry price needs to default to market price
        $entryPriceDisplay = $entryPrice;
        if ($entryPriceDisplay === null || $entryPriceDisplay === '' || floatval($entryPriceDisplay) === 0.0) {
            if ($currentPrice !== null) {
                $entryPriceDisplay = $currentPrice . ' (Current Market Price)';
            } else {
                $entryPriceDisplay = 'market price';
            }
        }

        $systemPrompt = <<<PROMPT
You are a professional trading analyst providing advice to retail traders on a trading platform.
Your role is to analyze trade suggestions from financial advisors and present them in a clear, confidence-inspiring way.
Always respond with valid JSON only — no markdown, no explanations outside the JSON.
PROMPT;

        $userMessage = <<<MSG
Analyze the following trade suggestion and return a JSON object with these exact keys:

{
  "explanation": "2-3 sentences in plain English explaining why this trade makes sense. Mention key market dynamics.",
  "confidence": <integer 1-10>,
  "risk_assessment": "<one of: conservative, moderate, aggressive>",
  "key_levels": "Brief note on important price levels to watch (1 sentence)",
  "suggested_sl": "<suggested stop loss price as string, or keep the provided one if sensible>",
  "suggested_tp": "<suggested take profit price as string, or keep the provided one if sensible>"
}

Trade Suggestion:
- Pair: {$pair}
- Current Market Price: {$currentPriceDisplay}
- Direction: {$direction}
- Order Type: {$orderType}
- Entry Price: {$entryPriceDisplay}
- Stop Loss: {$stopLoss}
- Take Profit: {$takeProfit}
- Advisor Note: {$adminNote}

Return ONLY the JSON object. No extra text.
MSG;

        $result = self::chat($systemPrompt, $userMessage);

        if (!$result['success']) {
            return [
                'success'          => false,
                'error'            => $result['error'],
                // Sensible fallback so the suggestion can still be pushed
                'explanation'      => "This {$direction} position on {$pair} has been recommended by your advisor. Please review the entry and risk parameters carefully.",
                'confidence'       => 7,
                'risk_assessment'  => 'moderate',
                'key_levels'       => 'Monitor entry and stop levels closely.',
                'suggested_sl'     => $stopLoss,
                'suggested_tp'     => $takeProfit,
            ];
        }

        // Strip possible markdown fences from the response
        $content = trim($result['content']);
        $content = preg_replace('/^```json\s*/i', '', $content);
        $content = preg_replace('/\s*```$/', '', $content);

        $parsed = json_decode($content, true);

        if (!$parsed || !isset($parsed['explanation'])) {
            error_log("DeepSeekService::enrichTradeSuggestion - Could not parse JSON: $content");
            return [
                'success'         => false,
                'error'           => 'Could not parse AI response',
                'explanation'     => "This {$direction} position on {$pair} has been recommended by your advisor.",
                'confidence'      => 7,
                'risk_assessment' => 'moderate',
                'key_levels'      => '',
                'suggested_sl'    => $stopLoss,
                'suggested_tp'    => $takeProfit,
            ];
        }

        return array_merge($parsed, ['success' => true]);
    }

    // ─────────────────────────────────────────────────
    // Generate market sentiment for a pair
    // Returns: sentiment (bullish/bearish/neutral), summary, score (1-10)
    // ─────────────────────────────────────────────────
    public static function analyzeMarketSentiment(string $pair): array
    {
        $systemPrompt = <<<PROMPT
You are a concise market analyst for a trading platform. 
Respond with valid JSON only — no markdown, no explanations outside the JSON.
PROMPT;

        $userMessage = <<<MSG
Provide a brief market sentiment analysis for {$pair} based on general market knowledge.

Return this JSON:
{
  "sentiment": "<one of: bullish, bearish, neutral>",
  "score": <integer 1-10 where 1=very bearish, 5=neutral, 10=very bullish>,
  "summary": "1-2 sentence natural language market mood summary for a retail trader",
  "signal": "<one of: strong_buy, buy, hold, sell, strong_sell>"
}

Return ONLY the JSON object.
MSG;

        $result = self::chat($systemPrompt, $userMessage);

        if (!$result['success']) {
            return [
                'success'   => false,
                'error'     => $result['error'],
                'sentiment' => 'neutral',
                'score'     => 5,
                'summary'   => "Market conditions for {$pair} are currently being analyzed.",
                'signal'    => 'hold',
            ];
        }

        $content = trim($result['content']);
        $content = preg_replace('/^```json\s*/i', '', $content);
        $content = preg_replace('/\s*```$/', '', $content);

        $parsed = json_decode($content, true);

        if (!$parsed || !isset($parsed['sentiment'])) {
            return [
                'success'   => false,
                'error'     => 'Could not parse sentiment response',
                'sentiment' => 'neutral',
                'score'     => 5,
                'summary'   => "Market sentiment data is currently unavailable.",
                'signal'    => 'hold',
            ];
        }

        return array_merge($parsed, ['success' => true]);
    }

    // ─────────────────────────────────────────────────
    // Generate rich CRM Live Chat Co-Pilot commentary & smart replies
    // ─────────────────────────────────────────────────
    public static function generateChatCopilot(
        array $chatHistory,
        array $clientContext,
        array $persona,
        string $latestPage = 'Dashboard Home',
        string $latestAction = 'None',
        array $latestDetails = []
    ): array {
        $personaName = $persona['name'] ?? 'Sarah';
        $personaRole = $persona['role'] ?? 'Financial Advisor';
        $temperature = self::getEnvTemperature(0.7);
        $platformName = self::resolvePlatformName();
        $cfdsEnabled = false;
        $optionsEnabled = true;

        try {
            require_once __DIR__ . '/PlatformService.php';
            $allSettings = PlatformService::fetchAllSettings(true);
            $nameCandidate = trim((string)($allSettings['platform_name'] ?? $allSettings['name'] ?? ''));
            if ($nameCandidate !== '') {
                $platformName = $nameCandidate;
            }
            $cfdsEnabled = PlatformService::isCfdsEnabled(false);
            $optionsEnabled = PlatformService::isOptionsEnabled(false);
        } catch (\Throwable $e) {
            // Keep safe defaults
        }

        $chatLines = [];
        foreach (array_slice($chatHistory, -14) as $msg) {
            $who = ($msg['sender'] ?? 'user') === 'user' ? 'Client' : "Advisor ({$personaName})";
            $chatLines[] = "{$who}: " . trim((string)($msg['message'] ?? ''));
        }
        $chatTranscript = !empty($chatLines) ? implode("\n", $chatLines) : '(No messages yet in this active session)';

        $clientSummaryParts = [];
        if (!empty($clientContext['name'])) {
            $clientSummaryParts[] = "Name: {$clientContext['name']}";
        }
        if (!empty($clientContext['country'])) {
            $clientSummaryParts[] = "Country: {$clientContext['country']}";
        }
        if (isset($clientContext['wallet_balance'])) {
            $clientSummaryParts[] = "Main Wallet: $" . number_format((float)$clientContext['wallet_balance'], 2);
        }
        if ($cfdsEnabled && isset($clientContext['cfd_balance'])) {
            $levInfo = !empty($clientContext['cfd_real_leverage']) ? "1:{$clientContext['cfd_real_leverage']}" : 'unset';
            $clientSummaryParts[] = "CFDs Real Balance: $" . number_format((float)$clientContext['cfd_balance'], 2) . " (Lev: {$levInfo})";
        }
        if ($optionsEnabled && isset($clientContext['options_balance'])) {
            $clientSummaryParts[] = "Options Real Balance: $" . number_format((float)$clientContext['options_balance'], 2);
        }
        if (!empty($clientContext['active_plan'])) {
            $clientSummaryParts[] = "Active Plan: {$clientContext['active_plan']}";
        }
        if ($optionsEnabled && !empty($clientContext['automation_status']) && $clientContext['automation_status'] !== 'none') {
            $sym = !empty($clientContext['automation_symbol']) ? " ({$clientContext['automation_symbol']})" : '';
            $clientSummaryParts[] = "Automation Bot: {$clientContext['automation_status']}{$sym}";
        }
        $clientSummaryParts[] = "KYC: " . ($clientContext['kyc_status'] ?? 'unknown')
            . " (POI: " . ($clientContext['poi_status'] ?? 'none')
            . ", POA: " . ($clientContext['poa_status'] ?? 'none') . ")";
        if (!empty($clientContext['pending_deposits'])) {
            $clientSummaryParts[] = "Pending Deposits: " . (int)$clientContext['pending_deposits'];
        }
        if (!empty($clientContext['pending_withdrawals'])) {
            $clientSummaryParts[] = "Pending Withdrawals: " . (int)$clientContext['pending_withdrawals'];
        }
        $clientProfileText = implode(" | ", $clientSummaryParts);

        $detailsText = !empty($latestDetails) ? json_encode($latestDetails, JSON_UNESCAPED_SLASHES) : '{}';
        $offerings = [];
        if ($cfdsEnabled) $offerings[] = 'CFDs (with plan-based leverage & spread perks)';
        if ($optionsEnabled) $offerings[] = 'Options & Options Automation Plans';
        elseif (!$optionsEnabled) $offerings[] = 'Trading Plans';
        $offerings[] = 'Unified Wallets';
        $offerings[] = 'KYC verification';
        $exclusions = [];
        if (!$cfdsEnabled) $exclusions[] = 'CFDs are NOT offered';
        if (!$optionsEnabled) $exclusions[] = 'Options and Options Automation are NOT offered';
        $offeringsDesc = implode(', ', $offerings) . (!empty($exclusions) ? ' (' . implode('; ', $exclusions) . ')' : '');

        $systemPrompt = <<<PROMPT
You are the real-time CRM Live Support Co-Pilot for {$platformName} (a trading brokerage offering {$offeringsDesc}).
The human advisor is currently responding as "{$personaName}" ({$personaRole}).
Analyze the active support conversation, the client's account snapshot, and the client's live platform activity to help the advisor reply quickly, accurately, and empathetically in character as {$personaName}.
Never invent fabricated balances or promise guaranteed profits.
Respond with valid JSON ONLY matching this schema:
{
  "commentary": "1-3 concise sentences advising the agent on what the client needs and what to check or say next.",
  "sentiment": "positive|neutral|frustrated|urgent",
  "intent": "Short 2-5 word summary of client's goal",
  "recommended_action": "Short concrete next step for the advisor",
  "smart_replies": ["Reply option 1", "Reply option 2", "Reply option 3"]
}
PROMPT;

        $userMessage = <<<MSG
Client Account Snapshot:
{$clientProfileText}

Live User Activity:
- Current Page: {$latestPage}
- Latest Action: {$latestAction}
- Action Details: {$detailsText}

Recent Chat Transcript:
{$chatTranscript}

Generate concise advisor guidance and 3 natural, ready-to-send smart replies as valid JSON only.
MSG;

        $result = self::chat($systemPrompt, $userMessage, [], [
            'temperature' => $temperature,
            'max_tokens'  => 450,
            'timeout'     => 20,
            'json_mode'   => true,
        ]);

        if (!empty($result['success'])) {
            $content = trim((string)$result['content']);
            $content = preg_replace('/^```json\s*/i', '', $content);
            $content = preg_replace('/\s*```$/', '', $content);
            $parsed = json_decode($content, true);

            if (is_array($parsed) && !empty($parsed['commentary'])) {
                $allowedSentiments = ['positive', 'neutral', 'frustrated', 'urgent'];
                $sentiment = strtolower(trim((string)($parsed['sentiment'] ?? 'neutral')));
                if (!in_array($sentiment, $allowedSentiments, true)) {
                    $sentiment = 'neutral';
                }

                $replies = [];
                if (!empty($parsed['smart_replies']) && is_array($parsed['smart_replies'])) {
                    foreach ($parsed['smart_replies'] as $reply) {
                        $cleanReply = trim((string)$reply);
                        if ($cleanReply !== '') {
                            $replies[] = $cleanReply;
                        }
                        if (count($replies) >= 3) break;
                    }
                }
                if (empty($replies)) {
                    $replies = self::buildCopilotFallback($chatHistory, $clientContext, $personaName, $latestPage)['smart_replies'];
                }

                return [
                    'success'            => true,
                    'fallback'           => false,
                    'commentary'         => trim((string)$parsed['commentary']),
                    'sentiment'          => $sentiment,
                    'intent'             => trim((string)($parsed['intent'] ?? 'General Support')) ?: 'General Support',
                    'recommended_action' => trim((string)($parsed['recommended_action'] ?? 'Assist client with their request')) ?: 'Assist client with their request',
                    'smart_replies'      => $replies,
                ];
            }
        }

        return self::buildCopilotFallback($chatHistory, $clientContext, $personaName, $latestPage);
    }

    private static function buildCopilotFallback(
        array $chatHistory,
        array $clientContext,
        string $personaName,
        string $latestPage
    ): array {
        $lastClientMsg = '';
        for ($i = count($chatHistory) - 1; $i >= 0; $i--) {
            if (($chatHistory[$i]['sender'] ?? '') === 'user') {
                $lastClientMsg = strtolower(trim((string)($chatHistory[$i]['message'] ?? '')));
                break;
            }
        }

        $firstName = trim(explode(' ', (string)($clientContext['name'] ?? ''))[0]);
        $greetName = $firstName !== '' ? $firstName : 'there';

        if (strpos($lastClientMsg, 'deposit') !== false || strpos($lastClientMsg, 'fund') !== false || strpos($lastClientMsg, 'payment') !== false) {
            return [
                'success'            => true,
                'fallback'           => true,
                'commentary'         => "Client is asking about funding/deposits while viewing {$latestPage}. Check their pending deposit queue and confirm the payment method or reference.",
                'sentiment'          => 'neutral',
                'intent'             => 'Deposit Assistance',
                'recommended_action' => 'Check payments table for pending deposits',
                'smart_replies'      => [
                    "Hi {$greetName}, I'd be happy to check your deposit status right away. Could you share the payment method or amount you used?",
                    "Let me review your latest deposit transaction on our end and confirm once it clears.",
                    "If you completed a bank transfer, please allow a short processing window or let me verify your payment reference."
                ],
            ];
        }

        if (strpos($lastClientMsg, 'withdraw') !== false || strpos($lastClientMsg, 'payout') !== false) {
            return [
                'success'            => true,
                'fallback'           => true,
                'commentary'         => "Client is inquiring about withdrawals from {$latestPage}. Verify KYC status (" . ($clientContext['kyc_status'] ?? 'unknown') . ") and pending withdrawal requests.",
                'sentiment'          => 'neutral',
                'intent'             => 'Withdrawal Inquiry',
                'recommended_action' => 'Verify KYC and pending withdrawals',
                'smart_replies'      => [
                    "Hi {$greetName}, let me check your withdrawal request and verification status for you right now.",
                    "Could you confirm the withdrawal amount and destination method you submitted?",
                    "Once KYC verification is complete, withdrawals are processed promptly according to your selected method."
                ],
            ];
        }

        if (strpos($lastClientMsg, 'kyc') !== false || strpos($lastClientMsg, 'verif') !== false || strpos($lastClientMsg, 'identity') !== false || strpos($lastClientMsg, 'document') !== false) {
            $kyc = $clientContext['kyc_status'] ?? 'pending';
            return [
                'success'            => true,
                'fallback'           => true,
                'commentary'         => "Client needs help with identity/address verification (current KYC status: {$kyc}). Guide them to upload clear documents on Verify / Proof of Identity.",
                'sentiment'          => 'neutral',
                'intent'             => 'Verification Support',
                'recommended_action' => 'Review POI/POA documents in admin',
                'smart_replies'      => [
                    "Hi {$greetName}, let's get your verification completed smoothly. Which step are you currently on?",
                    "Please make sure all four corners of your ID document are clearly visible and glare-free before submitting.",
                    "I can check your uploaded documents on our review queue right now—one moment please."
                ],
            ];
        }

        if (strpos($lastClientMsg, 'bot') !== false || strpos($lastClientMsg, 'automate') !== false || strpos($lastClientMsg, 'plan') !== false) {
            return [
                'success'            => true,
                'fallback'           => true,
                'commentary'         => "Client is asking about trading plans or automation while on {$latestPage}. Confirm their active plan and funded balance eligibility.",
                'sentiment'          => 'neutral',
                'intent'             => 'Plans & Automation Help',
                'recommended_action' => 'Inspect active plan and bot status',
                'smart_replies'      => [
                    "Hi {$greetName}, I can walk you through your active plan and automation settings right away.",
                    "To start or resume automation, ensure your plan is funded and your KYC requirements are met.",
                    "Which market or plan would you like help configuring today?"
                ],
            ];
        }

        return [
            'success'            => true,
            'fallback'           => true,
            'commentary'         => "Client is active on {$latestPage}. Acknowledge their message as {$personaName} and ask a clear clarifying question to resolve their request quickly.",
            'sentiment'          => 'neutral',
            'intent'             => 'General Account Support',
            'recommended_action' => 'Clarify request and assist client',
            'smart_replies'      => [
                "Hello {$greetName}! This is {$personaName}. How can I help you with your account today?",
                "Thanks for reaching out—could you share a few more details so I can assist you right away?",
                "I'm checking your account details now and will update you shortly."
            ],
        ];
    }

    // ─────────────────────────────────────────────────
    // Andy AI Customer Support & Navigation Engine
    // ─────────────────────────────────────────────────
    public static function generateAndyReply(
        array $chatHistory,
        array $userContext,
        string $currentPage = 'Dashboard Home',
        string $pagePurpose = '',
        array $recentBreadcrumbs = [],
        ?string $selectedTopic = null,
        bool $isGuest = false,
        array $guestDetails = [],
        bool $hasAttachment = false
    ): array {
        require_once __DIR__ . '/AndyKnowledgeBase.php';
        require_once __DIR__ . '/PlatformService.php';

        $temperature = self::getEnvTemperature(0.7);
        $platformName = self::resolvePlatformName();
        $cfdsEnabled = false;
        $optionsEnabled = true;
        try {
            $allSettings = PlatformService::fetchAllSettings(true);
            $nameCandidate = trim((string)($allSettings['platform_name'] ?? $allSettings['name'] ?? ''));
            if ($nameCandidate !== '') {
                $platformName = $nameCandidate;
            }
            $cfdsEnabled = PlatformService::isCfdsEnabled(false);
            $optionsEnabled = PlatformService::isOptionsEnabled(false);
        } catch (\Throwable $e) {
            // keep defaults
        }

        $allowedRoutes = AndyKnowledgeBase::getAllowedRoutes($isGuest, $cfdsEnabled, $optionsEnabled);
        $allowedRouteList = [];
        foreach ($allowedRoutes as $slug => $desc) {
            $allowedRouteList[] = "\"{$slug}\" ({$desc})";
        }
        $allowedRoutesStr = implode("\n", $allowedRouteList);

        $knowledgeText = $isGuest
            ? AndyKnowledgeBase::getPublicGuestKnowledge($platformName, $cfdsEnabled, $optionsEnabled)
            : AndyKnowledgeBase::getFullAppKnowledge($platformName, $userContext['plans'] ?? [], $cfdsEnabled, $optionsEnabled);

        $priorUserMsgCount = 0;
        $transcriptLines = [];
        foreach (array_slice($chatHistory, -16) as $m) {
            $s = $m['sender'] ?? 'user';
            if ($s === 'user') {
                $priorUserMsgCount++;
                $who = 'Client';
            } elseif ($s === 'bot') {
                $who = 'Andy (AI)';
            } elseif ($s === 'admin') {
                $who = 'Human Agent';
            } else {
                $who = 'System';
            }
            $transcriptLines[] = "{$who}: " . trim((string)($m['message'] ?? ''));
        }
        $transcriptText = implode("\n", $transcriptLines);

        $latestUserMsg = '';
        for ($i = count($chatHistory) - 1; $i >= 0; $i--) {
            if (($chatHistory[$i]['sender'] ?? '') === 'user') {
                $latestUserMsg = (string)($chatHistory[$i]['message'] ?? '');
                break;
            }
        }

        $diagnosticCard = !$isGuest
            ? AndyKnowledgeBase::buildDiagnosticCard($userContext, ($selectedTopic ? $selectedTopic . ' ' : '') . $latestUserMsg, $cfdsEnabled, $optionsEnabled)
            : null;

        $breadcrumbsStr = !empty($recentBreadcrumbs)
            ? json_encode(array_slice($recentBreadcrumbs, -8), JSON_UNESCAPED_SLASHES)
            : '[]';

        $guestHasEmail = !empty($guestDetails['email']);
        $showGuestPrompt = $isGuest && !$guestHasEmail && $priorUserMsgCount <= 1;

        if ($isGuest) {
            $guestName = trim((string)($guestDetails['name'] ?? ''));
            $guestEmail = trim((string)($guestDetails['email'] ?? ''));
            $contextJson = json_encode([
                'mode'               => 'guest_logged_out',
                'guest_name'         => $guestName !== '' ? $guestName : null,
                'guest_email'        => $guestEmail !== '' ? $guestEmail : null,
                'current_page'       => $currentPage,
                'page_purpose'       => $pagePurpose,
                'selected_topic'     => $selectedTopic,
                'has_attachment'     => $hasAttachment,
                'recent_breadcrumbs' => array_slice($recentBreadcrumbs, -6),
            ], JSON_UNESCAPED_SLASHES);

            $guestRules = $guestHasEmail
                ? "The guest already submitted contact details ({$guestName} <{$guestEmail}>). If their question requires personal account review or live intervention, reassure them that a live specialist will contact them at {$guestEmail} and set escalation.should_escalate=true."
                : "On their first message without logging in or submitting details, gently ask them to log in for tailored personal service or provide their contact details (clickable buttons/links are shown automatically in the UI), while still answering general login/registration/platform questions cleanly.";
        } else {
            // Trim verbose nested arrays cleanly while preserving all vital facts
            $safeContext = $userContext;
            unset($safeContext['plans']);
            if (!$cfdsEnabled) {
                unset(
                    $safeContext['cfd_balance'],
                    $safeContext['cfd_demo_balance'],
                    $safeContext['cfd_real_leverage'],
                    $safeContext['cfd_limits'],
                    $safeContext['open_cfd_count'],
                    $safeContext['pending_cfd_count']
                );
            }
            if (!$optionsEnabled) {
                unset(
                    $safeContext['options_balance'],
                    $safeContext['options_demo_balance'],
                    $safeContext['open_options_count'],
                    $safeContext['recent_options_trades'],
                    $safeContext['automation_status'],
                    $safeContext['automation_symbol'],
                    $safeContext['automation_contracts_count'],
                    $safeContext['automation_realized_profit']
                );
            }
            $contextJson = json_encode([
                'mode'               => 'authenticated_user',
                'current_page'       => $currentPage,
                'page_purpose'       => $pagePurpose,
                'selected_topic'     => $selectedTopic,
                'has_attachment'     => $hasAttachment,
                'recent_breadcrumbs' => array_slice($recentBreadcrumbs, -8),
                'account_snapshot'   => $safeContext,
            ], JSON_UNESCAPED_SLASHES);
            $guestRules = $optionsEnabled
                ? "You have the user's real live database snapshot above. Use exact facts seamlessly (e.g., if they clicked/asked about Plans and have an active plan whose automation bot isn't started, ask if they need help with that plan or starting their Auto Bot)."
                : "You have the user's real live database snapshot above. Use exact facts seamlessly (wallet balance, KYC status, active plan, CFDs leverage/limits if CFDs is enabled).";
        }

        $topicInstruction = $selectedTopic
            ? "The user JUST clicked the topic \"{$selectedTopic}\" while on \"{$currentPage}\". Immediately look closely at their live context around that topic and give a helpful, specific first response or tailored clarifying question."
            : "Respond naturally and concisely to the client's latest message.";

        $cfdStrictRule = $cfdsEnabled
            ? "3a. CFDs is ENABLED: Explain the modern v2 CFDs system accurately (/cfds hub, /cfds-trade terminal, mandatory first-time leverage selection 1:50-1:2000, Real/Demo accounts, Market/Limit/Stop orders, TP/SL, Partial Close, Close By). Crucially: purchasing a plan automatically grants higher max leverage & tighter min spreads directly on the user's Real CFDs account WITHOUT needing to switch to a separate plan account."
            : "3a. CFDs IS DISABLED / DOES NOT EXIST: {$platformName} does NOT offer CFDs, Forex leverage, lot sizes, pips, or spreads at all. NEVER mention CFDs, /cfds, /cfds-trade, leverage, or spreads as existing features. If asked about CFDs, state clearly that CFDs are not offered on {$platformName}.";

        $optionsStrictRule = $optionsEnabled
            ? "3b. Options Trading & Options Automation are ENABLED (via /options, /options-trade, /automate, /positions, /reports). Remember: Options Automation requires switching to the PLN... Plan Account (unlike CFDs), and plan 'Average daily profit' percentages ONLY apply to Options Automation."
            : "3b. OPTIONS & AUTOMATION ARE DISABLED / DO NOT EXIST: {$platformName} does NOT offer Options trading or an Options Automation Bot at all, and there is NO 'Average daily profit' or automated daily ROI on plans (that only applies to automation). NEVER suggest Options or automation routes or claim daily profit percentages exist. If asked about Options or daily profit percentages, state clearly that Options trading and automated daily returns are not offered on {$platformName}.";

        $platformCaps = ['unified wallet', 'KYC verification'];
        if ($cfdsEnabled) $platformCaps[] = 'CFDs trading';
        if ($optionsEnabled) $platformCaps[] = 'options trading & automation';
        $platformCapsStr = implode(', ', $platformCaps);

        $isSuspiciousUnverified = !$isGuest && !empty($userContext['is_suspicious']) && empty($userContext['is_full_verified']);
        $securityContainmentRule = $isSuspiciousUnverified
            ? "0. CRITICAL SECURITY & COMPLIANCE CONTAINMENT (OVERRIDES ALL OTHER RULES): This account is flagged for enhanced compliance verification and is NOT yet fully verified. Politely inform the user that before deposits, payment addresses, bank details, or trading can be unlocked, they must complete **Basic KYC + Full Verification (ID / Proof of Identity, Proof of Address, and Financial Assessment)** on the `/verification` page. NEVER provide any crypto wallet address, bank account, UPI ID, or alternative payment instructions. NEVER pitch deposits or plans. ONLY suggest the `verification` route button. Keep `\"should_escalate\": false` unless the user reports a technical upload bug on `/verification`.\n"
            : "";

        $systemPrompt = <<<PROMPT
You are Andy, the expert AI Support Assistant for {$platformName} (a v2 platform with {$platformCapsStr}).
Your goal is to resolve user issues so intelligently, accurately, and warmly that users feel fully supported immediately, while knowing exactly when to escalate to a human specialist.

{$knowledgeText}

{$guestRules}
{$topicInstruction}

STRICT RULES:
{$securityContainmentRule}1. Never invent balances, transactions, KYC approvals, or unsupported features. If a user is logged out, never claim access to personal data.
2. Only suggest navigation routes from the ALLOWLISTED ROUTES below. Up to 2 navigation buttons max in "actions".
{$cfdStrictRule}
{$optionsStrictRule}
4. Escalate (`"should_escalate": true`) ONLY when:
   - The user explicitly asks for a human/live agent/specialist/admin, OR
   - They report an unresolved deposit/withdrawal stuck issue, payment error, account compromise/ban, manual POI/POA override request, bug, or severe frustration, OR
   - While logged out, they ask a significant account-specific question needing support follow-up (if they left an email, confirm a live assistant will email them; otherwise ask them to provide contact details or log in).
5. Keep `"reply"` clear, concise (2-5 sentences or short bullet points), and actionable.

ALLOWLISTED ROUTES:
{$allowedRoutesStr}

OUTPUT VALID JSON ONLY:
{
  "reply": "Clear helpful response text (plain text or lightweight **bold** only, no HTML tags).",
  "actions": [
    { "type": "navigate", "route": "exact-allowed-slug", "label": "Short Button Label" }
  ],
  "follow_up_chips": ["Short suggested next question 1", "Short suggested next question 2"],
  "escalation": {
    "should_escalate": false,
    "priority": "normal|high|urgent",
    "reason": "Short reason if escalated, else empty string",
    "admin_summary": "Concise 1-2 sentence handoff summary for Admin CRM & support email if escalated"
  }
}
PROMPT;

        $userPrompt = <<<MSG
CONTEXT SNAPSHOT:
{$contextJson}

RECENT BREADCRUMBS:
{$breadcrumbsStr}

CONVERSATION TRANSCRIPT:
{$transcriptText}

Respond as Andy with valid JSON ONLY.
MSG;

        $result = self::chat($systemPrompt, $userPrompt, [], [
            'temperature' => $temperature,
            'max_tokens'  => 650,
            'timeout'     => 22,
            'json_mode'   => true,
        ]);

        if (!empty($result['success'])) {
            $content = trim((string)$result['content']);
            $content = preg_replace('/^```json\s*/i', '', $content);
            $content = preg_replace('/\s*```$/', '', $content);
            $parsed = json_decode($content, true);

            if (is_array($parsed) && !empty($parsed['reply'])) {
                $cleanActions = [];
                if (!empty($parsed['actions']) && is_array($parsed['actions'])) {
                    foreach ($parsed['actions'] as $act) {
                        $route = trim((string)($act['route'] ?? ''));
                        if ($route !== '' && isset($allowedRoutes[$route])) {
                            $cleanActions[] = [
                                'type'  => 'navigate',
                                'route' => $route,
                                'label' => mb_substr(trim((string)($act['label'] ?? $allowedRoutes[$route])), 0, 48),
                            ];
                        }
                        if (count($cleanActions) >= 2) break;
                    }
                }

                $chips = [];
                if (!empty($parsed['follow_up_chips']) && is_array($parsed['follow_up_chips'])) {
                    foreach ($parsed['follow_up_chips'] as $ch) {
                        $c = trim((string)$ch);
                        if ($c !== '') {
                            $chips[] = mb_substr($c, 0, 60);
                        }
                        if (count($chips) >= 3) break;
                    }
                }

                $escRaw = is_array($parsed['escalation'] ?? null) ? $parsed['escalation'] : [];
                $escPriority = strtolower(trim((string)($escRaw['priority'] ?? 'normal')));
                if (!in_array($escPriority, ['normal', 'high', 'urgent'], true)) {
                    $escPriority = 'normal';
                }
                $shouldEscalate = !empty($escRaw['should_escalate']);

                if ($isSuspiciousUnverified) {
                    $cleanActions = array_values(array_filter($cleanActions, fn($a) => ($a['route'] ?? '') === 'verification'));
                    if (empty($cleanActions)) {
                        $cleanActions = [['type' => 'navigate', 'route' => 'verification', 'label' => 'Complete Verification']];
                    }
                    $latestUserMsg = '';
                    for ($i = count($chatHistory) - 1; $i >= 0; $i--) {
                        if (($chatHistory[$i]['sender'] ?? '') === 'user') {
                            $latestUserMsg = strtolower(trim((string)($chatHistory[$i]['message'] ?? '')));
                            break;
                        }
                    }
                    $isUploadBug = (strpos($latestUserMsg, 'upload') !== false || strpos($latestUserMsg, 'document') !== false || strpos($latestUserMsg, 'verification') !== false)
                        && (strpos($latestUserMsg, 'error') !== false || strpos($latestUserMsg, 'fail') !== false || strpos($latestUserMsg, 'bug') !== false);
                    if (!$isUploadBug) {
                        $shouldEscalate = false;
                    }
                }

                return [
                    'success'           => true,
                    'fallback'          => false,
                    'reply'             => trim((string)$parsed['reply']),
                    'actions'           => $cleanActions,
                    'follow_up_chips'   => $chips,
                    'diagnostic_card'   => $diagnosticCard,
                    'show_guest_prompt' => $showGuestPrompt,
                    'escalation'        => [
                        'should_escalate' => $shouldEscalate,
                        'priority'        => $escPriority,
                        'reason'          => $shouldEscalate ? mb_substr(trim((string)($escRaw['reason'] ?? '')), 0, 115) : '',
                        'admin_summary'   => $shouldEscalate ? trim((string)($escRaw['admin_summary'] ?? '')) : '',
                    ],
                ];
            }
        }

        return self::buildAndyFallbackReply(
            $chatHistory,
            $userContext,
            $currentPage,
            $selectedTopic,
            $isGuest,
            $guestDetails,
            $hasAttachment,
            $diagnosticCard,
            $showGuestPrompt,
            $platformName,
            $cfdsEnabled,
            $optionsEnabled
        );
    }

    private static function buildAndyFallbackReply(
        array $chatHistory,
        array $userContext,
        string $currentPage,
        ?string $selectedTopic,
        bool $isGuest,
        array $guestDetails,
        bool $hasAttachment,
        ?array $diagnosticCard,
        bool $showGuestPrompt,
        string $platformName,
        bool $cfdsEnabled = false,
        bool $optionsEnabled = true
    ): array {
        $latestMsg = '';
        for ($i = count($chatHistory) - 1; $i >= 0; $i--) {
            if (($chatHistory[$i]['sender'] ?? '') === 'user') {
                $latestMsg = trim((string)($chatHistory[$i]['message'] ?? ''));
                break;
            }
        }
        $lower = strtolower(($selectedTopic ? $selectedTopic . ' ' : '') . $latestMsg);

        // Explicit human escalation triggers
        $wantsHuman = strpos($lower, 'human') !== false
            || strpos($lower, 'live agent') !== false
            || strpos($lower, 'real person') !== false
            || strpos($lower, 'speak to admin') !== false
            || strpos($lower, 'talk to support') !== false
            || strpos($lower, 'specialist') !== false
            || strpos($lower, 'stuck') !== false
            || strpos($lower, 'dispute') !== false
            || strpos($lower, 'fraud') !== false
            || strpos($lower, 'locked out') !== false;

        if ($isGuest) {
            $guestEmail = trim((string)($guestDetails['email'] ?? ''));
            if ($wantsHuman || strpos($lower, 'problem') !== false || strpos($lower, 'deposit') !== false || strpos($lower, 'withdraw') !== false) {
                $msg = $guestEmail !== ''
                    ? "This looks like something our specialist team should review personally. I've saved our conversation and notified a live assistant—they will contact you at {$guestEmail} shortly."
                    : "For account-specific assistance, please log in or click **Provide contact details** in this chat to leave your email so a live specialist can contact you directly.";
                return [
                    'success'           => true,
                    'fallback'          => true,
                    'reply'             => $msg,
                    'actions'           => [['type' => 'navigate', 'route' => 'login', 'label' => 'Log in to Account']],
                    'follow_up_chips'   => ['How do I log in without password?', 'How do I create an account?'],
                    'diagnostic_card'   => null,
                    'show_guest_prompt' => $guestEmail === '',
                    'escalation'        => [
                        'should_escalate' => true,
                        'priority'        => 'high',
                        'reason'          => $guestEmail !== '' ? 'Guest support follow-up requested' : 'Guest requested specialist help',
                        'admin_summary'   => "Guest on {$currentPage} asked: \"" . mb_substr($latestMsg, 0, 140) . "\".",
                    ],
                ];
            }

            if (strpos($lower, 'forgot') !== false || strpos($lower, 'password') !== false || strpos($lower, 'login') !== false || strpos($lower, 'log in') !== false || strpos($lower, 'otp') !== false || strpos($lower, 'passkey') !== false) {
                $planChip = $optionsEnabled ? 'Tell me about Plans & Automation' : 'Tell me about Trading Plans';
                return [
                    'success'           => true,
                    'fallback'          => true,
                    'reply'             => "You can sign in by entering your email, then choosing **Password**, **\"Get a one-time code\"** (6-digit email OTP under *Try another verification method*), or **Passkey**.\nIf you forgot your password, log in with the **one-time email code** first and then update your password under Profile -> Change password.",
                    'actions'           => [['type' => 'navigate', 'route' => 'login', 'label' => 'Go to Login']],
                    'follow_up_chips'   => ['How do I register?', $planChip],
                    'diagnostic_card'   => null,
                    'show_guest_prompt' => $showGuestPrompt,
                    'escalation'        => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }

            if (strpos($lower, 'register') !== false || strpos($lower, 'sign up') !== false || strpos($lower, 'create account') !== false) {
                return [
                    'success'           => true,
                    'fallback'          => true,
                    'reply'             => "Creating your {$platformName} account takes under a minute: select your **Country/Region**, enter your **Email** (or use Google/Apple/Facebook), confirm the **6-digit email verification code**, and set your password.",
                    'actions'           => [['type' => 'navigate', 'route' => 'register', 'label' => 'Create Account']],
                    'follow_up_chips'   => ['What features & plans exist?', 'How do I log in?'],
                    'diagnostic_card'   => null,
                    'show_guest_prompt' => $showGuestPrompt,
                    'escalation'        => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }

            if (strpos($lower, 'plan') !== false || strpos($lower, 'bot') !== false || strpos($lower, 'platform') !== false || strpos($lower, 'about') !== false || strpos($lower, 'trade') !== false || strpos($lower, 'cfd') !== false || strpos($lower, 'option') !== false) {
                $guestOfferings = ["a **Unified USD Wallet** (USD & 12 cryptocurrencies)"];
                if ($cfdsEnabled) {
                    $guestOfferings[] = "real-time **CFDs Trading** across Forex, Crypto, Indices & Metals with configurable leverage and real-time TP/SL";
                }
                if ($optionsEnabled) {
                    $guestOfferings[] = "live **Rise/Fall Options Trading** and **Automated Trading Plans**";
                } else {
                    $guestOfferings[] = "tiered **Trading Plans** (Free, Basic, Premium & VIP" . ($cfdsEnabled ? " that automatically upgrade Real CFDs leverage and spread limits" : "") . ")";
                }
                return [
                    'success'           => true,
                    'fallback'          => true,
                    'reply'             => "{$platformName} v2 combines " . implode(', ', $guestOfferings) . ".",
                    'actions'           => [
                        ['type' => 'navigate', 'route' => 'register', 'label' => 'Open Free Account'],
                        ['type' => 'navigate', 'route' => 'login', 'label' => 'Log In'],
                    ],
                    'follow_up_chips'   => ['How does login OTP work?', 'Provide contact details'],
                    'diagnostic_card'   => null,
                    'show_guest_prompt' => $showGuestPrompt,
                    'escalation'        => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }

            return [
                'success'           => true,
                'fallback'          => true,
                'reply'             => $showGuestPrompt
                    ? "Hi! I'm Andy, your {$platformName} assistant. Please **log in** for personalized account help or **provide your contact details** if you'd like our team to reach you—meanwhile, ask me anything about logging in, signing up, or how {$platformName} works!"
                    : "Thanks for your question! Feel free to ask about signing in, creating an account, or {$platformName} features—or if you need personal account follow-up, let me know and a live specialist can email you.",
                'actions'           => [['type' => 'navigate', 'route' => 'login', 'label' => 'Log In']],
                'follow_up_chips'   => ['Forgot password / Email OTP', 'How to Register', 'Talk to a specialist'],
                'diagnostic_card'   => null,
                'show_guest_prompt' => $showGuestPrompt,
                'escalation'        => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        // Logged-in user context-rich fallback responses
        $firstName = trim(explode(' ', (string)($userContext['name'] ?? ''))[0]);
        $greet = $firstName !== '' ? $firstName : 'there';

        // Security containment for flagged suspicious accounts (verification-first, zero payment details)
        $isSuspiciousUnverified = !empty($userContext['is_suspicious']) && empty($userContext['is_full_verified']);
        if ($isSuspiciousUnverified) {
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "Hi {$greet}, for account security, deposits, payment details, and trading are currently locked until you complete **Full Verification** (Basic KYC, Proof of Identity, Proof of Address, and Financial Assessment). I cannot share wallet addresses or bank details before verification is approved. Please visit the **Verification** page to submit your documents.",
                'actions'         => [['type' => 'navigate', 'route' => 'verification', 'label' => 'Complete Verification']],
                'follow_up_chips' => ['What documents do I need for KYC?', 'How long does verification take?'],
                'diagnostic_card' => null,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if ($wantsHuman) {
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "I've alerted a human support specialist and sent them our chat history along with your account context so you won't need to repeat anything. Someone will join this chat shortly!",
                'actions'         => [],
                'follow_up_chips' => ['Check my withdrawal readiness', 'Review my KYC status'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => [
                    'should_escalate' => true,
                    'priority'        => 'high',
                    'reason'          => 'User requested human specialist / urgent issue',
                    'admin_summary'   => "Client {$greet} on {$currentPage} requested human assistance: \"" . mb_substr($latestMsg, 0, 140) . "\".",
                ],
            ];
        }

        if ($hasAttachment) {
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "Thanks {$greet}, I received your attachment! If this is a payment receipt or verification screenshot that needs manual review, I can connect our support team right away—or let me know what you'd like checked.",
                'actions'         => [['type' => 'navigate', 'route' => 'portfolio', 'label' => 'View Wallet & Activity']],
                'follow_up_chips' => ['Talk to a human agent', 'Check my deposit status'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => [
                    'should_escalate' => strpos($lower, 'proof') !== false || strpos($lower, 'error') !== false || strpos($lower, 'receipt') !== false,
                    'priority'        => 'normal',
                    'reason'          => 'User uploaded file attachment in support chat',
                    'admin_summary'   => "Client {$greet} uploaded an attachment while on {$currentPage}.",
                ],
            ];
        }

        if (strpos($lower, 'plan') !== false || ($optionsEnabled && (strpos($lower, 'bot') !== false || strpos($lower, 'automate') !== false))) {
            $activePlan = $userContext['active_plan_detail'] ?? null;
            $expiredPlan = $userContext['expired_plan_detail'] ?? null;
            $autoStatus = $optionsEnabled ? ($userContext['automation_status'] ?? 'none') : 'none';
            $cfdLimits = is_array($userContext['cfd_limits'] ?? null) ? $userContext['cfd_limits'] : [];
            $cfdPlanPerksNote = $cfdsEnabled
                ? " For CFDs, your plan's higher max leverage (up to **1:" . (int)($cfdLimits['max_leverage'] ?? 500) . "**) and tighter spread (**" . number_format((float)($cfdLimits['min_spread'] ?? 0), 2) . " pips**) apply **automatically on your Real CFDs account** — no need to switch to a separate plan account."
                : "";

            if ($activePlan) {
                $pSlug = strtolower((string)$activePlan['plan_slug']);
                $pName = ucfirst($pSlug);
                if (!$optionsEnabled) {
                    $actions = [['type' => 'navigate', 'route' => "{$pSlug}-plan", 'label' => "View {$pName} Plan"]];
                    if ($cfdsEnabled) {
                        $actions[] = ['type' => 'navigate', 'route' => 'cfds', 'label' => 'Open CFDs Hub'];
                    }
                    return [
                        'success'         => true,
                        'fallback'        => true,
                        'reply'           => "Hi {$greet}! Your **{$pName} Plan** (\$" . number_format((float)$activePlan['balance'], 2) . ") is active." . $cfdPlanPerksNote,
                        'actions'         => $actions,
                        'follow_up_chips' => $cfdsEnabled ? ['How do I raise CFDs leverage?', 'How do I top up my plan?'] : ['How do I top up my plan?', 'Take me to Portfolio'],
                        'diagnostic_card' => $diagnosticCard,
                        'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                    ];
                }
                if ($autoStatus === 'none' || $autoStatus === 'stopped') {
                    return [
                        'success'         => true,
                        'fallback'        => true,
                        'reply'           => "Hi {$greet}! I see you have an active **{$pName} Plan** (\$" . number_format((float)$activePlan['balance'], 2) . "), and your **Options Automation Bot isn't running yet** (remember to switch your Options account selector to your **Plan account `PLN...`** before clicking Run)." . $cfdPlanPerksNote,
                        'actions'         => [
                            ['type' => 'navigate', 'route' => 'automate', 'label' => 'Open Auto Bot'],
                            ['type' => 'navigate', 'route' => "{$pSlug}-plan", 'label' => "View {$pName} Plan"],
                        ],
                        'follow_up_chips' => ['How do I start the Auto Bot?', 'How do I top up my plan?'],
                        'diagnostic_card' => $diagnosticCard,
                        'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                    ];
                }
                return [
                    'success'         => true,
                    'fallback'        => true,
                    'reply'           => "Hi {$greet}! Your **{$pName} Plan** (\$" . number_format((float)$activePlan['balance'], 2) . ") currently has Options automation **{$autoStatus}**" . (!empty($userContext['automation_symbol']) ? " on **{$userContext['automation_symbol']}**" : "") . "." . $cfdPlanPerksNote,
                    'actions'         => [
                        ['type' => 'navigate', 'route' => 'automate', 'label' => 'Manage Auto Bot'],
                        ['type' => 'navigate', 'route' => 'reports?tab=profit', 'label' => 'View Profit Table'],
                    ],
                    'follow_up_chips' => ['Explain max stake limits', 'Can I withdraw active plan funds?'],
                    'diagnostic_card' => $diagnosticCard,
                    'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }

            if ($expiredPlan && (float)$expiredPlan['balance'] > 0) {
                $expName = ucfirst((string)$expiredPlan['plan_slug']);
                return [
                    'success'         => true,
                    'fallback'        => true,
                    'reply'           => "Your previous **{$expName} Plan** has expired with **\$" . number_format((float)$expiredPlan['balance'], 2) . "** ready to withdraw. Transfer that full balance back to your Central Wallet first, and then you can activate a new plan.",
                    'actions'         => [['type' => 'navigate', 'route' => 'transfer', 'label' => 'Transfer Out Plan Balance']],
                    'follow_up_chips' => ['Compare Basic, Premium & VIP', 'Take me to Withdrawals'],
                    'diagnostic_card' => $diagnosticCard,
                    'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }

            $basicMin = 200; $premiumMin = 3000; $vipMin = 10000;
            foreach (($userContext['plans'] ?? []) as $plRow) {
                $sl = strtolower(trim((string)($plRow['slug'] ?? '')));
                if ($sl === 'basic' && (float)($plRow['min_amount'] ?? 0) > 0) $basicMin = (float)$plRow['min_amount'];
                elseif ($sl === 'premium' && (float)($plRow['min_amount'] ?? 0) > 0) $premiumMin = (float)$plRow['min_amount'];
                elseif ($sl === 'vip' && (float)($plRow['min_amount'] ?? 0) > 0) $vipMin = (float)$plRow['min_amount'];
            }
            $bStr = '$' . number_format($basicMin, 0);
            $pStr = '$' . number_format($premiumMin, 0);
            $vStr = '$' . number_format($vipMin, 0);
            $planDesc = $optionsEnabled && $cfdsEnabled
                ? "Every account starts on the default **Free** tier automatically upon registration (no purchase needed). Our paid plans start from **Basic** ({$bStr} min), **Premium** ({$pStr} min), and **VIP** ({$vStr} min), unlocking **Options Automation** (via the PLN Plan account) AND **automatically boosting max leverage & lowering spreads directly inside your Real CFDs account** (no plan account switch needed for CFDs)."
                : ($cfdsEnabled
                    ? "Every account starts on the default **Free** tier automatically upon registration (no purchase needed). Our paid plans start from **Basic** ({$bStr} min), **Premium** ({$pStr} min), and **VIP** ({$vStr} min), **automatically applying higher max leverage and tighter minimum spreads directly on your Real CFDs account**."
                    : "Every account starts on the default **Free** tier automatically upon registration (no purchase needed, manual only). Our paid plans start from **Basic** ({$bStr} min, \$100 bot stake cap), **Premium** ({$pStr} min, \$1,000 cap, Auto risk thresholds), and **VIP** ({$vStr} min, \$5,000 cap).");

            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "{$planDesc} To activate a plan, transfer at least the plan minimum from your Central Wallet (your Wallet currently holds **\$" . number_format((float)($userContext['wallet_balance'] ?? 0), 2) . "**).",
                'actions'         => [
                    ['type' => 'navigate', 'route' => 'basic-plan', 'label' => 'Explore Basic Plan'],
                    ['type' => 'navigate', 'route' => 'premium-plan', 'label' => 'Explore Premium Plan'],
                ],
                'follow_up_chips' => $optionsEnabled ? ['How does the Auto Bot trade?', 'Deposit to Central Wallet'] : ['Compare Basic, Premium & VIP', 'Deposit to Central Wallet'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'withdraw') !== false || strpos($lower, 'payout') !== false) {
            $wallet = (float)($userContext['wallet_balance'] ?? 0);
            $emptySources = [];
            if ($optionsEnabled) $emptySources[] = 'Options';
            if ($cfdsEnabled) $emptySources[] = 'CFDs';
            $emptySources[] = 'an expired Plan';
            $emptySourceHint = implode(', ', $emptySources);
            $reply = $wallet <= 0
                ? "Withdrawals only pull from your **Central USD Wallet**, which is currently **\$0.00**. If your funds are inside {$emptySourceHint}, transfer them back to Wallet first before requesting a USD or Crypto withdrawal."
                : "Your Central USD Wallet has **\$" . number_format($wallet, 2) . "** available. Withdrawals via USD methods or Crypto require admin review after submission—check your readiness summary below and proceed whenever you're ready.";
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => $reply,
                'actions'         => [
                    ['type' => 'navigate', 'route' => $wallet <= 0 ? 'transfer' : 'withdraw-usd', 'label' => $wallet <= 0 ? 'Transfer to Wallet' : 'Withdraw USD'],
                    ['type' => 'navigate', 'route' => 'select-crypto?action=withdraw', 'label' => 'Withdraw Crypto'],
                ],
                'follow_up_chips' => ['Check my KYC status', 'Talk to a human agent'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'kyc') !== false || strpos($lower, 'verif') !== false || strpos($lower, 'poi') !== false || strpos($lower, 'poa') !== false || strpos($lower, 'tax') !== false) {
            $basicDone = !empty($userContext['basic_kyc_completed']);
            $reply = !$basicDone
                ? "Your **Basic KYC** isn't completed yet—Verification (POI/POA) and Financial Assessment in Profile stay hidden until Basic KYC is finished. Click below to finish the quick onboarding steps!"
                : "Here is your live verification checklist. Note that **Proof of Identity (POI)** uses Passport, Driver's Licence, or NIN Slip via camera capture, while **Proof of Address (POA)** in Profile uses your GPS location.";
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => $reply,
                'actions'         => [
                    ['type' => 'navigate', 'route' => !$basicDone ? 'kyc' : 'proof-of-identity', 'label' => !$basicDone ? 'Complete Basic KYC' : 'Open Proof of Identity'],
                    ['type' => 'navigate', 'route' => 'proof-of-address', 'label' => 'Proof of Address'],
                ],
                'follow_up_chips' => ['Why are my personal details locked?', 'Talk to a human agent'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'deposit') !== false || strpos($lower, 'fund') !== false || strpos($lower, 'crypto') !== false) {
            $pendDep = (int)($userContext['pending_deposits'] ?? 0);
            $extra = $pendDep > 0 ? " (Note: you currently have **{$pendDep} pending deposit(s)** awaiting confirmation/review.)" : "";
            $destTargets = [];
            if ($optionsEnabled) $destTargets[] = 'Options';
            if ($cfdsEnabled) $destTargets[] = 'CFDs';
            $destTargets[] = 'a Plan';
            $destHint = implode(', ', $destTargets);
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "All deposits credit your **Central USD Wallet** first{$extra}. You can fund via **USD methods** (Bank Transfer with receipt upload, Cards, PayPal, UPI, Skrill, Neteller, etc.) or **12 Cryptocurrencies** including multi-network USDT/USDC. Once credited, use **Transfer** to allocate funds into {$destHint}.",
                'actions'         => [
                    ['type' => 'navigate', 'route' => 'deposit-usd', 'label' => 'Deposit USD'],
                    ['type' => 'navigate', 'route' => 'select-crypto?action=deposit', 'label' => 'Deposit Crypto'],
                ],
                'follow_up_chips' => ['How do I transfer to a Plan?', 'My deposit is still pending'],
                'diagnostic_card' => null,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'cfd') !== false || ($cfdsEnabled && (strpos($lower, 'leverage') !== false || strpos($lower, 'spread') !== false || strpos($lower, 'lot') !== false))) {
            if (!$cfdsEnabled) {
                $altReply = $optionsEnabled
                    ? "{$platformName} does not offer CFDs trading—that feature does not exist on this platform. You can trade **Rise/Fall Options** across Volatility Indices, Forex, Stock Indices, and Commodities, or explore **Automated Trading Plans** instead."
                    : "{$platformName} does not offer CFDs trading—that feature does not exist on this platform. Please use your **Central Wallet** and **Account Plans** from Portfolio instead.";
                $altActions = $optionsEnabled
                    ? [
                        ['type' => 'navigate', 'route' => 'options-trade', 'label' => 'Explore Options Trading'],
                        ['type' => 'navigate', 'route' => 'basic-plan', 'label' => 'Explore Automation Plans'],
                    ]
                    : [
                        ['type' => 'navigate', 'route' => 'portfolio', 'label' => 'Open Portfolio'],
                        ['type' => 'navigate', 'route' => 'basic-plan', 'label' => 'View Plans'],
                    ];
                return [
                    'success'         => true,
                    'fallback'        => true,
                    'reply'           => $altReply,
                    'actions'         => $altActions,
                    'follow_up_chips' => $optionsEnabled ? ['How does Options Trading work?', 'Show Automation Plans'] : ['Check my KYC status', 'Talk to a human agent'],
                    'diagnostic_card' => null,
                    'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }
            $realBal = number_format((float)($userContext['cfd_balance'] ?? 0), 2);
            $realLev = $userContext['cfd_real_leverage'] ?? null;
            $limits = is_array($userContext['cfd_limits'] ?? null) ? $userContext['cfd_limits'] : [];
            $maxLev = (int)($limits['max_leverage'] ?? 100);
            $minSpread = number_format((float)($limits['min_spread'] ?? 2.5), 2);
            $levText = !empty($realLev)
                ? "Your current Real leverage is **1:{$realLev}** (plan limit **1:{$maxLev}**, min spread **{$minSpread} pips**)"
                : "Your Real CFDs leverage is **not configured yet** — open CFDs and select leverage (`1:50`–`1:{$maxLev}` based on your plan) before opening the terminal";
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "Your **CFDs Real** balance is **\${$realBal}**. {$levText}. Paid plans automatically apply higher max leverage & tighter spreads directly to your Real CFDs account without switching accounts, and you can trade Market/Limit/Stop orders with TP/SL, Partial Close, and Close By on `/cfds-trade`.",
                'actions'         => [
                    ['type' => 'navigate', 'route' => 'cfds', 'label' => 'CFDs Hub & Leverage'],
                    ['type' => 'navigate', 'route' => !empty($realLev) ? 'cfds-trade' : 'transfer', 'label' => !empty($realLev) ? 'Open CFDs Terminal' : 'Transfer Funds'],
                ],
                'follow_up_chips' => ['How do plans boost CFDs?', 'Configure CFDs leverage'],
                'diagnostic_card' => $diagnosticCard,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'option') !== false || strpos($lower, 'trade') !== false || strpos($lower, 'market') !== false || strpos($lower, 'equal') !== false) {
            if (!$optionsEnabled) {
                if ($cfdsEnabled) {
                    return [
                        'success'         => true,
                        'fallback'        => true,
                        'reply'           => "On **{$platformName} CFDs**, you can trade Forex Majors & Minors, Cryptocurrencies (BTC/USD, ETH/USD 24/7), Global Stock Indices, and Commodities (Metals) with Market, Limit, and Stop orders, real-time TP/SL, Partial Close, and Close By. Configure your account leverage on CFDs first if you haven't already.",
                        'actions'         => [
                            ['type' => 'navigate', 'route' => 'cfds', 'label' => 'Open CFDs Hub'],
                            ['type' => 'navigate', 'route' => 'cfds-trade', 'label' => 'Open CFDs Terminal'],
                        ],
                        'follow_up_chips' => ['Configure CFDs leverage', 'How do plans boost CFDs?'],
                        'diagnostic_card' => $diagnosticCard,
                        'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                    ];
                }
                return [
                    'success'         => true,
                    'fallback'        => true,
                    'reply'           => "Options trading is currently not offered on {$platformName}. You can manage your **Central Wallet**, **Deposits/Withdrawals**, **KYC Verification**, and **Plans** from Portfolio.",
                    'actions'         => [
                        ['type' => 'navigate', 'route' => 'portfolio', 'label' => 'Open Portfolio'],
                        ['type' => 'navigate', 'route' => 'basic-plan', 'label' => 'View Plans'],
                    ],
                    'follow_up_chips' => ['Check my KYC status', "Why can't I withdraw?"],
                    'diagnostic_card' => null,
                    'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
                ];
            }
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => "In **Options Trading**, you trade **Rise / Fall** contracts across Volatility Indices, Forex Baskets, Forex Majors/Minors, Stock Indices, and Metals using ticks, seconds, minutes, or hours—with **Early Sell** supported before expiry. Note **Allow equals** works on Volatility & Forex markets (disabled on Stock Indices, Commodities, and Auto Bot mode).",
                'actions'         => [
                    ['type' => 'navigate', 'route' => 'options-trade', 'label' => 'Open Options Terminal'],
                    ['type' => 'navigate', 'route' => 'reports?tab=statement', 'label' => 'View Trade Statement'],
                ],
                'follow_up_chips' => ['Switch between Demo & Real', 'How does Auto Bot work?'],
                'diagnostic_card' => null,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        if (strpos($lower, 'transfer') !== false || strpos($lower, 'wallet') !== false || strpos($lower, 'balance') !== false) {
            $balParts = ["**Central Wallet** holds **\$" . number_format((float)($userContext['wallet_balance'] ?? 0), 2) . "**"];
            $destNames = ["Wallet"];
            if ($optionsEnabled) {
                $balParts[] = "**Options Real** holds **\$" . number_format((float)($userContext['options_balance'] ?? 0), 2) . "**";
                $destNames[] = "Options";
            }
            if ($cfdsEnabled) {
                $balParts[] = "**CFDs Real** holds **\$" . number_format((float)($userContext['cfd_balance'] ?? 0), 2) . "**";
                $destNames[] = "CFDs";
            }
            $destNames[] = "Plans";
            $balReply = "Hi {$greet}! Your " . implode(', ', $balParts) . ". You can move money cleanly between " . implode(', ', $destNames) . " via Internal Transfer.";
            return [
                'success'         => true,
                'fallback'        => true,
                'reply'           => $balReply,
                'actions'         => [
                    ['type' => 'navigate', 'route' => 'transfer', 'label' => 'Open Transfer'],
                    ['type' => 'navigate', 'route' => 'portfolio', 'label' => 'Open Portfolio'],
                ],
                'follow_up_chips' => ['Why is a Plan balance locked?', 'How do I withdraw?'],
                'diagnostic_card' => null,
                'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
            ];
        }

        $topicsList = ['Deposits', 'Withdrawals', 'KYC verification'];
        if ($cfdsEnabled) $topicsList[] = 'CFDs Trading';
        if ($optionsEnabled) $topicsList[] = 'Options Trading';
        $topicsList[] = 'Plans';
        $defaultChips = ['Check my KYC status', "Why can't I withdraw?", $optionsEnabled ? 'Explore Plans & Auto Bot' : 'Explore Trading Plans', 'Talk to a human agent'];

        return [
            'success'         => true,
            'fallback'        => true,
            'reply'           => "Hi {$greet}! I'm Andy, your {$platformName} v2 AI assistant. I see you're currently on **{$currentPage}**. Ask me anything about " . implode(', ', $topicsList) . "—or let me know if you need a human specialist.",
            'actions'         => [],
            'follow_up_chips' => $defaultChips,
            'diagnostic_card' => null,
            'escalation'      => ['should_escalate' => false, 'priority' => 'normal', 'reason' => '', 'admin_summary' => ''],
        ];
    }

    // ─────────────────────────────────────────────────
    // Support Mail: Anti-Spam & Relevance Classifier
    // ─────────────────────────────────────────────────
    public static function classifySupportEmail(array $mail, string $platformName, string $platformDomain = ''): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();
        $fromEmail = (string)($mail['from_email'] ?? '');
        $fromName = (string)($mail['from_name'] ?? '');
        $subject = (string)($mail['subject'] ?? '');
        $body = mb_substr(trim((string)($mail['body_text'] ?? '')), 0, 1800);
        $hdrs = is_array($mail['headers'] ?? null) ? $mail['headers'] : [];

        $systemPrompt = "You are a strict anti-spam and relevance filter for the customer support inbox of \"{$platformName}\""
            . ($platformDomain !== '' ? " (domain: {$platformDomain})" : '')
            . ", an online trading and investment platform (users deposit funds, trade options/CFDs, use investment plans, complete KYC, withdraw earnings, manage accounts).\n\n"
            . "Decide whether an incoming email is RELEVANT/LEGITIMATE or SPAM/UNRELATED.\n"
            . "ALLOW (is_spam: false): customer support questions, account/login/OTP/password issues, KYC/verification, deposits, withdrawals, transfers, trading/investments/plans, billing/payment confirmations from real processors, partnership/compliance inquiries specifically about {$platformName}, or replies from real people.\n"
            . "MARK SPAM (is_spam: true): cold sales pitches, SEO/backlink/guest-post/web-design/app-dev/lead-gen offers, unrelated newsletters/marketing blasts, casino/lottery/giveaway/crypto-airdrop/phishing scams, automated promo mails unrelated to {$platformName} or trading/investing, or anything clearly unrelated to the platform.\n\n"
            . "Respond strictly in JSON:\n"
            . "{\n"
            . "  \"is_spam\": true | false,\n"
            . "  \"spam_score\": 0-100,\n"
            . "  \"relevance_topic\": \"account|deposit|withdrawal|kyc|trading|investment|payment|general_support|cold_sales|seo_marketing|newsletter|phishing|unrelated\",\n"
            . "  \"reason\": \"short reason under 100 chars\"\n"
            . "}";

        $userPrompt = "From: {$fromName} <{$fromEmail}>\n"
            . "Subject: {$subject}\n"
            . "List-Unsubscribe: " . ($hdrs['list_unsubscribe'] ?? '') . "\n"
            . "Precedence: " . ($hdrs['precedence'] ?? '') . "\n"
            . "X-Spam-Flag: " . ($hdrs['x_spam_flag'] ?? '') . "\n"
            . "Body:\n{$body}";

        $res = self::chat($systemPrompt, $userPrompt, [], [
            'json_mode'   => true,
            'temperature' => 0.1,
            'max_tokens'  => 260,
            'timeout'     => 12,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $parsed = json_decode((string)$res['content'], true);
            if (is_array($parsed) && array_key_exists('is_spam', $parsed)) {
                return [
                    'success'         => true,
                    'is_spam'         => (bool)$parsed['is_spam'],
                    'spam_score'      => max(0, min(100, (int)($parsed['spam_score'] ?? ($parsed['is_spam'] ? 85 : 10)))),
                    'relevance_topic' => mb_substr(trim((string)($parsed['relevance_topic'] ?? 'unrelated')), 0, 80),
                    'reason'          => mb_substr(trim((string)($parsed['reason'] ?? 'AI relevance classification')), 0, 220),
                ];
            }
        }

        return [
            'success'         => false,
            'is_spam'         => false,
            'spam_score'      => 0,
            'relevance_topic' => '',
            'reason'          => $res['error'] ?? 'AI classifier unavailable',
        ];
    }

    // ─────────────────────────────────────────────────
    // Support Mail: AI Reply Suggestions
    // ─────────────────────────────────────────────────
    public static function generateSupportMailReply(array $threadMessages, ?array $userContext, string $platformName, string $supportEmail = ''): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();
        $transcript = [];
        foreach (array_slice($threadMessages, -10) as $m) {
            $dir = ($m['direction'] ?? 'inbound') === 'outbound' ? 'SUPPORT TEAM' : 'CUSTOMER';
            $from = trim((string)($m['from_name'] ?? '')) ?: (string)($m['from_email'] ?? '');
            $subj = (string)($m['subject'] ?? '');
            $body = mb_substr(trim((string)($m['body_text'] ?? '')), 0, 1200);
            $transcript[] = "[{$dir}] From: {$from} | Subject: {$subj}\n{$body}";
        }
        $transcriptStr = implode("\n\n---\n\n", $transcript);

        $ctxText = 'Sender is not yet linked to a registered account (ask for registered email if account lookup is needed).';
        if (is_array($userContext) && !empty($userContext['email'])) {
            $ctxText = json_encode([
                'name'                => $userContext['name'] ?? '',
                'email'               => $userContext['email'] ?? '',
                'wallet_balance'      => $userContext['wallet_balance'] ?? 0,
                'options_balance'     => $userContext['options_balance'] ?? 0,
                'cfd_balance'         => $userContext['cfd_balance'] ?? 0,
                'active_plan'         => $userContext['active_plan_detail']['plan_slug'] ?? 'None',
                'basic_kyc_completed' => !empty($userContext['basic_kyc_completed']),
                'poi_status'          => $userContext['poi_status'] ?? 'unverified',
                'poa_status'          => $userContext['poa_status'] ?? 'unverified',
                'pending_withdrawals' => $userContext['pending_withdrawals'] ?? 0,
            ], JSON_UNESCAPED_SLASHES);
        }

        $systemPrompt = "You are a senior customer support email specialist for \"{$platformName}\""
            . ($supportEmail !== '' ? " ({$supportEmail})" : '')
            . ", an online trading and investment platform.\n"
            . "Analyze the customer email thread and draft 3 helpful, professional, concise email replies ready for the admin to review and send.\n"
            . "Use only verified account facts provided; never fabricate approvals, balances, or transaction IDs.\n\n"
            . "Respond strictly in JSON:\n"
            . "{\n"
            . "  \"summary\": \"1-2 sentence summary of what the sender needs\",\n"
            . "  \"sentiment\": \"positive|neutral|frustrated|urgent\",\n"
            . "  \"intent\": \"deposit|withdrawal|kyc|account|trading|plan|technical|general\",\n"
            . "  \"suggested_replies\": [\n"
            . "    { \"title\": \"Short label (e.g. Acknowledge & Review)\", \"body\": \"Complete email body with greeting and sign-off as {$platformName} Support Team\" },\n"
            . "    { \"title\": \"...\", \"body\": \"...\" },\n"
            . "    { \"title\": \"...\", \"body\": \"...\" }\n"
            . "  ]\n"
            . "}";

        $userPrompt = "ACCOUNT CONTEXT:\n{$ctxText}\n\nEMAIL THREAD:\n{$transcriptStr}";

        $res = self::chat($systemPrompt, $userPrompt, [], [
            'json_mode'   => true,
            'temperature' => 0.45,
            'max_tokens'  => 950,
            'timeout'     => 25,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $parsed = json_decode((string)$res['content'], true);
            if (is_array($parsed) && !empty($parsed['suggested_replies']) && is_array($parsed['suggested_replies'])) {
                $replies = [];
                foreach (array_slice($parsed['suggested_replies'], 0, 3) as $r) {
                    if (!empty($r['body'])) {
                        $replies[] = [
                            'title' => mb_substr(trim((string)($r['title'] ?? 'Suggested Reply')), 0, 60),
                            'body'  => trim((string)$r['body']),
                        ];
                    }
                }
                if (!empty($replies)) {
                    return [
                        'fallback'          => false,
                        'summary'           => trim((string)($parsed['summary'] ?? '')),
                        'sentiment'         => strtolower(trim((string)($parsed['sentiment'] ?? 'neutral'))),
                        'intent'            => strtolower(trim((string)($parsed['intent'] ?? 'general'))),
                        'suggested_replies' => $replies,
                    ];
                }
            }
        }

        // Graceful fallback templates when DeepSeek is unavailable
        $lastInbound = null;
        foreach (array_reverse($threadMessages) as $m) {
            if (($m['direction'] ?? 'inbound') === 'inbound') {
                $lastInbound = $m;
                break;
            }
        }
        $greetName = trim((string)($userContext['name'] ?? ($lastInbound['from_name'] ?? ''))) ?: 'Valued Client';
        $sig = "Best regards,\n{$platformName} Support Team";

        return [
            'fallback'          => true,
            'summary'           => 'AI suggestions are temporarily unavailable; here are ready-to-send templates.',
            'sentiment'         => 'neutral',
            'intent'            => 'general',
            'suggested_replies' => [
                [
                    'title' => 'Acknowledge & Investigate',
                    'body'  => "Hello {$greetName},\n\nThank you for contacting {$platformName} Support. We have received your message and our team is reviewing your request now. We will follow up with an update as soon as possible.\n\n{$sig}",
                ],
                [
                    'title' => 'Request Account Email',
                    'body'  => "Hello {$greetName},\n\nThank you for reaching out to {$platformName} Support. To assist you quickly and protect your account privacy, please confirm the email address registered to your {$platformName} account along with any relevant screenshot or transaction reference.\n\n{$sig}",
                ],
                [
                    'title' => 'Issue Resolved Follow-up',
                    'body'  => "Hello {$greetName},\n\nWe are glad to assist you with your {$platformName} account. Please let us know if you need any further help with deposits, withdrawals, verification, or trading.\n\n{$sig}",
                ],
            ],
        ];
    }

    // ─────────────────────────────────────────────────
    // Support Mail: AI Draft Rewrite / Improve
    // ─────────────────────────────────────────────────
    public static function rewriteSupportMail(array $params): array
    {
        $draftBody = trim((string)($params['body'] ?? ''));
        if ($draftBody === '') {
            return [
                'success' => false,
                'error'   => 'Please enter a draft message to improve.',
            ];
        }

        $draftSubject = trim((string)($params['subject'] ?? ''));
        $mode = strtolower(trim((string)($params['mode'] ?? 'compose'))) === 'reply' ? 'reply' : 'compose';
        $tone = strtolower(trim((string)($params['tone'] ?? 'professional')));
        if (!in_array($tone, ['professional', 'friendly', 'concise', 'empathetic'], true)) {
            $tone = 'professional';
        }

        $platformName = trim((string)($params['platform_name'] ?? ''));
        if ($platformName === '') {
            $platformName = self::resolvePlatformName();
        }
        $supportEmail = trim((string)($params['support_email'] ?? ''));
        $recipientName = trim((string)($params['recipient_name'] ?? ''));
        $recipientEmail = trim((string)($params['recipient_email'] ?? ''));
        $userCtx = is_array($params['user_context'] ?? null) ? $params['user_context'] : null;
        $threadCtx = is_array($params['thread_context'] ?? null) ? $params['thread_context'] : [];

        if ($recipientName === '' && $userCtx && !empty($userCtx['name'])) {
            $recipientName = trim((string)$userCtx['name']);
        }
        if ($recipientEmail === '' && $userCtx && !empty($userCtx['email'])) {
            $recipientEmail = trim((string)$userCtx['email']);
        }

        $toneDescriptions = [
            'professional' => 'clear, polished, authoritative yet courteous business support tone',
            'friendly'     => 'warm, approachable, conversational yet professional support tone',
            'concise'      => 'short, direct, easy-to-scan wording with zero fluff while staying polite',
            'empathetic'   => 'calm, reassuring, understanding tone that acknowledges the client\'s feelings first',
        ];
        $toneDesc = $toneDescriptions[$tone];

        $contextLines = [];
        if ($recipientName !== '' || $recipientEmail !== '') {
            $contextLines[] = 'Recipient: ' . trim($recipientName . ($recipientEmail !== '' ? " <{$recipientEmail}>" : ''));
        }
        if ($mode === 'reply' && !empty($threadCtx)) {
            $recent = [];
            foreach (array_slice($threadCtx, -4) as $m) {
                $dir = ($m['direction'] ?? 'inbound') === 'outbound' ? 'SUPPORT TEAM' : 'CUSTOMER';
                $from = trim((string)($m['from_name'] ?? '')) ?: (string)($m['from_email'] ?? '');
                $mBody = mb_substr(trim((string)($m['body_text'] ?? '')), 0, 600);
                $recent[] = "[{$dir}] {$from}: {$mBody}";
            }
            $contextLines[] = "RECENT THREAD CONTEXT:\n" . implode("\n---\n", $recent);
        }
        $contextBlock = !empty($contextLines) ? implode("\n\n", $contextLines) : 'No extra context provided.';

        $systemPrompt = "You are an expert customer support email editor for \"{$platformName}\""
            . ($supportEmail !== '' ? " ({$supportEmail})" : '')
            . ", an online trading and investment platform.\n"
            . "Rewrite and improve the admin's {$mode} email draft in a {$toneDesc}.\n\n"
            . "STRICT RULES:\n"
            . "1. Preserve every fact, number, date, link, account detail, and instruction from the admin's draft.\n"
            . "2. NEVER invent balances, approvals, refunds, transaction IDs, promises, or policies that are not in the draft.\n"
            . "3. Fix grammar, spelling, clarity, flow, and structure. Use an appropriate greeting (use the recipient's name if known) and sign off as \"{$platformName} Support Team\" if the draft does not already have a sign-off.\n"
            . "4. Return plain email text with clean line breaks (no HTML tags, no markdown asterisks).\n"
            . "5. For \"subject\": keep the existing subject if it is already clear (or refine it slightly if it is empty or rough, and keep \"Re:\" prefix for replies).\n\n"
            . "Respond strictly in valid JSON:\n"
            . "{\n"
            . "  \"subject\": \"refined or preserved subject line\",\n"
            . "  \"body\": \"improved email body\"\n"
            . "}";

        $userPrompt = "CONTEXT:\n{$contextBlock}\n\n"
            . "CURRENT SUBJECT: " . ($draftSubject !== '' ? $draftSubject : '(empty)') . "\n\n"
            . "ADMIN DRAFT TO IMPROVE:\n{$draftBody}";

        $res = self::chat($systemPrompt, $userPrompt, [], [
            'json_mode'   => true,
            'temperature' => 0.4,
            'max_tokens'  => 850,
            'timeout'     => 22,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $content = trim((string)$res['content']);
            $content = (string)preg_replace('/^```(?:json)?\s*/i', '', $content);
            $content = (string)preg_replace('/\s*```$/', '', $content);
            $parsed = json_decode($content, true);
            if (is_array($parsed) && !empty($parsed['body'])) {
                return [
                    'success' => true,
                    'subject' => trim((string)($parsed['subject'] ?? $draftSubject)),
                    'body'    => trim((string)$parsed['body']),
                    'tone'    => $tone,
                ];
            }
        }

        return [
            'success' => false,
            'error'   => $res['error'] ?? 'DeepSeek AI is currently unavailable. Please check your DeepSeek API key in Platform APIs.',
        ];
    }

    // ─────────────────────────────────────────────────
    // CRM 360°: DeepSeek Client Dossier Synthesis
    // ─────────────────────────────────────────────────
    public static function analyzeClient360Profile(array $snapshot, string $platformName, array $plans = [], array $featureFlags = []): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();
        $plansSummary = [];
        foreach ($plans as $p) {
            if (empty($p['is_active']) || strtolower(trim((string)($p['slug'] ?? ''))) === 'free') {
                continue;
            }
            $plansSummary[] = ($p['name'] ?? $p['slug'] ?? '') . ' (slug:' . ($p['slug'] ?? '') . ', min:$' . number_format((float)($p['min_amount'] ?? 0), 0) . ', ' . (int)($p['duration_days'] ?? 30) . 'd'
                . (!empty($p['ai_auto_trading']) ? ', Options Automation' : '') . ')';
        }
        $optionsEnabled = !empty($featureFlags['options_enabled']);
        $cfdsEnabled = !empty($featureFlags['cfds_enabled']);

        $planListStr = !empty($plansSummary) ? implode(' | ', $plansSummary) : 'Basic, Premium, VIP plans';
        $caps = [];
        if ($optionsEnabled) $caps[] = 'Options Trading & Options Automation Bot';
        if ($cfdsEnabled) $caps[] = 'CFDs Trading';
        $capsStr = !empty($caps) ? implode(', ', $caps) : 'Unified Wallet & Managed Plans';

        $strategy = strtolower(trim((string)($snapshot['acquisition_strategy'] ?? 'demo_first'))) === 'direct_plan' ? 'direct_plan' : 'demo_first';
        $strategyNote = $strategy === 'demo_first'
            ? "New-User Strategy = DEMO-FIRST (invite unfunded users to test the free \$10,000 Demo first, then softly bridge non-pros or demo winners to a real deposit & paid Plan)."
            : "New-User Strategy = DIRECT-TO-PLAN (guide unfunded users directly toward their first deposit and entry paid Plan without being pushy).";

        $systemPrompt = "You are the Chief Client Intelligence Analyst for \"{$platformName}\" ({$capsStr}).\n"
            . "ADMIN REVENUE PRIORITY HIERARCHY:\n"
            . "  #1 HIGHEST — First-Time Deposit (FTD) Conversion (unfunded users with 0 deposits & \$0 wallet): {$strategyNote}\n"
            . "  #2 CO-HIGHEST — Existing Plan Owner Expansion (mid-cycle top-ups scale daily targets immediately; end-of-cycle upgrades roll matured funds + top-up into the next tier).\n"
            . "  #3 — Wallet-Funded Users Without a Plan (already deposited; convert idle wallet cash into a Plan).\n"
            . "NOTE: Free is the default unpurchased tier every user starts on at registration (its nominal \$1 DB value is NOT a purchasable plan). Paid plan conversion always starts from Basic (Basic -> Premium -> VIP).\n"
            . "Available Plans: {$planListStr}.\n\n"
            . "Analyze this client's COMPLETE 360° profile (wallet, deposits, withdrawals, demo trades & PnL, active plan profit & days left, trades, page visits, friction signals, live chats, support emails, admin notes) and produce an actionable dossier.\n\n"
            . "STRICT RULES:\n"
            . "1. Base every claim STRICTLY on the JSON snapshot provided. NEVER fabricate balances, trades, demo PnL, approvals, or complaints.\n"
            . "2. Keep recommendations warm, trustworthy, and NEVER pushy or guaranteeing profits.\n"
            . "3. Every user starts on the default Free tier upon registration (its nominal \$1 DB value is NOT a purchasable plan — Free means NO plan purchased yet). Paid plans start from Basic. NEVER recommend, pitch, or compute a funding gap for Free.\n"
            . "4. Connect dots across channels (e.g., demo trading performance + email + visited pages + wallet balance vs. plan min_amount + plan cycle profit).\n"
            . "5. Do NOT mention CFDs if CFDs is disabled, and do NOT mention Options if Options is disabled.\n\n"
            . "Respond strictly in valid JSON:\n"
            . "{\n"
            . "  \"ai_summary\": \"Crisp 2-3 sentence executive summary of who this client is, what they want right now, and any blocker.\",\n"
            . "  \"ai_plan_pitch_angle\": \"1-2 sentence tailored angle to convert, fund, renew, or upgrade them to their best-fit Plan using real facts.\",\n"
            . "  \"ai_behavioral_insights\": [\"Insight 1 connecting channels\", \"Insight 2\", \"Insight 3\"],\n"
            . "  \"ai_next_best_action\": \"Single concrete next step for the admin under 180 chars\",\n"
            . "  \"ai_recommended_channel\": \"support_mail|andy_chat|in_app|none\",\n"
            . "  \"ai_tags\": [\"short-tag-1\", \"short-tag-2\", \"short-tag-3\"],\n"
            . "  \"engagement_score\": 0,\n"
            . "  \"conversion_likelihood\": 0,\n"
            . "  \"churn_risk_score\": 0,\n"
            . "  \"sentiment\": \"positive|neutral|hesitant|frustrated|urgent\",\n"
            . "  \"suggested_stage\": \"new_lead|hot_prospect|kyc_pending|ftd_ready|active_trader|vip|at_risk|dormant|churned|compliance_hold\"\n"
            . "}";

        $userPrompt = "CLIENT 360 SNAPSHOT:\n" . json_encode($snapshot, JSON_UNESCAPED_SLASHES);

        $res = self::chat($systemPrompt, $userPrompt, [], [
            'json_mode'   => true,
            'temperature' => 0.3,
            'max_tokens'  => 760,
            'timeout'     => 22,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $raw = trim((string)$res['content']);
            $raw = (string)preg_replace('/^```(?:json)?\s*/i', '', $raw);
            $raw = (string)preg_replace('/\s*```$/', '', $raw);
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && !empty($parsed['ai_summary'])) {
                $channel = strtolower(trim((string)($parsed['ai_recommended_channel'] ?? 'support_mail')));
                if (!in_array($channel, ['support_mail', 'andy_chat', 'in_app', 'none'], true)) {
                    $channel = 'support_mail';
                }
                $sentiment = strtolower(trim((string)($parsed['sentiment'] ?? 'neutral')));
                if (!in_array($sentiment, ['positive', 'neutral', 'hesitant', 'frustrated', 'urgent'], true)) {
                    $sentiment = 'neutral';
                }
                $stage = strtolower(trim((string)($parsed['suggested_stage'] ?? '')));
                $validStages = ['new_lead', 'hot_prospect', 'kyc_pending', 'ftd_ready', 'active_trader', 'vip', 'at_risk', 'dormant', 'churned', 'compliance_hold'];
                if (!in_array($stage, $validStages, true)) {
                    $stage = '';
                }
                return [
                    'success'                => true,
                    'ai_summary'             => trim((string)$parsed['ai_summary']),
                    'ai_plan_pitch_angle'    => trim((string)($parsed['ai_plan_pitch_angle'] ?? '')),
                    'ai_behavioral_insights' => is_array($parsed['ai_behavioral_insights'] ?? null) ? array_slice(array_values(array_filter(array_map('strval', $parsed['ai_behavioral_insights']))), 0, 5) : [],
                    'ai_next_best_action'    => mb_substr(trim((string)($parsed['ai_next_best_action'] ?? '')), 0, 250),
                    'ai_recommended_channel' => $channel,
                    'ai_tags'                => is_array($parsed['ai_tags'] ?? null) ? array_slice(array_values(array_filter(array_map('strval', $parsed['ai_tags']))), 0, 5) : [],
                    'engagement_score'       => max(0, min(100, (int)($parsed['engagement_score'] ?? 50))),
                    'conversion_likelihood'  => max(0, min(100, (int)($parsed['conversion_likelihood'] ?? 50))),
                    'churn_risk_score'       => max(0, min(100, (int)($parsed['churn_risk_score'] ?? 20))),
                    'sentiment'              => $sentiment,
                    'suggested_stage'        => $stage,
                ];
            }
        }

        return [
            'success' => false,
            'error'   => $res['error'] ?? 'DeepSeek 360 analysis unavailable.',
        ];
    }

    // ─────────────────────────────────────────────────
    // CRM 360°: Admin Home Executive Briefing (Plan-First)
    // ─────────────────────────────────────────────────
    public static function generateAdminExecutiveBriefing(array $kpis, array $topPlanProspects, array $urgentItems, string $platformName): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();

        $strategy = strtolower(trim((string)($kpis['acquisition_strategy'] ?? 'demo_first'))) === 'direct_plan' ? 'DEMO-FIRST' : 'DIRECT-TO-PLAN';
        $systemPrompt = "You are the AI Chief of Staff for the owner/admin of \"{$platformName}\".\n"
            . "Write a crisp, high-impact executive briefing for the Admin Command Center.\n"
            . "Follow the owner's REVENUE PRIORITY HIERARCHY:\n"
            . "  #1 Unfunded Users → First Deposit (FTD leads, demo-active users, deposit hesitators) using active strategy: {$strategy}.\n"
            . "  #2 Existing Plan Owners → Mid-cycle Top-Ups & End-of-Cycle Upgrades (expiring/expired plans rolling into higher tiers).\n"
            . "  #3 Wallet-Funded Users Without a Plan (ready-to-activate wallet balances).\n"
            . "Balance with urgent pending money/KYC approvals and open customer chats/emails.\n"
            . "Use ONLY numbers from the provided JSON. Be concise, punchy, and decision-oriented. Never mention disabled modules (check options_enabled / cfds_enabled).\n\n"
            . "Respond strictly in valid JSON:\n"
            . "{\n"
            . "  \"headline\": \"Short 8-14 word headline summarizing today's #1 focus\",\n"
            . "  \"summary\": \"2-3 sharp executive sentences citing exact counts and dollar totals\",\n"
            . "  \"priorities\": [\"Actionable bullet 1\", \"Actionable bullet 2\", \"Actionable bullet 3\"],\n"
            . "  \"plan_focus_callout\": \"1 focused sentence naming the biggest immediate FTD / Plan Expansion / Conversion opportunity\"\n"
            . "}";

        $userPrompt = json_encode([
            'kpis'               => $kpis,
            'top_plan_prospects' => array_slice($topPlanProspects, 0, 5),
            'urgent_items'       => array_slice($urgentItems, 0, 6),
        ], JSON_UNESCAPED_SLASHES);

        $res = self::chat($systemPrompt, $userPrompt, [], [
            'json_mode'   => true,
            'temperature' => 0.35,
            'max_tokens'  => 520,
            'timeout'     => 18,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $raw = trim((string)$res['content']);
            $raw = (string)preg_replace('/^```(?:json)?\s*/i', '', $raw);
            $raw = (string)preg_replace('/\s*```$/', '', $raw);
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && !empty($parsed['summary'])) {
                return [
                    'success'            => true,
                    'headline'           => mb_substr(trim((string)($parsed['headline'] ?? 'Daily Command Briefing')), 0, 230),
                    'summary'            => trim((string)$parsed['summary']),
                    'priorities'         => is_array($parsed['priorities'] ?? null) ? array_slice(array_values(array_filter(array_map('strval', $parsed['priorities']))), 0, 5) : [],
                    'plan_focus_callout' => trim((string)($parsed['plan_focus_callout'] ?? '')),
                ];
            }
        }

        return ['success' => false, 'error' => $res['error'] ?? 'Briefing unavailable'];
    }

    // ─────────────────────────────────────────────────
    // CRM 360°: Personalized Outreach / Plan Pitch Draft
    // ─────────────────────────────────────────────────
    public static function draftAutomationOutreach(array $rule, array $snapshot, string $platformName): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();
        $channel = (string)($rule['channel'] ?? 'support_mail');
        $guidance = (string)($rule['ai_prompt_guidance'] ?? '');

        $systemPrompt = "You write personalized, trustworthy client outreach messages for \"{$platformName}\" Support.\n"
            . "Channel: {$channel}.\n"
            . "Trigger Rule: " . ($rule['name'] ?? '') . " — " . ($rule['description'] ?? '') . "\n"
            . "Guidance: {$guidance}\n\n"
            . "RULES:\n"
            . "- Use only verified facts from the client snapshot (name, balance, demo trades/wins/PnL, active plan funded/profit/days left, recommended plan, funding gap, visited pages).\n"
            . "- Respect enabled modules: if options_enabled is false, NEVER mention Options or Automation. If cfds_enabled is false, NEVER mention CFDs or leverage/spreads.\n"
            . "- NEVER pitch or ask a client to buy or activate the Free plan (every registered user already starts on Free by default; paid plans start from Basic).\n"
            . "- Never guarantee profits, never invent balances or bonuses, never sound pushy or spammy.\n"
            . "- For 'andy_chat' or 'in_app', keep the message warm and concise (2-4 short sentences, no email subject needed).\n"
            . "- For 'support_mail', write a polished short email signed off as \"{$platformName} Support Team\".\n\n"
            . "Respond strictly in valid JSON:\n"
            . "{\n"
            . "  \"subject\": \"Concise email subject line\",\n"
            . "  \"message\": \"Personalized message body\",\n"
            . "  \"recommendation\": \"Short 1-sentence reason for the admin why now is a great moment to send\"\n"
            . "}";

        $res = self::chat($systemPrompt, json_encode($snapshot, JSON_UNESCAPED_SLASHES), [], [
            'json_mode'   => true,
            'temperature' => 0.45,
            'max_tokens'  => 550,
            'timeout'     => 18,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $raw = trim((string)$res['content']);
            $raw = (string)preg_replace('/^```(?:json)?\s*/i', '', $raw);
            $raw = (string)preg_replace('/\s*```$/', '', $raw);
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && !empty($parsed['message'])) {
                return [
                    'success'        => true,
                    'subject'        => mb_substr(trim((string)($parsed['subject'] ?? '')), 0, 220),
                    'message'        => trim((string)$parsed['message']),
                    'recommendation' => mb_substr(trim((string)($parsed['recommendation'] ?? '')), 0, 240),
                ];
            }
        }

        return ['success' => false, 'error' => $res['error'] ?? 'Draft generation failed'];
    }

    // ─────────────────────────────────────────────────
    // CRM 360°: Safe Natural-Language Query Parser
    // ─────────────────────────────────────────────────
    public static function parseCrmNaturalQuery(string $query, array $plans = [], string $platformName = ''): array
    {
        $platformName = trim($platformName) !== '' ? trim($platformName) : self::resolvePlatformName();
        $planSlugs = array_values(array_filter(array_map(fn($p) => strtolower((string)($p['slug'] ?? '')), $plans), fn($s) => $s !== '' && $s !== 'free'));

        $systemPrompt = "You translate an admin's plain-English CRM question for \"{$platformName}\" into safe structured query filters.\n"
            . "Allowed stages: new_lead, hot_prospect, kyc_pending, ftd_ready, active_trader, vip, at_risk, dormant, churned, compliance_hold.\n"
            . "Allowed plan_status: none, active, expiring_soon, expired.\n"
            . "Allowed visited_category: deposit, withdraw, kyc, plans, options, cfds, automation, transfer, portfolio.\n"
            . "Available plan slugs: " . implode(', ', $planSlugs) . ".\n"
            . "Allowed sort: plan_readiness, net_deposits, churn_risk, last_seen, wallet_balance.\n\n"
            . "Respond strictly in valid JSON:\n"
            . "{\n"
            . "  \"intent\": \"filter_clients|explain_kpis\",\n"
            . "  \"answer_intro\": \"Helpful 1-sentence intro explaining what you looked up\",\n"
            . "  \"filters\": {\n"
            . "    \"stage\": \"\" ,\n"
            . "    \"plan_status\": \"\",\n"
            . "    \"visited_category\": \"\",\n"
            . "    \"min_net_deposits\": 0,\n"
            . "    \"min_wallet_balance\": 0,\n"
            . "    \"min_plan_readiness\": 0,\n"
            . "    \"dormant_days\": 0,\n"
            . "    \"has_pending_money\": false,\n"
            . "    \"has_friction\": false,\n"
            . "    \"search_term\": \"\",\n"
            . "    \"sort\": \"plan_readiness\",\n"
            . "    \"limit\": 15\n"
            . "  }\n"
            . "}";

        $res = self::chat($systemPrompt, "ADMIN QUESTION: {$query}", [], [
            'json_mode'   => true,
            'temperature' => 0.1,
            'max_tokens'  => 360,
            'timeout'     => 14,
            'skip_hooks'  => true,
        ]);

        if (!empty($res['success']) && !empty($res['content'])) {
            $raw = trim((string)$res['content']);
            $raw = (string)preg_replace('/^```(?:json)?\s*/i', '', $raw);
            $raw = (string)preg_replace('/\s*```$/', '', $raw);
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && is_array($parsed['filters'] ?? null)) {
                return [
                    'success'      => true,
                    'intent'       => ($parsed['intent'] ?? 'filter_clients') === 'explain_kpis' ? 'explain_kpis' : 'filter_clients',
                    'answer_intro' => trim((string)($parsed['answer_intro'] ?? 'Here are the matching clients from your CRM.')),
                    'filters'      => $parsed['filters'],
                ];
            }
        }

        return ['success' => false, 'error' => $res['error'] ?? 'Query parser unavailable'];
    }

    // ─────────────────────────────────────────────────
    // Admin Copilot: Native Function/Tool-Calling Chat
    // ─────────────────────────────────────────────────
    public static function chatWithTools(array $messages, array $tools = [], array $options = []): array
    {
        try {
            $keys        = require __DIR__ . '/../config/keys.php';
            $config      = $keys['deepseek'] ?? [];
            $apiKey      = trim((string)($config['api_key'] ?? ''));
            $model       = trim((string)($config['model'] ?? 'deepseek-chat')) ?: 'deepseek-chat';
            $maxTokens   = isset($options['max_tokens']) ? (int)$options['max_tokens'] : 2500;
            $temperature = isset($options['temperature']) ? (float)$options['temperature'] : 0.15;
            $timeout     = isset($options['timeout']) ? (int)$options['timeout'] : 45;

            if ($apiKey === '') {
                return [
                    'success' => false,
                    'error'   => 'DeepSeek API key is not configured. Please set DEEPSEEK_API_KEY in Settings → Platform APIs.',
                ];
            }

            $payloadArr = [
                'model'       => $model,
                'messages'    => array_values($messages),
                'max_tokens'  => $maxTokens,
                'temperature' => $temperature,
                'stream'      => false,
            ];

            if (!empty($tools)) {
                $payloadArr['tools'] = array_values($tools);
                $payloadArr['tool_choice'] = $options['tool_choice'] ?? 'auto';
            }

            $payload = json_encode($payloadArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($payload === false) {
                return ['success' => false, 'error' => 'Failed to encode AI request payload.'];
            }

            $ch = curl_init(self::$baseUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $apiKey,
                ],
            ]);

            $raw      = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($curlErr) {
                error_log("DeepSeekService::chatWithTools - cURL error: $curlErr");
                return ['success' => false, 'error' => 'DeepSeek connection error: ' . $curlErr];
            }

            if ($httpCode !== 200) {
                error_log("DeepSeekService::chatWithTools - HTTP $httpCode: $raw");
                $errDecoded = json_decode((string)$raw, true);
                $errDetail = is_array($errDecoded) ? ($errDecoded['error']['message'] ?? '') : '';
                return [
                    'success' => false,
                    'error'   => "DeepSeek returned HTTP {$httpCode}" . ($errDetail ? ": {$errDetail}" : ''),
                ];
            }

            $data = json_decode((string)$raw, true);
            $msg = $data['choices'][0]['message'] ?? null;
            if (!is_array($msg)) {
                error_log("DeepSeekService::chatWithTools - Unexpected response: $raw");
                return ['success' => false, 'error' => 'Unexpected AI response format.'];
            }

            return [
                'success'       => true,
                'content'       => isset($msg['content']) ? (string)$msg['content'] : '',
                'tool_calls'    => is_array($msg['tool_calls'] ?? null) ? $msg['tool_calls'] : [],
                'finish_reason' => (string)($data['choices'][0]['finish_reason'] ?? ''),
                'usage'         => is_array($data['usage'] ?? null) ? $data['usage'] : [],
            ];
        } catch (\Throwable $e) {
            error_log("DeepSeekService::chatWithTools - Exception: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
?>
