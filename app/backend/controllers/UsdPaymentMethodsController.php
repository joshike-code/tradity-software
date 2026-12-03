<?php

use Core\SanitizationService;

require_once __DIR__ . '/../services/UsdPaymentMethodsService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';

class UsdPaymentMethodsController
{
    public static function getAll()
    {
        UsdPaymentMethodsService::getAll(false);
    }

    public static function getPublicActiveMethods()
    {
        Response::success(UsdPaymentMethodsService::getPublicActiveMethods());
    }

    public static function update(string $methodId)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if (!is_array($input) || empty($input)) {
            Response::error('No USD payment method fields provided to update.', 422);
        }

        UsdPaymentMethodsService::updateMethod($methodId, $input);
    }
}
