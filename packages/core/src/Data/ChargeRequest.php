<?php

namespace Cobrancas\Core\Data;

use Cobrancas\Core\Enums\BillingMethod;
use DateTimeInterface;

final readonly class ChargeRequest
{
    public function __construct(
        public string $gatewayCustomerId,
        public int $amountCents,
        public BillingMethod $method,
        public DateTimeInterface $dueDate,
        public ?string $description = null,
        public ?string $externalReference = null,
        public ?ChargeFees $fees = null,
    ) {}
}
