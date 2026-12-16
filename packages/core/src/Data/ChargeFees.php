<?php

namespace Cobrancas\Core\Data;

use InvalidArgumentException;

/**
 * Multa, juros e desconto de uma cobrança.
 * Valores fixos em centavos; percentuais como número (2 = 2%). Juros são ao mês.
 */
final readonly class ChargeFees
{
    public function __construct(
        public ?float $finePercent = null,
        public ?int $fineCents = null,
        public ?float $interestPercent = null,
        public ?int $discountCents = null,
        public ?float $discountPercent = null,
        public int $discountDays = 0,
    ) {
        foreach (['finePercent', 'fineCents', 'interestPercent', 'discountCents', 'discountPercent', 'discountDays'] as $field) {
            if ($this->{$field} !== null && $this->{$field} < 0) {
                throw new InvalidArgumentException("Multa, juros e desconto não podem ser negativos ({$field}).");
            }
        }
        if ($this->finePercent !== null && $this->fineCents !== null) {
            throw new InvalidArgumentException('Use multa percentual ou fixa, não as duas.');
        }
        if ($this->discountPercent !== null && $this->discountCents !== null) {
            throw new InvalidArgumentException('Use desconto percentual ou fixo, não os dois.');
        }
    }

    public function hasFine(): bool
    {
        return ($this->finePercent ?? 0) > 0 || ($this->fineCents ?? 0) > 0;
    }

    public function hasInterest(): bool
    {
        return ($this->interestPercent ?? 0) > 0;
    }

    public function hasDiscount(): bool
    {
        return ($this->discountPercent ?? 0) > 0 || ($this->discountCents ?? 0) > 0;
    }

    public function isEmpty(): bool
    {
        return ! $this->hasFine() && ! $this->hasInterest() && ! $this->hasDiscount();
    }

    /** @return array<string, int|float>|null */
    public function toArray(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        return array_filter([
            'fine_percent' => $this->hasFine() ? $this->finePercent : null,
            'fine_cents' => $this->hasFine() ? $this->fineCents : null,
            'interest_percent' => $this->hasInterest() ? $this->interestPercent : null,
            'discount_percent' => $this->hasDiscount() ? $this->discountPercent : null,
            'discount_cents' => $this->hasDiscount() ? $this->discountCents : null,
            'discount_days' => $this->hasDiscount() ? $this->discountDays : null,
        ], fn ($v) => $v !== null);
    }

    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $float = fn (string $k) => isset($data[$k]) ? (float) $data[$k] : null;
        $int = fn (string $k) => isset($data[$k]) ? (int) $data[$k] : null;

        return new self(
            finePercent: $float('fine_percent'),
            fineCents: $int('fine_cents'),
            interestPercent: $float('interest_percent'),
            discountCents: $int('discount_cents'),
            discountPercent: $float('discount_percent'),
            discountDays: $int('discount_days') ?? 0,
        );
    }

    /** Padrões do config/cobrancas.php (multa e juros percentuais). */
    public static function defaults(): self
    {
        $num = fn ($v) => is_numeric($v) && (float) $v > 0 ? (float) $v : null;

        return new self(
            finePercent: $num(config('cobrancas.fees.fine_percent')),
            interestPercent: $num(config('cobrancas.fees.interest_percent')),
        );
    }

    public function with(array $changes): self
    {
        return self::fromArray(array_merge([
            'fine_percent' => $this->finePercent, 'fine_cents' => $this->fineCents,
            'interest_percent' => $this->interestPercent,
            'discount_percent' => $this->discountPercent, 'discount_cents' => $this->discountCents,
            'discount_days' => $this->discountDays,
        ], $changes));
    }
}
