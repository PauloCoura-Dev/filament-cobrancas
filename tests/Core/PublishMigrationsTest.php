<?php

use Illuminate\Support\Facades\File;

afterEach(function () {
    File::delete(glob(database_path('migrations/*_billing_*.php')) ?: []);
});

function publicadas(): array
{
    return array_map('basename', glob(database_path('migrations/*_billing_*.php')) ?: []);
}

it('publicar de novo após atualizar o pacote traz só a migração nova', function () {
    // Situação de quem instalou antes: só a primeira migração publicada.
    File::ensureDirectoryExists(database_path('migrations'));
    File::copy(
        __DIR__.'/../../packages/core/database/migrations/create_billing_tables.php.stub',
        database_path('migrations/2026_01_01_000000_create_billing_tables.php'),
    );
    app()->register(Cobrancas\Core\CobrancasServiceProvider::class, force: true); // recalcula os destinos

    $this->artisan('vendor:publish', ['--tag' => 'cobrancas-migrations'])->assertSuccessful();

    expect(publicadas())->toHaveCount(3)
        ->and(publicadas())->toContain('2026_01_01_000000_create_billing_tables.php')
        ->and(collect(publicadas())->filter(fn ($f) => str_ends_with($f, '_add_account_to_billing_tables.php')))->toHaveCount(1)
        ->and(collect(publicadas())->filter(fn ($f) => str_ends_with($f, '_add_fees_to_billing_charges.php')))->toHaveCount(1);

    // E uma segunda vez não duplica nada.
    app()->register(Cobrancas\Core\CobrancasServiceProvider::class, force: true);
    $this->artisan('vendor:publish', ['--tag' => 'cobrancas-migrations'])->assertSuccessful();
    expect(publicadas())->toHaveCount(3);
});
