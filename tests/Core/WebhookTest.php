<?php

use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Events\ChargeOverdue;
use Cobrancas\Core\Events\ChargePaid;
use Cobrancas\Core\Events\ChargeRefunded;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Tests\Core\Aluno;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const HDR = ['asaas-access-token' => 'segredo-do-webhook'];

function pendingCharge(string $id = 'pay_080225913252', ChargeStatus $status = ChargeStatus::Pending): Charge
{
    $aluno = Aluno::create(['name' => 'Maria', 'email' => 'm@example.com', 'password' => 'x']);
    $customer = $aluno->billingCustomers()->create(['driver' => 'asaas', 'gateway_id' => 'cus_1', 'name' => 'Maria']);

    return $customer->charges()->create([
        'driver' => 'asaas', 'gateway_id' => $id, 'method' => 'pix', 'status' => $status, 'amount_cents' => 15000,
    ]);
}

it('rejeita webhook sem token ou com token errado', function () {
    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'))->assertUnauthorized();
    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), ['asaas-access-token' => 'errado'])
        ->assertUnauthorized();

    expect(WebhookCall::count())->toBe(0);
});

it('rejeita tudo quando o token do servidor não está configurado (falha fechada)', function () {
    config(['cobrancas.drivers.asaas.webhook_token' => null]);

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), ['asaas-access-token' => ''])
        ->assertUnauthorized();
});

it('devolve 404 para driver desconhecido', function () {
    $this->postJson('/cobrancas/webhook/xyz', [], HDR)->assertNotFound();
});

it('marca a cobrança como paga e dispara ChargePaid', function () {
    Event::fake([ChargePaid::class]);
    $charge = pendingCharge();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid)
        ->and($charge->fresh()->paid_at)->not->toBeNull();
    Event::assertDispatched(ChargePaid::class, 1);
    expect(WebhookCall::first()->status)->toBe('processed');
});

it('é idempotente: o mesmo evento duas vezes dispara um só ChargePaid', function () {
    Event::fake([ChargePaid::class]);
    pendingCharge();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), HDR)->assertOk();
    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), HDR)
        ->assertOk()->assertJson(['status' => 'duplicate']);

    Event::assertDispatched(ChargePaid::class, 1);
    expect(WebhookCall::count())->toBe(1);
});

it('evento atrasado não desfaz pagamento (overdue depois de paid)', function () {
    $charge = pendingCharge(status: ChargeStatus::Paid);
    Event::fake([ChargeOverdue::class]);

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_overdue'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid);
    Event::assertNotDispatched(ChargeOverdue::class);
});

it('estorno de cobrança paga dispara ChargeRefunded', function () {
    Event::fake([ChargeRefunded::class]);
    $charge = pendingCharge(status: ChargeStatus::Paid);

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_refunded'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Refunded)->and($charge->fresh()->refunded_at)->not->toBeNull();
    Event::assertDispatched(ChargeRefunded::class);
});

it('vencimento marca overdue e dispara evento', function () {
    Event::fake([ChargeOverdue::class]);
    $charge = pendingCharge();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_overdue'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Overdue);
    Event::assertDispatched(ChargeOverdue::class);
});

it('grava e ignora evento sem mudança de status ou de cobrança desconhecida', function () {
    $charge = pendingCharge();
    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_created'), HDR)->assertOk();

    $unknown = $this->fixture('webhook_payment_received');
    $unknown['id'] = 'evt_outro';
    $unknown['payment']['id'] = 'pay_desconhecido';
    $this->postJson('/cobrancas/webhook/asaas', $unknown, HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Pending)
        ->and(WebhookCall::pluck('status')->unique()->all())->toBe(['ignored']);
});

it('reprocessa um evento que falhou', function () {
    $charge = pendingCharge();
    $call = WebhookCall::create([
        'driver' => 'asaas', 'event_id' => 'evt_x', 'event_type' => 'PAYMENT_RECEIVED',
        'payload' => $this->fixture('webhook_payment_received'), 'status' => 'failed', 'error' => 'boom',
    ]);

    $call->process();

    expect($call->fresh()->status)->toBe('processed')->and($call->fresh()->error)->toBeNull()
        ->and($charge->fresh()->status)->toBe(ChargeStatus::Paid);
});

it('cobrancas:sync corrige cobrança cujo webhook se perdeu', function () {
    Http::fake(['*/payments/pay_080225913252' => Http::response(['id' => 'pay_080225913252', 'status' => 'RECEIVED', 'billingType' => 'PIX', 'value' => 150])]);
    $charge = pendingCharge();

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid);
});
