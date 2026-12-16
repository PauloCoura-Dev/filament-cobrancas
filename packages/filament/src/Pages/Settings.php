<?php

namespace Cobrancas\Filament\Pages;

use Cobrancas\Core\GatewayManager;
use Cobrancas\Filament\Support\Authorization;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Settings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'cobrancas-configuracoes';

    protected string $view = 'cobrancas-filament::pages.settings';

    public static function canAccess(): bool
    {
        return Authorization::allows(Authorization::SETTINGS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('cobrancas-filament::messages.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('cobrancas-filament::messages.settings');
    }

    public function getTitle(): string
    {
        return __('cobrancas-filament::messages.settings');
    }

    /** Só mostra o final da chave; segredos nunca chegam ao navegador inteiros. */
    public function getInfo(): array
    {
        $driver = config('cobrancas.default');
        $cfg = (array) config("cobrancas.drivers.{$driver}", []);
        $m = 'cobrancas-filament::messages.settings_page.';
        $key = (string) ($cfg['api_key'] ?? '');

        return [
            ['label' => 'Gateway', 'value' => $driver],
            ['label' => __($m.'environment'), 'value' => $cfg['environment'] ?? 'sandbox'],
            ['label' => __($m.'api_key'), 'value' => $key !== ''
                ? __($m.'api_key_set', ['suffix' => substr($key, -4)])
                : __($m.'api_key_missing')],
            ['label' => __($m.'webhook_url'), 'value' => url(config('cobrancas.webhook.path').'/'.$driver)],
            ['label' => __($m.'webhook_token'), 'value' => filled($cfg['webhook_token'] ?? null)
                ? __($m.'webhook_token_set')
                : __($m.'webhook_token_missing')],
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label(__('cobrancas-filament::messages.actions.test_connection'))
                ->icon('heroicon-o-signal')
                ->action(function () {
                    try {
                        app(GatewayManager::class)->driver()->ping();
                    } catch (\Throwable $e) {
                        Notification::make()->danger()
                            ->title(__('cobrancas-filament::messages.notifications.connection_failed'))
                            ->body($e->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()
                        ->title(__('cobrancas-filament::messages.notifications.connection_ok'))->send();
                }),
        ];
    }
}
