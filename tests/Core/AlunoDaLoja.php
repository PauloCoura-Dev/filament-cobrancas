<?php

namespace Cobrancas\Tests\Core;

/** Aluno de um SaaS multiempresa: cada loja cobra na própria conta Asaas. */
class AlunoDaLoja extends Aluno
{
    public function billingAccount(): ?string
    {
        return 'loja-a';
    }
}
