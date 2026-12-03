<?php

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/PlanService.php';

class PlanController
{
    public static function getPublicPlans(): void
    {
        Response::success([
            'plans' => PlanService::getAllPlans(true),
        ]);
    }

    public static function getUserPlans(int $user_id): void
    {
        Response::success(PlanService::getUserPlansPayload($user_id));
    }

    public static function getAdminPlans(): void
    {
        Response::success(PlanService::getAllPlans(false));
    }

    public static function getAdminPlanById(int $id): void
    {
        $plan = PlanService::getPlanById($id);
        if (!$plan) {
            Response::error('Plan not found', 404);
        }
        Response::success($plan);
    }

    public static function updatePlan(int $id): void
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        if (!is_array($rawInput) || empty($rawInput)) {
            Response::error('No plan fields provided to update.', 422);
        }

        $input = SanitizationService::sanitize($rawInput);
        $updated = PlanService::updatePlan($id, $input);

        Response::success([
            'message' => 'Plan updated successfully',
            'plan'    => $updated,
            'plans'   => PlanService::getAllPlans(false),
        ]);
    }
}
