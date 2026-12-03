<?php

use Core\SanitizationService;

require_once __DIR__ . '/../services/TransferService.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../middleware/Validator.php';

class TransferController
{
    public static function transfer(int $user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'from'   => 'required|string',
            'to'     => 'required|string',
            'amount' => 'required|float',
        ];
        $errors = Validator::validate($input, $rules);
        if (!empty($errors)) {
            Response::error(['validation_errors' => $errors], 422);
        }

        TransferService::executeTransfer($user_id, $input);
    }
}
