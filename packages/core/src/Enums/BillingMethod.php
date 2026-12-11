<?php

namespace Cobrancas\Core\Enums;

enum BillingMethod: string
{
    case Pix = 'pix';
    case Boleto = 'boleto';

    public function label(): string
    {
        return __('cobrancas::method.'.$this->value);
    }
}
