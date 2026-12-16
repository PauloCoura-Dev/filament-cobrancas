<?php

namespace Cobrancas\Core\Models;

use Cobrancas\Core\Contracts\Gateway;
use Cobrancas\Core\Data\ChargeData;
use Cobrancas\Core\Data\ChargeFees;
use Cobrancas\Core\Data\ChargeUpdate;
use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Events\ChargeCanceled;
use Cobrancas\Core\Events\ChargeOverdue;
use Cobrancas\Core\Events\ChargePaid;
use Cobrancas\Core\Events\ChargePartiallyRefunded;
use Cobrancas\Core\Events\ChargeRefunded;
use Cobrancas\Core\Events\ChargeUpdated;
use Cobrancas\Core\GatewayManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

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
            'refunded_cents' => 'integer',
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
     * Estorna a cobrança: tudo, ou só $amountCents (estorno parcial, aceito pelo Asaas em Pix).
     * Devolve true quando o gateway já concluiu o estorno; um estorno pendente se completa
     * depois, pelo webhook ou pelo cobrancas:sync.
     */
    public function refund(?int $amountCents = null): bool
    {
        if ($amountCents !== null) {
            $available = $this->amount_cents - (int) $this->refunded_cents;
            if ($amountCents <= 0 || $amountCents > $available) {
                throw new InvalidArgumentException("O valor do estorno deve estar entre 1 e {$available} centavos.");
            }
            if ($amountCents === $this->amount_cents) {
                $amountCents = null; // o valor inteiro, sem estorno anterior: estorno total
            }
        }

        $data = $this->gateway()->refund($this->gateway_id, $amountCents);
        $before = (int) $this->refunded_cents;

        if ($data->refundedCents !== null) {
            $this->recordRefundedCents($data->refundedCents);
        }

        if ($data->status === ChargeStatus::Refunded) {
            return $this->transitionTo(ChargeStatus::Refunded);
        }

        return (int) $this->refunded_cents > $before;
    }

    /**
     * Registra o total já devolvido informado pelo gateway. Só aumenta (eventos podem chegar
     * fora de ordem) e avisa com ChargePartiallyRefunded enquanto não for o valor inteiro.
     */
    public function recordRefundedCents(int $total): bool
    {
        $total = min($total, $this->amount_cents);

        $changed = DB::transaction(function () use ($total) {
            $fresh = static::query()->lockForUpdate()->find($this->getKey());

            if ($total <= (int) $fresh->refunded_cents) {
                $this->setRawAttributes($fresh->getAttributes(), true);

                return false;
            }

            $fresh->refunded_cents = $total;
            $fresh->save();
            $this->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });

        if ($changed && $total < $this->amount_cents) {
            ChargePartiallyRefunded::dispatch($this, $total);
        }

        return $changed;
    }

    /**
     * Altera uma cobrança em aberto no gateway e aqui. O que não for passado fica como está;
     * $fees substitui multa, juros e desconto (passe new ChargeFees para tirar todos).
     * Devolve true se algo mudou localmente.
     */
    public function edit(
        ?int $amountCents = null,
        ?DateTimeInterface $dueDate = null,
        ?string $description = null,
        ?ChargeFees $fees = null,
    ): bool {
        if (! $this->status->isOpen()) {
            throw new LogicException('Só dá para editar cobrança pendente ou vencida.');
        }
        if ($amountCents !== null && $amountCents <= 0) {
            throw new InvalidArgumentException('O valor da cobrança deve ser maior que zero.');
        }

        $fees ??= $this->fees();

        $data = $this->gateway()->updateCharge($this->gateway_id, new ChargeUpdate(
            amountCents: $amountCents ?? $this->amount_cents,
            method: $this->method,
            dueDate: $dueDate ?? $this->due_date,
            description: $description ?? $this->description,
            fees: $fees->isEmpty() ? null : $fees,
        ));

        $changed = $this->applyDetails($data, ['fees' => $fees->toArray()]);

        return $this->transitionTo($data->status) || $changed;
    }

    /**
     * Busca de novo valor, vencimento, descrição e dados de pagamento no gateway; usado quando
     * chega PAYMENT_UPDATED (a cobrança foi editada fora daqui, no painel do Asaas por exemplo).
     */
    public function refreshDetailsFromGateway(): bool
    {
        $data = $this->gateway()->fetchCharge($this->gateway_id, withPaymentData: true);

        $changed = $this->applyDetails($data);

        return $this->transitionTo($data->status) || $changed;
    }

    /** Grava o que o gateway devolveu e avisa com ChargeUpdated as colunas que mudaram. */
    private function applyDetails(ChargeData $data, array $extra = []): bool
    {
        $this->fill(array_filter([
            'amount_cents' => $data->amountCents ?: null,
            'due_date' => $data->dueDate,
            'description' => $data->description,
            'invoice_url' => $data->invoiceUrl,
            'boleto_url' => $data->boletoUrl,
            'boleto_line' => $data->boletoLine,
            'pix_payload' => $data->pixPayload,
            'pix_qr_code' => $data->pixQrCode,
        ], fn ($v) => $v !== null) + $extra);

        $changed = array_keys($this->getDirty());
        if ($changed === []) {
            return false;
        }

        $this->save();
        ChargeUpdated::dispatch($this, $changed);

        return true;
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

        $refunds = $data->refundedCents !== null && $this->recordRefundedCents($data->refundedCents);

        return $this->transitionTo($data->status) || $refunds;
    }
}
