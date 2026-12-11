<?php

namespace Cobrancas\Core\Models;

use Cobrancas\Core\Webhooks\WebhookProcessor;
use Illuminate\Database\Eloquent\Model;

class WebhookCall extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'processed_at' => 'datetime'];
    }

    public function getTable(): string
    {
        return config('cobrancas.table_prefix', 'billing_').'webhook_calls';
    }

    /** Processa (ou reprocessa) este evento. Seguro de repetir: as transições são idempotentes. */
    public function process(): void
    {
        app(WebhookProcessor::class)->handle($this);
    }
}
