<?php

namespace Cobrancas\Core;

use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Drivers\AsaasGateway;
use Illuminate\Support\Manager;

/** @mixin Gateway */
class GatewayManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('cobrancas.default', 'asaas');
    }

    protected function createAsaasDriver(): Gateway
    {
        return new AsaasGateway($this->config->get('cobrancas.drivers.asaas', []));
    }
}
