<?php

namespace Cobrancas\Core\Credentials;

use Cobrancas\Core\Contracts\CredentialsResolver;
use Cobrancas\Core\Exceptions\UnknownAccountException;
use Illuminate\Contracts\Config\Repository;

/**
 * Padrão: credenciais do config/cobrancas.php. Contas extras podem ser listadas em
 * cobrancas.accounts.{conta}.{driver}; o que não for informado herda do driver.
 * Para ler do banco (uma conta por empresa), implemente CredentialsResolver e faça o bind.
 */
class ConfigCredentialsResolver implements CredentialsResolver
{
    public function __construct(private readonly Repository $config) {}

    public function resolve(string $driver, ?string $account = null): array
    {
        $base = (array) $this->config->get("cobrancas.drivers.{$driver}", []);

        if ($account === null) {
            return $base;
        }

        $override = $this->config->get("cobrancas.accounts.{$account}.{$driver}");
        if (! is_array($override)) {
            throw UnknownAccountException::for($driver, $account);
        }

        return array_merge($base, $override);
    }
}
