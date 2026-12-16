<?php

namespace Cobrancas\Core\Models;

use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Data\ChargeFees;
use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Events\ChargeCanceled;
use Cobrancas\Core\Events\ChargeOverdue;
use Cobrancas\Core\Events\ChargePaid;
use Cobrancas\Core\Events\ChargeRefunded;
use Cobrancas\Core\GatewayManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Charge extends Model
{
    protected $guarded = [];

    protected $hidden = ['pix_qr_code'];

    protected function casts(): array
    {
        return [
            'status' => ChargeStatus::class,
            'method' => BillingMethod::class,
            'amount_cents' => 'integer',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'canceled_at' => 'datetime',
            'refunded_at' => 'datetime',
            'fees' => 'array',
        ];
    }

    public function getTable(): string
    {
        return config('cobrancas.table_prefix', 'billing_').'charges';
    }

    /** Multa, juros e desconto combinados na criação. */
    public function fees(): ChargeFees
    {
        return ChargeFees::fromArray($this->getAttribute('fees'));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** Valor em reais, só para exibição. */
    public function amountFormatted(): string
    {
        return 'R$ '.number_format($this->amount_cents / 100, 2, ',', '.');
    }

    /**
     * Aplica um novo status respeitando as transições permitidas (um webhook
     * atrasado nunca "desfaz" um pagamento). Devolve true se mudou algo.
     */
    public function transitionTo(ChargeStatus $next): bool
    {
        $changed = DB::transaction(function () use ($next) {
            $fresh = static::query()->lockForUpdate()->find($this->getKey());

            if (! $fresh->status->canTransitionTo($next)) {
                $this->setRawAttributes($fresh->getAttributes(), true);

                return false;
            }

            $fresh->status = $next;
            match ($next) {
                ChargeStatus::Paid => $fresh->paid_at ??= now(),
                ChargeStatus::Canceled => $fresh->canceled_at ??= now(),
                ChargeStatus::Refunded => $fresh->refunded_at ??= now(),
                default => null,
            };
            $fresh->save();
            $this->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });

        if ($changed) {
            match ($next) {
                ChargeStatus::Paid => ChargePaid::dispatch($this),
                ChargeStatus::Overdue => ChargeOverdue::dispatch($this),
                ChargeStatus::Refunded => ChargeRefunded::dispatch($this),
                ChargeStatus::Canceled => ChargeCanceled::dispatch($this),
                default => null,
            };
        }

        return $changed;
    }

    /** O driver desta cobrança, com as credenciais da conta em que ela foi criada. */
    public function gateway(): Gateway
    {
        return app(GatewayManager::class)->forAccount($this->account, $this->driver);
    }

    public function cancel(): bool
    {
        $this->gateway()->cancelCharge($this->gateway_id);

        return $this->transitionTo(ChargeStatus::Canceled);
    }

    /**
     * Pede o estorno integral. Só marca Estornada se o gateway já concluiu; se ficou
     * pendente, continua Paga até chegar PAYMENT_REFUNDED (ou o cobrancas:sync ver).
     * Devolve true se o status mudou agora.
     */
    public function refund(): bool
    {
        $data = $this->gateway()->refund($this->gateway_id);

        return $data->status === ChargeStatus::Refunded && $this->transitionTo(ChargeStatus::Refunded);
    }

    /** Cobrança removida e depois restaurada no gateway volta a ficar em aberto. */
    public function reopen(ChargeStatus $next): bool
    {
        if ($this->status !== ChargeStatus::Canceled || ! in_array($next, [ChargeStatus::Pending, ChargeStatus::Overdue], true)) {
            return $this->transitionTo($next);
        }

        $this->forceFill(['status' => $next, 'canceled_at' => null])->save();

        return true;
    }

    /** Consulta o gateway e corrige o status (rede de segurança para webhook perdido). */
    public function syncFromGateway(): bool
    {
        $data = $this->gateway()->fetchCharge($this->gateway_id);

        return $this->transitionTo($data->status);
    }
}
