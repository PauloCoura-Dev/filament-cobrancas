<?php

namespace Cobrancas\Core\Events;

use Cobrancas\Core\Models\Charge;
use Illuminate\Foundation\Events\Dispatchable;

/** Parte do valor foi devolvida; a cobrança continua paga. $refundedCents é o total já devolvido. */
class ChargePartiallyRefunded
{
    use Dispatchable;

    public function __construct(public readonly Charge $charge, public readonly int $refundedCents) {}
}
