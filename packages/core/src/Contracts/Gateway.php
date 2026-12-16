<?php

namespace Cobrancas\Core\Contracts;

use Cobrancas\Core\Data\ChargeData;
use Cobrancas\Core\Data\ChargeRequest;
use Cobrancas\Core\Data\CustomerData;
use Cobrancas\Core\Data\WebhookEvent;
use Illuminate\Http\Request;

interface Gateway
{
    /** Cria o cliente no gateway e devolve o id dele. */
    public function createCustomer(CustomerData $customer): string;

    public function createCharge(ChargeRequest $request): ChargeData;

    public function cancelCharge(string $gatewayId): void;

    /** Pede o estorno integral e devolve a cobrança como ficou (o estorno pode ficar pendente). */
    public function refund(string $gatewayId, ?int $amountCents = null): ChargeData;

    public function fetchCharge(string $gatewayId): ChargeData;

    /** Valida a autenticidade da chamada; falso = rejeitar com 401. */
    public function verifyWebhook(Request $request): bool;

    /** Traduz o corpo bruto para um evento neutro. */
    public function parseWebhook(array $payload): WebhookEvent;

    /** Chamada barata para testar credenciais. */
    public function ping(): bool;
}
