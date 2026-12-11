<?php

namespace Cobrancas\Core\Facades;

use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\GatewayManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Gateway driver(?string $driver = null)
 * @method static Gateway forAccount(?string $account, ?string $driver = null)
 *
 * @mixin GatewayManager
 */
class Cobranca extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return GatewayManager::class;
    }
}
