<?php

namespace Cobrancas\Core\Models;

use Cobrancas\Core\Charges\ChargeBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Customer extends Model
{
    protected $guarded = [];

    protected $hidden = ['document'];

    public function getTable(): string
    {
        return config('cobrancas.table_prefix', 'billing_').'customers';
    }

    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class, 'customer_id');
    }

    /** Permite cobrar direto um cliente já cadastrado no gateway: $customer->charge(15000)->pix(). */
    public function billingCustomer(?string $driver = null): static
    {
        if ($driver !== null && $driver !== $this->driver) {
            throw new \InvalidArgumentException("Cliente cadastrado no driver {$this->driver}, não em {$driver}.");
        }

        return $this;
    }

    public function billingAccount(): ?string
    {
        return $this->account;
    }

    public function charge(int $amountCents): ChargeBuilder
    {
        return (new ChargeBuilder($this, $amountCents))->driver($this->driver);
    }
}
