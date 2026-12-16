<?php

return [
    // Driver padrão. O MVP traz só o Asaas.
    'default' => env('COBRANCAS_DRIVER', 'asaas'),

    // Prefixo das tabelas (billing_customers, billing_charges, billing_webhook_calls).
    'table_prefix' => env('COBRANCAS_TABLE_PREFIX', 'billing_'),

    'drivers' => [
        'asaas' => [
            // sandbox | production
            'environment' => env('ASAAS_ENV', 'sandbox'),
            'api_key' => env('ASAAS_API_KEY'),
            // Token fixo cadastrado no webhook do Asaas (header asaas-access-token).
            'webhook_token' => env('ASAAS_WEBHOOK_TOKEN'),
            'timeout' => 15,
        ],
    ],

    // Contas extras (multiempresa), quando cada cliente do seu SaaS usa a própria conta.
    // O que não for informado herda de 'drivers'. Para guardar no banco, implemente
    // Cobrancas\Core\Contracts\CredentialsResolver e faça o bind no container.
    // Webhook de cada conta: /cobrancas/webhook/{driver}/{conta}
    'accounts' => [
        // 'loja-centro' => ['asaas' => ['api_key' => env('ASAAS_KEY_CENTRO'), 'webhook_token' => env('ASAAS_TOKEN_CENTRO')]],
    ],

    // Multa e juros aplicados a toda cobrança, salvo ->fine(), ->interest() ou ->withoutFees().
    // Percentuais: multa em % (o CDC limita a 2% em relação de consumo) e juros em % ao mês.
    'fees' => [
        'fine_percent' => env('COBRANCAS_FINE_PERCENT'),
        'interest_percent' => env('COBRANCAS_INTEREST_PERCENT'),
    ],

    'webhook' => [
        'path' => 'cobrancas/webhook',
        'middleware' => ['throttle:120,1'],
        // Processar em fila (true) ou na própria requisição (false).
        'queue' => env('COBRANCAS_WEBHOOK_QUEUE', true),
    ],
];
