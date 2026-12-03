<?php

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/OptionsStatementService.php';

class OptionsStatementController
{
    public static function getStatement(int $user_id): void
    {
        $accountFilter = isset($_GET['account']) ? trim((string)$_GET['account']) : null;
        $filters = [
            'type'   => $_GET['type'] ?? 'all',
            'from'   => $_GET['from'] ?? null,
            'to'     => $_GET['to'] ?? null,
            'limit'  => isset($_GET['limit']) ? (int)$_GET['limit'] : 250,
            'offset' => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];
        $data = OptionsStatementService::getUserStatement($user_id, $accountFilter, $filters);
        Response::success($data);
    }
}
