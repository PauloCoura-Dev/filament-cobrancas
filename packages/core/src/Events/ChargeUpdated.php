<?php

namespace Cobrancas\Core\Events;

use Cobrancas\Core\Models\Charge;
use Illuminate\Foundation\Events\Dispatchable;

/** Valor, vencimento, descrição ou multa/juros/desconto mudaram (pelo painel, pelo código ou no gateway). */
class ChargeUpdated
{
    use Dispatchable;

    /** @param  list<string>  $changed  colunas alteradas */
    public function __construct(public readonly Charge $charge, public readonly array $changed) {}
}
