<?php

namespace Cobrancas\Core\Exceptions;

use RuntimeException;

class UnknownAccountException extends RuntimeException
{
    public static function for(string $driver, string $account): self
    {
        return new self("Conta '{$account}' não configurada para o driver {$driver}.");
    }
}
