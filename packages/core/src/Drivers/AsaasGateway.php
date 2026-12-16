<?php

namespace Cobrancas\Core\Drivers;

use Carbon\CarbonImmutable;
use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Data\ChargeData;
use Cobrancas\Core\Data\ChargeFees;
use Cobrancas\Core\Data\ChargeUpdate;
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
            ...self::feesPayload($request->fees),
        ], fn ($v) => $v !== null));

        return $this->hydrate($payment, withPaymentData: true);
    }

    public function cancelCharge(string $gatewayId): void
    {
        $this->send('delete', "/payments/{$gatewayId}");
    }

    public function refund(string $gatewayId, ?int $amountCents = null): ChargeData
    {
        // Sem valor, devolve tudo. Com valor, estorno parcial (o Asaas aceita vários, até o total).
        // O estorno pode ficar pendente (REFUND_REQUESTED, REFUND_IN_PROGRESS) e só concluir
        // depois; aí chegam PAYMENT_REFUNDED ou PAYMENT_PARTIALLY_REFUNDED.
        $body = $amountCents === null ? [] : ['value' => $amountCents / 100];

        return $this->hydrate($this->send('post', "/payments/{$gatewayId}/refund", $body), withPaymentData: false);
    }

    public function fetchCharge(string $gatewayId, bool $withPaymentData = false): ChargeData
    {
        return $this->hydrate($this->send('get', "/payments/{$gatewayId}"), $withPaymentData);
    }

    public function updateCharge(string $gatewayId, ChargeUpdate $update): ChargeData
    {
        // O PUT exige billingType, value e dueDate sempre. Multa, juros e desconto ausentes são
        // mandados zerados, para que tirar um deles na edição também tire no Asaas.
        $fees = $update->fees ?? new ChargeFees;
        $payload = self::feesPayload($fees) + [
            'fine' => ['value' => 0, 'type' => 'PERCENTAGE'],
            'interest' => ['value' => 0, 'type' => 'PERCENTAGE'],
            'discount' => ['value' => 0, 'dueDateLimitDays' => 0, 'type' => 'FIXED'],
        ];

        $payment = $this->send('put', "/payments/{$gatewayId}", array_filter([
            'billingType' => $update->method === BillingMethod::Pix ? 'PIX' : 'BOLETO',
            'value' => $update->amountCents / 100,
            'dueDate' => $update->dueDate->format('Y-m-d'),
            'description' => $update->description,
            ...$payload,
        ], fn ($v) => $v !== null));

        // Valor e vencimento novos mudam o Pix e a linha digitável: busca de novo.
        return $this->hydrate($payment, withPaymentData: true);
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

        // Eventos em https://docs.asaas.com/docs/webhook-para-cobrancas. Os que não mudam o
        // status (PAYMENT_REFUND_IN_PROGRESS, PAYMENT_REFUND_DENIED,
        // visualizações...) são gravados e ficam como "ignored". PAYMENT_PARTIALLY_REFUNDED não muda
        // o status, mas atualiza o valor estornado (refundedCents).
        $status = match ($type) {
            'PAYMENT_RECEIVED', 'PAYMENT_CONFIRMED' => ChargeStatus::Paid,
            'PAYMENT_OVERDUE' => ChargeStatus::Overdue,
            'PAYMENT_REFUNDED' => ChargeStatus::Refunded,
            'PAYMENT_DELETED' => ChargeStatus::Canceled,
            'PAYMENT_RESTORED' => self::mapStatus((string) ($payment['status'] ?? 'PENDING')),
            // Valor ou vencimento alterados: o status pode voltar de vencida para pendente.
            'PAYMENT_UPDATED' => self::mapStatus((string) ($payment['status'] ?? 'PENDING')),
            default => null,
        };

        return new WebhookEvent(
            id: (string) ($payload['id'] ?? ''),
            type: $type,
            chargeGatewayId: isset($payment['id']) ? (string) $payment['id'] : null,
            status: $status,
            payload: $payload,
            reopens: $type === 'PAYMENT_RESTORED',
            refundedCents: in_array($type, ['PAYMENT_PARTIALLY_REFUNDED', 'PAYMENT_REFUNDED'], true) ? self::refundedCents($payment) : null,
            detailsChanged: $type === 'PAYMENT_UPDATED',
        );
    }

    public function ping(): bool
    {
        $this->send('get', '/customers', ['limit' => 1]);

        return true;
    }

    public static function mapStatus(string $asaasStatus): ChargeStatus
    {
        // Status da API v3. Estorno pedido ou em andamento ainda é dinheiro recebido;
        // chargeback só existe em cartão, fora do escopo do MVP.
        return match ($asaasStatus) {
            'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'DUNNING_RECEIVED',
            'REFUND_REQUESTED', 'REFUND_IN_PROGRESS',
            'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL' => ChargeStatus::Paid,
            'OVERDUE', 'DUNNING_REQUESTED' => ChargeStatus::Overdue,
            'REFUNDED' => ChargeStatus::Refunded,
            default => ChargeStatus::Pending, // PENDING, AWAITING_RISK_ANALYSIS
        };
    }

    /** Soma dos estornos concluídos (status DONE) da lista `refunds` do pagamento. */
    private static function refundedCents(array $payment): ?int
    {
        if (! is_array($payment['refunds'] ?? null)) {
            return null;
        }

        return (int) round(collect($payment['refunds'])
            ->filter(fn ($r) => ($r['status'] ?? null) === 'DONE')
            ->sum(fn ($r) => (float) ($r['value'] ?? 0)) * 100);
    }

    /** Multa, juros e desconto no formato do POST /payments. */
    private static function feesPayload(?ChargeFees $fees): array
    {
        if ($fees === null || $fees->isEmpty()) {
            return [];
        }

        $payload = [];
        if ($fees->hasFine()) {
            $payload['fine'] = $fees->fineCents !== null
                ? ['value' => $fees->fineCents / 100, 'type' => 'FIXED']
                : ['value' => $fees->finePercent, 'type' => 'PERCENTAGE'];
        }
        if ($fees->hasInterest()) {
            $payload['interest'] = ['value' => $fees->interestPercent, 'type' => 'PERCENTAGE'];
        }
        if ($fees->hasDiscount()) {
            $payload['discount'] = $fees->discountCents !== null
                ? ['value' => $fees->discountCents / 100, 'dueDateLimitDays' => $fees->discountDays, 'type' => 'FIXED']
                : ['value' => $fees->discountPercent, 'dueDateLimitDays' => $fees->discountDays, 'type' => 'PERCENTAGE'];
        }

        return $payload;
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
            refundedCents: self::refundedCents($payment),
            description: $payment['description'] ?? null,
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
