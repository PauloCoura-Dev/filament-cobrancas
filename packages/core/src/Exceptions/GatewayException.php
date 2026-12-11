<?php

namespace Cobrancas\Core\Exceptions;

use RuntimeException;

class GatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly array $body = [])
    {
        parent::__construct($message, $status);
    }
}
