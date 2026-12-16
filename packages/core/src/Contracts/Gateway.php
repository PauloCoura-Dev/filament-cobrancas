<?php

namespace Cobrancas\Core\Contracts;

use Cobrancas\Core\Data\ChargeData;
use Cobrancas\Core\Data\ChargeRequest;
use Cobrancas\Core\Data\ChargeUpdate;
use Cobrancas\Core\Data\CustomerData;
use Cobrancas\Core\Data\WebhookEvent;
use Illuminate\Http\Request;

interface Gateway
{
    /** Cria o cliente no gateway e devolve o id dele. */
    public function createCustomer(CustomerData $customer): string;

    public function createCharge(ChargeRequest $request): ChargeData;

    public function cancelCharge(string $gatewayId): void;

    /** Altera valor, vencimento, descrição e multa/juros/desconto de uma cobrança em aberto. */
    public function updateCharge(string $gatewayId, ChargeUpdate $update): ChargeData;

    /** Pede o estorno (integral, ou parcial com $amountCents) e devolve a cobrança como ficou; o estorno pode ficar pendente. */
    public function refund(string $gatewayId, ?int $amountCents = null): ChargeData;

    /** Com $withPaymentData, traz também o Pix copia e cola, o QR Code e a linha digitável. */
    public function fetchCharge(string $gatewayId, bool $withPaymentData = false): ChargeData;

    /** Valida a autenticidade da chamada; falso = rejeitar com 401. */
    public function verifyWebhook(Request $request): bool;

    /** Traduz o corpo bruto para um evento neutro. */
    public function parseWebhook(array $payload): WebhookEvent;

    /** Chamada barata para testar credenciais. */
    public function ping(): bool;
}
