<?php

namespace Cobrancas\Filament;

use Cobrancas\Filament\Pages\Settings;
use Cobrancas\Filament\Resources\ChargeResource;
use Cobrancas\Filament\Resources\CustomerResource;
use Cobrancas\Filament\Resources\WebhookCallResource;
use Filament\Contracts\Plugin;
use Closure;
use Filament\Panel;

class CobrancasPlugin implements Plugin
{
    protected ?Closure $authorizeUsing = null;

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

    /**
     * Decide quem pode usar cada tela e ação do plugin.
     * Recebe a ability (viewAny, create, cancel, refund, reprocessWebhook, settings),
     * o usuário e, quando houver, o registro.
     *
     * @param  Closure(string, \Illuminate\Contracts\Auth\Authenticatable, ?\Illuminate\Database\Eloquent\Model): bool  $callback
     */
    public function authorize(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function getAuthorizeUsing(): ?Closure
    {
        return $this->authorizeUsing;
    }
}
