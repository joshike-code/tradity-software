<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/ExtStorage.php';

/**
 * Lightweight Hook/Event Bus with crash isolation and auto-disable recovery for extensions.
 */
class HookManager
{
    private static array $actions = [];
    private static array $filters = [];
    private static ?string $activeExtensionSlug = null;
    private static bool $activeExtensionIsLocal = false;
    private static ?string $bootingExtensionSlug = null;
    private static bool $bootingExtensionIsLocal = false;
    private static bool $shutdownRegistered = false;
    private static bool $autoloaderRegistered = false;
    private static bool $loaded = false;

    private const RESTRICTED_AUTOLOAD_CLASSES = [
        'configservice', 'configcontroller',
        'updateservice', 'updatecontroller',
        'installservice', 'installcontroller',
        'envsyncservice',
    ];

    public static function registerServiceAutoloader(): void
    {
        if (self::$autoloaderRegistered) {
            return;
        }
        self::$autoloaderRegistered = true;

        spl_autoload_register(function (string $className): void {
            $clean = ltrim($className, '\\');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $clean)) {
                return;
            }
            if (in_array(strtolower($clean), self::RESTRICTED_AUTOLOAD_CLASSES, true)) {
                return;
            }

            $candidates = [
                __DIR__ . '/../services/' . $clean . '.php',
                __DIR__ . '/' . $clean . '.php',
            ];
            foreach ($candidates as $path) {
                if (is_file($path)) {
                    require_once $path;
                    return;
                }
            }
        });
    }

    public static function isSafeMode(): bool
    {
        if (isset($_GET['safe_mode']) && (string)$_GET['safe_mode'] === '1') {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_TRADITY_SAFE_MODE']) && (string)$_SERVER['HTTP_X_TRADITY_SAFE_MODE'] === '1') {
            return true;
        }
        return false;
    }

    public static function setActiveExtension(?string $slug, bool $isLocal = false): void
    {
        self::$activeExtensionSlug = $slug;
        self::$activeExtensionIsLocal = ($slug !== null) ? $isLocal : false;
    }

    public static function getActiveExtension(): ?string
    {
        return self::$activeExtensionSlug;
    }

    public static function registerCrashGuard(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;

        register_shutdown_function(function () {
            if (self::$bootingExtensionSlug !== null) {
                self::disableExtensionWithError(
                    self::$bootingExtensionSlug,
                    'Extension terminated PHP execution during boot (do not call Response::error/exit/die outside an if (isset($extContext)) block). Auto-disabled to protect the platform.',
                    self::$bootingExtensionIsLocal
                );
                return;
            }

            $lastError = error_get_last();
            if (!$lastError) {
                return;
            }
            $fatalTypes = [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR, E_USER_ERROR];
            if (!in_array($lastError['type'] ?? 0, $fatalTypes, true)) {
                return;
            }

            $slug = self::$activeExtensionSlug;
            $isLocal = self::$activeExtensionIsLocal;
            $file = str_replace('\\', '/', (string)($lastError['file'] ?? ''));
            if (!$slug && preg_match('#/custom/extensions/([a-z0-9_-]+)/#i', $file, $m)) {
                $slug = $m[1];
                $isLocal = false;
            } elseif (!$slug && preg_match('#/custom/local/([a-z0-9_-]+)/#i', $file, $m)) {
                $slug = $m[1];
                $isLocal = true;
            }

            if ($slug) {
                $msg = sprintf(
                    'Fatal error in %s:%d — %s',
                    basename($file),
                    (int)($lastError['line'] ?? 0),
                    (string)($lastError['message'] ?? 'Unknown fatal error')
                );
                self::disableExtensionWithError($slug, $msg, $isLocal);
            }
        });
    }

    public static function disableExtensionWithError(string $slug, string $errorMessage, bool $isLocal = false): void
    {
        error_log("Extension [$slug] auto-disabled due to error: $errorMessage");
        if ($isLocal) {
            $markerPath = self::getLocalDisabledMarkerPath($slug);
            $dir = dirname($markerPath);
            if (is_dir($dir)) {
                @file_put_contents($markerPath, date('c') . ' - ' . substr($errorMessage, 0, 2000) . "\n");
            }
            return;
        }
        try {
            $conn = Database::getConnection();
            $truncated = substr($errorMessage, 0, 2000);
            $stmt = $conn->prepare("UPDATE extensions SET status = 'error', last_error = ? WHERE slug = ?");
            if ($stmt) {
                $stmt->bind_param("ss", $truncated, $slug);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log("Failed to mark extension [$slug] as error: " . $e->getMessage());
        }
    }

    public static function addAction(string $hook, callable $cb, int $priority = 10, string $ownerSlug = ''): void
    {
        self::$actions[$hook][$priority][] = [
            'cb' => $cb,
            'slug' => $ownerSlug ?: (self::$activeExtensionSlug ?? ''),
        ];
    }

    public static function doAction(string $hook, ...$args): void
    {
        if (empty(self::$actions[$hook])) {
            return;
        }
        ksort(self::$actions[$hook]);
        foreach (self::$actions[$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                $prevSlug = self::$activeExtensionSlug;
                self::$activeExtensionSlug = $entry['slug'] ?: null;
                try {
                    call_user_func_array($entry['cb'], $args);
                } catch (\Throwable $e) {
                    if ($entry['slug']) {
                        self::disableExtensionWithError($entry['slug'], $e->getMessage());
                    } else {
                        error_log("HookManager action [$hook] error: " . $e->getMessage());
                    }
                } finally {
                    self::$activeExtensionSlug = $prevSlug;
                }
            }
        }
    }

    public static function addFilter(string $hook, callable $cb, int $priority = 10, string $ownerSlug = ''): void
    {
        self::$filters[$hook][$priority][] = [
            'cb' => $cb,
            'slug' => $ownerSlug ?: (self::$activeExtensionSlug ?? ''),
        ];
    }

    public static function applyFilters(string $hook, $value, ...$args)
    {
        if (empty(self::$filters[$hook])) {
            return $value;
        }
        ksort(self::$filters[$hook]);
        $current = $value;
        foreach (self::$filters[$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                $prevSlug = self::$activeExtensionSlug;
                self::$activeExtensionSlug = $entry['slug'] ?: null;
                try {
                    $callArgs = array_merge([$current], $args);
                    $current = call_user_func_array($entry['cb'], $callArgs);
                } catch (\Throwable $e) {
                    if ($entry['slug']) {
                        self::disableExtensionWithError($entry['slug'], $e->getMessage());
                    } else {
                        error_log("HookManager filter [$hook] error: " . $e->getMessage());
                    }
                } finally {
                    self::$activeExtensionSlug = $prevSlug;
                }
            }
        }
        return $current;
    }

    public static function getExtensionFilePath(string $slug): string
    {
        $safeSlug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
        return __DIR__ . '/../custom/extensions/' . $safeSlug . '/backend.php';
    }

    public static function getLocalExtensionFilePath(string $slug): string
    {
        $safeSlug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
        return __DIR__ . '/../custom/local/' . $safeSlug . '/backend.php';
    }

    public static function getLocalDisabledMarkerPath(string $slug): string
    {
        $safeSlug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
        return __DIR__ . '/../custom/local/' . $safeSlug . '/.disabled';
    }

    public static function loadLocalBackendExtensions(): void
    {
        if (self::isSafeMode()) {
            return;
        }
        $localFiles = glob(__DIR__ . '/../custom/local/*/backend.php') ?: [];
        if (empty($localFiles)) {
            return;
        }

        require_once __DIR__ . '/../services/ExtensionValidator.php';

        foreach ($localFiles as $filePath) {
            $slug = basename(dirname($filePath));
            if ($slug === '' || is_file(self::getLocalDisabledMarkerPath($slug))) {
                continue;
            }

            $code = @file_get_contents($filePath);
            if ($code === false || trim($code) === '') {
                continue;
            }

            $validation = ExtensionValidator::validatePhp($code);
            if (empty($validation['valid'])) {
                self::disableExtensionWithError($slug, implode(' ', $validation['errors']), true);
                continue;
            }

            self::setActiveExtension($slug, true);
            self::$bootingExtensionSlug = $slug;
            self::$bootingExtensionIsLocal = true;
            ob_start();
            try {
                include_once $filePath;
            } catch (\Throwable $e) {
                self::disableExtensionWithError($slug, $e->getMessage(), true);
            } finally {
                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
                self::$bootingExtensionSlug = null;
                self::$bootingExtensionIsLocal = false;
                self::setActiveExtension(null);
            }
        }
    }

    public static function syncExtensionFile(string $slug, ?string $backendPhp, bool $enabled): void
    {
        $filePath = self::getExtensionFilePath($slug);
        $dir = dirname($filePath);

        if (!$enabled || trim((string)$backendPhp) === '') {
            if (is_file($filePath)) {
                @unlink($filePath);
            }
            return;
        }

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($filePath, (string)$backendPhp);
    }

    public static function loadEnabledBackendExtensions(): void
    {
        if (self::$loaded || self::isSafeMode()) {
            return;
        }
        self::$loaded = true;
        self::registerServiceAutoloader();
        self::registerCrashGuard();

        try {
            $conn = Database::getConnection();
            $tableCheck = $conn->query("SHOW TABLES LIKE 'extensions'");
            if ($tableCheck && $tableCheck->num_rows > 0) {
                $res = $conn->query("SELECT slug, backend_php FROM extensions WHERE status = 'enabled' AND backend_php IS NOT NULL AND TRIM(backend_php) <> ''");
                if ($res) {
                    while ($row = $res->fetch_assoc()) {
                        $slug = (string)$row['slug'];
                        $code = (string)$row['backend_php'];
                        $filePath = self::getExtensionFilePath($slug);
                        if (!is_file($filePath)) {
                            self::syncExtensionFile($slug, $code, true);
                        }
                        if (is_file($filePath)) {
                            self::setActiveExtension($slug, false);
                            self::$bootingExtensionSlug = $slug;
                            self::$bootingExtensionIsLocal = false;
                            ob_start();
                            try {
                                include_once $filePath;
                            } catch (\Throwable $e) {
                                self::disableExtensionWithError($slug, $e->getMessage(), false);
                            } finally {
                                if (ob_get_level() > 0) {
                                    ob_end_clean();
                                }
                                self::$bootingExtensionSlug = null;
                                self::$bootingExtensionIsLocal = false;
                                self::setActiveExtension(null);
                            }
                        }
                    }
                }
            }

            self::loadLocalBackendExtensions();
            self::doAction('ext.init');
        } catch (\Throwable $e) {
            error_log("HookManager::loadEnabledBackendExtensions error: " . $e->getMessage());
        }
    }
}
