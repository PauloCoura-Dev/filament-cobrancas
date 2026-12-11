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

function pendingCharge(string $id = 'pay_0_w0emlmj8nyln97', ChargeStatus $status = ChargeStatus::Pending): Charge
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
    $charge = pendingCharge('pay_0_7fngs5tp3p0v9d', ChargeStatus::Paid);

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
    Http::fake(['*/payments/pay_0_w0emlmj8nyln97' => Http::response(['id' => 'pay_0_w0emlmj8nyln97', 'status' => 'RECEIVED', 'billingType' => 'PIX', 'value' => 15])]);
    $charge = pendingCharge();

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid);
});

it('PAYMENT_DELETED real do Asaas cancela a cobrança (status vem PENDING com deleted=true)', function () {
    $charge = pendingCharge('pay_0_w6aqw3imecx9nc');

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_deleted'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Canceled)->and($charge->fresh()->canceled_at)->not->toBeNull();
});

it('aceita o id real do evento, com "&" e sufixo numérico, e grava o payload completo', function () {
    pendingCharge();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), HDR)->assertOk();

    $call = WebhookCall::first();
    expect($call->event_id)->toBe('evt_d26e303b238e509335ac9ba210e51b0f&28567992')
        ->and($call->payload['payment']['netValue'])->toBe(14.01);
});

it('cobrancas:sync cancela cobrança apagada no Asaas fora do app', function () {
    Http::fake(['*/payments/pay_0_w6aqw3imecx9nc' => Http::response($this->fixture('payment_boleto_deleted'))]);
    $charge = pendingCharge('pay_0_w6aqw3imecx9nc');

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Canceled);
});

it('consulta de cobrança estornada devolve Refunded e valor em centavos', function () {
    Http::fake(['*/payments/pay_0_w0emlmj8nyln97' => Http::response($this->fixture('payment_pix_refunded'))]);

    $data = app(Cobrancas\Core\GatewayManager::class)->driver('asaas')->fetchCharge('pay_0_w0emlmj8nyln97');

    expect($data->status)->toBe(ChargeStatus::Refunded)->and($data->amountCents)->toBe(1500);
});

it('webhook que chega antes da cobrança ser gravada é aplicado quando ela é criada', function () {
    Event::fake([ChargePaid::class]);
    // O pagamento chega primeiro: a cobrança ainda não existe localmente.
    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), HDR)->assertOk();
    expect(WebhookCall::first())->status->toBe('ignored')->error->toContain('não encontrada');

    Http::fake([
        '*/customers' => Http::response($this->fixture('customer')),
        '*/pixQrCode' => Http::response($this->fixture('pix_qrcode')),
        '*/payments' => Http::response($this->fixture('payment_pix')),
    ]);
    $charge = Aluno::create(['name' => 'Maria', 'email' => 'm@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    expect($charge->status)->toBe(ChargeStatus::Paid)
        ->and(WebhookCall::first()->status)->toBe('processed');
    Event::assertDispatched(ChargePaid::class, 1);
});

it('cobrancas:sync detecta estorno feito direto no Asaas em cobrança paga', function () {
    Event::fake([ChargeRefunded::class]);
    Http::fake(['*/payments/pay_0_w0emlmj8nyln97' => Http::response($this->fixture('payment_pix_refunded'))]);
    $charge = pendingCharge(status: ChargeStatus::Paid);

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Refunded);
    Event::assertDispatched(ChargeRefunded::class, 1);
});

it('estorno pendente no gateway mantém Paga até chegar PAYMENT_REFUNDED', function () {
    Event::fake([ChargeRefunded::class]);
    $pendente = array_merge($this->fixture('payment_pix_refunded'), ['id' => 'pay_0_7fngs5tp3p0v9d', 'status' => 'REFUND_REQUESTED']);
    $pendente['refunds'][0]['status'] = 'PENDING';
    Http::fake(['*/payments/pay_0_7fngs5tp3p0v9d/refund' => Http::response($pendente)]);
    $charge = pendingCharge('pay_0_7fngs5tp3p0v9d', ChargeStatus::Paid);

    expect($charge->refund())->toBeFalse()->and($charge->fresh()->status)->toBe(ChargeStatus::Paid);
    Event::assertNotDispatched(ChargeRefunded::class);

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_refunded'), HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Refunded);
    Event::assertDispatched(ChargeRefunded::class, 1);
});

it('estorno negado (PAYMENT_REFUND_DENIED) não mexe na cobrança paga', function () {
    $charge = pendingCharge('pay_0_7fngs5tp3p0v9d', ChargeStatus::Paid);
    $evento = $this->fixture('webhook_payment_refunded');
    $evento['id'] = 'evt_negado';
    $evento['event'] = 'PAYMENT_REFUND_DENIED';
    $evento['payment']['status'] = 'RECEIVED';

    $this->postJson('/cobrancas/webhook/asaas', $evento, HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid)
        ->and(WebhookCall::first()->status)->toBe('ignored');
});

it('PAYMENT_RESTORED reabre cobrança removida; evento atrasado comum não reabre', function () {
    $charge = pendingCharge('pay_0_w6aqw3imecx9nc', ChargeStatus::Canceled);
    $atrasado = $this->fixture('webhook_payment_overdue');
    $atrasado['payment']['id'] = 'pay_0_w6aqw3imecx9nc';
    $this->postJson('/cobrancas/webhook/asaas', $atrasado, HDR)->assertOk();
    expect($charge->fresh()->status)->toBe(ChargeStatus::Canceled);

    $restaurada = $this->fixture('webhook_payment_created');
    $restaurada['id'] = 'evt_restored';
    $restaurada['event'] = 'PAYMENT_RESTORED';
    $this->postJson('/cobrancas/webhook/asaas', $restaurada, HDR)->assertOk();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Pending)->and($charge->fresh()->canceled_at)->toBeNull();
});

it('status intermediários do Asaas não rebaixam cobrança paga no sync', function (string $status) {
    Http::fake(['*/payments/pay_0_w0emlmj8nyln97' => Http::response(array_merge($this->fixture('payment_pix_refunded'), ['status' => $status]))]);
    $charge = pendingCharge(status: ChargeStatus::Paid);

    $this->artisan('cobrancas:sync')->assertSuccessful();

    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid);
})->with(['REFUND_REQUESTED', 'REFUND_IN_PROGRESS', 'RECEIVED', 'CONFIRMED']);
