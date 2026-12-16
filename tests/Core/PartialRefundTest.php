<?php

use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Events\ChargePartiallyRefunded;
use Cobrancas\Core\Events\ChargeRefunded;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Tests\Core\Aluno;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const TOKEN = ['asaas-access-token' => 'segredo-do-webhook'];

function cobrancaPaga(int $refunded = 0): Charge
{
    $aluno = Aluno::create(['name' => 'Maria', 'email' => 'm@example.com', 'password' => 'x']);
    $customer = $aluno->billingCustomers()->create(['driver' => 'asaas', 'gateway_id' => 'cus_1', 'name' => 'Maria']);

    return $customer->charges()->create([
        'driver' => 'asaas', 'gateway_id' => 'pay_0_w0emlmj8nyln97', 'method' => 'pix',
        'status' => ChargeStatus::Paid, 'amount_cents' => 15000, 'refunded_cents' => $refunded,
    ]);
}

/** Pagamento como o Asaas devolve, com a lista de estornos. */
function pagamentoComEstornos(string $status, array $refunds): array
{
    return array_merge(test()->fixture('payment_pix_refunded'), [
        'status' => $status,
        'refunds' => array_map(fn ($r) => ['dateCreated' => '2026-12-16 10:00:00', 'status' => $r[0], 'value' => $r[1]], $refunds),
    ]);
}

function webhookDeEstorno(string $event, array $refunds, string $status = 'RECEIVED'): array
{
    $payload = test()->fixture('webhook_payment_refunded');
    $payload['id'] = 'evt_'.uniqid();
    $payload['event'] = $event;
    $payload['payment'] = pagamentoComEstornos($status, $refunds);

    return $payload;
}

it('estorna parte do valor e a cobrança continua paga', function () {
    Event::fake([ChargePartiallyRefunded::class, ChargeRefunded::class]);
    Http::fake(['*/refund' => Http::response(pagamentoComEstornos('RECEIVED', [['DONE', 50]]))]);
    $charge = cobrancaPaga();

    expect($charge->refund(5000))->toBeTrue()
        ->and($charge->status)->toBe(ChargeStatus::Paid)
        ->and($charge->refunded_cents)->toBe(5000);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refund') && $r['value'] == 50);
    Event::assertDispatched(ChargePartiallyRefunded::class, fn ($e) => $e->refundedCents === 5000);
    Event::assertNotDispatched(ChargeRefunded::class);
});

it('estorno parcial pendente no gateway ainda não conta', function () {
    Event::fake([ChargePartiallyRefunded::class]);
    Http::fake(['*/refund' => Http::response(pagamentoComEstornos('RECEIVED', [['PENDING', 50]]))]);
    $charge = cobrancaPaga();

    expect($charge->refund(5000))->toBeFalse()->and($charge->refunded_cents)->toBe(0);
    Event::assertNotDispatched(ChargePartiallyRefunded::class);
});

it('recusa estorno maior que o valor ainda não devolvido', function () {
    Http::fake();
    $charge = cobrancaPaga(refunded: 10000);

    expect(fn () => $charge->refund(6000))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $charge->refund(0))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('o estorno do que falta depois de um parcial manda o valor e termina estornada', function () {
    Event::fake([ChargePartiallyRefunded::class, ChargeRefunded::class]);
    Http::fake(['*/refund' => Http::response(pagamentoComEstornos('REFUNDED', [['DONE', 50], ['DONE', 100]]))]);
    $charge = cobrancaPaga(refunded: 5000);

    expect($charge->refund(10000))->toBeTrue()
        ->and($charge->status)->toBe(ChargeStatus::Refunded)
        ->and($charge->refunded_cents)->toBe(15000);

    Http::assertSent(fn ($r) => $r['value'] == 100);
    Event::assertDispatched(ChargeRefunded::class);
    Event::assertNotDispatched(ChargePartiallyRefunded::class);
});

it('sem valor, continua sendo o estorno total de sempre', function () {
    Http::fake(['*/refund' => Http::response($this->fixture('payment_pix_refunded'))]);
    $charge = cobrancaPaga();

    expect($charge->refund())->toBeTrue()
        ->and($charge->status)->toBe(ChargeStatus::Refunded)
        ->and($charge->refunded_cents)->toBe(1500); // a fixture real devolveu R$ 15,00 de uma cobrança de R$ 15,00

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refund') && ! isset($r['value']));
});

it('PAYMENT_PARTIALLY_REFUNDED atualiza o valor devolvido sem mudar o status', function () {
    Event::fake([ChargePartiallyRefunded::class]);
    $charge = cobrancaPaga();

    $this->postJson('/cobrancas/webhook/asaas', webhookDeEstorno('PAYMENT_PARTIALLY_REFUNDED', [['DONE', 30]]), TOKEN)->assertOk();

    expect($charge->fresh())->status->toBe(ChargeStatus::Paid)->refunded_cents->toBe(3000)
        ->and(WebhookCall::sole()->status)->toBe('processed');
    Event::assertDispatched(ChargePartiallyRefunded::class);
});

it('um evento antigo, com total menor, não diminui o valor devolvido', function () {
    $charge = cobrancaPaga(refunded: 8000);

    $this->postJson('/cobrancas/webhook/asaas', webhookDeEstorno('PAYMENT_PARTIALLY_REFUNDED', [['DONE', 30]]), TOKEN)->assertOk();

    expect($charge->fresh()->refunded_cents)->toBe(8000);
});

it('o cobrancas:sync também traz estornos parciais perdidos', function () {
    Http::fake(['*/payments/*' => Http::response(pagamentoComEstornos('RECEIVED', [['DONE', 20], ['DONE', 10]]))]);
    $charge = cobrancaPaga();

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh())->refunded_cents->toBe(3000)->status->toBe(ChargeStatus::Paid);
});
