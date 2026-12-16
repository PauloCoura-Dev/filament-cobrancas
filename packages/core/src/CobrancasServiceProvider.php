<?php

namespace Cobrancas\Core;

use Cobrancas\Core\Console\SyncCommand;
use Cobrancas\Core\Contracts\CredentialsResolver;
use Cobrancas\Core\Credentials\ConfigCredentialsResolver;
use Illuminate\Support\ServiceProvider;

class CobrancasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cobrancas.php', 'cobrancas');
        $this->app->bindIf(CredentialsResolver::class, ConfigCredentialsResolver::class);
        $this->app->singleton(GatewayManager::class, fn ($app) => new GatewayManager($app));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'cobrancas');
        $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);

            $this->publishes([__DIR__.'/../config/cobrancas.php' => config_path('cobrancas.php')], 'cobrancas-config');
            // Rodar de novo após atualizar o pacote publica só as migrações novas.
            $this->publishes([
                __DIR__.'/../database/migrations/create_billing_tables.php.stub' => $this->migrationTarget('create_billing_tables', 0),
                __DIR__.'/../database/migrations/add_account_to_billing_tables.php.stub' => $this->migrationTarget('add_account_to_billing_tables', 1),
                __DIR__.'/../database/migrations/add_fees_to_billing_charges.php.stub' => $this->migrationTarget('add_fees_to_billing_charges', 2),
                __DIR__.'/../database/migrations/add_refunded_cents_to_billing_charges.php.stub' => $this->migrationTarget('add_refunded_cents_to_billing_charges', 3),
            ], 'cobrancas-migrations');
            $this->publishes([__DIR__.'/../lang' => lang_path('vendor/cobrancas')], 'cobrancas-lang');
        }
    }

    /**
     * Caminho de destino de uma migração: o arquivo já publicado, se existir (o
     * vendor:publish então o pula), ou um novo com a data de agora.
     */
    private function migrationTarget(string $name, int $order): string
    {
        $existing = glob(database_path("migrations/*_{$name}.php")) ?: [];

        return $existing[0] ?? database_path('migrations/'.date('Y_m_d_His', time() + $order)."_{$name}.php");
    }
}
