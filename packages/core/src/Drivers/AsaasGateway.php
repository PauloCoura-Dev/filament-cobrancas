<?php

namespace Cobrancas\Core\Drivers;

use Carbon\CarbonImmutable;
use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Data\ChargeData;
use Cobrancas\Core\Data\ChargeRequest;
use Cobrancas\Core\Data\CustomerData;
use Cobrancas\Core\Data\WebhookEvent;
use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Exceptions\GatewayException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AsaasGateway implements Gateway
{
    public const SANDBOX_URL = 'https://api-sandbox.asaas.com/v3';

    public const PRODUCTION_URL = 'https://api.asaas.com/v3';

    public function __construct(private readonly array $config) {}

    public function createCustomer(CustomerData $customer): string
    {
        $body = array_filter([
            'name' => $customer->name,
            'cpfCnpj' => preg_replace('/\D/', '', $customer->document),
            'email' => $customer->email,
            'mobilePhone' => $customer->phone ? preg_replace('/\D/', '', $customer->phone) : null,
            'externalReference' => $customer->externalReference,
        ], fn ($v) => $v !== null && $v !== '');

        return (string) $this->send('post', '/customers', $body)['id'];
    }

    public function createCharge(ChargeRequest $request): ChargeData
    {
        $payment = $this->send('post', '/payments', array_filter([
            'customer' => $request->gatewayCustomerId,
            'billingType' => $request->method === BillingMethod::Pix ? 'PIX' : 'BOLETO',
            'value' => $request->amountCents / 100,
            'dueDate' => $request->dueDate->format('Y-m-d'),
            'description' => $request->description,
            'externalReference' => $request->externalReference,
        ], fn ($v) => $v !== null));

        return $this->hydrate($payment, withPaymentData: true);
    }

    public function cancelCharge(string $gatewayId): void
    {
        $this->send('delete', "/payments/{$gatewayId}");
    }

    public function refund(string $gatewayId): void
    {
        $this->send('post', "/payments/{$gatewayId}/refund");
    }

    public function fetchCharge(string $gatewayId): ChargeData
    {
        return $this->hydrate($this->send('get', "/payments/{$gatewayId}"), withPaymentData: false);
    }

    public function verifyWebhook(Request $request): bool
    {
        $expected = (string) ($this->config['webhook_token'] ?? '');
        $given = (string) $request->header('asaas-access-token', '');

        // Sem token configurado, rejeita tudo: falha fechada.
        return $expected !== '' && hash_equals($expected, $given);
    }

    public function parseWebhook(array $payload): WebhookEvent
    {
        $type = (string) ($payload['event'] ?? '');
        $payment = $payload['payment'] ?? [];

        $status = match ($type) {
            'PAYMENT_RECEIVED', 'PAYMENT_CONFIRMED' => ChargeStatus::Paid,
            'PAYMENT_OVERDUE' => ChargeStatus::Overdue,
            'PAYMENT_REFUNDED' => ChargeStatus::Refunded,
            'PAYMENT_DELETED' => ChargeStatus::Canceled,
            default => null,
        };

        return new WebhookEvent(
            id: (string) ($payload['id'] ?? ''),
            type: $type,
            chargeGatewayId: isset($payment['id']) ? (string) $payment['id'] : null,
            status: $status,
            payload: $payload,
        );
    }

    public function ping(): bool
    {
        $this->send('get', '/customers', ['limit' => 1]);

        return true;
    }

    public static function mapStatus(string $asaasStatus): ChargeStatus
    {
        return match ($asaasStatus) {
            'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH' => ChargeStatus::Paid,
            'OVERDUE' => ChargeStatus::Overdue,
            'REFUNDED' => ChargeStatus::Refunded,
            'DELETED' => ChargeStatus::Canceled,
            default => ChargeStatus::Pending,
        };
    }

    private function hydrate(array $payment, bool $withPaymentData): ChargeData
    {
        $method = ($payment['billingType'] ?? 'PIX') === 'BOLETO' ? BillingMethod::Boleto : BillingMethod::Pix;
        $id = (string) $payment['id'];

        $pix = $line = null;
        if ($withPaymentData && $method === BillingMethod::Pix) {
            $pix = $this->send('get', "/payments/{$id}/pixQrCode");
        }
        if ($withPaymentData && $method === BillingMethod::Boleto) {
            $line = $this->send('get', "/payments/{$id}/identificationField");
        }

        return new ChargeData(
            gatewayId: $id,
            // Cobrança apagada no Asaas continua com status PENDING e deleted=true.
            status: ($payment['deleted'] ?? false) ? ChargeStatus::Canceled : self::mapStatus((string) ($payment['status'] ?? 'PENDING')),
            method: $method,
            amountCents: (int) round(((float) ($payment['value'] ?? 0)) * 100),
            dueDate: isset($payment['dueDate']) ? CarbonImmutable::parse($payment['dueDate']) : null,
            invoiceUrl: $payment['invoiceUrl'] ?? null,
            boletoUrl: $payment['bankSlipUrl'] ?? null,
            boletoLine: $line['identificationField'] ?? null,
            pixPayload: $pix['payload'] ?? null,
            pixQrCode: $pix['encodedImage'] ?? null,
            raw: $payment,
        );
    }

    private function send(string $verb, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = $this->client()->{$verb}($path, $data ?: null);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new GatewayException('Asaas indisponível: '.$e->getMessage(), 0);
        }

        if ($response->failed()) {
            $errors = collect($response->json('errors', []))->pluck('description')->filter()->implode('; ');

            throw new GatewayException(
                'Asaas recusou a chamada ('.$response->status().')'.($errors ? ': '.$errors : ''),
                $response->status(),
                (array) $response->json(),
            );
        }

        return (array) $response->json();
    }

    private function client(): PendingRequest
    {
        $key = (string) ($this->config['api_key'] ?? '');
        if ($key === '') {
            throw new GatewayException('ASAAS_API_KEY não configurada.');
        }

        $base = ($this->config['environment'] ?? 'sandbox') === 'production'
            ? self::PRODUCTION_URL
            : self::SANDBOX_URL;

        return Http::baseUrl($base)
            ->withHeaders(['access_token' => $key, 'User-Agent' => 'cobrancas-core'])
            ->acceptJson()
            ->asJson()
            ->timeout((int) ($this->config['timeout'] ?? 15));
    }
}
