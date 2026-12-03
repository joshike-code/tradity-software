<?php

use Core\SanitizationService;

require_once __DIR__ . '/../services/OfficeLocationService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class OfficeLocationController
{
    public static function getOfficeLocations()
    {
        $locations = OfficeLocationService::getAllLocations(true, 'DESC');
        Response::success([
            'allOfficeLocations' => $locations,
        ]);
    }

    public static function getPublicOfficeLocations()
    {
        $locations = OfficeLocationService::getAllLocations(true, 'ASC');
        Response::success([
            'office_locations' => $locations,
        ]);
    }

    public static function getSelectOfficeLocation($id)
    {
        $location = OfficeLocationService::getLocationById($id);
        Response::success($location);
    }

    public static function createOfficeLocation()
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = is_array($rawInput) ? SanitizationService::sanitize($rawInput) : [];

        $rules = [
            'country' => 'required|string',
            'state_province' => 'required|string',
            'address' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        OfficeLocationService::createLocation($input);
    }

    public static function updateOfficeLocation($id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = is_array($rawInput) ? SanitizationService::sanitize($rawInput) : [];

        $rules = [
            'country' => 'required|string',
            'state_province' => 'required|string',
            'address' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        OfficeLocationService::updateLocation($id, $input);
    }

    public static function deleteOfficeLocation($id)
    {
        OfficeLocationService::deleteLocation($id);
    }
}
