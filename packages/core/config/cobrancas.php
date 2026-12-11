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

    'webhook' => [
        'path' => 'cobrancas/webhook',
        'middleware' => ['throttle:120,1'],
        // Processar em fila (true) ou na própria requisição (false).
        'queue' => env('COBRANCAS_WEBHOOK_QUEUE', true),
    ],
];
