<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../core/HookManager.php';
require_once __DIR__ . '/../core/ExtStorage.php';
require_once __DIR__ . '/DeepSeekService.php';
require_once __DIR__ . '/ExtensionValidator.php';

class ExtensionService
{
    private static bool $versionColumnChecked = false;

    public static function getPlatformName(): string
    {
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

    public static function getCurrentPlatformVersion(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $isDev = isset($keys['system']['environment']) && $keys['system']['environment'] === 'development';
        $path = __DIR__ . '/../version.txt';
        if ($isDev) {
            $path = __DIR__ . '/../../tradity-software/app/backend/version.txt';
        };
        if (is_file($path)) {
            $content = @file_get_contents($path);
            if (is_string($content) && preg_match('/version\s*=\s*v?([\d\.]+)/i', $content, $m)) {
                return self::normalizeVersion($m[1]);
            }
        }
        return '';
    }

    private static function normalizeVersion(?string $ver): string
    {
        $clean = ltrim(trim((string)$ver), 'vV');
        if ($clean === '' || !preg_match('/^\d+(?:\.\d+){1,3}$/', $clean)) {
            return '';
        }
        return $clean;
    }

    private static function isIncompatibleVersion(?string $minVer, ?string $currentVer = null): bool
    {
        $min = self::normalizeVersion($minVer);
        $cur = self::normalizeVersion($currentVer ?? self::getCurrentPlatformVersion());
        return $min !== '' && $cur !== '' && version_compare($min, $cur, '>');
    }

    private static function ensureVersionColumn(\mysqli $conn): void
    {
        if (self::$versionColumnChecked) {
            return;
        }
        self::$versionColumnChecked = true;
        $colCheck = $conn->query("SHOW COLUMNS FROM extensions LIKE 'min_traditi_version'");
        if ($colCheck && $colCheck->num_rows === 0) {
            @$conn->query("ALTER TABLE extensions ADD COLUMN min_traditi_version VARCHAR(24) NULL DEFAULT NULL AFTER version");
        }
    }

    public static function listExtensions(): array
    {
        $conn = Database::getConnection();
        self::ensureVersionColumn($conn);
        $res = $conn->query(
            "SELECT id, slug, name, description, prompt, status, frontend_js, style_css, backend_php, version, min_traditi_version, last_error, created_by, created_at, updated_at
             FROM extensions ORDER BY updated_at DESC, id DESC"
        );
        $items = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $row['id'] = (int)$row['id'];
                $row['version'] = (int)$row['version'];
                $row['min_traditi_version'] = (string)($row['min_traditi_version'] ?? '');
                $row['has_js'] = trim((string)$row['frontend_js']) !== '';
                $row['has_css'] = trim((string)$row['style_css']) !== '';
                $row['has_php'] = trim((string)$row['backend_php']) !== '';
                $items[] = $row;
            }
        }
        return $items;
    }

    public static function getExtension(int $id): ?array
    {
        $conn = Database::getConnection();
        self::ensureVersionColumn($conn);
        $stmt = $conn->prepare("SELECT * FROM extensions WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $ext = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$ext) {
            return null;
        }

        $ext['id'] = (int)$ext['id'];
        $ext['version'] = (int)$ext['version'];
        $ext['min_traditi_version'] = (string)($ext['min_traditi_version'] ?? '');

        $vStmt = $conn->prepare(
            "SELECT id, version, prompt, frontend_js, style_css, backend_php, created_at
             FROM extension_versions WHERE extension_id = ? ORDER BY version DESC LIMIT 25"
        );
        $versions = [];
        if ($vStmt) {
            $vStmt->bind_param("i", $id);
            $vStmt->execute();
            $vRes = $vStmt->get_result();
            while ($vRow = $vRes->fetch_assoc()) {
                $vRow['id'] = (int)$vRow['id'];
                $vRow['version'] = (int)$vRow['version'];
                $versions[] = $vRow;
            }
            $vStmt->close();
        }
        $ext['versions'] = $versions;
        return $ext;
    }

    private static function loadLlmGuide(): string
    {
        $candidates = [
            __DIR__ . '/../../LLM_EXTENSION_GUIDE.md',
            __DIR__ . '/../../../LLM_EXTENSION_GUIDE.md',
            __DIR__ . '/../../tradity-software/LLM_EXTENSION_GUIDE.md',
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tradity-software' . DIRECTORY_SEPARATOR . 'LLM_EXTENSION_GUIDE.md',
        ];
        foreach ($candidates as $path) {
            $real = realpath($path);
            if ($real && is_file($real)) {
                $content = file_get_contents($real);
                if ($content !== false && trim($content) !== '') {
                    return $content;
                }
            }
        }

        $platformName = self::getPlatformName();
        return <<<SDK
{$platformName} Extension SDK:
- Frontend runtime: window.TradityExt with methods: on(event, cb), off(event, cb), getState(), navigate(path), api(path, options), toast(message, type), registerSlot(slotName, fn), registerStyle(id, css), isSafeMode().
- Events: app:ready, route:change ({ path, slug, role, query }), view:mounted ({ path, slug, role, query }).
- Backend (optional PHP): /api/ext/<slug>/<action> receives \$extContext = ['slug', 'action', 'method', 'input', 'query', 'user', 'storage']. Use Response::success(...) or Response::error(...), ExtStorage::get/set/delete, HookManager::addAction.
- Return valid JSON only with keys: name, slug, description, frontend_js, style_css, backend_php, notes.
SDK;
    }

    private static function findLlmDocsDir(): ?string
    {
        $candidates = [
            __DIR__ . '/../../docs/llm',
            __DIR__ . '/../../../docs/llm',
            __DIR__ . '/../../tradity-software/docs/llm',
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tradity-software' . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'llm',
        ];
        foreach ($candidates as $dir) {
            $real = realpath($dir);
            if ($real && is_dir($real)) {
                return $real;
            }
        }
        return null;
    }

    private static function rankMarkdownSectionsByPrompt(string $markdown, string $prompt, int $maxChars): string
    {
        if (strlen($markdown) <= $maxChars) {
            return $markdown;
        }
        $keywords = array_values(array_unique(array_filter(
            preg_split('/[^a-z0-9_]+/i', strtolower($prompt)) ?: [],
            static fn(string $w): bool => strlen($w) >= 3
        )));
        $sections = preg_split('/(?=\n##[#]?\s)/', $markdown) ?: [$markdown];
        $header = array_shift($sections) ?? '';

        $scored = [];
        foreach ($sections as $idx => $sec) {
            $lower = strtolower($sec);
            $score = 0;
            foreach ($keywords as $kw) {
                if (str_contains($lower, $kw)) {
                    $score += 10;
                }
            }
            if (str_contains($lower, 'hookmanager') || str_contains($lower, 'wallet') || str_contains($lower, 'user')) {
                $score += 2;
            }
            $scored[] = ['idx' => $idx, 'score' => $score, 'text' => $sec];
        }
        usort($scored, static fn($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));

        $out = $header;
        foreach ($scored as $item) {
            if (strlen($out) + strlen($item['text']) > $maxChars) {
                continue;
            }
            $out .= $item['text'];
        }
        return $out;
    }

    public static function loadProjectContextMaps(string $prompt = ''): string
    {
        $guide = self::loadLlmGuide();
        $docsDir = self::findLlmDocsDir();
        if (!$docsDir) {
            return $guide;
        }

        $mapNames = [
            'DB_SCHEMA.md',
            'BACKEND_SERVICES.md',
            'API_ENDPOINTS.md',
            'FRONTEND_MAP.md',
            'UI_DESIGN_SYSTEM.md',
        ];

        $maps = [];
        $totalLen = strlen($guide);
        foreach ($mapNames as $file) {
            $path = $docsDir . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) {
                $content = (string)file_get_contents($path);
                if (trim($content) !== '') {
                    $maps[$file] = $content;
                    $totalLen += strlen($content) + 40;
                }
            }
        }

        if (empty($maps)) {
            return $guide;
        }

        $maxTotalBudget = 180000;
        $parts = [$guide];

        if ($totalLen <= $maxTotalBudget) {
            foreach ($maps as $file => $content) {
                $parts[] = "\n--- PROJECT MAP: {$file} ---\n" . $content;
            }
            return implode("\n", $parts);
        }

        // Keep DB_SCHEMA, API_ENDPOINTS, and UI_DESIGN_SYSTEM in full; keyword-rank large service/frontend maps if over budget.
        $coreMaps = ['DB_SCHEMA.md', 'API_ENDPOINTS.md', 'UI_DESIGN_SYSTEM.md'];
        $used = strlen($guide);
        foreach ($coreMaps as $cm) {
            if (isset($maps[$cm])) {
                $block = "\n--- PROJECT MAP: {$cm} ---\n" . $maps[$cm];
                $parts[] = $block;
                $used += strlen($block);
            }
        }

        $remaining = max(20000, $maxTotalBudget - $used);
        $largeMaps = ['BACKEND_SERVICES.md', 'FRONTEND_MAP.md'];
        $perLargeBudget = (int)floor($remaining / count($largeMaps));
        foreach ($largeMaps as $lm) {
            if (isset($maps[$lm])) {
                $trimmed = self::rankMarkdownSectionsByPrompt($maps[$lm], $prompt, $perLargeBudget);
                $parts[] = "\n--- PROJECT MAP: {$lm} ---\n" . $trimmed;
            }
        }

        return implode("\n", $parts);
    }

    public static function generateWithAi(string $prompt, ?int $existingExtensionId = null): array
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return ['success' => false, 'error' => 'Please enter a feature description or change request.'];
        }

        $guide = self::loadProjectContextMaps($prompt);
        $existing = $existingExtensionId ? self::getExtension($existingExtensionId) : null;

        $platformName = self::getPlatformName();
        $systemPrompt = <<<PROMPT
You are an expert extension developer for the {$platformName} platform.
Follow the Extension SDK specification and Project Reference Maps below strictly. Do NOT reference or attempt to modify core bundled files or core PHP services.
Always use real database table/column names, real PHP service methods, real API endpoints, real frontend routes, and real DOM selectors from the maps below.

CRITICAL backend_php RULE:
- backend_php is included ONCE on EVERY API request during boot (when \$extContext is NOT set) so extensions can register HookManager hooks, and included again on /api/ext/<slug>/<action> (when \$extContext IS set).
- NEVER write `if (!isset(\$extContext)) { Response::error(...); }` or call `exit`, `die`, `http_response_code()`, or `Response::*()` at top level or outside `if (isset(\$extContext)) { ... }`. Doing so breaks every API route on the site!

CRITICAL UI DISCOVERABILITY RULE:
- Whenever creating a feature with UI, make it immediately reachable: for admin features, register a page via `TradityExt.registerRoute('<slug>', handler, { title, requireAuth: true, roles: ['admin', 'superadmin'] })` AND add a sidebar entry via `TradityExt.nav.addAdminMenuItem({ id, label, href: 'ext/<slug>', iconHtml })`.
- When injecting UI into existing user/trader/admin pages (like `cfds`, `portfolio`, `cfds-trade`, `transfer`), ALWAYS prefer `TradityExt.ui.mountOnPage('<slug>', { id: 'ext-...', target: 'main', className: 'mt-6', render: (el, ctx) => { ... } })` over raw `setTimeout` + `appendChild`, because `mountOnPage` automatically survives hard page reloads and skeleton-to-loaded DOM swaps.
- Always explain in `notes` exactly where the owner should click or navigate to use the feature.

Always return a single valid JSON object matching the schema in the guide (keys: name, slug, description, frontend_js, style_css, backend_php, notes) with no markdown fences or text outside the JSON.

--- SDK GUIDE & FULL PROJECT MAPS ---
$guide
PROMPT;

        $userMessage = "Feature / Change Request:\n" . $prompt;
        if ($existing) {
            $userMessage .= "\n\nExisting Extension to Modify (preserve slug '{$existing['slug']}' unless requested otherwise):\n";
            $userMessage .= json_encode([
                'name' => $existing['name'],
                'slug' => $existing['slug'],
                'description' => $existing['description'],
                'frontend_js' => $existing['frontend_js'],
                'style_css' => $existing['style_css'],
                'backend_php' => $existing['backend_php'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $aiResult = DeepSeekService::chat($systemPrompt, $userMessage, [], [
            'json_mode' => true,
            'max_tokens' => 8192,
            'temperature' => 0.3,
            'timeout' => 120,
            'skip_hooks' => true,
        ]);

        if (empty($aiResult['success'])) {
            return [
                'success' => false,
                'error' => $aiResult['error'] ?? 'AI generation failed.',
            ];
        }

        $rawContent = trim((string)($aiResult['content'] ?? ''));
        // Strip accidental markdown fences if model emits them despite json_mode
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $rawContent, $m)) {
            $rawContent = $m[1];
        }

        $parsed = json_decode($rawContent, true);
        if (!is_array($parsed)) {
            return [
                'success' => false,
                'error' => 'AI returned an invalid JSON payload. Please try refining your prompt.',
                'raw' => substr($rawContent, 0, 1000),
            ];
        }

        $rawSlug = (string)($parsed['slug'] ?? $parsed['name'] ?? 'custom-feature');
        try {
            $slug = ExtensionValidator::validateSlug($rawSlug);
        } catch (\Throwable $e) {
            $slug = 'custom-feature-' . substr(md5((string)time()), 0, 6);
        }

        $frontendJs = (string)($parsed['frontend_js'] ?? '');
        $styleCss = (string)($parsed['style_css'] ?? '');
        $backendPhp = (string)($parsed['backend_php'] ?? '');

        $validation = ExtensionValidator::validateAll($frontendJs, $styleCss, $backendPhp);

        return [
            'success' => true,
            'generated' => [
                'name' => substr(trim((string)($parsed['name'] ?? 'Custom Feature')), 0, 120),
                'slug' => $slug,
                'description' => trim((string)($parsed['description'] ?? '')),
                'frontend_js' => $frontendJs,
                'style_css' => $styleCss,
                'backend_php' => $backendPhp,
                'notes' => trim((string)($parsed['notes'] ?? '')),
                'prompt' => $prompt,
            ],
            'validation' => $validation,
            'usage' => $aiResult['usage'] ?? [],
        ];
    }

    public static function saveExtension(array $payload, ?int $adminId = null): array
    {
        $id = isset($payload['id']) ? (int)$payload['id'] : 0;
        $name = trim((string)($payload['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'Extension name is required.'];
        }
        $name = substr($name, 0, 120);

        try {
            $slug = ExtensionValidator::validateSlug((string)($payload['slug'] ?? $name));
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $description = trim((string)($payload['description'] ?? ''));
        $prompt = trim((string)($payload['prompt'] ?? ''));
        $frontendJs = (string)($payload['frontend_js'] ?? '');
        $styleCss = (string)($payload['style_css'] ?? '');
        $backendPhp = (string)($payload['backend_php'] ?? '');
        $enable = !empty($payload['enable']);

        $validation = ExtensionValidator::validateAll($frontendJs, $styleCss, $backendPhp);
        if (!$validation['valid']) {
            return [
                'success' => false,
                'error' => implode(' ', $validation['errors']),
                'validation' => $validation,
            ];
        }

        $conn = Database::getConnection();
        self::ensureVersionColumn($conn);

        $requestedMinVer = self::normalizeVersion((string)($payload['min_traditi_version'] ?? ''));
        $platformVer = self::getCurrentPlatformVersion();
        $preserveRequested = !empty($payload['preserve_min_version']);

        if ($id > 0) {
            $existing = self::getExtension($id);
            if (!$existing) {
                return ['success' => false, 'error' => 'Extension not found.'];
            }
            $newVersion = (int)$existing['version'] + 1;
            $status = $enable ? 'enabled' : ($existing['status'] === 'enabled' ? 'enabled' : 'draft');
            if (array_key_exists('enable', $payload)) {
                $status = $enable ? 'enabled' : 'disabled';
            }

            $existingMin = self::normalizeVersion((string)($existing['min_traditi_version'] ?? ''));
            if ($preserveRequested && $requestedMinVer !== '') {
                $minTraditiVer = $requestedMinVer;
            } elseif ($existingMin !== '' && $platformVer !== '' && version_compare($existingMin, $platformVer, '>')) {
                $minTraditiVer = $existingMin;
            } else {
                $minTraditiVer = $platformVer !== ''
                    ? $platformVer
                    : ($requestedMinVer !== '' ? $requestedMinVer : $existingMin);
            }
            $minParam = $minTraditiVer !== '' ? $minTraditiVer : null;

            if ($enable && self::isIncompatibleVersion($minTraditiVer, $platformVer)) {
                $platformName = self::getPlatformName();
                return [
                    'success' => false,
                    'error' => "Cannot enable this extension: it requires {$platformName} v{$minTraditiVer} and above, but your installation is on v{$platformVer}. Save as Draft or update {$platformName} first.",
                ];
            }

            // If slug changed, remove old file
            if ($existing['slug'] !== $slug) {
                HookManager::syncExtensionFile($existing['slug'], null, false);
            }

            $stmt = $conn->prepare(
                "UPDATE extensions
                 SET slug = ?, name = ?, description = ?, prompt = ?, status = ?, frontend_js = ?, style_css = ?, backend_php = ?, version = ?, min_traditi_version = ?, last_error = NULL
                 WHERE id = ?"
            );
            if (!$stmt) {
                return ['success' => false, 'error' => 'Database error preparing update.'];
            }
            $stmt->bind_param("ssssssssisi", $slug, $name, $description, $prompt, $status, $frontendJs, $styleCss, $backendPhp, $newVersion, $minParam, $id);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                return ['success' => false, 'error' => 'Failed to save extension: ' . $err];
            }
            $stmt->close();
        } else {
            // Check duplicate slug
            $dupStmt = $conn->prepare("SELECT id FROM extensions WHERE slug = ? LIMIT 1");
            if ($dupStmt) {
                $dupStmt->bind_param("s", $slug);
                $dupStmt->execute();
                $dupRow = $dupStmt->get_result()->fetch_assoc();
                $dupStmt->close();
                if ($dupRow) {
                    return ['success' => false, 'error' => "An extension with slug '$slug' already exists."];
                }
            }

            $minTraditiVer = ($preserveRequested && $requestedMinVer !== '')
                ? $requestedMinVer
                : ($platformVer !== '' ? $platformVer : $requestedMinVer);
            $minParam = $minTraditiVer !== '' ? $minTraditiVer : null;

            if ($enable && self::isIncompatibleVersion($minTraditiVer, $platformVer)) {
                $platformName = self::getPlatformName();
                return [
                    'success' => false,
                    'error' => "Cannot enable this extension: it requires {$platformName} v{$minTraditiVer} and above, but your installation is on v{$platformVer}. Save as Draft or update {$platformName} first.",
                ];
            }

            $newVersion = 1;
            $status = $enable ? 'enabled' : 'draft';
            $stmt = $conn->prepare(
                "INSERT INTO extensions (slug, name, description, prompt, status, frontend_js, style_css, backend_php, version, min_traditi_version, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$stmt) {
                return ['success' => false, 'error' => 'Database error preparing insert.'];
            }
            $stmt->bind_param("ssssssssisi", $slug, $name, $description, $prompt, $status, $frontendJs, $styleCss, $backendPhp, $newVersion, $minParam, $adminId);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                return ['success' => false, 'error' => 'Failed to create extension: ' . $err];
            }
            $id = (int)$conn->insert_id;
            $stmt->close();
        }

        // Record version snapshot
        $vStmt = $conn->prepare(
            "INSERT INTO extension_versions (extension_id, version, prompt, frontend_js, style_css, backend_php)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        if ($vStmt) {
            $vStmt->bind_param("iissss", $id, $newVersion, $prompt, $frontendJs, $styleCss, $backendPhp);
            $vStmt->execute();
            $vStmt->close();
        }

        HookManager::syncExtensionFile($slug, $backendPhp, $status === 'enabled');

        return [
            'success' => true,
            'extension' => self::getExtension($id),
        ];
    }

    public static function toggleExtension(int $id, bool $enable): array
    {
        $ext = self::getExtension($id);
        if (!$ext) {
            return ['success' => false, 'error' => 'Extension not found.'];
        }

        if ($enable) {
            $minVer = self::normalizeVersion((string)($ext['min_traditi_version'] ?? ''));
            $currentVer = self::getCurrentPlatformVersion();
            if (self::isIncompatibleVersion($minVer, $currentVer)) {
                $platformName = self::getPlatformName();
                return [
                    'success' => false,
                    'error' => "Cannot enable this extension: it requires {$platformName} v{$minVer} and above, but your installation is on v{$currentVer}. Please update {$platformName} first.",
                ];
            }
            $validation = ExtensionValidator::validateAll($ext['frontend_js'], $ext['style_css'], $ext['backend_php']);
            if (!$validation['valid']) {
                return ['success' => false, 'error' => implode(' ', $validation['errors'])];
            }
        }

        $status = $enable ? 'enabled' : 'disabled';
        $conn = Database::getConnection();
        $stmt = $conn->prepare("UPDATE extensions SET status = ?, last_error = NULL WHERE id = ?");
        if (!$stmt) {
            return ['success' => false, 'error' => 'Database error updating extension status.'];
        }
        $stmt->bind_param("si", $status, $id);
        $stmt->execute();
        $stmt->close();

        HookManager::syncExtensionFile($ext['slug'], $ext['backend_php'], $enable);

        return [
            'success' => true,
            'extension' => self::getExtension($id),
        ];
    }

    public static function rollbackExtension(int $id, int $targetVersion): array
    {
        $ext = self::getExtension($id);
        if (!$ext) {
            return ['success' => false, 'error' => 'Extension not found.'];
        }

        $conn = Database::getConnection();
        $vStmt = $conn->prepare(
            "SELECT prompt, frontend_js, style_css, backend_php FROM extension_versions WHERE extension_id = ? AND version = ? LIMIT 1"
        );
        if (!$vStmt) {
            return ['success' => false, 'error' => 'Database error looking up version.'];
        }
        $vStmt->bind_param("ii", $id, $targetVersion);
        $vStmt->execute();
        $ver = $vStmt->get_result()->fetch_assoc();
        $vStmt->close();

        if (!$ver) {
            return ['success' => false, 'error' => "Version v$targetVersion not found."];
        }

        return self::saveExtension([
            'id' => $id,
            'name' => $ext['name'],
            'slug' => $ext['slug'],
            'description' => $ext['description'],
            'prompt' => $ver['prompt'],
            'frontend_js' => $ver['frontend_js'],
            'style_css' => $ver['style_css'],
            'backend_php' => $ver['backend_php'],
            'enable' => ($ext['status'] === 'enabled'),
        ]);
    }

    public static function deleteExtension(int $id): bool
    {
        $ext = self::getExtension($id);
        if (!$ext) {
            return false;
        }

        $slug = $ext['slug'];
        HookManager::syncExtensionFile($slug, null, false);
        $dir = dirname(HookManager::getExtensionFilePath($slug));
        if (is_dir($dir)) {
            @rmdir($dir);
        }

        $conn = Database::getConnection();
        $vStmt = $conn->prepare("DELETE FROM extension_versions WHERE extension_id = ?");
        if ($vStmt) {
            $vStmt->bind_param("i", $id);
            $vStmt->execute();
            $vStmt->close();
        }

        $sStmt = $conn->prepare("DELETE FROM ext_storage WHERE extension_slug = ?");
        if ($sStmt) {
            $sStmt->bind_param("s", $slug);
            $sStmt->execute();
            $sStmt->close();
        }

        $stmt = $conn->prepare("DELETE FROM extensions WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("i", $id);
        $ok = $stmt->execute();
        $stmt->close();

        return (bool)$ok;
    }

    public static function getActiveManifest(): array
    {
        if (HookManager::isSafeMode()) {
            return ['safe_mode' => true, 'extensions' => []];
        }

        $conn = Database::getConnection();
        $tableCheck = $conn->query("SHOW TABLES LIKE 'extensions'");
        if (!$tableCheck || $tableCheck->num_rows === 0) {
            return ['safe_mode' => false, 'extensions' => []];
        }
        self::ensureVersionColumn($conn);

        $res = $conn->query(
            "SELECT slug, name, description, version, min_traditi_version, frontend_js, style_css, updated_at
             FROM extensions WHERE status = 'enabled' ORDER BY id ASC"
        );
        $list = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $list[] = [
                    'slug' => $row['slug'],
                    'name' => $row['name'],
                    'description' => (string)($row['description'] ?? ''),
                    'version' => (int)$row['version'],
                    'min_traditi_version' => (string)($row['min_traditi_version'] ?? ''),
                    'frontend_js' => (string)($row['frontend_js'] ?? ''),
                    'style_css' => (string)($row['style_css'] ?? ''),
                    'updated_at' => $row['updated_at'],
                ];
            }
        }

        return ['safe_mode' => false, 'extensions' => $list];
    }

    public static function dispatchCustomEndpoint(string $slug, string $action): void
    {
        if (HookManager::isSafeMode()) {
            Response::error('Extensions are disabled in safe mode.', 503);
        }
        HookManager::registerServiceAutoloader();

        try {
            $slug = ExtensionValidator::validateSlug($slug);
        } catch (\InvalidArgumentException $e) {
            Response::error('Invalid extension slug.', 400);
        }

        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT slug, status, backend_php FROM extensions WHERE slug = ? LIMIT 1");
        if (!$stmt) {
            Response::error('Extension lookup failed.', 500);
        }
        $stmt->bind_param("s", $slug);
        $stmt->execute();
        $ext = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $isLocal = false;
        $filePath = '';

        if ($ext && $ext['status'] === 'enabled' && trim((string)$ext['backend_php']) !== '') {
            $filePath = HookManager::getExtensionFilePath($slug);
            if (!is_file($filePath)) {
                HookManager::syncExtensionFile($slug, $ext['backend_php'], true);
            }
        } else {
            // Fall back to IDE/local file-based extension in custom/local/<slug>/backend.php
            $localPath = HookManager::getLocalExtensionFilePath($slug);
            if (is_file($localPath) && !is_file(HookManager::getLocalDisabledMarkerPath($slug))) {
                $localCode = (string)@file_get_contents($localPath);
                $validation = ExtensionValidator::validatePhp($localCode);
                if (empty($validation['valid'])) {
                    $errMsg = implode(' ', $validation['errors']);
                    HookManager::disableExtensionWithError($slug, $errMsg, true);
                    Response::error('Local extension failed security/syntax validation and was auto-disabled: ' . $errMsg, 400);
                }
                $isLocal = true;
                $filePath = $localPath;
            }
        }

        if ($filePath === '' || !is_file($filePath)) {
            Response::error('Extension endpoint not found or disabled.', 404);
        }

        // Optional authenticated user context
        $user = null;
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if ($authHeader && stripos($authHeader, 'Bearer ') === 0) {
            try {
                $decoded = verify_jwt(trim(substr($authHeader, 7)));
                if ($decoded) {
                    $user = $decoded;
                }
            } catch (\Throwable $e) {
                $user = null;
            }
        }

        $rawBody = file_get_contents('php://input');
        $decodedBody = json_decode((string)$rawBody, true);
        $extContext = [
            'slug' => $slug,
            'action' => $action,
            'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'input' => is_array($decodedBody) ? $decodedBody : [],
            'query' => $_GET,
            'user' => $user,
            'storage' => ExtStorage::class,
        ];

        HookManager::registerCrashGuard();
        HookManager::setActiveExtension($slug, $isLocal);
        try {
            $result = (static function (string $path, array $extContext) {
                return include $path;
            })($filePath, $extContext);

            // If extension returned an array instead of calling Response::success directly
            if (is_array($result)) {
                Response::success($result);
            }
        } catch (\Throwable $e) {
            HookManager::disableExtensionWithError($slug, $e->getMessage(), $isLocal);
            Response::error('Extension execution failed and was auto-disabled: ' . $e->getMessage(), 500);
        } finally {
            HookManager::setActiveExtension(null);
        }
    }

    public static function exportExtensionPackage(int $id): array
    {
        $ext = self::getExtension($id);
        if (!$ext) {
            return ['success' => false, 'error' => 'Extension not found.'];
        }

        $frontendJs = (string)($ext['frontend_js'] ?? '');
        $styleCss = (string)($ext['style_css'] ?? '');
        $backendPhp = (string)($ext['backend_php'] ?? '');

        $minTraditiVer = self::normalizeVersion((string)($ext['min_traditi_version'] ?? '')) ?: self::getCurrentPlatformVersion();

        $manifest = [
            'format' => 'traditi-extension',
            'schema_version' => 1,
            'name' => (string)$ext['name'],
            'slug' => (string)$ext['slug'],
            'description' => (string)($ext['description'] ?? ''),
            'version' => (int)($ext['version'] ?? 1),
            'min_traditi_version' => $minTraditiVer,
            'prompt' => (string)($ext['prompt'] ?? ''),
            'files' => [
                'frontend_js' => trim($frontendJs) !== '' ? 'frontend.js' : null,
                'style_css' => trim($styleCss) !== '' ? 'style.css' : null,
                'backend_php' => trim($backendPhp) !== '' ? 'backend.php' : null,
            ],
            'exported_at' => gmdate('c'),
        ];

        $safeSlug = preg_replace('/[^a-z0-9\-_]/', '-', strtolower((string)$ext['slug'])) ?: 'extension';

        if (class_exists('ZipArchive')) {
            $tmpPath = tempnam(sys_get_temp_dir(), 'traditi_ext_');
            if ($tmpPath === false) {
                return ['success' => false, 'error' => 'Unable to allocate temporary file for export.'];
            }

            $zip = new \ZipArchive();
            if ($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                @unlink($tmpPath);
                return ['success' => false, 'error' => 'Failed to create extension ZIP archive.'];
            }

            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if (trim($frontendJs) !== '') {
                $zip->addFromString('frontend.js', $frontendJs);
            }
            if (trim($styleCss) !== '') {
                $zip->addFromString('style.css', $styleCss);
            }
            if (trim($backendPhp) !== '') {
                $zip->addFromString('backend.php', $backendPhp);
            }

            $zip->addFromString('AI_CONTEXT/LLM_EXTENSION_GUIDE.md', self::loadLlmGuide());
            $docsDir = self::findLlmDocsDir();
            if ($docsDir) {
                $docFiles = [
                    'DB_SCHEMA.md',
                    'BACKEND_SERVICES.md',
                    'API_ENDPOINTS.md',
                    'FRONTEND_MAP.md',
                    'UI_DESIGN_SYSTEM.md',
                ];
                foreach ($docFiles as $docFile) {
                    $docPath = $docsDir . DIRECTORY_SEPARATOR . $docFile;
                    if (is_file($docPath)) {
                        $docContent = @file_get_contents($docPath);
                        if (is_string($docContent) && trim($docContent) !== '') {
                            $zip->addFromString('AI_CONTEXT/docs/' . $docFile, $docContent);
                        }
                    }
                }
            }

            $platformName = self::getPlatformName();
            $readme = "{$platformName} Extension Package\r\n"
                . "=========================\r\n"
                . "Name: {$manifest['name']}\r\n"
                . "Slug: {$manifest['slug']}\r\n"
                . "Version: v{$manifest['version']}\r\n"
                . ($minTraditiVer !== '' ? "Compatibility: {$platformName} v{$minTraditiVer} and above\r\n" : '')
                . "Description: {$manifest['description']}\r\n\r\n"
                . "How to Install / Update:\r\n"
                . "1. Open Admin -> Add Feature & Extensions.\r\n"
                . "2. Click 'Import Extension' and upload this .zip file.\r\n"
                . "3. Check 'Overwrite existing extension' if updating an existing extension.\r\n"
                . "4. Click 'Import as Draft' or 'Import & Activate'.\r\n\r\n"
                . "Improving with an External AI (Claude, ChatGPT, Cursor, etc.):\r\n"
                . "1. Read AI_CONTEXT/LLM_EXTENSION_GUIDE.md and AI_CONTEXT/docs/*.md first.\r\n"
                . "2. Edit frontend.js, style.css, and/or backend.php following the SDK and rules.\r\n"
                . "3. Keep manifest.json intact (AI_CONTEXT/ is safe to keep or omit when re-zipping).\r\n"
                . "4. Re-zip and import back via Admin -> Add Feature -> Import Extension.\r\n";
            $zip->addFromString('README.txt', $readme);
            $zip->close();

            $binary = file_get_contents($tmpPath);
            @unlink($tmpPath);
            if ($binary === false || $binary === '') {
                return ['success' => false, 'error' => 'Exported ZIP archive was empty.'];
            }

            return [
                'success' => true,
                'filename' => $safeSlug . '.traditi-ext.zip',
                'mime' => 'application/zip',
                'binary' => $binary,
            ];
        }

        $jsonPkg = $manifest;
        $jsonPkg['frontend_js'] = $frontendJs;
        $jsonPkg['style_css'] = $styleCss;
        $jsonPkg['backend_php'] = $backendPhp;

        return [
            'success' => true,
            'filename' => $safeSlug . '.traditi-ext.json',
            'mime' => 'application/json',
            'binary' => json_encode($jsonPkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    private static function parseZipExtensionPackage(string $filePath): array
    {
        if (!class_exists('ZipArchive')) {
            return [
                'success' => false,
                'error' => 'ZIP import requires PHP ZipArchive on the server. Use a .traditi-ext.json package instead.',
            ];
        }

        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return ['success' => false, 'error' => 'Could not open ZIP archive. Ensure the file is a valid .zip package.'];
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = (string)$zip->getNameIndex($i);
            if ($entryName === '' || strpos($entryName, '__MACOSX/') === 0 || substr($entryName, -1) === '/') {
                continue;
            }
            if (strpos($entryName, '..') !== false || strpos($entryName, '\\') !== false || strpos($entryName, "\0") !== false || substr($entryName, 0, 1) === '/') {
                $zip->close();
                return ['success' => false, 'error' => 'Invalid extension archive: unsafe entry path detected.'];
            }
            $stat = $zip->statIndex($i);
            if (is_array($stat) && isset($stat['size']) && (int)$stat['size'] > 262144) {
                $zip->close();
                return ['success' => false, 'error' => 'Archive entry exceeds the 256 KB per-file size limit.'];
            }
            $entries[$entryName] = $i;
        }

        $prefix = '';
        $manifestIndex = $entries['manifest.json'] ?? null;
        if ($manifestIndex === null) {
            foreach ($entries as $entryName => $idx) {
                if (substr_count($entryName, '/') === 1 && substr($entryName, -14) === '/manifest.json') {
                    $manifestIndex = $idx;
                    $prefix = substr($entryName, 0, -13);
                    break;
                }
            }
        }

        if ($manifestIndex === null) {
            $zip->close();
            $platformName = self::getPlatformName();
            return ['success' => false, 'error' => "Invalid {$platformName} extension package: manifest.json is missing."];
        }

        $manifestRaw = $zip->getFromIndex($manifestIndex);
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'traditi-extension') {
            $zip->close();
            $platformName = self::getPlatformName();
            return ['success' => false, 'error' => "Invalid {$platformName} extension package: unrecognized manifest format."];
        }

        $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
        $readZipAsset = static function (string $key, string $defaultFile) use ($files, $entries, $prefix, $zip): string {
            $rel = isset($files[$key]) && is_string($files[$key]) && trim($files[$key]) !== ''
                ? ltrim($files[$key], '/')
                : $defaultFile;
            if (strpos($rel, '..') !== false || strpos($rel, '\\') !== false) {
                return '';
            }
            $fullName = $prefix . $rel;
            if (!isset($entries[$fullName])) {
                return '';
            }
            $content = $zip->getFromIndex($entries[$fullName]);
            return is_string($content) ? $content : '';
        };

        $pkg = [
            'name' => (string)($manifest['name'] ?? ''),
            'slug' => (string)($manifest['slug'] ?? ''),
            'description' => (string)($manifest['description'] ?? ''),
            'min_traditi_version' => (string)($manifest['min_traditi_version'] ?? ''),
            'prompt' => (string)($manifest['prompt'] ?? ''),
            'frontend_js' => $readZipAsset('frontend_js', 'frontend.js'),
            'style_css' => $readZipAsset('style_css', 'style.css'),
            'backend_php' => $readZipAsset('backend_php', 'backend.php'),
        ];
        $zip->close();

        return ['success' => true, 'package' => $pkg];
    }

    private static function resolveUniqueSlug(\mysqli $conn, string $baseSlug): string
    {
        for ($counter = 2; $counter <= 100; $counter++) {
            $suffix = '-' . $counter;
            $candidate = substr($baseSlug, 0, 60 - strlen($suffix)) . $suffix;
            $stmt = $conn->prepare("SELECT id FROM extensions WHERE slug = ? LIMIT 1");
            if (!$stmt) {
                continue;
            }
            $stmt->bind_param("s", $candidate);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                return $candidate;
            }
        }

        $randSuffix = '-' . substr(md5((string)microtime(true)), 0, 6);
        return substr($baseSlug, 0, 60 - strlen($randSuffix)) . $randSuffix;
    }

    public static function importExtensionPackage(
        string $filePath,
        string $originalName = '',
        bool $enable = false,
        bool $overwrite = false,
        ?int $adminId = null,
        bool $forceIncompatible = false
    ): array {
        if ($filePath === '' || !is_file($filePath)) {
            return ['success' => false, 'error' => 'Uploaded extension file could not be read.'];
        }

        $fileSize = @filesize($filePath);
        if (!$fileSize || $fileSize > 1048576) {
            return ['success' => false, 'error' => 'Extension package must be non-empty and under 1 MB.'];
        }

        $fh = @fopen($filePath, 'rb');
        $magic = $fh ? fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }
        $isZip = (substr((string)$magic, 0, 2) === 'PK') || (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'zip');

        if ($isZip) {
            $parsed = self::parseZipExtensionPackage($filePath);
            if (empty($parsed['success'])) {
                return $parsed;
            }
            $pkg = $parsed['package'];
        } else {
            $rawJson = @file_get_contents($filePath);
            $decoded = is_string($rawJson) ? json_decode($rawJson, true) : null;
            if (!is_array($decoded) || ($decoded['format'] ?? '') !== 'traditi-extension') {
                return ['success' => false, 'error' => 'Invalid extension file. Upload a .traditi-ext.zip or .traditi-ext.json package.'];
            }
            $pkg = [
                'name' => (string)($decoded['name'] ?? ''),
                'slug' => (string)($decoded['slug'] ?? ''),
                'description' => (string)($decoded['description'] ?? ''),
                'min_traditi_version' => (string)($decoded['min_traditi_version'] ?? ''),
                'prompt' => (string)($decoded['prompt'] ?? ''),
                'frontend_js' => (string)($decoded['frontend_js'] ?? ''),
                'style_css' => (string)($decoded['style_css'] ?? ''),
                'backend_php' => (string)($decoded['backend_php'] ?? ''),
            ];
        }

        $frontendJs = (string)$pkg['frontend_js'];
        $styleCss = (string)$pkg['style_css'];
        $backendPhp = (string)$pkg['backend_php'];

        if (trim($frontendJs) === '' && trim($styleCss) === '' && trim($backendPhp) === '') {
            return ['success' => false, 'error' => 'Extension package contains no JS, CSS, or PHP code.'];
        }

        $name = substr(trim((string)$pkg['name']), 0, 120);
        if ($name === '') {
            $name = 'Imported Extension';
        }

        try {
            $slug = ExtensionValidator::validateSlug((string)($pkg['slug'] ?: $name));
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $pkgMinVersion = self::normalizeVersion((string)($pkg['min_traditi_version'] ?? ''));
        $currentVersion = self::getCurrentPlatformVersion();
        $isIncompatible = self::isIncompatibleVersion($pkgMinVersion, $currentVersion);
        $savedAsDraftDueToVersion = false;

        if ($isIncompatible) {
            if (!$forceIncompatible) {
                $platformName = self::getPlatformName();
                return [
                    'success' => false,
                    'requires_confirmation' => true,
                    'draft_only' => true,
                    'code' => 'VERSION_INCOMPATIBLE',
                    'extension_name' => $name,
                    'extension_slug' => $slug,
                    'required_version' => $pkgMinVersion,
                    'current_version' => $currentVersion,
                    'error' => "This extension requires {$platformName} v{$pkgMinVersion} or above, but your installation is on v{$currentVersion}.",
                ];
            }
            $enable = false;
            $savedAsDraftDueToVersion = true;
        }

        $conn = Database::getConnection();
        self::ensureVersionColumn($conn);
        $targetId = 0;
        $finalSlug = $slug;
        $renamedFrom = null;

        $dupStmt = $conn->prepare("SELECT id FROM extensions WHERE slug = ? LIMIT 1");
        if ($dupStmt) {
            $dupStmt->bind_param("s", $slug);
            $dupStmt->execute();
            $dupRow = $dupStmt->get_result()->fetch_assoc();
            $dupStmt->close();

            if ($dupRow) {
                if ($overwrite) {
                    $targetId = (int)$dupRow['id'];
                } else {
                    $finalSlug = self::resolveUniqueSlug($conn, $slug);
                    $renamedFrom = $slug;
                }
            }
        }

        $saveResult = self::saveExtension([
            'id' => $targetId,
            'name' => $name,
            'slug' => $finalSlug,
            'description' => trim((string)$pkg['description']),
            'prompt' => trim((string)$pkg['prompt']),
            'frontend_js' => $frontendJs,
            'style_css' => $styleCss,
            'backend_php' => $backendPhp,
            'min_traditi_version' => ($pkgMinVersion !== '' ? $pkgMinVersion : $currentVersion),
            'preserve_min_version' => true,
            'enable' => $enable,
        ], $adminId);

        if (empty($saveResult['success'])) {
            return $saveResult;
        }

        $response = [
            'success' => true,
            'extension' => $saveResult['extension'],
            'imported' => true,
            'overwritten' => ($targetId > 0),
            'saved_as_draft_due_to_version' => $savedAsDraftDueToVersion,
        ];
        if ($renamedFrom !== null) {
            $response['renamed_from'] = $renamedFrom;
        }
        return $response;
    }
}
