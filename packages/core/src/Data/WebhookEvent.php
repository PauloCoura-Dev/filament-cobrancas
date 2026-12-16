<?php

namespace Cobrancas\Core\Data;

use Cobrancas\Core\Enums\ChargeStatus;

final readonly class WebhookEvent
{
    public function __construct(
        public string $id,        // id único do evento no gateway (idempotência)
        public string $type,      // ex.: PAYMENT_RECEIVED
        public ?string $chargeGatewayId,
        public ?ChargeStatus $status, // status resultante, null se o evento não muda status
        public array $payload,
        public bool $reopens = false, // cobrança removida e restaurada no gateway
        public ?int $refundedCents = null, // total já estornado, quando o evento informa
        public bool $detailsChanged = false, // valor, vencimento ou descrição mudaram no gateway
    ) {}
}
