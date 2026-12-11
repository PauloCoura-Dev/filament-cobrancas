<?php

namespace Cobrancas\Core\Contracts;

use Cobrancas\Core\Exceptions\UnknownAccountException;

/**
 * Diz quais credenciais usar para um driver. $account identifica a conta do gateway
 * (por exemplo, a empresa de um SaaS); null = a conta única do app, vinda do config.
 */
interface CredentialsResolver
{
    /**
     * @return array{api_key?: string, webhook_token?: string, environment?: string}
     *
     * @throws UnknownAccountException se a conta não existir
     */
    public function resolve(string $driver, ?string $account = null): array;
}
