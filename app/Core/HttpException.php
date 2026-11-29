<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** An error that maps directly to an HTTP response. Messages are safe to show to clients. */
class HttpException extends RuntimeException
{
    /**
     * @param array<string, mixed>  $details
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly ?string $errorCode = null,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }
}
