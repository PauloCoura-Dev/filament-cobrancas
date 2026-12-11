<?php

namespace Cobrancas\Filament;

use Illuminate\Support\ServiceProvider;

class CobrancasFilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'cobrancas-filament');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cobrancas-filament');

        $this->publishes([__DIR__.'/../lang' => lang_path('vendor/cobrancas-filament')], 'cobrancas-filament-lang');
    }
}
