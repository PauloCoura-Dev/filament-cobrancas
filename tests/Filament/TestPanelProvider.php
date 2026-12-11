<?php

namespace Cobrancas\Tests\Filament;

use Cobrancas\Filament\CobrancasPlugin;
use Filament\Panel;
use Filament\PanelProvider;

class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->default()->id('admin')->path('admin')->plugin(CobrancasPlugin::make());
    }
}
