<?php

namespace Cobrancas\Core;

use Cobrancas\Core\Contracts\CredentialsResolver;
use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Drivers\AsaasGateway;
use Illuminate\Support\Manager;
use InvalidArgumentException;

/** @mixin Gateway */
class GatewayManager extends Manager
{
    /** @var array<string, Gateway> */
    private array $accountDrivers = [];

    public function getDefaultDriver(): string
    {
        return $this->config->get('cobrancas.default', 'asaas');
    }

    /**
     * Driver com as credenciais de uma conta específica. Sem conta, igual a driver().
     */
    public function forAccount(?string $account, ?string $driver = null): Gateway
    {
        $driver ??= $this->getDefaultDriver();

        if ($account === null || $account === '') {
            return $this->driver($driver);
        }

        return $this->accountDrivers["{$driver}|{$account}"] ??= $this->build($driver, $this->credentials($driver, $account));
    }

    /** Esquece os drivers já montados (útil quando credenciais mudam em tempo de execução). */
    public function flush(): static
    {
        $this->accountDrivers = [];

        return $this->forgetDrivers();
    }

    protected function createAsaasDriver(): Gateway
    {
        return $this->build('asaas', $this->credentials('asaas', null));
    }

    private function credentials(string $driver, ?string $account): array
    {
        return array_merge(
            (array) $this->config->get("cobrancas.drivers.{$driver}", []),
            $this->container->make(CredentialsResolver::class)->resolve($driver, $account),
        );
    }

    private function build(string $driver, array $config): Gateway
    {
        return match ($driver) {
            'asaas' => new AsaasGateway($config),
            default => throw new InvalidArgumentException("Driver [{$driver}] não suporta contas separadas."),
        };
    }
}
