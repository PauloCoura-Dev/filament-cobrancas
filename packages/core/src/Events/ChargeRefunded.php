<?php

namespace Cobrancas\Core\Events;

use Cobrancas\Core\Models\Charge;
use Illuminate\Foundation\Events\Dispatchable;

class ChargeRefunded
{
    use Dispatchable;

    public function __construct(public readonly Charge $charge) {}
}
