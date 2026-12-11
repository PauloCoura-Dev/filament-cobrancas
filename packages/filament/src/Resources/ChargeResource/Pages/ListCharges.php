<?php

namespace Cobrancas\Filament\Resources\ChargeResource\Pages;

use Cobrancas\Filament\Actions\CreateChargeAction;
use Cobrancas\Filament\Resources\ChargeResource;
use Filament\Resources\Pages\ListRecords;

class ListCharges extends ListRecords
{
    protected static string $resource = ChargeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateChargeAction::make()->askForCustomer()];
    }
}
