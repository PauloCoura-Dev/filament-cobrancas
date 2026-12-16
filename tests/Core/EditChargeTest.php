<?php

use Carbon\CarbonImmutable;
use Cobrancas\Core\Data\ChargeFees;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Events\ChargeUpdated;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Tests\Core\Aluno;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function cobrancaEmAberto(ChargeStatus $status = ChargeStatus::Pending, array $extra = []): Charge
{
    $aluno = Aluno::create(['name' => 'Maria', 'email' => 'm@example.com', 'password' => 'x']);
    $customer = $aluno->billingCustomers()->create(['driver' => 'asaas', 'gateway_id' => 'cus_1', 'name' => 'Maria']);

    return $customer->charges()->create([
        'driver' => 'asaas', 'gateway_id' => 'pay_0_w0emlmj8nyln97', 'method' => 'pix',
        'status' => $status, 'amount_cents' => 1500, 'due_date' => '2026-12-14',
        'description' => 'Teste', 'pix_payload' => 'pix-antigo', ...$extra,
    ]);
}

/** Respostas do Asaas a um PUT: o pagamento alterado e o Pix novo. */
function fakeEdicao(array $payment = []): void
{
    Http::fake([
        '*/pixQrCode' => Http::response(array_merge(test()->fixture('pix_qrcode'), ['payload' => 'pix-novo'])),
        '*/payments/*' => Http::response(array_merge(test()->fixture('payment_pix'), [
            'value' => 20, 'dueDate' => '2026-12-20', 'description' => 'Mensalidade de dezembro',
        ], $payment)),
    ]);
}

function putEnviado(): array
{
    $put = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'PUT');
    expect($put)->not->toBeNull();

    return $put[0]->data();
}

it('edita valor, vencimento e descrição no gateway e aqui', function () {
    Event::fake([ChargeUpdated::class]);
    fakeEdicao();
    $charge = cobrancaEmAberto();

    expect($charge->edit(2000, CarbonImmutable::parse('2026-12-20'), 'Mensalidade de dezembro'))->toBeTrue();

    $body = putEnviado();
    expect($body)->toMatchArray([
        'billingType' => 'PIX', 'value' => 20, 'dueDate' => '2026-12-20', 'description' => 'Mensalidade de dezembro',
    ]);

    $charge->refresh();
    expect($charge->amount_cents)->toBe(2000)
        ->and($charge->due_date->toDateString())->toBe('2026-12-20')
        ->and($charge->description)->toBe('Mensalidade de dezembro')
        ->and($charge->pix_payload)->toBe('pix-novo');

    Event::assertDispatched(ChargeUpdated::class, fn ($e) => in_array('amount_cents', $e->changed, true) && in_array('due_date', $e->changed, true));
});

it('o que não é passado segue igual no PUT, que o Asaas exige completo', function () {
    fakeEdicao(['value' => 15, 'dueDate' => '2026-12-20', 'description' => 'Teste']);
    $charge = cobrancaEmAberto();

    $charge->edit(dueDate: CarbonImmutable::parse('2026-12-20'));

    expect(putEnviado())->toMatchArray(['value' => 15, 'dueDate' => '2026-12-20', 'description' => 'Teste'])
        ->and($charge->fresh()->amount_cents)->toBe(1500);
});

it('mantém a multa e os juros combinados, e tirar todos manda zero', function () {
    fakeEdicao();
    $charge = cobrancaEmAberto(extra: ['fees' => ['fine_percent' => 2, 'interest_percent' => 1]]);

    $charge->edit(2000);
    expect(putEnviado())->toMatchArray([
        'fine' => ['value' => 2, 'type' => 'PERCENTAGE'],
        'interest' => ['value' => 1, 'type' => 'PERCENTAGE'],
        'discount' => ['value' => 0, 'dueDateLimitDays' => 0, 'type' => 'FIXED'],
    ]);

    Http::fake(); // zera o registro de chamadas
    fakeEdicao();
    $charge->edit(fees: new ChargeFees);
    expect(putEnviado()['fine'])->toBe(['value' => 0, 'type' => 'PERCENTAGE'])
        ->and($charge->fresh()->fees()->isEmpty())->toBeTrue();
});

it('vencida com vencimento novo volta a ficar pendente', function () {
    fakeEdicao(['status' => 'PENDING']);
    $charge = cobrancaEmAberto(ChargeStatus::Overdue);

    $charge->edit(dueDate: CarbonImmutable::parse('2026-12-20'));

    expect($charge->fresh()->status)->toBe(ChargeStatus::Pending);
});

it('recusa editar cobrança paga, cancelada ou estornada', function (ChargeStatus $status) {
    Http::fake();
    $charge = cobrancaEmAberto($status);

    expect(fn () => $charge->edit(2000))->toThrow(LogicException::class);
    Http::assertNothingSent();
})->with([ChargeStatus::Paid, ChargeStatus::Canceled, ChargeStatus::Refunded]);

it('recusa valor zero ou negativo', function () {
    Http::fake();

    expect(fn () => cobrancaEmAberto()->edit(0))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('PAYMENT_UPDATED busca a cobrança de novo, com o Pix novo', function () {
    Event::fake([ChargeUpdated::class]);
    fakeEdicao();
    $charge = cobrancaEmAberto();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_updated'), ['asaas-access-token' => 'segredo-do-webhook'])->assertOk();

    $charge->refresh();
    expect($charge->amount_cents)->toBe(2000)
        ->and($charge->due_date->toDateString())->toBe('2026-12-20')
        ->and($charge->pix_payload)->toBe('pix-novo')
        ->and(WebhookCall::sole()->status)->toBe('processed');

    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/pixQrCode'));
    Event::assertDispatched(ChargeUpdated::class);
});

it('PAYMENT_UPDATED de cobrança desconhecida fica como ignorado', function () {
    Http::fake();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_updated'), ['asaas-access-token' => 'segredo-do-webhook'])->assertOk();

    expect(WebhookCall::sole()->status)->toBe('ignored');
    Http::assertNothingSent();
});
