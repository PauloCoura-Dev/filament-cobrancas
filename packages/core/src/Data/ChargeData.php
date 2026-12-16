<?php

namespace Cobrancas\Core\Data;

use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use DateTimeInterface;

final readonly class ChargeData
{
    public function __construct(
        public string $gatewayId,
        public ChargeStatus $status,
        public BillingMethod $method,
        public int $amountCents,
        public ?DateTimeInterface $dueDate = null,
        public ?string $invoiceUrl = null,
        public ?string $boletoUrl = null,
        public ?string $boletoLine = null,
        public ?string $pixPayload = null,
        public ?string $pixQrCode = null, // PNG em base64
        public array $raw = [],
        public ?int $refundedCents = null, // soma dos estornos concluídos; null se o gateway não informou
        public ?string $description = null,
    ) {}
}
