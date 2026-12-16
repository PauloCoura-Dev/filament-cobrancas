<?php

use Cobrancas\Core\Data\ChargeFees;
use Cobrancas\Tests\Core\Aluno;
use Illuminate\Support\Facades\Http;

function fakeBoleto(): void
{
    Http::fake([
        '*/customers' => Http::response(test()->fixture('customer')),
        '*/payments/*/identificationField' => Http::response(test()->fixture('boleto_line')),
        '*/payments' => fn () => Http::response(array_merge(test()->fixture('payment_boleto'), ['id' => 'pay_'.uniqid()])),
    ]);
}

function pagante(): Aluno
{
    return Aluno::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria Souza', 'password' => 'x', 'document' => '249.715.637-92']);
}

function enviadoAoAsaas(): array
{
    $payment = collect(Http::recorded())->last(fn ($pair) => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/payments'));

    return $payment[0]->data();
}

it('envia multa, juros e desconto ao Asaas e guarda na cobrança', function () {
    fakeBoleto();

    $charge = pagante()->charge(15000)->due(now()->addDays(10))
        ->fine(2)->interest(1)->discount(1000, days: 5)
        ->boleto();

    expect(enviadoAoAsaas())
        ->fine->toBe(['value' => 2.0, 'type' => 'PERCENTAGE'])
        ->interest->toBe(['value' => 1.0, 'type' => 'PERCENTAGE'])
        ->discount->toBe(['value' => 10, 'dueDateLimitDays' => 5, 'type' => 'FIXED']);

    expect($charge->fresh()->fees())
        ->finePercent->toBe(2.0)
        ->interestPercent->toBe(1.0)
        ->discountCents->toBe(1000)
        ->discountDays->toBe(5);
});

it('aceita multa fixa em centavos e desconto percentual', function () {
    fakeBoleto();

    pagante()->charge(15000)->fine(500, fixed: true)->discount(5, percent: true)->boleto();

    expect(enviadoAoAsaas())
        ->fine->toBe(['value' => 5, 'type' => 'FIXED'])
        ->discount->toBe(['value' => 5.0, 'dueDateLimitDays' => 0, 'type' => 'PERCENTAGE'])
        ->not->toHaveKey('interest');
});

it('sem nada configurado, não envia multa, juros nem desconto', function () {
    fakeBoleto();

    $charge = pagante()->charge(15000)->boleto();

    expect(enviadoAoAsaas())->not->toHaveKeys(['fine', 'interest', 'discount'])
        ->and($charge->fees)->toBeNull()
        ->and($charge->fees()->isEmpty())->toBeTrue();
});

it('usa os padrões do config, que podem ser sobrescritos ou tirados', function () {
    config(['cobrancas.fees.fine_percent' => '2', 'cobrancas.fees.interest_percent' => '1']);
    fakeBoleto();

    pagante()->charge(15000)->boleto();
    expect(enviadoAoAsaas())->fine->toBe(['value' => 2.0, 'type' => 'PERCENTAGE'])
        ->interest->toBe(['value' => 1.0, 'type' => 'PERCENTAGE']);

    fakeBoleto();
    pagante()->charge(15000)->fine(0)->boleto();
    expect(enviadoAoAsaas())->not->toHaveKey('fine')->toHaveKey('interest');

    fakeBoleto();
    pagante()->charge(15000)->withoutFees()->boleto();
    expect(enviadoAoAsaas())->not->toHaveKeys(['fine', 'interest']);
});

it('recusa valores negativos e combinações ambíguas', function () {
    expect(fn () => new ChargeFees(finePercent: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ChargeFees(finePercent: 2, fineCents: 500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ChargeFees(discountPercent: 5, discountCents: 500))->toThrow(InvalidArgumentException::class);
});
