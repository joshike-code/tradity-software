<?php

use Core\SanitizationService;

require_once __DIR__ . '/../services/ExtensionService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';

class ExtensionController
{
    public static function listExtensions(): void
    {
        $items = ExtensionService::listExtensions();
        Response::success([
            'extensions' => $items,
            'current_traditi_version' => ExtensionService::getCurrentPlatformVersion(),
        ]);
    }

    public static function getExtension(): void
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            Response::error('Valid extension id is required.', 400);
        }
        $ext = ExtensionService::getExtension($id);
        if (!$ext) {
            Response::error('Extension not found.', 404);
        }
        Response::success(['extension' => $ext]);
    }

    public static function generate(): void
    {
        $raw = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON body.', 400);
        }
        $prompt = trim((string)($raw['prompt'] ?? ''));
        $existingId = !empty($raw['extension_id']) ? (int)$raw['extension_id'] : null;

        $result = ExtensionService::generateWithAi($prompt, $existingId);
        if (empty($result['success'])) {
            Response::error($result['error'] ?? 'AI generation failed.', 400);
        }
        Response::success($result);
    }

    public static function save($user): void
    {
        $raw = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON body.', 400);
        }

        // Preserve raw code strings without HTML escaping! Only sanitize metadata fields.
        $payload = [
            'id' => isset($raw['id']) ? (int)$raw['id'] : 0,
            'name' => SanitizationService::sanitizeParam((string)($raw['name'] ?? '')),
            'slug' => trim((string)($raw['slug'] ?? '')),
            'description' => trim((string)($raw['description'] ?? '')),
            'prompt' => trim((string)($raw['prompt'] ?? '')),
            'frontend_js' => (string)($raw['frontend_js'] ?? ''),
            'style_css' => (string)($raw['style_css'] ?? ''),
            'backend_php' => (string)($raw['backend_php'] ?? ''),
            'min_traditi_version' => trim((string)($raw['min_traditi_version'] ?? '')),
        ];
        if (array_key_exists('enable', $raw)) {
            $payload['enable'] = !empty($raw['enable']);
        }

        $adminId = !empty($user->user_id) ? (int)$user->user_id : null;
        $result = ExtensionService::saveExtension($payload, $adminId);
        if (empty($result['success'])) {
            Response::error($result['error'] ?? 'Failed to save extension.', 400);
        }
        Response::success($result);
    }

    public static function toggle(): void
    {
        $raw = json_decode((string)file_get_contents('php://input'), true);
        $id = isset($raw['id']) ? (int)$raw['id'] : 0;
        $enable = !empty($raw['enabled']);
        if ($id <= 0) {
            Response::error('Valid extension id is required.', 400);
        }

        $result = ExtensionService::toggleExtension($id, $enable);
        if (empty($result['success'])) {
            Response::error($result['error'] ?? 'Failed to toggle extension.', 400);
        }
        Response::success($result);
    }

    public static function rollback(): void
    {
        $raw = json_decode((string)file_get_contents('php://input'), true);
        $id = isset($raw['id']) ? (int)$raw['id'] : 0;
        $version = isset($raw['version']) ? (int)$raw['version'] : 0;
        if ($id <= 0 || $version <= 0) {
            Response::error('Valid extension id and version are required.', 400);
        }

        $result = ExtensionService::rollbackExtension($id, $version);
        if (empty($result['success'])) {
            Response::error($result['error'] ?? 'Failed to rollback extension.', 400);
        }
        Response::success($result);
    }

    public static function delete(): void
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            $raw = json_decode((string)file_get_contents('php://input'), true);
            $id = isset($raw['id']) ? (int)$raw['id'] : 0;
        }
        if ($id <= 0) {
            Response::error('Valid extension id is required.', 400);
        }

        $deleted = ExtensionService::deleteExtension($id);
        if (!$deleted) {
            Response::error('Extension not found or could not be deleted.', 404);
        }
        Response::success(['deleted' => true]);
    }

    public static function export(): void
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            Response::error('Valid extension id is required.', 400);
        }

        $pkg = ExtensionService::exportExtensionPackage($id);
        if (empty($pkg['success'])) {
            Response::error($pkg['error'] ?? 'Failed to export extension.', 404);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $safeFileName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$pkg['filename']);
        header('Content-Type: ' . $pkg['mime']);
        header('Content-Disposition: attachment; filename="' . $safeFileName . '"');
        header('Content-Length: ' . strlen((string)$pkg['binary']));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Access-Control-Expose-Headers: Content-Disposition');

        echo $pkg['binary'];
        exit;
    }

    public static function import($user): void
    {
        $enable = !empty($_POST['enable']) && $_POST['enable'] !== '0' && $_POST['enable'] !== 'false';
        $overwrite = !empty($_POST['overwrite']) && $_POST['overwrite'] !== '0' && $_POST['overwrite'] !== 'false';
        $forceIncompatible = !empty($_POST['force_incompatible']) && $_POST['force_incompatible'] !== '0' && $_POST['force_incompatible'] !== 'false';
        $adminId = !empty($user->user_id) ? (int)$user->user_id : null;

        if (isset($_FILES['file']) && is_array($_FILES['file'])) {
            $errCode = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($errCode !== UPLOAD_ERR_OK) {
                Response::error('File upload failed (error code ' . $errCode . ').', 400);
            }
            $result = ExtensionService::importExtensionPackage(
                (string)$_FILES['file']['tmp_name'],
                (string)($_FILES['file']['name'] ?? ''),
                $enable,
                $overwrite,
                $adminId,
                $forceIncompatible
            );
        } else {
            $rawBody = (string)file_get_contents('php://input');
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded) || ($decoded['format'] ?? '') !== 'traditi-extension') {
                Response::error('Extension package file (.zip or .json) is required.', 400);
            }
            $enable = !empty($decoded['enable']);
            $overwrite = !empty($decoded['overwrite']);
            $forceIncompatible = !empty($decoded['force_incompatible']);
            $tmpJson = tempnam(sys_get_temp_dir(), 'traditi_imp_');
            if ($tmpJson === false) {
                Response::error('Unable to process imported extension package.', 500);
            }
            file_put_contents($tmpJson, $rawBody);
            $result = ExtensionService::importExtensionPackage($tmpJson, 'package.traditi-ext.json', $enable, $overwrite, $adminId, $forceIncompatible);
            @unlink($tmpJson);
        }

        if (!empty($result['requires_confirmation'])) {
            Response::success($result);
        }
        if (empty($result['success'])) {
            Response::error($result['error'] ?? 'Failed to import extension.', 400);
        }
        Response::success($result);
    }

    public static function manifest(): void
    {
        $manifest = ExtensionService::getActiveManifest();
        Response::success($manifest);
    }
}
