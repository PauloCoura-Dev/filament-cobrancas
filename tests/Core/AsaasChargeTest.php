<?php

use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Exceptions\GatewayException;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Tests\Core\Aluno;
use Illuminate\Support\Facades\Http;

function aluno(): Aluno
{
    return Aluno::create(['name' => 'Maria Souza', 'email' => 'maria@example.com', 'password' => 'x', 'document' => '249.715.637-92']);
}

it('cria cobrança Pix com QR e copia e cola, valor em centavos', function () {
    Http::fake([
        '*/customers' => Http::response($this->fixture('customer')),
        '*/payments/pay_0_w0emlmj8nyln97/pixQrCode' => Http::response($this->fixture('pix_qrcode')),
        '*/payments' => Http::response($this->fixture('payment_pix')),
    ]);

    $charge = aluno()->charge(1500)->description('Mensalidade')->pix();

    expect($charge->amount_cents)->toBe(1500)
        ->and($charge->method)->toBe(BillingMethod::Pix)
        ->and($charge->status)->toBe(ChargeStatus::Pending)
        ->and($charge->pix_payload)->toStartWith('000201')
        ->and($charge->pix_qr_code)->not->toBeEmpty();

    Http::assertSent(fn ($r) => $r->url() === 'https://api-sandbox.asaas.com/v3/payments'
        && $r->hasHeader('access_token', 'test_key')
        && $r['billingType'] === 'PIX'
        && $r['value'] == 15.0
        && $r['customer'] === 'cus_000005401844');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/customers') && $r['cpfCnpj'] === '24971563792');
});

it('cria cobrança de boleto com linha digitável e URL', function () {
    Http::fake([
        '*/customers' => Http::response($this->fixture('customer')),
        '*/payments/pay_0_w6aqw3imecx9nc/identificationField' => Http::response($this->fixture('boleto_line')),
        '*/payments' => Http::response($this->fixture('payment_boleto')),
    ]);

    $charge = aluno()->charge(2500)->boleto();

    expect($charge->method)->toBe(BillingMethod::Boleto)
        ->and($charge->boleto_url)->toContain('/b/pdf/')
        ->and($charge->boleto_line)->toBe('46191110000000000000014752721010616600000002500')
        ->and($charge->amount_cents)->toBe(2500);
});

it('reaproveita o cliente do gateway em cobranças seguintes', function () {
    Http::fake([
        '*/customers' => Http::response($this->fixture('customer')),
        '*/pixQrCode' => Http::response($this->fixture('pix_qrcode')),
        '*/payments' => Http::response($this->fixture('payment_pix')),
    ]);
    $aluno = aluno();
    $aluno->charge(1000)->pix();
    Charge::query()->delete(); // só para liberar a unique do gateway_id fixo
    $aluno->charge(2000)->pix();

    Http::assertSentCount(5); // 1 cliente + 2x (pagamento + QR)
});

it('rejeita valor zero ou negativo', function () {
    aluno()->charge(0);
})->throws(InvalidArgumentException::class);

it('traduz erro do Asaas em GatewayException legível', function () {
    Http::fake(['*' => Http::response(['errors' => [['description' => 'CPF/CNPJ inválido']]], 400)]);

    aluno()->charge(1000)->pix();
})->throws(GatewayException::class, 'CPF/CNPJ inválido');

it('falha claro sem chave de API', function () {
    config(['cobrancas.drivers.asaas.api_key' => null]);
    aluno()->charge(1000)->pix();
})->throws(GatewayException::class, 'ASAAS_API_KEY');

it('cancela e estorna chamando o gateway', function () {
    Http::fake([
        '*/refund' => Http::response(array_merge($this->fixture('payment_pix_refunded'), ['id' => 'pay_b'])),
        '*' => Http::response(['deleted' => true, 'id' => 'pay_a']),
    ]);
    $customer = aluno()->billingCustomers()->create(['driver' => 'asaas', 'gateway_id' => 'cus_1', 'name' => 'M']);
    $mk = fn (string $id, ChargeStatus $s) => $customer->charges()->create([
        'driver' => 'asaas', 'gateway_id' => $id, 'method' => 'pix', 'status' => $s, 'amount_cents' => 100,
    ]);

    $pending = $mk('pay_a', ChargeStatus::Pending);
    $paid = $mk('pay_b', ChargeStatus::Paid);

    expect($pending->cancel())->toBeTrue()->and($pending->fresh()->status)->toBe(ChargeStatus::Canceled)
        ->and($paid->refund())->toBeTrue()->and($paid->fresh()->status)->toBe(ChargeStatus::Refunded);

    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/payments/pay_a'));
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/payments/pay_b/refund'));
});
