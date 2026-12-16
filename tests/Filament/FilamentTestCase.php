<?php

namespace Cobrancas\Tests\Filament;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Cobrancas\Filament\CobrancasFilamentServiceProvider;
use Cobrancas\Filament\CobrancasPlugin;
use Filament\Facades\Filament;
use Cobrancas\Tests\TestCase;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Livewire\LivewireServiceProvider;

abstract class FilamentTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            CobrancasFilamentServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(AdminUser::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x']));

        // As suítes do painel testam as telas com acesso liberado; o controle de acesso tem testes próprios.
        $this->plugin()->authorize(fn () => true);
    }

    protected function plugin(): CobrancasPlugin
    {
        return Filament::getPanel('admin')->getPlugin('cobrancas');
    }
}
