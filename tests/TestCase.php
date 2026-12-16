<?php

namespace Cobrancas\Tests;

use Cobrancas\Core\CobrancasServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CobrancasServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cobrancas.drivers.asaas.api_key', 'test_key');
        $app['config']->set('cobrancas.drivers.asaas.webhook_token', 'segredo-do-webhook');
        $app['config']->set('cobrancas.webhook.queue', false);
        $app['config']->set('cobrancas.webhook.middleware', []);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadLaravelMigrations();
        $this->artisan('migrate', ['--database' => 'testing'])->run();
        \Illuminate\Support\Facades\Schema::table('users', fn ($t) => $t->string('document')->nullable());
        (require __DIR__.'/../packages/core/database/migrations/create_billing_tables.php.stub')->up();
        (require __DIR__.'/../packages/core/database/migrations/add_account_to_billing_tables.php.stub')->up();
        (require __DIR__.'/../packages/core/database/migrations/add_fees_to_billing_charges.php.stub')->up();
        (require __DIR__.'/../packages/core/database/migrations/add_refunded_cents_to_billing_charges.php.stub')->up();
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__."/Fixtures/asaas/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }
}
