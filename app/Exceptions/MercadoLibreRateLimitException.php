<?php

namespace App\Exceptions;

use RuntimeException;

class MercadoLibreRateLimitException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $retryAfterSeconds = 30,
    ) {
        parent::__construct($message, 429);
    }
}
