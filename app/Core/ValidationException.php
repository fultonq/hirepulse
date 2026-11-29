<?php

declare(strict_types=1);

namespace App\Core;

final class ValidationException extends HttpException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct(422, $message, 'validation_failed', ['field' => $field]);
    }
}
