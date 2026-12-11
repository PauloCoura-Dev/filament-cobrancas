<?php

namespace Cobrancas\Core\Http;

use Cobrancas\Core\Exceptions\UnknownAccountException;
use Cobrancas\Core\GatewayManager;
use Cobrancas\Core\Jobs\ProcessWebhookCall;
use Cobrancas\Core\Models\WebhookCall;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController
{
    public function __invoke(Request $request, GatewayManager $gateways, string $driver, ?string $account = null): JsonResponse
    {
        abort_unless(array_key_exists($driver, config('cobrancas.drivers', [])), 404);

        try {
            $gateway = $gateways->forAccount($account, $driver);
        } catch (UnknownAccountException) {
            abort(404);
        }

        if (! $gateway->verifyWebhook($request)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $payload = (array) $request->json()->all();
        $event = $gateway->parseWebhook($payload);

        if ($event->id === '') {
            return response()->json(['error' => 'missing event id'], 422);
        }

        // Grava o bruto antes de qualquer processamento; o índice único garante idempotência.
        try {
            $call = WebhookCall::create([
                'driver' => $driver,
                'account' => $account,
                'event_id' => $event->id,
                'event_type' => $event->type,
                'charge_gateway_id' => $event->chargeGatewayId,
                'payload' => $payload,
                'status' => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate']);
        }

        config('cobrancas.webhook.queue', true)
            ? ProcessWebhookCall::dispatch($call)
            : ProcessWebhookCall::dispatchSync($call);

        return response()->json(['status' => 'received']);
    }
}
