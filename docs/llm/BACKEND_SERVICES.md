# Traditi Backend Services & HookManager Reference

All classes below live in `app/backend/core/` and `app/backend/services/` and are **auto-loaded automatically** for extensions — call them directly (e.g. `WalletService::credit(...)`) without writing `require_once` or `../..` paths.

## Live `HookManager` Hooks
### Actions (`HookManager::addAction`)
- `ext.init` (Core boot after enabled extensions load)
- `cfds.order.placed` (CfdsTradeService.php)
- `cfds.position.closed` (CfdsTradeService.php)
- `chat.admin.joined` (ChatService.php)
- `chat.escalation.claimed` (ChatService.php)
- `chat.escalation.created` (ChatService.php)
- `chat.escalation.resolved` (ChatService.php)
- `chat.feedback.saved` (ChatService.php)
- `chat.guest.details_saved` (ChatService.php)
- `chat.message.after_saved` (ChatService.php)
- `chat.session.ended` (ChatService.php)
- `chat.session.user_closed` (ChatService.php)
- `crm.note.added` (ChatService.php)
- `crm.note.deleted` (ChatService.php)
- `crm.suggestion.activated` (CrmSuggestionService.php)
- `crm.suggestion.cancelled` (CrmSuggestionService.php)
- `crm.suggestion.created` (CrmSuggestionService.php)
- `crm.suggestion.dismissed` (CrmSuggestionService.php)
- `deposit.created` (BankPaymentService.php, CryptoPaymentService.php)
- `deposit.status_updated` (BankPaymentService.php, CryptoPaymentService.php)
- `mail.after_send` (MailService.php)
- `mail.send_failed` (MailService.php)
- `notification.sent` (NotificationService.php)
- `options.automation.paused` (OptionsAutomationService.php)
- `options.automation.resumed` (OptionsAutomationService.php)
- `options.automation.started` (OptionsAutomationService.php)
- `options.automation.stopped` (OptionsAutomationService.php)
- `options.automation.topup_recalculated` (OptionsAutomationService.php)
- `options.contract.bought` (OptionsTradeService.php)
- `options.contract.settled` (OptionsTradeService.php)
- `payment.recorded` (PaymentService.php)
- `plan.activated` (TransferService.php)
- `plan.expired` (PlanService.php)
- `plan.topped_up` (TransferService.php)
- `plan.updated` (PlanService.php)
- `plan.withdrawn` (TransferService.php)
- `transfer.executed` (TransferService.php)
- `user.activity.logged` (ActivityService.php)
- `user.login.after` (UserService.php)
- `user.online_status.changed` (OnlineActivityService.php)
- `user.register.after` (UserService.php)
- `wallet.credited` (WalletService.php)
- `wallet.debited` (WalletService.php)
- `withdraw.approved` (WithdrawService.php)
- `withdraw.created` (WithdrawService.php)
- `withdraw.declined` (WithdrawService.php)

### Filters (`HookManager::addFilter`)
- `ai.chat.system_prompt` (DeepSeekService.php)
- `cfds.order.before_place` (CfdsTradeService.php)
- `chat.andy.context` (ChatService.php)
- `chat.andy.reply` (ChatService.php)
- `chat.message.before_send` (ChatService.php)
- `mail.before_send` (MailService.php)
- `mail.template_replacements` (MailService.php)
- `notification.before_send` (NotificationService.php)
- `options.automation.plan_max_stake` (OptionsAutomationService.php)
- `plan.cfd_limits` (PlanService.php)
- `transfer.before_execute` (TransferService.php)
- `withdraw.before_create` (WithdrawService.php)

## `core/` Classes & Public Signatures

### `ExtStorage` (`core/ExtStorage.php`)
- `static get(string $slug, string $key, $default = null)`
- `static set(string $slug, string $key, $value): bool`
- `static delete(string $slug, string $key): bool`
- `static all(string $slug): array`

### `HookManager` (`core/HookManager.php`)
- `static registerServiceAutoloader(): void`
- `static isSafeMode(): bool`
- `static setActiveExtension(?string $slug, bool $isLocal = false): void`
- `static getActiveExtension(): ?string`
- `static registerCrashGuard(): void`
- `static disableExtensionWithError(string $slug, string $errorMessage, bool $isLocal = false): void`
- `static addAction(string $hook, callable $cb, int $priority = 10, string $ownerSlug = ''): void`
- `static doAction(string $hook, ...$args): void`
- `static addFilter(string $hook, callable $cb, int $priority = 10, string $ownerSlug = ''): void`
- `static applyFilters(string $hook, $value, ...$args)`
- `static getExtensionFilePath(string $slug): string`
- `static getLocalExtensionFilePath(string $slug): string`
- `static getLocalDisabledMarkerPath(string $slug): string`
- `static loadLocalBackendExtensions(): void`
- `static syncExtensionFile(string $slug, ?string $backendPhp, bool $enabled): void`
- `static loadEnabledBackendExtensions(): void`

### `InputData` (`core/InputData.php`)
- `add($key, $value, $sanitizeType = 'string')`
- `get($key)`
- `getAll()`

### `SanitizationService` (`core/SanitizationService.php`)
- `static sanitize(array $data): array`
- `static sanitizeParam(string $value)`
- `static sanitizeUrl(string $value)`

### `WebhookHelper` (`core/WebhookHelper.php`)
- `static getHeader(string $name): string`
- `static getFrontendBaseUrl(): string`
- `static getBackendBaseUrl(): string`
- `static buildFrontendCallbackUrl(string $method, string $txRef, ?string $source = null, array $extra = []): string`

### `Response` (`core/response.php`)
- `static disableExit()`
- `static enableExit()`
- `static willExit()`
- `static success($data, $code = 200)`
- `static error($message, $code = 400)`

## `services/` Classes & Public Signatures

### `ActivityService` (`services/ActivityService.php`)
- `static getUserActivity($user_id)`
- `static logActivity($user_id, $input)`
- `static logActivitySilent($user_id, $input)`
- `static getActivityById($activity_id)`
- `static getAllActivity()`
- `static searchActivityByAction($action)`
- `static deleteActivity($activity_id)`
- `static getUserActivityByDateRange($user_id, $start_date, $end_date)`

### `AirtmPaymentService` (`services/AirtmPaymentService.php`)
- `static createAirtmPayment(int $user_id, array $input)`
- `static confirmAirtmPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleAirtmWebhook()`

### `AlteredCandleCacheService` (`services/AlteredCandleCacheService.php`)
- `static saveAlteredCandle($candle, $mode, $pair, $interval, $accType = null, $accountId = null)`
- `static getAlteredCandlesForPair($pair, $interval, $accType)`
- `static getAlteredCandlesForAccountPair($accountId, $pair, $interval)`
- `static mergeCandlesWithAltered($binanceCandles, $pair, $interval, $accType, $accountId = null)`
- `static cleanOldCaches($daysToKeep = 30)`

### `AndyKnowledgeBase` (`services/AndyKnowledgeBase.php`)
- `static getAllowedRoutes(bool $isGuest = false, bool $cfdsEnabled = false, bool $optionsEnabled = true): array`
- `static getPublicGuestKnowledge(string $platformName = 'Traditi', bool $cfdsEnabled = false, bool $optionsEnabled = true): string`
- `static getFullAppKnowledge( string $platformName = 'Traditi', array $plansFromDb = [], bool $cfdsEnabled = false, bool $optionsEnabled = true ): string`
- `static buildDiagnosticCard(array $ctx, string $text, bool $cfdsEnabled = false, bool $optionsEnabled = true): ?array`

### `ApiKeysService` (`services/ApiKeysService.php`)
- `static getApiKeys($keyNames = ['FINNHUB_API_KEY', 'TWELVE_DATA_API_KEY', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'FACEBOOK_APP_ID', 'FACEBOOK_APP_SECRET', 'APPLE_CLIENT_ID', 'APPLE_TEAM_ID', 'APPLE_KEY_ID', 'APPLE_PRIVATE_KEY', 'PAYMENTO_API_KEY', 'PAYMENTO_SECRET_KEY'])`
- `static updateApiKeys($input)`

### `BankAccountsService` (`services/BankAccountsService.php`)
- `static getAllBankAccounts($getResult = false)`
- `static getBankAccountById($id)`
- `static createBankAccount($input)`
- `static updateBankAccount($id, $input)`
- `static deleteBankAccount($id)`
- `static createBankPayment(int $user_id, array $input)`
- `static updateBankPaymentStatus($id, $input)`

### `BankPaymentService` (`services/BankPaymentService.php`)
- `static createBankPayment(int $user_id, array $input)`
- `static updateBankPaymentStatus($id, $input)`

### `BotTradeService` (`services/BotTradeService.php`)
- `static getUserTrade($user_id)`
- `static createTrade($user_id, $input)`
- `static pauseTrade($user_id, $trade_ref, $input)`
- `static resumeTrade($user_id, $trade_ref, $input)`
- `static updateProfit($user_id, $input)`
- `static endTrade($user_id)`
- `static getTradeById($trade_id)`
- `static getAllTrades($trade_acc)`
- `static searchAllTrades($search, $trade_acc)`
- `static getUserTradesByAccount($user_id, $account_id)`
- `static deleteTrade($trade_id)`

### `CardPaymentService` (`services/CardPaymentService.php`)
- `static createCardPayment(int $user_id, array $input)`
- `static confirmCardPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleStripeWebhook()`

### `CfdsAlterService` (`services/CfdsAlterService.php`)
- `static scopeKeyForAlter(array $alter): string`
- `static getAlters(array $filters = []): array`
- `static getActiveAlters(): array`
- `static createAlter(array $input, ?int $adminId = null): array`
- `static controlAlter(string $alterId, string $action): array`
- `static getCandidateScopeKeysForConnection(?string $accountHash, ?string $accountType, string $symbol): array`
- `static getMerged1mCandles(string $symbol, int $limit, ?string $accountHash = null, ?string $accountType = null): array`
- `static normalizeAlterRow(array $row): array`

### `CfdsMarketScheduleService` (`services/CfdsMarketScheduleService.php`)
- `static evaluateMarketStatus( array $market, array $globalSettings = [], ?int $nowSec = null, array $feedState = [] ): array`

### `CfdsMarketService` (`services/CfdsMarketService.php`)
- `static getGlobalSettings(): array`
- `static updateGlobalSettings(array $input): array`
- `static syncCfdsEnabledFlagFromPlatform(int $enabled): void`
- `static getAllMarkets(bool $includeInactive = false): array`
- `static getMarketBySymbol(string $symbolOrName): ?array`
- `static getMarketById(int $id): ?array`
- `static getLiveSnapshotCache(): array`
- `static getLiveSnapshotMeta(): array`
- `static buildQuote(array $market, float $mid, ?array $planLimits = null): array`
- `static getMinStopDistance(array $market, array $quote): float`
- `static getMarketsGrouped( bool $includeInactive = false, ?array $liveSummaries = null, ?int $nowSec = null, ?array $finnhubMeta = null ): array`
- `static createMarket(array $input): array`
- `static updateMarket(int $id, array $input): array`
- `static deleteMarket(int $id): bool`
- `static normalizeMarketRow(array $row): array`

### `CfdsTradeService` (`services/CfdsTradeService.php`)
- `static resolveUserCfdsAccount(mysqli $conn, int $userId, ?string $accountFilter = null): ?array`
- `static getEffectiveLimitsForAccount(int $userId, string $accountType, array $market, ?array $accountRow = null): array`
- `static computePositionPnl(array $pos, float $exitQuotePrice): float`
- `static getLiveMidForSymbol(string $symbol): ?array`
- `static checkMarketOpenForSymbol(string $symbol, ?array $settings = null): ?array`
- `static placeOrder( int $userId, array $params, ?float $authoritativeMid = null, ?int $authoritativeTimeMs = null ): array`
- `static activatePendingOrder(string $positionId, float $fillPrice, ?int $nowMs = null): array`
- `static closePosition( string $positionId, float $exitQuotePrice, string $closeReason = 'Manual close', ?int $userIdGuard = null, ?int $nowMs = null ): array`
- `static partialClosePosition( int $userId, string $positionId, float $closeVolume, float $exitQuotePrice, ?int $nowMs = null ): array`
- `static modifyPosition(int $userId, string $positionId, array $params, bool $isAdmin = false): array`
- `static validateTpSlLevels( string $side, string $context, array $market, array $quote, ?float $triggerPrice, ?float $stopLoss, ?float $takeProfit, ?float $entryPrice = null ): ?array`
- `static cancelPendingOrder(int $userId, string $positionId, bool $isAdmin = false): array`
- `static closeAllPositions(int $userId, ?string $accountFilter = null): array`
- `static getUserPositions(int $userId, array $filters = []): array`
- `static formatPositionForClient(array $row, float $liveMid = 0.0): array`
- `static getAdminPositions(array $filters = []): array`
- `static getAdminPositionDetail(string $positionId): ?array`
- `static adminForceClose(string $positionId, ?float $customExitPrice = null): array`

### `ChartDataService` (`services/ChartDataService.php`)
- `static getHistoricalCandles($pair, $interval = '5m', $limit = 100, $userId = null)`
- `static getAvailableIntervals()`
- `static getBatchHistoricalCandles($input, $userId = null)`

### `ChatService` (`services/ChatService.php`)
- `static formatIsoTimestamp(?string $ts): string`
- `static savePersonaAvatarImage(?string $fileData, string $prefix = 'persona'): ?string`
- `static saveChatAttachment(?string $fileData, ?string $origName = null): ?array`
- `static getPersonas(): array`
- `static getPersonaById(int $personaId): ?array`
- `static savePersona(string $name, string $role, int $isDefault, ?string $avatarData = null): array`
- `static updatePersona(int $id, string $name, string $role, int $isDefault, ?string $avatarData = null, bool $removeAvatar = false): array`
- `static deletePersona(int $id): bool`
- `static resolveActivePersonaId(int $userId, int $personaId = 0): int`
- `static formatMessageRow(array $row): array`
- `static getSessionById(int $sessionId): ?array`
- `static getActiveUserSession(int $userId): ?array`
- `static getOrCreateUserSession(int $userId, ?string $page = null, ?string $topic = null): array`
- `static getSessionMessages(int $sessionId, int $limit = 120): array`
- `static getChatHistory(int $userId, int $personaId = 0, bool $includeEnded = false, int $limit = 120, int $sessionId = 0): array`
- `static userCloseSession(int $userId, int $sessionId = 0): bool`
- `static adminJoinSession(int $sessionId, int $userId, int $personaId, int $adminId = 0): array`
- `static adminEndSession(int $sessionId, int $userId, int $personaId = 0): array`
- `static sendMessage( int $userId, int $personaId, string $sender, string $message, ?int $sessionId = null, ?array $metadata = null ): array`
- `static processUserMessageWithAndy(int $userId, string $message, array $options = []): array`
- `static getOrCreateGuestSession(?string $guestToken = null, ?string $page = null): array`
- `static saveGuestDetails(string $guestToken, ?string $name, string $email): array`
- `static processGuestMessageWithAndy(?string $guestToken, string $message, array $options = []): array`
- `static closeGuestSession(string $guestToken): bool`
- `static linkGuestSessionToUser(string $guestToken, int $userId): ?array`
- `static markMessagesRead(int $userId, int $personaId, string $readerRole, int $sessionId = 0): int`
- `static getUserUnreadCount(int $userId): int`
- `static getAdminConversations(int $limit = 60): array`
- `static createEscalation(array $data, array $transcript = []): array`
- `static getOpenEscalations(int $limit = 30): array`
- `static claimEscalation(int $sessionId, int $adminId = 0, int $personaId = 0): void`
- `static resolveEscalation(int $escalationId): bool`
- `static getUserNotes(int $userId, int $limit = 30): array`
- `static addUserNote(int $userId, int $adminId, ?string $adminEmail, string $note): array`
- `static deleteUserNote(int $noteId): bool`
- `static saveFeedback(int $userId, int $personaId, string $rating, ?string $comment = null): array`
- `static getRecentFeedback(int $userId, int $limit = 5): array`
- `static getFullUserContextForAndy(int $userId): array`
- `static getClientContextForCopilot(int $userId): array`

### `CredentialService` (`services/CredentialService.php`)
- `static requestCredentialChange(int $user_id, string $change_type)`
- `static verifyCredentialChangeToken(string $token): array`
- `static updateCredentials(string $token, array $data): array`
- `static getUserCredentials(int $user_id): array`

### `CrmSuggestionService` (`services/CrmSuggestionService.php`)
- `static createSuggestion(array $input, int $adminId): array`
- `static getUserSuggestions(int $userId): array`
- `static getAllSuggestions(string $status = 'all'): array`
- `static getSuggestionById(int $id): ?array`
- `static activateSuggestion(int $suggestionId, int $userId): array`
- `static dismissSuggestion(int $suggestionId, int $userId): bool`
- `static cancelSuggestion(int $suggestionId, int $adminId): bool`
- `static enrichWithAI(array $suggestionData): array`
- `static getAISettings(): array`
- `static updateAISettings(array $settings): bool`

### `CryptoPaymentService` (`services/CryptoPaymentService.php`)
- `static createCryptoPayment(int $user_id, array $input)`
- `static updateCryptoPaymentStatus($id, $input)`

### `CryptoRateService` (`services/CryptoRateService.php`)
- `static convertUsdToCrypto(float $usdAmount, string $coin): array`
- `static getUsdRate(string $coin): float`

### `DeepSeekService` (`services/DeepSeekService.php`)
- `static chat(string $systemPrompt, string $userMessage, array $context = [], array $options = []): array`
- `static enrichTradeSuggestion(array $suggestion): array`
- `static analyzeMarketSentiment(string $pair): array`
- `static generateChatCopilot( array $chatHistory, array $clientContext, array $persona, string $latestPage = 'Dashboard Home', string $latestAction = 'None', array $latestDetails = [] ): array`
- `static generateAndyReply( array $chatHistory, array $userContext, string $currentPage = 'Dashboard Home', string $pagePurpose = '', array $recentBreadcrumbs = [], ?string $selectedTopic = null, bool $isGuest = false, array $guestDetails = [], bool $hasAttachment = false ): array`

### `ExchangeService` (`services/ExchangeService.php`)
- `static getUsdToNairaRate()`

### `ExtensionService` (`services/ExtensionService.php`)
- `static getCurrentPlatformVersion(): string`
- `static listExtensions(): array`
- `static getExtension(int $id): ?array`
- `static loadProjectContextMaps(string $prompt = ''): string`
- `static generateWithAi(string $prompt, ?int $existingExtensionId = null): array`
- `static saveExtension(array $payload, ?int $adminId = null): array`
- `static toggleExtension(int $id, bool $enable): array`
- `static rollbackExtension(int $id, int $targetVersion): array`
- `static deleteExtension(int $id): bool`
- `static getActiveManifest(): array`
- `static dispatchCustomEndpoint(string $slug, string $action): void`

### `ExtensionValidator` (`services/ExtensionValidator.php`)
- `static validateSlug(string $slug): string`
- `static validatePhp(?string $code): array`
- `static validateJs(?string $code): array`
- `static validateCss(?string $code): array`
- `static validateAll(?string $frontendJs, ?string $styleCss, ?string $backendPhp): array`

### `FlutterwaveService` (`services/FlutterwaveService.php`)
- `static createFlutterwavePayment(int $user_id, array $input)`
- `static verifyFlutterwaveTransaction(string $transaction_id)`
- `static handleFlutterwaveWebhook()`

### `IcashonePaymentService` (`services/IcashonePaymentService.php`)
- `static createIcashonePayment(int $user_id, array $input)`
- `static confirmIcashonePayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`

### `InvestmentService` (`services/InvestmentService.php`)
- `static getUserInvestments($user_id, $getResult = false)`
- `static createInvestment(string $user_id, array $input)`
- `static getUserTotalSpent($user_id)`
- `static userSearchInvestments($user_id, $searchTerm)`
- `static getAdminOrderStats()`
- `static getAllInvestments()`
- `static getInvestmentById($id)`
- `static deleteInvestment($id)`
- `static searchAllInvestments($searchTerm)`

### `JetonPaymentService` (`services/JetonPaymentService.php`)
- `static createJetonPayment(int $user_id, array $input)`
- `static confirmJetonPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleJetonWebhook()`

### `KycService` (`services/KycService.php`)
- `static clearCache(): void`
- `static ensureV2Schema(): void`
- `static getPlatformKycConfig()`
- `static getKycConfig($key, $default = null)`
- `static fetchAllKycConfig()`
- `static updateKycConfig($settings)`
- `static getUserKycSummary(int $user_id): array`
- `static checkUserKycPermission($service, $user_id)`

### `MailManagerService` (`services/MailManagerService.php`)
- `static getMailSettings()`
- `static updateMailSettings($input)`

### `MailService` (`services/MailService.php`)
- `static sendOtpEmail(string $toEmail, string $otp, string $type = 'register'): bool`
- `static sendContactFormToAdmin(string $name, string $email, string $message): bool`
- `static sendMailToSelectUser(string $message, string $subject, string $userName, string $toEmail): bool`
- `static sendCredentialChangeEmail(string $toEmail, string $userName, string $changeType, string $changeUrl): bool`
- `static sendCredentialChangeConfirmation(string $toEmail, string $userName, string $changeType, string $newValue = ''): bool`
- `static sendAccountNotification( string $toEmail, string $userName, string $type, string $title, string $message, ?string $cta = null, ?string $ctaLink = null ): bool`
- `static sendAdminNotification( int $userId, string $userName, string $userEmail, string $type, string $title, string $message ): bool`
- `static sendCrmEscalationEmail(array $escalation, array $transcript = []): bool`
- `static sendCustomEmail(string $toEmail, string $subject, string $htmlMessage, bool $useTemplate = true): bool`

### `NetellerPaymentService` (`services/NetellerPaymentService.php`)
- `static createNetellerPayment(int $user_id, array $input)`
- `static confirmNetellerPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleNetellerWebhook()`

### `NotificationService` (`services/NotificationService.php`)
- `static sendNotification( int $userId, string $type, string $title, string $message, bool $sendEmail = true, ?string $cta = null, ?string $ctaLink = null ): array`
- `static unsnoozeExpired(int $userId): void`
- `static saveInAppNotification( int $userId, string $type, string $title, string $message, ?string $cta, ?string $ctaLink, ?array $metadata = null ): bool`
- `static getCounts(int $userId): array`
- `static getInboxNotifications(int $userId, string $filter = 'all', int $limit = 30, int $offset = 0): array`
- `static getUserNotifications(int $userId, bool $unreadOnly = true, int $limit = 50): array`
- `static markAsRead(array $input, int $userId): bool`
- `static markAsUnread(int $notificationId, int $userId): bool`
- `static markAllAsRead(int $userId): bool`
- `static archiveOne(int $notificationId, int $userId): bool`
- `static unarchiveOne(int $notificationId, int $userId): bool`
- `static archiveAll(int $userId): bool`
- `static archiveRead(int $userId): bool`
- `static snoozeOne(int $notificationId, int $userId, string $snoozedUntil): bool`
- `static unsnoozeOne(int $notificationId, int $userId): bool`
- `static getUnreadCount(int $userId): int`
- `static sendWelcomeNotification(int $userId): void`
- `static sendDepositPendingNotification(int $userId, float $amount, string $method): void`
- `static sendDepositApprovedNotification(int $userId, float $amount, string $method): void`
- `static sendDepositRejectedNotification(int $userId, float $amount, string $reason = ''): void`
- `static sendWithdrawalPendingNotification(int $userId, float $amount, string $method): void`
- `static sendWithdrawalApprovedNotification(int $userId, float $amount, string $method): void`
- `static sendWithdrawalRejectedNotification(int $userId, float $amount, string $reason = ''): void`
- `static sendUserAccountSuspendedNotification(int $userId, string $reason = ''): void`
- `static sendTradeAccountSuspendedNotification(int $userId, string $type, string $id_hash, string $reason = ''): void`
- `static sendUserAccountReactivatedNotification(int $userId): void`
- `static sendTradeAccountReactivatedNotification(int $userId, string $type, string $id_hash,): void`
- `static sendBotTradeStartNotification(int $userId, float $amount): void`
- `static sendBotTradeEndNotification(int $userId, float $amount): void`
- `static sendLargeTradeNotification(int $userId, float $amount, string $pair): void`
- `static sendMarginCallNotification(int $userId, float $marginLevel): void`
- `static sendBasicKycCompletedNotification(int $userId): void`
- `static sendReverificationRequiredNotification(int $userId, string $docType, string $reason = ''): void`
- `static sendVerificationApprovedNotification(int $userId, string $docType): void`
- `static sendTaxInfoRequestedNotification(int $userId): void`
- `static sendPasswordChangedNotification(int $userId, bool $sendEmail = true): void`
- `static sendEmailChangedNotification(int $userId, string $newEmail, bool $sendEmail = false): void`
- `static sendTransferNotification( int $userId, string $fromLabel, string $toLabel, float $amount, string $ref, string $ctaText = 'View Portfolio', string $ctaLink = 'portfolio' ): void`
- `static sendPlanActivatedNotification( int $userId, string $planName, string $planSlug, float $amount, int $durationDays, string $expiresAt ): void`
- `static sendPlanTopUpNotification( int $userId, string $planName, string $planSlug, float $amount, float $newBalance, string $ref ): void`
- `static sendPlanWithdrawnNotification( int $userId, string $planName, float $amount, string $ref ): void`
- `static sendPlanExpiredNotification( int $userId, string $planName, string $planSlug, float $remainingBalance ): void`
- `static sendAutomationStartedNotification( int $userId, string $planName, string $marketName, float $maxStake ): void`
- `static sendAutomationResumedNotification( int $userId, string $planName, string $marketName ): void`
- `static sendAutomationPausedNotification( int $userId, string $planName, string $marketName, ?string $reason = null ): void`
- `static sendAutomationStoppedNotification( int $userId, string $planName, string $marketName, float $realizedProfit = 0.0 ): void`
- `static sendPasskeyAddedNotification(int $userId, string $deviceName): void`
- `static sendPasskeyRemovedNotification(int $userId, string $deviceName): void`
- `static sendVerificationSubmittedNotification(int $userId, string $docType): void`
- `static sendTaxInfoSubmittedNotification(int $userId): void`
- `static sendFinancialAssessmentCompletedNotification(int $userId, bool $isUpdate = false): void`
- `static sendPhoneUpdatedNotification(int $userId): void`
- `static sendReferralConvertedNotification(int $userId, float $amount): void`
- `static sendNewLoginNotification(int $userId, string $ipAddress, string $device): void`

### `OfficeLocationService` (`services/OfficeLocationService.php`)
- `static ensureTable($conn): void`
- `static buildGoogleMapsUrl($address, $stateProvince, $country): string`
- `static getAllLocations($getResult = false, $order = 'DESC')`
- `static getLocationById($id)`
- `static createLocation($input)`
- `static updateLocation($id, $input)`
- `static deleteLocation($id)`

### `OnlineActivityService` (`services/OnlineActivityService.php`)
- `static updateOnlineStatus($user_id, $status, $last_activity_timestamp = null)`
- `static sendHeartbeat($user_id, $last_activity_timestamp = null)`
- `static getUserOnlineStatus($user_id)`
- `static getAccountOnlineStatus($account_id_hash)`
- `static getOnlineUsersCount()`
- `static markOffline($user_id)`
- `static cleanupStaleStatuses()`

### `OpayService` (`services/OpayService.php`)
- `static createOpayPayment(int $user_id, array $input)`
- `static handleOpayWebhook()`

### `OptionsAutomationService` (`services/OptionsAutomationService.php`)
- `static ensureSchema(): void`
- `static getPlanMaxStake(?string $slug): float`
- `static getRiskThresholdLabel(?string $slug): string`
- `static getSessionByPlanId(int $userPlanId): ?array`
- `static getSessionById(int $sessionId): ?array`
- `static formatSessionForClient(?array $row): ?array`
- `static getStatusPayload(int $userId): array`
- `static clampMaxStake(?float $requested, string $planSlug, float $minStake = 0.35): float`
- `static pickTargetDailyPct(float $minPct, float $maxPct): float`
- `static pickRandomVolatilitySymbol(): string`
- `static pickRandomDuration(string $planSlug): array`
- `static getMarketMinStakeAndPayout(string $symbol): array`
- `static generateTradeBatch( float $sliceTargetProfit, float $maxStake, float $availableBalance, string $planSlug, float $payoutRate = 0.95, float $minStake = 0.35, int $targetBatchCount = 14 ): array`
- `static computeSliceTarget(array $session, int $nowSec): float`
- `static startSession(int $userId, ?float $requestedMaxStake = null, bool $isResume = false): array`
- `static pauseSession(int $userId): array`
- `static resumeSession(int $userId): array`
- `static stopSession(int $userId): array`
- `static recalculateForTopUp(int $userId, int $userPlanId): void`
- `static getAdminAutomations(array $filters = []): array`
- `static adminControlSession(int $sessionId, string $action): array`

### `OptionsMarketScheduleService` (`services/OptionsMarketScheduleService.php`)
- `static evaluateMarketStatus( array $market, array $globalSettings = [], ?int $nowSec = null, array $feedState = [] ): array`

### `OptionsMarketService` (`services/OptionsMarketService.php`)
- `static getGlobalSettings(): array`
- `static updateGlobalSettings(array $input): array`
- `static syncOptionsEnabledFlagFromPlatform(int $enabled): void`
- `static getAllMarkets(bool $includeInactive = false): array`
- `static getMarketBySymbol(string $symbolOrName): ?array`
- `static getMarketById(int $id): ?array`
- `static getLiveSnapshotCache(): array`
- `static getLiveSnapshotMeta(): array`
- `static getMarketsGrouped( bool $includeInactive = false, ?array $liveSummaries = null, ?int $nowSec = null, ?array $finnhubMeta = null ): array`
- `static createMarket(array $input): array`
- `static updateMarket(int $id, array $input): array`
- `static deleteMarket(int $id): bool`
- `static normalizeMarketRow(array $row): array`

### `OptionsStatementService` (`services/OptionsStatementService.php`)
- `static createEntry( int $user_id, string $account_hash, string $ref_id, string $type, float $amount, float $balance, ?string $market_name = null, ?string $market_type = null, ?mysqli $conn = null ): bool`
- `static resolveTargetAccountHash(int $user_id, ?string $accountFilter = null): ?string`
- `static getUserStatement(int $user_id, ?string $accountFilter = null, array $filters = []): array`

### `OptionsTradeService` (`services/OptionsTradeService.php`)
- `static resolveUserPlanAccount(mysqli $conn, int $userId, ?string $filter = null): ?array`
- `static resolveUserOptionsAccount(mysqli $conn, int $userId, ?string $accountFilter = null): ?array`
- `static getLivePriceForSymbol(string $symbol): ?array`
- `static buyContract( int $userId, array $params, ?float $authoritativePrice = null, ?int $authoritativeTimeMs = null ): array`
- `static isDirectionWinning(string $direction, float $entryPrice, float $exitPrice, bool $allowEquals, int $digits = 4): bool`
- `static calculateIndicativeSellValue(array $contract, float $currentPrice, int $nowMs, int $digits = 4): ?float`
- `static settleContract( string $contractId, float $exitPrice, int $exitTimeMs, string $closeReason = 'expiry', ?int $ticksElapsed = null, ?float $overridePayout = null, ?string $overrideStatus = null ): array`
- `static earlySellContract( int $userId, string $contractId, ?float $currentPrice = null, ?int $nowMs = null ): array`
- `static adminSettleContract(string $contractId, string $outcome, ?float $customExitPrice = null): array`
- `static getUserPositions(int $userId, array $filters = []): array`
- `static formatContractForClient(array $row, float $livePrice, int $nowMs, bool $earlySellEnabled = false): array`
- `static getAdminContracts(array $filters = []): array`
- `static getAdminContractDetail(string $contractId): ?array`
- `static getAdminStatement(array $filters = []): array`
- `static generateContractId(): string`

### `OtpService` (`services/OtpService.php`)
- `static generateOtp(string $email): string`
- `static validateOtp(string $email, string $otp): bool`

### `PairsService` (`services/PairsService.php`)
- `static getAllPairs()`
- `static getPairById($id)`
- `static getPairByName($pair_name)`
- `static updatePairStatus($id, $input)`
- `static updatePair($pair_name, $input)`
- `static deletePair($pair_name)`
- `static getPairsByType($type)`
- `static getActivePairs()`

### `PasskeyService` (`services/PasskeyService.php`)
- `static ensureTables($conn): void`
- `static sendRegistrationOtp(int $userId): void`
- `static verifyRegistrationOtp(int $userId, string $otp): void`
- `static getRegistrationOptions(int $userId, string $setupToken, ?string $requestedRpId = null): void`
- `static verifyRegistration(int $userId, array $input): void`
- `static getLoginOptions(?string $email = null, ?string $requestedRpId = null): void`
- `static verifyLogin(array $input): void`
- `static getUserPasskeys(int $userId): void`
- `static deleteUserPasskey(int $userId, int $passkeyId): void`

### `PayPalService` (`services/PayPalService.php`)
- `static getAccessToken(): ?string`
- `static createPayPalPayment(int $user_id, array $input)`
- `static confirmPayPalPayment(int $user_id, array $input)`
- `static initiatePayout(array $pending_withdrawal): array`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handlePayPalWebhook()`

### `PaymentService` (`services/PaymentService.php`)
- `static recordTransfer( int $user_id, string $service, string $direction, float $amount, string $tx_ref, string $description = '', ?mysqli $conn = null ): bool`
- `static getUserPayments($user_id, $getResult = false)`
- `static searchUserPayments($user_id, $searchTerm)`
- `static getAllPayments()`
- `static getPaymentByID($id)`
- `static getPendingDeposits()`
- `static deletePayment($id)`
- `static editPaymentRecord($id, $input)`
- `static searchPaymentsByRef($searchTerm)`
- `static saveProofFile($user_id, $fileData)`

### `PaymentWalletsService` (`services/PaymentWalletsService.php`)
- `static getAllWallets($getResult = false, bool $forUser = false)`
- `static getWalletById($id)`
- `static createWallet($input)`
- `static updateWallet($id, $input)`
- `static deleteWallet($id)`

### `PaymentoService` (`services/PaymentoService.php`)
- `static isConfigured(): bool`
- `static getSupportedCoins(bool $forceRefresh = false): array`
- `static isWalletSupported(array $wallet, ?array $liveCoins = null): array`
- `static testConnection(): void`
- `static syncWebhookUrl(): void`
- `static createPayment(int $user_id, array $input): void`
- `static verifyPayment(int $user_id, array $input): void`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref, ?string $txHash = null): bool`
- `static handleWebhook(): void`

### `PaystackService` (`services/PaystackService.php`)
- `static createPaystackPayment(int $user_id, array $input)`
- `static confirmPaystackPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handlePaystackWebhook()`
- `static initiatePayout(array $pending_withdrawal): array`

### `PendingTradeMonitorService` (`services/PendingTradeMonitorService.php`)
- `static setNotificationCallback($callback)`
- `static checkPendingOrders($currentPrices)`
- `static checkExpiredOrders()`

### `PendingTradeService` (`services/PendingTradeService.php`)
- `static getPendingTrades($user_id)`
- `static submitPendingTrade($user_id, $input)`
- `static cancelPendingTrade($user_id, $pending_trade_id)`

### `PermissionService` (`services/PermissionService.php`)
- `static getAllPermissions(): array`
- `static isValidPermission(string $permission): bool`
- `static validatePermissions(array $inputPermissions): bool`
- `static hasPermission($user, $permission)`

### `PlanService` (`services/PlanService.php`)
- `static expireStalePlans(?int $user_id = null): void`
- `static formatPlanRow(array $row): array`
- `static formatUserPlanRow(array $row): array`
- `static getAllPlans(bool $onlyActive = false): array`
- `static getPlanById(int $id): ?array`
- `static getPlanBySlug(string $slug): ?array`
- `static updatePlan(int $id, array $input): array`
- `static getActiveUserPlan(int $user_id): ?array`
- `static getExpiredPlanWithBalance(int $user_id): ?array`
- `static getUserPlanHistory(int $user_id): array`
- `static getEffectiveCfdLimits(int $user_id): array`
- `static getUserPlansPayload(int $user_id): array`

### `PlatformService` (`services/PlatformService.php`)
- `static getPlatformSettings()`
- `static getSetting($key, $default = null)`
- `static fetchAllSettings($fresh = false)`
- `static isCfdsEnabled(bool $fresh = true): bool`
- `static isOptionsEnabled(bool $fresh = true): bool`
- `static updateSettings($settings)`

### `PolPaymentService` (`services/PolPaymentService.php`)
- `static createPolPayment(int $user_id, array $input)`
- `static confirmPolPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref, string $tx_hash = '')`

### `PriceFormatterService` (`services/PriceFormatterService.php`)
- `static preloadPairConfigs()`
- `static formatPrice($pairName, $price)`
- `static formatVolume($pairName, $volume)`
- `static formatPriceUpdate($pairName, $price, $additional = [])`
- `static formatCandle($pairName, $candle)`
- `static formatPriceString($pairName, $price)`
- `static clearCache()`
- `static getCacheCount()`

### `ProfileService` (`services/ProfileService.php`)
- `static getUserProfile($user_id)`
- `static updatePersonalDetails(int $user_id, array $input): bool`
- `static updateHomeAddress(int $user_id, array $input): bool`
- `static updateAdditionalInfo(int $user_id, array $input): bool`
- `static updateTaxInfo(int $user_id, array $input): bool`
- `static updateFinancialAssessment(int $user_id, array $input): bool`
- `static updatePhone(int $user_id, array $input): bool`
- `static completeBasicKyc(int $user_id, array $input): bool`
- `static submitPoi(int $user_id, array $rawInput): bool`
- `static submitPoa(int $user_id, array $input): bool`
- `static getAllUserProfiles()`
- `static searchUsersByName($name)`

### `ProfitCalculationService` (`services/ProfitCalculationService.php`)
- `static getCurrentPairPrice($pair, $maxAge = 10)`
- `static getPairKey($pair)`
- `static calculateTradeProfit($trade, $currentPrice, $pairConfig)`
- `static calculateSpread($pair, $currentPrice)`
- `static calculateRequiredMargin($trade, $pairData, $leverage, $currentPrice)`
- `static calculateAccountBalances($accountId, $currentPrices)`
- `static calculateCurrentAccountBalances($userId, $currentPrices = [])`
- `static getOpenTradesProfits($userId, $currentPrices = [], $filterPairs = null)`
- `static checkTradeTriggers($trade, $currentPrice)`
- `static checkMarginCall($balances, $marginCallLevel = 50, $stopOutLevel = 20)`
- `static getTradesSortedByProfit($userId, $currentPrices)`

### `ReferralService` (`services/ReferralService.php`)
- `static handleReferralBonus(string $payer_id, float $amount, string $payment_id): void`
- `static convertReferralBonusToBalance(string $user_id): void`
- `static getAllReferralEarnings()`

### `SafehavenService` (`services/SafehavenService.php`)
- `static createVirtualAccount(string $user_id, array $input)`
- `static handleSafehavenWebhook()`

### `SkrillPaymentService` (`services/SkrillPaymentService.php`)
- `static createSkrillPayment(int $user_id, array $input)`
- `static confirmSkrillPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleSkrillWebhook()`

### `SocialLoginService` (`services/SocialLoginService.php`)
- `static getProviderKeys(): array`
- `static loginWithSocial(string $provider, string $code, string $redirectUri): void`

### `TradeAccountService` (`services/TradeAccountService.php`)
- `static getUserAccounts($user_id)`
- `static findServiceAccount(int $user_id, string $type, string $service): ?array`
- `static ensureDemoOptionsAccount(int $user_id): ?array`
- `static ensureDemoCfdsAccount(int $user_id): ?array`
- `static createAccount($user_id, $type, $balance = '0', $service = 'cfds')`
- `static getAccountById($user_id, $id_hash)`
- `static getUserCurrentAccount($user_id)`
- `static updateAccountLeverage($user_id, $input)`
- `static updateAccountBalance($user_id, $amount, $checks = true)`
- `static updateSpecificAccountBalance($user_id, $id_hash, $amount, $checks = true)`
- `static resetAccountBalance($user_id, $service = 'cfds')`
- `static getAccountByUniqueId($id)`
- `static getAllAccounts($filter = 'all')`
- `static updateAccountStatus($id, $input)`
- `static deleteAccount($account_id)`
- `static switchCurrentAccount($user_id, $id_hash)`
- `static switchOptionsMode(int $user_id, string $targetType): array`
- `static switchCfdsMode(int $user_id, string $targetType): array`
- `static updateFirstDeposit($account)`
- `static topUpBalance($input)`
- `static deductBalance($input)`

### `TradeAlterMonitorService` (`services/TradeAlterMonitorService.php`)
- `static processAlterTrades($currentPrices)`
- `static getAlteredPriceForTrade($trade, $alteredPrices, $defaultPrice)`
- `static getAlteredPriceForTradeById($tradeId, $tradeRef, $pair, $account, $tradeAcc)`
- `static generateSyntheticCandle($alterInfo, $interval, $candleStartTime, $previousClose = null)`
- `static shouldAlterCandle($chartAlters, $pair, $userId, $accountType, $accountId = null)`
- `static createAlteredCandle($realCandle, $alterInfo, $previousClose = null)`

### `TradeAlterService` (`services/TradeAlterService.php`)
- `static getAllAlters()`
- `static getAlterTrade($ref)`
- `static getAlterPair($pair, $acc_type)`
- `static getAlterAccountPair($account)`
- `static createAlterTrade($input, $reason)`
- `static createAlterPair($input, $reason)`
- `static createAlterAccountPair($input, $reason)`
- `static deleteAlterTrade($id, $mode)`

### `TradeMonitorService` (`services/TradeMonitorService.php`)
- `static monitorAndCloseTrades($currentPrices)`
- `static getTradesNearTriggers($currentPrices, $threshold = 5.0)`
- `static monitorMarginCalls($currentPrices, $marginCallLevel = 50, $stopOutLevel = 20)`

### `TradeService` (`services/TradeService.php`)
- `static setNotificationCallback($callback)`
- `static getUserTrades($user_id)`
- `static getOpenTrades($user_id)`
- `static getClosedTrades($user_id)`
- `static openTrade($user_id, $input)`
- `static closeTrade($reason, $input, $overridePrice = null)`
- `static closeTradeWithNotification($reason, $input, $overridePrice = null)`
- `static editTrade($user_id, $input)`
- `static getTradeById($trade_id)`
- `static getAllTrades($trade_acc, $pair, $status, $type, $account)`
- `static searchAllTrades($searchTerm, $trade_acc = 'real')`
- `static getAdminTradeStats($trade_acc = 'real')`
- `static getAdminTradeStatsForAcc($account)`
- `static getUserTradesByAccount($user_id, $account_id)`
- `static deleteTrade($trade_id)`
- `static updateTrade($trade_id, $input)`
- `static filterOpenTradesByDate($user_id, $input)`
- `static filterClosedTradesByDate($user_id, $input)`

### `TransactionService` (`services/TransactionService.php`)
- `static getUserTransactions($user_id)`
- `static createTransaction($user_id, $id_hash, $type, $trx, $ref, $amount, $balance = '0')`
- `static getTransactionById($transaction_id)`
- `static getAllTransactions()`
- `static getUserTransactionsByAccount($user_id, $account_id)`
- `static searchTransactionsByRef($ref)`
- `static deleteTransaction($transaction_id)`
- `static updateTransactionBalance($transaction_id, $new_balance)`
- `static filterTransactionsByDate($user_id, $input)`

### `TransferService` (`services/TransferService.php`)
- `static executeTransfer(int $user_id, array $input)`

### `UpiPaymentService` (`services/UpiPaymentService.php`)
- `static createUpiPayment(int $user_id, array $input)`
- `static updateUpiPaymentStatus($id, array $input)`
- `static confirmUpiPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`
- `static handleRazorpayWebhook()`

### `UsdPaymentMethodsService` (`services/UsdPaymentMethodsService.php`)
- `static tableExists($conn): bool`
- `static usageColumnExists($conn, string $table): bool`
- `static recordUsage(string $method, ?string $coin = null, ?string $network = null): void`
- `static getPopularityData($conn = null): array`
- `static walletPinColumnsExist($conn): bool`
- `static getPinnedCounts($conn = null): array`
- `static getNextPinOrder($conn, string $orderCol): int`
- `static getKeyConfiguredMap($conn): array`
- `static getAll(bool $getResult = false)`
- `static updateMethod(string $methodId, array $input)`
- `static getPinnedMethodsForPlatform($conn = null): array`
- `static getPublicActiveMethods(): array`

### `UserService` (`services/UserService.php`)
- `static loginWithPassword(string $email, string $password)`
- `static preLoginUser(string $email)`
- `static loginWithOtp(string $email, string $otp)`
- `static loginAsDemoAdmin(string $email, string $password)`
- `static loginUser(string $email, string $password, string $type)`
- `static preRegisterUser(array $input)`
- `static verifyRegisterUser(array $input)`
- `static registerUser(array $input)`
- `static createNewUser(array $input)`
- `static createUsersFromCsv(array $users)`
- `static normalizeCountryCode(string $country): string`
- `static adminLoginAsUser(int $id)`
- `static checkEmail(array $input)`
- `static createNewPassword($input, $action)`
- `static getUserById($id)`
- `static getAllUsers($role = 'user')`
- `static deleteUser($user_id, $role = 'user')`
- `static getAdminUserStats()`
- `static updateUserStatus($user_id, $input)`
- `static updateVerificationStatus(int $user_id, array $input): bool`
- `static updateTaxInfoRequirement(int $user_id, array $input): bool`
- `static updateUserProfile($user_id, $input)`
- `static createAdmin($input)`
- `static updateUserPassword($user_id, $oldPassword, $newPassword)`
- `static getUserReferralCount($user_id)`
- `static searchUsersByEmail($searchTerm)`
- `static getClientIp(): string`
- `static getIpData(): array`
- `static passkeyLoginOptions(?string $email = null, ?string $rpId = null)`
- `static loginWithPasskey(array $input)`
- `static checkCloseAccountEligibility(int $userId): array`
- `static sendCloseAccountOtp(int $userId): void`
- `static verifyCloseAccountOtp(int $userId, string $otp): void`
- `static closeUserAccount(int $userId, string $closeToken, array $reasons = []): void`

### `VoucherryPaymentService` (`services/VoucherryPaymentService.php`)
- `static createVoucherryPayment(int $user_id, array $input)`
- `static confirmVoucherryPayment(int $user_id, array $input)`
- `static fulfillPayment(array $payment, float $amount, string $tx_ref)`

### `WalletService` (`services/WalletService.php`)
- `static getBalance(int $user_id): float`
- `static credit( int $user_id, float $amount, string $ref, string $trx = 'deposit', bool $inTransaction = false, bool $logTransaction = false ): float`
- `static debit( int $user_id, float $amount, string $ref, string $trx = 'withdraw', bool $inTransaction = false, bool $logTransaction = false ): float`

### `WebSocketNotificationQueue` (`services/WebSocketNotificationQueue.php`)
- `static queueTradeClosureNotification($trade, $reason)`
- `static queueTradeSuggestionNotification(array $suggestion, string $targetType, ?string $targetValue)`
- `static queueAiCommentary(int $userId, int $personaId, string $commentary, array $smartReplies)`
- `static queueChatMessage(array $payload)`
- `static queueEscalationAlert(array $escalation)`
- `static queueOptionsBalanceUpdate(int $userId, string $accountHash, string $accountType, float $balance)`
- `static queueOptionsStatementEntry(int $userId, string $accountHash, array $entry)`
- `static queueOptionsContractSettled(int $userId, array $payload)`
- `static queueOptionsConfigReload()`
- `static queueOptionsAutomationReload(int $userId)`
- `static queueCfdsConfigReload()`
- `static queueCfdsAlterReload()`
- `static queueCfdsBalanceUpdate(int $userId, string $accountHash, string $accountType, float $balance)`
- `static queueCfdsPositionEvent(int $userId, string $eventType, array $payload)`
- `static queueInAppNotification(int $userId, array $notification, ?int $unreadCount = null)`
- `static getAndClearQueue()`

### `WebSocketService` (`services/WebSocketService.php`)
- `static getConnectionInfo($user_id)`
- `static getServerStatus()`

### `WithdrawService` (`services/WithdrawService.php`)
- `static getPendingWithdrawals()`
- `static getPendingWithdrawalById($id)`
- `static createWithdrawal(int $user_id, array $input, string $method)`
- `static approveWithdrawal($id)`
- `static declineWithdrawal($id)`
