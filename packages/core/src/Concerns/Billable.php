<?php

namespace Cobrancas\Core\Concerns;

use Cobrancas\Core\Charges\ChargeBuilder;
use Cobrancas\Core\Data\CustomerData;
use Cobrancas\Core\GatewayManager;
use Cobrancas\Core\Models\Customer;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Para models cobráveis (User, Aluno, Empresa...). Por padrão lê name, document e email;
 * sobrescreva billingName(), billingDocument() ou billingEmail() se os campos forem outros.
 */
trait Billable
{
    public function billingCustomers(): MorphMany
    {
        return $this->morphMany(Customer::class, 'billable');
    }

    public function billingName(): string
    {
        return (string) $this->name;
    }

    public function billingDocument(): string
    {
        return (string) ($this->document ?? $this->cpf_cnpj ?? '');
    }

    public function billingEmail(): ?string
    {
        return $this->email ?? null;
    }

    /** Cria no gateway (uma vez só) e devolve o cliente. */
    public function billingCustomer(?string $driver = null): Customer
    {
        $driver ??= config('cobrancas.default');

        $existing = $this->billingCustomers()->where('driver', $driver)->first();
        if ($existing) {
            return $existing;
        }

        $gatewayId = app(GatewayManager::class)->driver($driver)->createCustomer(new CustomerData(
            name: $this->billingName(),
            document: $this->billingDocument(),
            email: $this->billingEmail(),
            externalReference: static::class.':'.$this->getKey(),
        ));

        return $this->billingCustomers()->create([
            'driver' => $driver,
            'gateway_id' => $gatewayId,
            'name' => $this->billingName(),
            'document' => $this->billingDocument(),
            'email' => $this->billingEmail(),
        ]);
    }

    /** $user->charge(15000)->pix() — valor em centavos. */
    public function charge(int $amountCents): ChargeBuilder
    {
        return new ChargeBuilder($this, $amountCents);
    }
}
