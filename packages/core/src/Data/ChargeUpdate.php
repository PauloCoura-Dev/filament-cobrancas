<?php

namespace Cobrancas\Core\Data;

use Cobrancas\Core\Enums\BillingMethod;
use DateTimeInterface;

/** Novo estado de uma cobrança em aberto: o gateway recebe todos os campos, mudados ou não. */
final readonly class ChargeUpdate
{
    public function __construct(
        public int $amountCents,
        public BillingMethod $method,
        public DateTimeInterface $dueDate,
        public ?string $description = null,
        public ?ChargeFees $fees = null,
    ) {}
}
