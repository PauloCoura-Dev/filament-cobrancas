<?php

namespace Cobrancas\Filament;

use Cobrancas\Filament\Pages\Settings;
use Cobrancas\Filament\Resources\ChargeResource;
use Cobrancas\Filament\Resources\CustomerResource;
use Cobrancas\Filament\Resources\WebhookCallResource;
use Filament\Contracts\Plugin;
use Filament\Panel;

class CobrancasPlugin implements Plugin
{
    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'cobrancas';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources([ChargeResource::class, CustomerResource::class, WebhookCallResource::class])
            ->pages([Settings::class]);
    }

    public function boot(Panel $panel): void {}
}
