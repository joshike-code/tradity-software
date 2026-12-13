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
        Response::success(['extensions' => $items]);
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

    public static function manifest(): void
    {
        $manifest = ExtensionService::getActiveManifest();
        Response::success($manifest);
    }
}
