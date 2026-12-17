<?php

namespace App\Exceptions;

use RuntimeException;

class MercadoLibreNotFoundException extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 404);
    }
}
