<?php

namespace Cobrancas\Filament\Resources\ChargeResource\Pages;

use Cobrancas\Core\Models\Charge;
use Cobrancas\Filament\Resources\ChargeResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;

class ViewCharge extends ViewRecord
{
    protected static string $resource = ChargeResource::class;

    /** Intervalo da atualização automática enquanto a cobrança está em aberto. Null desliga. */
    protected static ?string $pollingInterval = '5s';

    /**
     * Enquanto a cobrança pode ser paga, relê o registro do banco de tempos em tempos:
     * quando o webhook do gateway chega, o status muda na tela sem recarregar.
     * Só lê o banco local; nunca chama o gateway.
     */
    public function getFooter(): ?View
    {
        /** @var Charge $charge */
        $charge = $this->getRecord();

        if (static::$pollingInterval === null || ! $charge->status->isOpen()) {
            return null;
        }

        return view('cobrancas-filament::pages.charge-polling', ['interval' => static::$pollingInterval]);
    }

    public function refreshCharge(): void
    {
        $this->getRecord()->refresh();
    }
}
