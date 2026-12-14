<?php
require_once __DIR__."/../vendor/autoload.php";
require_once __DIR__ . '/../core/response.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;

$algorithm = "HS256";
$keys = require __DIR__ . '/../config/keys.php';
$secret_key = $keys['jwt']['secret_key'];
$GLOBALS['algorithm'] = $algorithm;
$GLOBALS['secret_key'] = $secret_key;

function generate_jwt($payload, $key, $algorithm = 'HS256') {
    global $secret_key;
    if (empty($secret_key)) {
        $cfg = require __DIR__ . '/../config/keys.php';
        $secret_key = $cfg['jwt']['secret_key'];
    }
    $secret = $key === 'base' ? $secret_key : $key; // base uses the secret_key in keys.php;
    return JWT::encode($payload, $secret, $algorithm ?: 'HS256');
}

function validate_jwt($token) {
    global $secret_key, $algorithm;
    if (empty($algorithm)) {
        $algorithm = 'HS256';
    }
    if (empty($secret_key)) {
        $cfg = require __DIR__ . '/../config/keys.php';
        $secret_key = $cfg['jwt']['secret_key'];
    }
    try {
        return JWT::decode($token, new Key($secret_key, $algorithm));
    } catch(ExpiredException $e) {
        http_response_code(401);
        echo json_encode(['error'=> 'Token expired']);
        exit;
    } catch(SignatureInvalidException $e) {
        http_response_code(401);
        echo json_encode(['error'=> 'Invalid signature']);
        exit;
    } catch(Exception $e) {
        http_response_code(401);
        echo json_encode(['error'=> 'Invalid token']);
        exit;
    }
}

// Alias for WebSocket usage (non-exiting version)
function verify_jwt($token, $key = 'base') {
    global $secret_key, $algorithm;
    if (empty($algorithm)) {
        $algorithm = 'HS256';
    }
    if (empty($secret_key)) {
        $cfg = require __DIR__ . '/../config/keys.php';
        $secret_key = $cfg['jwt']['secret_key'];
    }
    $secret = $key === 'base' ? $secret_key : $key;
    try {
        return JWT::decode($token, new Key($secret, $algorithm));
    } catch(Exception $e) {
        return false;
    }
}

?>