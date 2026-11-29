<?php

declare(strict_types=1);

namespace App\Core;

final class JsonResponse
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE;

    public static function make(mixed $data, int $status = 200): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, self::FLAGS),
        );
    }

    public static function noContent(): Response
    {
        return new Response(204);
    }

    /** @param array<string, mixed> $details */
    public static function error(int $status, string $message, ?string $code = null, array $details = []): Response
    {
        $error = ['error' => $message, 'code' => $code ?? 'error'];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return self::make($error, $status);
    }
}
