<?php

declare(strict_types=1);

namespace LunvexMail\Http;

/**
 * Immutable HTTP JSON response representation.
 */
final readonly class JsonResponse
{
    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $statusCode,
        public array $data,
        public array $headers = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function ok(array $data = [], int $statusCode = 200): self
    {
        return new self($statusCode, $data);
    }

    /**
     * @param array<string, mixed> $extra
     */
    public static function error(string $errorCode, string $message, int $statusCode = 400, array $extra = []): self
    {
        return new self($statusCode, array_merge([
            'error' => [
                'code' => $errorCode,
                'message' => $message,
            ],
        ], $extra));
    }

    public function emit(): void
    {
        http_response_code($this->statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
