<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/update_env.php';

class InstallService
{
    private static $connection = null;
    private static array $completedSteps = [];
    private static string $activeInstallId = '';

    private static function sanitizeInstallId(?string $id): string
    {
        $trimmed = trim((string)$id);
        if ($trimmed === '' || !preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $trimmed)) {
            return '';
        }
        return $trimmed;
    }

    private static function getProgressDir(): string
    {
        $tmp = @sys_get_temp_dir();
        if (is_string($tmp) && $tmp !== '' && is_dir($tmp) && is_writable($tmp)) {
            return $tmp;
        }
        $fallback = __DIR__ . '/../temp';
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0755, true);
        }
        return $fallback;
    }

    public static function getProgressFilePath(string $installId): ?string
    {
        $safe = self::sanitizeInstallId($installId);
        if ($safe === '') {
            return null;
        }
        return rtrim(self::getProgressDir(), '/\\') . DIRECTORY_SEPARATOR . 'traditi_install_' . $safe . '.json';
    }

    private static function cleanupStaleProgressFiles(): void
    {
        try {
            $dir = rtrim(self::getProgressDir(), '/\\');
            $files = @glob($dir . DIRECTORY_SEPARATOR . 'traditi_install_*.json');
            if (!is_array($files)) {
                return;
            }
            $cutoff = time() - 3600;
            foreach ($files as $f) {
                if (@is_file($f) && @filemtime($f) < $cutoff) {
                    @unlink($f);
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    public static function writeProgress(?string $installId, string $step, int $percent, string $message, array $extra = []): void
    {
        $safe = self::sanitizeInstallId($installId);
        if ($safe === '') {
            return;
        }
        if (self::$activeInstallId !== $safe) {
            self::$activeInstallId = $safe;
            self::$completedSteps = [];
        }
        if (!empty($extra['mark_completed'])) {
            $toMark = (string)$extra['mark_completed'];
            if (!in_array($toMark, self::$completedSteps, true)) {
                self::$completedSteps[] = $toMark;
            }
            unset($extra['mark_completed']);
        }
        $path = self::getProgressFilePath($safe);
        if (!$path) {
            return;
        }
        $payload = array_merge([
            'status'          => 'running',
            'step'            => $step,
            'percent'         => max(0, min(100, $percent)),
            'message'         => $message,
            'completed_steps' => self::$completedSteps,
            'updated_at'      => gmdate('c'),
        ], $extra);

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $tmpPath = $path . '.tmp';
        if (@file_put_contents($tmpPath, $json, LOCK_EX) !== false) {
            if (!@rename($tmpPath, $path)) {
                @unlink($tmpPath);
                @file_put_contents($path, $json, LOCK_EX);
            }
        } else {
            @file_put_contents($path, $json, LOCK_EX);
        }
    }

    public static function writeErrorProgress(?string $installId, string $step, string $errorMessage): void
    {
        $safe = self::sanitizeInstallId($installId);
        if ($safe === '') {
            return;
        }
        $existing = self::getProgress($safe);
        $percent = isset($existing['percent']) ? (int)$existing['percent'] : 0;
        self::writeProgress($safe, $step, $percent, $errorMessage, [
            'status' => 'error',
            'error'  => $errorMessage,
        ]);
    }

    public static function getProgress(string $installId): array
    {
        $path = self::getProgressFilePath($installId);
        if ($path && @is_file($path)) {
            $raw = @file_get_contents($path);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        return [
            'status'          => 'starting',
            'step'            => 'validate_db',
            'percent'         => 3,
            'message'         => 'Initializing installer...',
            'completed_steps' => [],
        ];
    }

    public static function createProfile(array $input, array $logos, string $installId = '') {

        $hostlink = '/app/backend/';
        $environment = 'production';
        $dbHost = $input['db_host'];
        $dbName = $input['db_name'];
        $dbUser = $input['db_user'];
        $dbPass = $input['db_pass'] ?? '';
        $dbPort = '';
        $platformName = $input['platform_name'];
        $platformURl = $input['platform_url'];
        $address = trim((string)$input['address']);
        $country = trim((string)($input['country'] ?? ''));
        $countryCode = trim((string)($input['country_code'] ?? ''));
        $stateProvince = trim((string)($input['state_province'] ?? ''));
        $licensedBy = $input['licensed_by'];
        $supportMail = trim((string)$input['support_mail']);
        $theme = $input['theme'];
        $themeColor = ltrim($input['theme_color'], '#') ?? '006CBF'; // Remove # to avoid .env comment issues
        $mainLogo = $logos['main_logo'];
        $mainIcon = $logos['main_icon'];
        $appIcon180 = $logos['app_icon_180'];
        $appIcon512 = $logos['app_icon_512'];
        $favicon = $logos['favicon'];
        $jwtSecret = 'ujbdi93ndufis30dbksdrtdcalg94';
        $websocket_control = 'traditi_socket_control';
        $update_source = 'updates-v2';

        if (self::$connection === null) {
            self::writeProgress($installId, 'validate_db', 8, 'Verifying database connection...');
            self::checkDBCredentials($dbHost, $dbUser, $dbPass, $dbName, $installId);
        }

        // Write backend .env
        self::writeProgress($installId, 'create_env', 38, 'Creating environment configuration (.env)...');
        $envContent = "# System Configuration\nHOST_LINK=$hostlink\nENVIRONMENT=$environment\nUPDATE_SOURCE=$update_source\n\n# Database Configuration\nDB_HOST=$dbHost\nDB_PORT=$dbPort\nDB_NAME=$dbName\nDB_USERNAME=$dbUser\nDB_PASSWORD=$dbPass\n\n# Platform Configuration\nPLATFORM_NAME=$platformName\nMAIN_LOGO=$mainLogo\nMAIN_ICON=$mainIcon\nTHEME_NAME=$theme\nTHEME_COLOR=$themeColor\nPLATFORM_URL=$platformURl\nPLATFORM_LICENSED_BY=$licensedBy\n\n# JWT Configuration\nJWT_SECRET_KEY=$jwtSecret\n\n# Degiant Configuration\nDEGIANT_PASSKEY=\n\n# Websocket and server control\nWEBSOCKET_CONTROL_KEY=$websocket_control\n\n# PHPMailer Configuration\nPHPMAILER_HOST=\nPHPMAILER_USERNAME=\nPHPMAILER_FROM=\nPHPMAILER_PASSWORD=\nPHPMAILER_AUTH=true\nPHPMAILER_SECURITY=TLS\nPHPMAILER_PORT=587\nPHPMAILER_ADMIN=\n\n";
        file_put_contents(__DIR__ . '/../.env', $envContent);

        // Configure app index, public index, config.json, and manifest.json
        self::writeProgress($installId, 'configure_brand', 45, 'Configuring app branding, manifest & config.json...', [
            'mark_completed' => 'create_env',
        ]);

        // Install in app index
        $indexPath = realpath(__DIR__ . '/../../index.html');
        if ($indexPath && file_exists($indexPath)) {
            $indexContent = file_get_contents($indexPath);
            $indexContent = str_replace('Traditi', $platformName, $indexContent);
            $indexContent = str_replace('backend/logos/default/main_logo_traditi.png', "backend/$mainLogo", $indexContent);
            $indexContent = str_replace('backend/logos/default/main_icon_512_traditi.png', "backend/$mainIcon", $indexContent);
            $indexContent = str_replace('backend/logos/default/favicon_traditi.png', "backend/$favicon", $indexContent);
            $indexContent = str_replace('backend/logos/default/app_icon_180_traditi.png', "backend/$appIcon180", $indexContent);
            $indexContent = str_replace('seaBlue', $theme, $indexContent);
            file_put_contents($indexPath, $indexContent);
        }

        // Install in public index
        $mainIndexPath = realpath(__DIR__ . '/../../../index.html');
        if ($mainIndexPath && file_exists($mainIndexPath)) {
            $mainIndexContent = file_get_contents($mainIndexPath);
            $mainIndexContent = str_replace('Traditi', $platformName, $mainIndexContent);
            $mainIndexContent = str_replace('app/backend/logos/default/main_logo_traditi.png', "app/backend/$mainLogo", $mainIndexContent);
            $mainIndexContent = str_replace('app/backend/logos/default/main_icon_512_traditi.png', "app/backend/$mainIcon", $mainIndexContent);
            $mainIndexContent = str_replace('app/backend/logos/default/favicon_traditi.png', "app/backend/$favicon", $mainIndexContent);
            $mainIndexContent = str_replace('app/backend/logos/default/app_icon_180_traditi.png', "app/backend/$appIcon180", $mainIndexContent);
            $mainIndexContent = str_replace('seaBlue', $theme, $mainIndexContent);
            file_put_contents($mainIndexPath, $mainIndexContent);
        }

        // Create new config
        $formattedAddress = implode(', ', array_filter([$address, $stateProvince, $country], function ($v) {
            return $v !== '';
        }));
        $config = [
            "platformName" => $platformName,
            "meta_description" => "$platformName - Professional broker for trading financial markets",
            "meta_keywords" => "$platformName, Broker, Forex, Stocks, Crypto, Trading, Options",
            "logo" => "app/backend/$mainLogo",
            "icon" => "app/backend/$mainIcon",
            "favicon" => "app/backend/$favicon",
            "email" => "$supportMail",
            "address" => "$formattedAddress",
            "licensed_by" => "$licensedBy",
        ];
        $configPath = realpath(__DIR__ . '/../../') . '/config.json';
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Create new manifest
        $manifest = [
            "name" => strtoupper($platformName),
            "short_name" => $platformName,
            "start_url" => "/app/",
            "scope" => "/app/",
            "theme_color" => "#FFFFFF",
            "description" => "$platformName - Professional broker for trading financial markets",
            "display" => "fullscreen",
            "icons" => [
                [
                    "src" => "backend/$appIcon512",
                    "sizes" => "512x512",
                    "type" => "image/png"
                ],
                [
                    "src" => "backend/$appIcon180",
                    "sizes" => "180x180",
                    "type" => "image/png"
                ],
                [
                    "src" => "backend/$favicon",
                    "sizes" => "32x32",
                    "type" => "image/png"
                ],
            ],
            "categories" => ["Forex", "Stocks", "Crypto", "Trading", "Options"]
        ];
        $manifestPath = realpath(__DIR__ . '/../../') . '/manifest.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Run migrations (buffer defensively so no stray stdout corrupts JSON response)
        self::writeProgress($installId, 'run_migrations', 48, 'Preparing database migrations...', [
            'mark_completed' => 'configure_brand',
        ]);
        if ($installId !== '') {
            $GLOBALS['__install_progress_callback'] = function (int $done, int $total, string $name = '', string $phase = 'migrating') use ($installId) {
                $safeTotal = max(1, $total);
                $pct = 48 + (int)round(($done / $safeTotal) * 38);
                $pct = max(48, min(86, $pct));
                $label = $name !== '' ? " — {$name}" : '';
                $msg = "Running database migrations ({$done} / {$safeTotal}){$label}";
                self::writeProgress($installId, 'run_migrations', $pct, $msg, [
                    'migration_current' => $done,
                    'migration_total'   => $safeTotal,
                    'migration_name'    => $name,
                    'migration_phase'   => $phase,
                ]);
            };
        }
        $obLevel = ob_get_level();
        ob_start();
        try {
            $result = include __DIR__ . '/../run-migrations.php';
        } finally {
            unset($GLOBALS['__install_progress_callback']);
            while (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
        if (is_array($result)) {
            if($result['status'] === 'error') {
                $e = $result['error'];
                error_log("Update migrations error: {$e}");
                self::writeErrorProgress($installId, 'run_migrations', 'Failed to run database migrations.');
                Response::error("Migration failed.", 400);
            }
        } else {
            self::writeErrorProgress($installId, 'run_migrations', 'Unknown migration error.');
            Response::error("Unknown migration error.", 400);
        }

        //Update .env from .env-example
        self::writeProgress($installId, 'sync_env', 90, 'Synchronizing environment variables...', [
            'mark_completed' => 'run_migrations',
        ]);
        require_once __DIR__ . '/EnvSyncService.php';
        $envSyncResult = EnvSyncService::syncEnvironmentFiles();
        
        if ($envSyncResult['status'] === 'error') {
            error_log("ENV sync error: {$envSyncResult['message']}");
            self::writeErrorProgress($installId, 'sync_env', 'Environment synchronization failed.');
            Response::error("Environment synchronization failed: " . $envSyncResult['message'], 400);
        }

        // Save support email and initial office location to DB
        self::writeProgress($installId, 'save_platform', 96, 'Saving support email & office location...', [
            'mark_completed' => 'sync_env',
        ]);
        require_once __DIR__ . '/../config/db.php';
        require_once __DIR__ . '/PlatformService.php';
        require_once __DIR__ . '/OfficeLocationService.php';

        $conn = Database::resetConnection();

        $existingSettings = PlatformService::fetchAllSettings(true);
        $platformUpdates = ['support_email' => $supportMail];
        if (!array_key_exists('whatsapp_number', $existingSettings)) {
            $platformUpdates['whatsapp_number'] = '';
        }
        if (!array_key_exists('telegram_number', $existingSettings)) {
            $platformUpdates['telegram_number'] = '';
        }
        PlatformService::upsertSettings($platformUpdates);

        if ($address !== '') {
            OfficeLocationService::ensureTable($conn);
            $dupStmt = $conn->prepare("SELECT id FROM office_locations WHERE country = ? AND state_province = ? AND address = ? LIMIT 1");
            $alreadyExists = false;
            if ($dupStmt) {
                $dupStmt->bind_param("sss", $country, $stateProvince, $address);
                $dupStmt->execute();
                $alreadyExists = (bool)$dupStmt->get_result()->fetch_assoc();
                $dupStmt->close();
            }
            if (!$alreadyExists) {
                $inserted = OfficeLocationService::insertLocation([
                    'country' => $country,
                    'country_code' => $countryCode,
                    'state_province' => $stateProvince,
                    'address' => $address,
                ]);
                if (!$inserted) {
                    error_log("InstallService::createProfile - Failed to insert initial office location.");
                    self::writeErrorProgress($installId, 'save_platform', 'Failed to save office location.');
                    Response::error("Failed to save office location.", 500);
                }
            }
        }

        self::writeProgress($installId, 'complete', 100, 'Installation complete! Redirecting to login...', [
            'status'         => 'completed',
            'mark_completed' => 'save_platform',
        ]);
        Response::success("Installation credentials saved successfully.");
    }

    public static function uploadLogo(array $input) {
        @set_time_limit(300);
        self::cleanupStaleProgressFiles();
        $installId = self::sanitizeInstallId((string)($input['install_id'] ?? ''));

        try {
            // Step 1: Validate DB credentials before writing any files
            self::writeProgress($installId, 'validate_db', 8, 'Verifying database connection...');
            self::checkDBCredentials(
                $input['db_host'],
                $input['db_user'],
                $input['db_pass'] ?? '',
                $input['db_name'],
                $installId
            );

            // Step 2: Upload & save brand logo + icon
            self::writeProgress($installId, 'upload_logos', 18, 'Uploading brand logo & icon...', [
                'mark_completed' => 'validate_db',
            ]);
            $upload_dir = __DIR__ . '/../logos/';
            
            // Create uploads directory if it doesn't exist
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $allowed_mime_types = [
                'image/jpeg' => 'jpg',
                'image/jpg' => 'jpg',
                'image/png' => 'png'
            ];

            $max_size = 5 * 1024 * 1024; // 5MB in bytes
            $uploaded_files = [];

            // Process both logos
            $logos = [
                'main_logo' => $input['main_logo'],
                'main_icon' => $input['main_icon']
            ];

            foreach ($logos as $logo_type => $fileData) {
                // Extract MIME type and base64 data
                if (!preg_match('/^data:([^;]+);base64,(.+)$/', $fileData, $matches)) {
                    self::writeErrorProgress($installId, 'upload_logos', "Invalid base64 file format for {$logo_type}");
                    Response::error("Invalid base64 file format for {$logo_type}", 400);
                    return;
                }

                $mimeType = $matches[1];
                $base64Data = $matches[2];

                // Validate MIME type
                if (!isset($allowed_mime_types[$mimeType])) {
                    self::writeErrorProgress($installId, 'upload_logos', "Invalid file format for {$logo_type}. Only JPG, JPEG, PNG allowed");
                    Response::error("Invalid file format for {$logo_type}. Only JPG, JPEG, PNG allowed", 400);
                    return;
                }

                $extension = $allowed_mime_types[$mimeType];

                // Decode base64 data
                $fileContent = base64_decode($base64Data);
                if ($fileContent === false) {
                    self::writeErrorProgress($installId, 'upload_logos', "Invalid base64 data for {$logo_type}");
                    Response::error("Invalid base64 data for {$logo_type}", 400);
                    return;
                }

                // Check file size (5MB max)
                if (strlen($fileContent) > $max_size) {
                    self::writeErrorProgress($installId, 'upload_logos', "File too large for {$logo_type}. Maximum size is 5MB");
                    Response::error("File too large for {$logo_type}. Maximum size is 5MB", 400);
                    return;
                }

                // Generate unique filename with logo type prefix
                $filename = $logo_type . '_' . time() . '_' . bin2hex(random_bytes(5));
                $file_path = $upload_dir . $filename . '.' . $extension;
                $relative_path = 'logos/' . $filename . '.' . $extension;

                // Save file
                if (!file_put_contents($file_path, $fileContent)) {
                    self::writeErrorProgress($installId, 'upload_logos', "Failed to save {$logo_type}");
                    Response::error("Failed to save {$logo_type}", 500);
                    return;
                }

                // Optimize main_logo to <= 150KB while retaining maximum visual quality
                if ($logo_type === 'main_logo') {
                    self::optimizeMainLogo($file_path, 150 * 1024);
                }

                $uploaded_files[$logo_type] = $relative_path;
            }

            // Step 3: Generate resized versions of main_icon & Apple Touch icons
            self::writeProgress($installId, 'generate_icons', 28, 'Generating app icons & favicon (512px, 180px, 32px)...', [
                'mark_completed' => 'upload_logos',
            ]);
            $mainIcon = self::resizeImage($uploaded_files['main_icon'], 512, 512, 'main_icon_512');
            $favicon = self::resizeImage($uploaded_files['main_icon'], 32, 32, 'favicon');
            
            // Generate Apple Touch Icon with white background and centered logo
            $appIcon180 = self::createAppleTouchIcon($uploaded_files['main_icon'], 180, 'app_icon_180');
            $appIcon512 = self::createAppleTouchIcon($uploaded_files['main_icon'], 512, 'app_icon_512');

            $logos = [
                'main_logo' => $uploaded_files['main_logo'],
                'main_icon' => $mainIcon,
                'app_icon_180' => $appIcon180,
                'app_icon_512' => $appIcon512,
                'favicon' => $favicon,
            ];

            self::writeProgress($installId, 'create_env', 35, 'Preparing environment configuration...', [
                'mark_completed' => 'generate_icons',
            ]);
            self::createProfile($input, $logos, $installId);
        } catch (Exception $e) {
            error_log("InstallService::uploadLogo - " . $e->getMessage());
            self::writeErrorProgress($installId, 'upload_logos', 'Failed to upload logos.');
            Response::error('Failed to upload logos', 500);
        }
    }

    /**
     * Optimize main_logo file size to at most $maxBytes (default 150KB) while retaining quality.
     * - Leaves files already <= $maxBytes untouched.
     * - PNG: lossless compression first, then gentle aspect-ratio-preserving downscale (preserves alpha).
     * - JPEG: progressive high-quality re-encode first, then gentle downscale, lowering quality only as a last resort.
     */
    private static function optimizeMainLogo(string $filePath, int $maxBytes = 153600): void
    {
        $sourceImage = null;
        try {
            if (!file_exists($filePath) || !extension_loaded('gd')) {
                return;
            }

            $originalSize = filesize($filePath);
            if ($originalSize === false || $originalSize <= $maxBytes) {
                return;
            }

            $imageInfo = @getimagesize($filePath);
            if ($imageInfo === false) {
                return;
            }

            $mimeType = strtolower((string)($imageInfo['mime'] ?? ''));
            if ($mimeType === 'image/png') {
                $sourceImage = @imagecreatefrompng($filePath);
            } elseif ($mimeType === 'image/jpeg' || $mimeType === 'image/jpg') {
                $sourceImage = @imagecreatefromjpeg($filePath);
            } else {
                return;
            }

            if (!$sourceImage) {
                return;
            }

            $srcW = imagesx($sourceImage);
            $srcH = imagesy($sourceImage);
            if ($srcW <= 0 || $srcH <= 0) {
                return;
            }

            $bestBytes = null;
            $recordBest = function (?string $bytes) use (&$bestBytes, $maxBytes): bool {
                if ($bytes === null || $bytes === '') {
                    return false;
                }
                if ($bestBytes === null || strlen($bytes) < strlen($bestBytes)) {
                    $bestBytes = $bytes;
                }
                return strlen($bytes) <= $maxBytes;
            };

            $createScaled = function (int $targetW, int $targetH) use ($sourceImage, $srcW, $srcH, $mimeType) {
                $scaled = imagecreatetruecolor($targetW, $targetH);
                if (!$scaled) {
                    return null;
                }
                if ($mimeType === 'image/png') {
                    imagealphablending($scaled, false);
                    imagesavealpha($scaled, true);
                    $transparent = imagecolorallocatealpha($scaled, 255, 255, 255, 127);
                    imagefilledrectangle($scaled, 0, 0, $targetW, $targetH, $transparent);
                }
                imagecopyresampled($scaled, $sourceImage, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
                return $scaled;
            };

            $buildScaleTargets = function (int $minLongestSide) use ($srcW, $srcH): array {
                $targets = [];
                $longest = max($srcW, $srcH);
                $currentLongest = $longest > 1200 ? 1200 : (int)floor($longest * 0.85);
                while ($currentLongest >= $minLongestSide) {
                    $scale = $currentLongest / $longest;
                    $tw = max(1, (int)round($srcW * $scale));
                    $th = max(1, (int)round($srcH * $scale));
                    $targets[] = [$tw, $th];
                    $next = (int)floor($currentLongest * 0.85);
                    if ($next >= $currentLongest) {
                        $next = $currentLongest - 1;
                    }
                    $currentLongest = $next;
                }
                return $targets;
            };

            if ($mimeType === 'image/png') {
                imagealphablending($sourceImage, false);
                imagesavealpha($sourceImage, true);

                // Pass 1: 100% lossless PNG re-encode at original dimensions
                if ($recordBest(self::encodeImageToBytes($sourceImage, $mimeType))) {
                    file_put_contents($filePath, $bestBytes);
                    return;
                }

                // Pass 2: Gentle aspect-ratio-preserving downscale (lossless PNG-9, alpha preserved)
                foreach ($buildScaleTargets(160) as [$tw, $th]) {
                    $scaled = $createScaled($tw, $th);
                    if (!$scaled) {
                        continue;
                    }
                    try {
                        if ($recordBest(self::encodeImageToBytes($scaled, $mimeType))) {
                            file_put_contents($filePath, $bestBytes);
                            return;
                        }
                    } finally {
                        imagedestroy($scaled);
                    }
                }
            } else {
                // Pass 1: Progressive high-quality JPEG at original dimensions
                foreach ([92, 88, 85] as $q) {
                    if ($recordBest(self::encodeImageToBytes($sourceImage, $mimeType, $q))) {
                        file_put_contents($filePath, $bestBytes);
                        return;
                    }
                }

                // Pass 2: Gentle aspect-ratio-preserving downscale at high quality
                $lastScaled = null;
                try {
                    foreach ($buildScaleTargets(240) as [$tw, $th]) {
                        $scaled = $createScaled($tw, $th);
                        if (!$scaled) {
                            continue;
                        }
                        if ($lastScaled) {
                            imagedestroy($lastScaled);
                        }
                        $lastScaled = $scaled;

                        foreach ([88, 85] as $q) {
                            if ($recordBest(self::encodeImageToBytes($lastScaled, $mimeType, $q))) {
                                file_put_contents($filePath, $bestBytes);
                                return;
                            }
                        }
                    }

                    // Pass 3: Last-resort quality step-down only if still > $maxBytes
                    if ($lastScaled) {
                        foreach ([80, 75, 70] as $q) {
                            if ($recordBest(self::encodeImageToBytes($lastScaled, $mimeType, $q))) {
                                file_put_contents($filePath, $bestBytes);
                                return;
                            }
                        }
                    }
                } finally {
                    if ($lastScaled) {
                        imagedestroy($lastScaled);
                    }
                }
            }

            if ($bestBytes !== null && strlen($bestBytes) < $originalSize) {
                file_put_contents($filePath, $bestBytes);
            }
        } catch (Throwable $e) {
            error_log("InstallService::optimizeMainLogo - " . $e->getMessage());
        } finally {
            if ($sourceImage) {
                imagedestroy($sourceImage);
            }
        }
    }

    /**
     * Encode a GD image resource to raw bytes without leaking output to stdout.
     */
    private static function encodeImageToBytes($image, string $mimeType, int $jpegQuality = 90): ?string
    {
        $obLevel = ob_get_level();
        ob_start();
        try {
            if ($mimeType === 'image/png') {
                $ok = imagepng($image, null, 9, PNG_ALL_FILTERS);
            } else {
                imageinterlace($image, true);
                $ok = imagejpeg($image, null, $jpegQuality);
            }
            if (!$ok) {
                return null;
            }
            $bytes = ob_get_clean();
            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        } catch (Throwable $e) {
            error_log("InstallService::encodeImageToBytes - " . $e->getMessage());
            return null;
        } finally {
            while (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
    }

    /**
     * Resize image to specified dimensions
     * Uses GD Library with fallback to original image if GD not available
     * 
     * @param string $originalPath - Relative path to original image
     * @param int $width - Target width
     * @param int $height - Target height
     * @param string $prefix - Filename prefix for resized image
     * @return string - Relative path to resized image (or original if resize fails)
     */
    private static function resizeImage($originalPath, $width, $height, $prefix) {
        try {
            // Check if GD library is available
            if (!extension_loaded('gd')) {
                error_log("InstallService::resizeImage - GD Library not available. Using original image.");
                return $originalPath; // Fallback to original
            }

            $upload_dir = __DIR__ . '/../logos/';
            $source_file = __DIR__ . '/../' . $originalPath;

            // Check if source file exists
            if (!file_exists($source_file)) {
                error_log("InstallService::resizeImage - Source file not found: {$source_file}");
                return $originalPath;
            }

            // Get image info
            $imageInfo = getimagesize($source_file);
            if ($imageInfo === false) {
                error_log("InstallService::resizeImage - Invalid image file");
                return $originalPath;
            }

            $mimeType = $imageInfo['mime'];

            // Create image resource from original
            $sourceImage = null;
            switch ($mimeType) {
                case 'image/jpeg':
                case 'image/jpg':
                    $sourceImage = imagecreatefromjpeg($source_file);
                    $extension = 'jpg';
                    break;
                case 'image/png':
                    $sourceImage = imagecreatefrompng($source_file);
                    $extension = 'png';
                    break;
                default:
                    error_log("InstallService::resizeImage - Unsupported image type: {$mimeType}");
                    return $originalPath;
            }

            if ($sourceImage === false) {
                error_log("InstallService::resizeImage - Failed to create image resource");
                return $originalPath;
            }

            // Create resized image with transparency support
            $resizedImage = imagecreatetruecolor($width, $height);
            
            // Preserve transparency for PNG
            if ($mimeType === 'image/png') {
                imagealphablending($resizedImage, false);
                imagesavealpha($resizedImage, true);
                $transparent = imagecolorallocatealpha($resizedImage, 255, 255, 255, 127);
                imagefilledrectangle($resizedImage, 0, 0, $width, $height, $transparent);
            }

            // Resize image
            $sourceWidth = imagesx($sourceImage);
            $sourceHeight = imagesy($sourceImage);
            imagecopyresampled(
                $resizedImage, 
                $sourceImage, 
                0, 0, 0, 0, 
                $width, $height, 
                $sourceWidth, $sourceHeight
            );

            // Generate filename for resized image
            $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $extension;
            $resized_file_path = $upload_dir . $filename;
            $relative_path = 'logos/' . $filename;

            // Save resized image
            $saved = false;
            if ($mimeType === 'image/png') {
                $saved = imagepng($resizedImage, $resized_file_path, 9); // Max compression
            } else {
                $saved = imagejpeg($resizedImage, $resized_file_path, 90); // 90% quality
            }

            // Free memory
            imagedestroy($sourceImage);
            imagedestroy($resizedImage);

            if (!$saved) {
                error_log("InstallService::resizeImage - Failed to save resized image");
                return $originalPath;
            }

            return $relative_path;

        } catch (Exception $e) {
            error_log("InstallService::resizeImage - " . $e->getMessage());
            return $originalPath; // Fallback to original on any error
        }
    }

    /**
     * Create Apple Touch Icon with white background and centered logo
     * Apple requires icons to have padding and background for rounded corners
     * 
     * @param string $originalPath - Relative path to original image
     * @param int $size - Final size (180x180 recommended for Apple)
     * @param string $prefix - Filename prefix
     * @return string - Relative path to Apple Touch Icon (or original if fails)
     */
    private static function createAppleTouchIcon($originalPath, $size, $prefix) {
        try {
            // Check if GD library is available
            if (!extension_loaded('gd')) {
                error_log("InstallService::createAppleTouchIcon - GD Library not available. Using fallback.");
                return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            $upload_dir = __DIR__ . '/../logos/';
            $source_file = __DIR__ . '/../' . $originalPath;

            // Check if source file exists
            if (!file_exists($source_file)) {
                error_log("InstallService::createAppleTouchIcon - Source file not found");
                return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            // Get image info
            $imageInfo = getimagesize($source_file);
            if ($imageInfo === false) {
                error_log("InstallService::createAppleTouchIcon - Invalid image file");
                return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            $mimeType = $imageInfo['mime'];

            // Create image resource from original
            $sourceImage = null;
            switch ($mimeType) {
                case 'image/jpeg':
                case 'image/jpg':
                    $sourceImage = imagecreatefromjpeg($source_file);
                    break;
                case 'image/png':
                    $sourceImage = imagecreatefrompng($source_file);
                    break;
                default:
                    error_log("InstallService::createAppleTouchIcon - Unsupported image type");
                    return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            if ($sourceImage === false) {
                error_log("InstallService::createAppleTouchIcon - Failed to create image resource");
                return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            // Create canvas with white background
            $canvas = imagecreatetruecolor($size, $size);
            $white = imagecolorallocate($canvas, 255, 255, 255); // White background
            imagefill($canvas, 0, 0, $white);

            // Calculate logo size with padding (70% of canvas size for safe zone)
            $logoSize = (int)($size * 0.7);
            $padding = (int)(($size - $logoSize) / 2);

            // Resize logo to fit with padding
            $logoResized = imagecreatetruecolor($logoSize, $logoSize);
            
            // Preserve transparency during resize
            imagealphablending($logoResized, false);
            imagesavealpha($logoResized, true);
            $transparent = imagecolorallocatealpha($logoResized, 255, 255, 255, 127);
            imagefilledrectangle($logoResized, 0, 0, $logoSize, $logoSize, $transparent);

            // Resize original logo
            $sourceWidth = imagesx($sourceImage);
            $sourceHeight = imagesy($sourceImage);
            imagecopyresampled(
                $logoResized,
                $sourceImage,
                0, 0, 0, 0,
                $logoSize, $logoSize,
                $sourceWidth, $sourceHeight
            );

            // Enable alpha blending for canvas to merge logo with background
            imagealphablending($canvas, true);

            // Place resized logo onto white canvas (centered)
            imagecopy($canvas, $logoResized, $padding, $padding, 0, 0, $logoSize, $logoSize);

            // Generate filename
            $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.png';
            $final_file_path = $upload_dir . $filename;
            $relative_path = 'logos/' . $filename;

            // Save as PNG (Apple Touch Icons should be PNG)
            $saved = imagepng($canvas, $final_file_path, 9);

            // Free memory
            imagedestroy($sourceImage);
            imagedestroy($logoResized);
            imagedestroy($canvas);

            if (!$saved) {
                error_log("InstallService::createAppleTouchIcon - Failed to save icon");
                return self::resizeImage($originalPath, $size, $size, $prefix);
            }

            return $relative_path;

        } catch (Exception $e) {
            error_log("InstallService::createAppleTouchIcon - " . $e->getMessage());
            return self::resizeImage($originalPath, $size, $size, $prefix); // Fallback
        }
    }

    public static function checkDBCredentials($host, $username, $password, $db_name, string $installId = '') {

        try {
            self::$connection = new mysqli($host, $username, $password, $db_name);
        } catch (Exception $e) {
            self::writeErrorProgress($installId, 'validate_db', 'Database connection failed. Please verify host, database name, user, and password.');
            Response::error('Database connection failed', 400);
        }

        return true;
    }

    public static function updatePasskey(array $input) {

        $passkey = $input['passkey'];
        $envFile = __DIR__ . '/../.env';
        $envKey = 'DEGIANT_PASSKEY';

        try {
            updateEnvValue($envFile, $envKey, $passkey);
            Response::success("Installation credentials submitted.");
        } catch (Exception $e) {
            error_log("Passkey update Error: {$e->getMessage()}");
            Response::error("An error occured", 500);
        }
    }
}



?>