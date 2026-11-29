<?php

declare(strict_types=1);

namespace App\Core;

use JsonException;

final class Request
{
    public const MAX_BODY_BYTES = 1_048_576;

    /** @var array<string, mixed> Per-request state (authenticated user, request id, ...). */
    public array $attributes = [];

    /** @var array<string, mixed>|null */
    private ?array $decoded = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers Header names must be lower-case.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        private readonly array $headers = [],
        public readonly string $body = '',
        public readonly string $ip = '0.0.0.0',
        public readonly Session $session = new ArraySession(),
    ) {
    }

    public static function fromGlobals(Session $session): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key])) {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }
        if (isset($_SERVER['REQUEST_ID']) && !isset($headers['x-request-id'])) {
            $headers['x-request-id'] = (string) $_SERVER['REQUEST_ID'];
        }

        // Read one byte past the limit so oversized bodies are detected, never silently truncated.
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);

        return new self(
            $method,
            $path,
            $_GET,
            $headers,
            $body === false ? '' : $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $session,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isUnsafe(): bool
    {
        return !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** @return array<string, mixed> The decoded JSON object body ([] when empty). */
    public function json(): array
    {
        if ($this->decoded !== null) {
            return $this->decoded;
        }
        if (strlen($this->body) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'Request body is too large', 'payload_too_large');
        }
        if (trim($this->body) === '') {
            return $this->decoded = [];
        }
        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Request body is not valid JSON', 'malformed_json');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new HttpException(400, 'Request body must be a JSON object', 'malformed_json');
        }
        return $this->decoded = $data;
    }

    public function queryInt(string $key, int $default, int $min, int $max): int
    {
        $value = $this->query[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) || preg_match('/^\d{1,9}$/', $value) !== 1) {
            throw new ValidationException($key, "{$key} must be a non-negative integer");
        }
        return max($min, min($max, (int) $value));
    }

    public function queryString(string $key, int $maxLength = 200): ?string
    {
        $value = $this->query[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new ValidationException($key, "{$key} must be a string");
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maxLength) {
            throw new ValidationException($key, "{$key} is invalid or too long");
        }
        return $value;
    }

    /** @return array<string, mixed>|null The authenticated user, once Security::requireAuth has run. */
    public function user(): ?array
    {
        return $this->attributes['user'] ?? null;
    }

    public function userId(): ?int
    {
        $user = $this->user();
        return $user === null ? null : (int) $user['id'];
    }
}
