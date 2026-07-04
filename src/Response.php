<?php
declare(strict_types=1);

namespace KBObj;

/**
 * Helpers for emitting JSON API responses and reading the request body.
 */
final class Response
{
    /**
     * Send a JSON response and stop execution.
     */
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Decode the JSON request body into an associative array.
     */
    public static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::json(['error' => 'Invalid JSON body'], 400);
        }
        return $data;
    }

    public static function error(string $message, int $status = 400): never
    {
        self::json(['error' => $message], $status);
    }
}
