<?php

use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\Customer;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Filament\Actions\CreateChargeAction;
use Cobrancas\Filament\Pages\Settings;
use Cobrancas\Filament\Resources\ChargeResource\Pages\ListCharges;
use Cobrancas\Filament\Resources\ChargeResource\Pages\ViewCharge;
use Cobrancas\Filament\Resources\CustomerResource\Pages\ListCustomers;
use Cobrancas\Filament\Resources\WebhookCallResource\Pages\ListWebhookCalls;
use Illuminate\Support\Facades\Http;
use Filament\Actions\Testing\TestAction;
use function Pest\Livewire\livewire;

function customer(): Customer
{
    return Customer::create(['driver' => 'asaas', 'gateway_id' => 'cus_000005401844', 'name' => 'Maria Souza', 'email' => 'maria@example.com']);
}

function charge(Customer $c, string $id = 'pay_1', ChargeStatus $s = ChargeStatus::Pending, string $method = 'pix'): Charge
{
    return $c->charges()->create([
        'driver' => 'asaas', 'gateway_id' => $id, 'method' => $method, 'status' => $s, 'amount_cents' => 15000,
        'due_date' => today()->addDays(2), 'pix_payload' => '000201abc', 'invoice_url' => 'https://sandbox.asaas.com/i/1',
    ]);
}

it('lista cobranças e filtra por status', function () {
    $c = customer();
    $pending = charge($c, 'pay_1');
    $paid = charge($c, 'pay_2', ChargeStatus::Paid);

    livewire(ListCharges::class)
        ->assertCanSeeTableRecords([$pending, $paid])
        ->filterTable('status', ['paid'])
        ->assertCanSeeTableRecords([$paid])
        ->assertCanNotSeeTableRecords([$pending]);
});

it('mostra valor formatado em reais', function () {
    charge(customer());

    livewire(ListCharges::class)->assertSee('R$ 150,00')->assertSee('Maria Souza');
});

it('abre o detalhe com Pix copia e cola', function () {
    $ch = charge(customer());

    livewire(ViewCharge::class, ['record' => $ch->getKey()])->assertSee('000201abc');
});

it('cancela cobrança pendente pelo painel', function () {
    Http::fake(['*' => Http::response(['deleted' => true])]);
    $ch = charge(customer());

    livewire(ListCharges::class)->callAction(TestAction::make('cancelCharge')->table($ch));

    expect($ch->fresh()->status)->toBe(ChargeStatus::Canceled);
    Http::assertSent(fn ($r) => $r->method() === 'DELETE');
});

it('esconde cancelar em paga e estornar em pendente', function () {
    $c = customer();
    $pending = charge($c, 'pay_1');
    $paid = charge($c, 'pay_2', ChargeStatus::Paid);

    livewire(ListCharges::class)
        ->assertActionHidden(TestAction::make('cancelCharge')->table($paid))
        ->assertActionHidden(TestAction::make('refundCharge')->table($pending))
        ->assertActionVisible(TestAction::make('refundCharge')->table($paid));
});

it('estorna cobrança paga pelo painel', function () {
    Http::fake(['*' => Http::response(array_merge($this->fixture('payment_pix_refunded'), ['id' => 'pay_2']))]);
    $ch = charge(customer(), 'pay_2', ChargeStatus::Paid);

    livewire(ListCharges::class)->callAction(TestAction::make('refundCharge')->table($ch));

    expect($ch->fresh()->status)->toBe(ChargeStatus::Refunded);
});

it('erro do gateway no cancelamento não altera o status', function () {
    Http::fake(['*' => Http::response(['errors' => [['description' => 'Não pode cancelar']]], 400)]);
    $ch = charge(customer());

    livewire(ListCharges::class)->callAction(TestAction::make('cancelCharge')->table($ch));

    expect($ch->fresh()->status)->toBe(ChargeStatus::Pending);
});

it('cria cobrança Pix pelo cabeçalho escolhendo o cliente', function () {
    Http::fake([
        '*/pixQrCode' => Http::response($this->fixture('pix_qrcode')),
        '*/payments' => Http::response($this->fixture('payment_pix')),
    ]);
    $c = customer();

    livewire(ListCharges::class)
        ->callAction('createCharge', ['customer_id' => $c->id, 'amount' => '150.00', 'method' => 'pix', 'due_date' => today()->addDay()->toDateString()])
        ->assertHasNoActionErrors();

    expect(Charge::first())->amount_cents->toBe(15000)->pix_payload->toStartWith('000201');
});

it('valida valor obrigatório na criação', function () {
    livewire(ListCharges::class)
        ->callAction('createCharge', ['customer_id' => customer()->id, 'amount' => null, 'method' => 'pix'])
        ->assertHasActionErrors(['amount' => 'required']);
});

it('lista clientes e oferece cobrança por linha', function () {
    $c = customer();

    livewire(ListCustomers::class)
        ->assertCanSeeTableRecords([$c])
        ->assertActionVisible(TestAction::make('createCharge')->table($c));
});

it('reprocessa webhook com falha pelo painel', function () {
    $c = customer();
    $ch = charge($c, 'pay_0_w0emlmj8nyln97');
    $call = WebhookCall::create([
        'driver' => 'asaas', 'event_id' => 'evt_1', 'event_type' => 'PAYMENT_RECEIVED',
        'payload' => $this->fixture('webhook_payment_received'), 'status' => 'failed', 'error' => 'boom',
    ]);

    livewire(ListWebhookCalls::class)
        ->assertCanSeeTableRecords([$call])
        ->callAction(TestAction::make('reprocess')->table($call));

    expect($call->fresh()->status)->toBe('processed')->and($ch->fresh()->status)->toBe(ChargeStatus::Paid);
});

it('página de configurações mascara a chave e testa conexão', function () {
    config(['cobrancas.drivers.asaas.api_key' => '$aact_secretaaaaaaaaaaaa1234']);
    Http::fake(['*/customers*' => Http::response(['data' => []])]);

    livewire(Settings::class)
        ->assertSee('1234')
        ->assertDontSee('secretaaaa')
        ->callAction('testConnection');

    Http::assertSent(fn ($r) => str_contains($r->url(), '/customers'));
});

it('registra as rotas do painel', function () {
    $this->get('/admin/charges')->assertOk();
    $this->get('/admin/cobrancas-configuracoes')->assertOk();
});

it('mostra o QR Code do Pix enquanto a cobrança está em aberto', function () {
    $ch = charge(customer());
    $ch->update(['pix_qr_code' => 'iVBORw0KGgoQR']);

    livewire(ViewCharge::class, ['record' => $ch->getKey()])
        ->assertSee('data:image/png;base64,iVBORw0KGgoQR', escape: false);

    $ch->update(['status' => ChargeStatus::Paid]);

    livewire(ViewCharge::class, ['record' => $ch->getKey()])
        ->assertDontSee('data:image/png;base64,iVBORw0KGgoQR', escape: false);
});

it('atualiza o detalhe sozinho até a cobrança ser paga', function () {
    $ch = charge(customer());

    $page = livewire(ViewCharge::class, ['record' => $ch->getKey()])
        ->assertSeeHtml('wire:poll.5s="refreshCharge"')
        ->assertSee(ChargeStatus::Pending->label());

    // o webhook marca como paga em outra requisição
    Charge::query()->whereKey($ch->getKey())->update(['status' => ChargeStatus::Paid->value, 'paid_at' => now()]);

    $page->call('refreshCharge')
        ->assertSee(ChargeStatus::Paid->label())
        ->assertDontSeeHtml('wire:poll');
});

it('mostra o status do webhook traduzido', function () {
    app()->setLocale('pt_BR');
    WebhookCall::create([
        'driver' => 'asaas', 'event_id' => 'evt_traduzido', 'event_type' => 'PAYMENT_RECEIVED', 'charge_gateway_id' => 'pay_1',
        'payload' => $this->fixture('webhook_payment_received'), 'status' => 'processed',
    ]);

    livewire(ListWebhookCalls::class)->assertSee('Processado');
});

it('cria cobrança com multa, juros e desconto pelo painel e mostra no detalhe', function () {
    app()->setLocale('pt_BR');
    Http::fake([
        '*/identificationField' => Http::response($this->fixture('boleto_line')),
        '*/payments' => Http::response($this->fixture('payment_boleto')),
    ]);
    $c = customer();

    livewire(ListCharges::class)
        ->callAction('createCharge', [
            'customer_id' => $c->id, 'amount' => '150.00', 'method' => 'boleto', 'due_date' => today()->addDays(10)->toDateString(),
            'fine_percent' => '2', 'interest_percent' => '1', 'discount' => '10.00', 'discount_days' => '5',
        ])
        ->assertHasNoActionErrors();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments') && $r->method() === 'POST'
        && $r['fine'] === ['value' => 2.0, 'type' => 'PERCENTAGE']
        && $r['interest'] === ['value' => 1.0, 'type' => 'PERCENTAGE']
        && $r['discount'] === ['value' => 10, 'dueDateLimitDays' => 5, 'type' => 'FIXED']);

    livewire(ViewCharge::class, ['record' => Charge::first()->getKey()])
        ->assertSee('Multa de 2% · Juros de 1% ao mês · Desconto de R$ 10,00 até 5 dias antes do vencimento');
});

it('o modal vem com multa e juros padrão do config', function () {
    config(['cobrancas.fees.fine_percent' => 2, 'cobrancas.fees.interest_percent' => 1]);

    livewire(ListCharges::class)
        ->mountAction('createCharge')
        ->assertActionDataSet(['fine_percent' => 2, 'interest_percent' => 1]);
});

it('estorna parte do valor pelo painel e mostra o valor devolvido', function () {
    app()->setLocale('pt_BR');
    Http::fake(['*/refund' => Http::response(array_merge($this->fixture('payment_pix_refunded'), [
        'id' => 'pay_2', 'status' => 'RECEIVED', 'refunds' => [['status' => 'DONE', 'value' => 40]],
    ]))]);
    $ch = charge(customer(), 'pay_2', ChargeStatus::Paid);

    livewire(ListCharges::class)
        ->callAction(TestAction::make('refundCharge')->table($ch), ['amount' => '40.00'])
        ->assertHasNoActionErrors()
        ->assertNotified('Estorno parcial solicitado');

    expect($ch->fresh())->status->toBe(ChargeStatus::Paid)->refunded_cents->toBe(4000);
    Http::assertSent(fn ($r) => $r['value'] == 40);

    livewire(ViewCharge::class, ['record' => $ch->getKey()])->assertSee('Valor devolvido')->assertSee('R$ 40,00');
});

it('não aceita estornar mais do que falta devolver', function () {
    Http::fake();
    $ch = charge(customer(), 'pay_2', ChargeStatus::Paid);
    $ch->update(['refunded_cents' => 10000]);

    livewire(ListCharges::class)
        ->callAction(TestAction::make('refundCharge')->table($ch), ['amount' => '60.00'])
        ->assertHasActionErrors(['amount' => 'max']);

    Http::assertNothingSent();
});

it('edita valor, vencimento e descrição de uma cobrança em aberto', function () {
    app()->setLocale('pt_BR');
    $due = today()->addDays(10)->toDateString();
    Http::fake([
        '*/pixQrCode' => Http::response(array_merge($this->fixture('pix_qrcode'), ['payload' => 'pix-novo'])),
        '*/payments/*' => Http::response(array_merge($this->fixture('payment_pix'), [
            'id' => 'pay_1', 'value' => 180, 'dueDate' => $due, 'description' => 'Mensalidade',
        ])),
    ]);
    $ch = charge(customer());

    livewire(ListCharges::class)
        ->mountAction(TestAction::make('editCharge')->table($ch))
        ->assertActionDataSet(['amount' => 150, 'description' => null]);

    livewire(ListCharges::class)
        ->callAction(TestAction::make('editCharge')->table($ch), ['amount' => '180.00', 'due_date' => $due, 'description' => 'Mensalidade'])
        ->assertHasNoActionErrors()
        ->assertNotified('Cobrança alterada');

    expect($ch->fresh())
        ->amount_cents->toBe(18000)
        ->description->toBe('Mensalidade')
        ->pix_payload->toBe('pix-novo');
    Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['value'] == 180 && $r['dueDate'] === $due);
});

it('editar só aparece para cobrança em aberto', function () {
    $c = customer();
    $pending = charge($c, 'pay_1');
    $paid = charge($c, 'pay_2', ChargeStatus::Paid);

    livewire(ListCharges::class)
        ->assertActionVisible(TestAction::make('editCharge')->table($pending))
        ->assertActionHidden(TestAction::make('editCharge')->table($paid));
});
