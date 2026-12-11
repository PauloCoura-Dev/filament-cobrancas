<?php

namespace Cobrancas\Core;

use Cobrancas\Core\Console\SyncCommand;
use Illuminate\Support\ServiceProvider;

class CobrancasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cobrancas.php', 'cobrancas');
        $this->app->singleton(GatewayManager::class, fn ($app) => new GatewayManager($app));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'cobrancas');
        $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);

            $this->publishes([__DIR__.'/../config/cobrancas.php' => config_path('cobrancas.php')], 'cobrancas-config');
            $this->publishes([
                __DIR__.'/../database/migrations/create_billing_tables.php.stub'
                    => database_path('migrations/'.date('Y_m_d_His').'_create_billing_tables.php'),
            ], 'cobrancas-migrations');
            $this->publishes([__DIR__.'/../lang' => lang_path('vendor/cobrancas')], 'cobrancas-lang');
        }
    }
}
