<?php

namespace Cobrancas\Core\Enums;

enum ChargeStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Canceled = 'canceled';
    case Refunded = 'refunded';
    case Blocked = 'blocked';

    public function label(): string
    {
        return __('cobrancas::status.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Paid => 'success',
            self::Overdue => 'danger',
            self::Canceled => 'gray',
            self::Refunded => 'info',
            self::Blocked => 'danger',
        };
    }

    /** Estados dos quais o status não sai mais por webhook (exceto estorno de pago). */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        return match ($this) {
            self::Pending, self::Overdue, self::Blocked => true,
            self::Paid => $next === self::Refunded,
            self::Canceled, self::Refunded => false,
        };
    }

    /** Cobrança que ainda pode ser paga. */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Overdue;
    }
}
