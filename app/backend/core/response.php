<?php

/**
 * Thrown instead of echoing + exiting when Response throw mode is enabled.
 * Extends \Error (not \Exception) so legacy `catch (Exception $e)` blocks do not swallow it.
 */
class ResponseInterceptException extends \Error
{
    public bool $isError;
    public $payload;
    public int $statusCode;

    public function __construct(bool $isError, $payload, int $statusCode = 200)
    {
        $this->isError = $isError;
        $this->payload = $payload;
        $this->statusCode = $statusCode;
        $msg = is_string($payload)
            ? $payload
            : (is_array($payload) && isset($payload['message']) && is_string($payload['message'])
                ? $payload['message']
                : 'Response intercepted');
        parent::__construct($msg, $statusCode);
    }
}

class Response
{
    /**
     * Flag to control whether Response methods should exit
     * Set to false when running in WebSocket server context
     */
    private static $shouldExit = true;

    /**
     * When true, success()/error() throw ResponseInterceptException instead of echoing/exiting.
     */
    private static bool $throwOnResponse = false;

    public static function enableThrowMode(): void
    {
        self::$throwOnResponse = true;
    }

    public static function disableThrowMode(): void
    {
        self::$throwOnResponse = false;
    }

    public static function isThrowMode(): bool
    {
        return self::$throwOnResponse;
    }
    
    /**
     * Disable exit() calls - for use in WebSocket server
     */
    public static function disableExit()
    {
        self::$shouldExit = false;
    }
    
    /**
     * Enable exit() calls - default behavior for API
     */
    public static function enableExit()
    {
        self::$shouldExit = true;
    }
    
    /**
     * Check if Response is in exit mode
     */
    public static function willExit()
    {
        return self::$shouldExit;
    }
    
    public static function success($data, $code = 200)
    {
        $code = (int)$code;
        if (self::$throwOnResponse) {
            throw new ResponseInterceptException(false, $data, $code);
        }

        http_response_code($code);
        echo json_encode($data);
        
        if (self::$shouldExit) {
            exit;
        }
    }

    public static function error($message, $code = 400)
    {
        $code = (int)$code;
        if (self::$throwOnResponse) {
            throw new ResponseInterceptException(true, $message, $code);
        }

        http_response_code($code);
        echo json_encode(['status' => 'error', 'message' => $message]);
        
        if (self::$shouldExit) {
            exit;
        }
    }
}