<?php

namespace Cobrancas\Core\Webhooks;

use Cobrancas\Core\GatewayManager;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use Throwable;

class WebhookProcessor
{
    public function __construct(private readonly GatewayManager $gateways) {}

    public function handle(WebhookCall $call): void
    {
        $call->increment('attempts');

        try {
            $event = $this->gateways->forAccount($call->account, $call->driver)->parseWebhook($call->payload);

            $charge = $event->chargeGatewayId
                ? Charge::query()
                    ->where('driver', $call->driver)
                    ->where('gateway_id', $event->chargeGatewayId)
                    ->when($call->account === null, fn ($q) => $q->whereNull('account'), fn ($q) => $q->where('account', $call->account))
                    ->first()
                : null;

            if ($charge && $event->refundedCents !== null) {
                $charge->recordRefundedCents($event->refundedCents);
            }

            if ($charge && $event->detailsChanged) {
                // Editada fora daqui: o payload traz valor e vencimento, mas não o Pix nem a
                // linha digitável novos; refreshDetailsFromGateway busca tudo e aplica o status.
                $charge->refreshDetailsFromGateway();
                $call->update(['status' => 'processed', 'error' => null, 'processed_at' => now()]);

                return;
            }

            if (! $charge || (! $event->status && $event->refundedCents === null)) {
                $call->update([
                    'status' => 'ignored',
                    'error' => $charge ? null : 'Cobrança não encontrada localmente (ainda).',
                    'processed_at' => now(),
                ]);

                return;
            }

            if ($event->status) {
                $event->reopens ? $charge->reopen($event->status) : $charge->transitionTo($event->status);
            }

            $call->update(['status' => 'processed', 'error' => null, 'processed_at' => now()]);
        } catch (Throwable $e) {
            $call->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            throw $e;
        }
    }
}
