<?php

namespace Cobrancas\Core\Charges;

use Cobrancas\Core\Data\ChargeRequest;
use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\GatewayManager;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class ChargeBuilder
{
    private ?DateTimeInterface $due = null;

    private ?string $description = null;

    private ?string $reference = null;

    private ?string $driver = null;

    public function __construct(private readonly Model $billable, private readonly int $amountCents)
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('O valor da cobrança deve ser positivo, em centavos.');
        }
    }

    public function due(DateTimeInterface $date): static
    {
        $this->due = $date;

        return $this;
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    public function reference(string $reference): static
    {
        $this->reference = $reference;

        return $this;
    }

    public function driver(string $driver): static
    {
        $this->driver = $driver;

        return $this;
    }

    public function pix(): Charge
    {
        return $this->create(BillingMethod::Pix);
    }

    public function boleto(): Charge
    {
        return $this->create(BillingMethod::Boleto);
    }

    public function create(BillingMethod $method): Charge
    {
        $driver = $this->driver ?? config('cobrancas.default');
        $customer = $this->billable->billingCustomer($driver);

        $account = $customer->account;

        $data = app(GatewayManager::class)->forAccount($account, $driver)->createCharge(new ChargeRequest(
            gatewayCustomerId: $customer->gateway_id,
            amountCents: $this->amountCents,
            method: $method,
            dueDate: $this->due ?? now()->addDays(3),
            description: $this->description,
            externalReference: $this->reference,
        ));

        $charge = $customer->charges()->create([
            'driver' => $driver,
            'account' => $account,
            'gateway_id' => $data->gatewayId,
            'method' => $data->method,
            'status' => $data->status,
            'amount_cents' => $this->amountCents,
            'due_date' => $data->dueDate,
            'description' => $this->description,
            'external_reference' => $this->reference,
            'invoice_url' => $data->invoiceUrl,
            'boleto_url' => $data->boletoUrl,
            'boleto_line' => $data->boletoLine,
            'pix_payload' => $data->pixPayload,
            'pix_qr_code' => $data->pixQrCode,
        ]);

        // Um webhook pode chegar antes de a cobrança ser gravada (pagamento instantâneo
        // ou PAYMENT_CREATED). Esses eventos ficaram "ignored": aplica agora.
        WebhookCall::query()
            ->where('driver', $driver)
            ->where('charge_gateway_id', $charge->gateway_id)
            ->when($account === null, fn ($q) => $q->whereNull('account'), fn ($q) => $q->where('account', $account))
            ->where('status', 'ignored')
            ->orderBy('id')
            ->each(fn (WebhookCall $call) => $call->process());

        return $charge->refresh();
    }
}
