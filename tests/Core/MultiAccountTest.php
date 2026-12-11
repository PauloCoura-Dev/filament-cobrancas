<?php

use Cobrancas\Core\Contracts\CredentialsResolver;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\GatewayManager;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Tests\Core\Aluno;
use Cobrancas\Tests\Core\AlunoDaLoja;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['cobrancas.accounts.loja-a.asaas' => ['api_key' => 'chave_loja_a', 'webhook_token' => 'token-loja-a']]);
});

function fakeAsaas(): void
{
    Http::fake([
        '*/customers' => Http::response(test()->fixture('customer')),
        '*/pixQrCode' => Http::response(test()->fixture('pix_qrcode')),
        '*/payments' => Http::response(test()->fixture('payment_pix')),
        '*' => Http::response(['ok' => true]),
    ]);
}

it('cobra com a chave da conta do model e grava a conta no cliente e na cobrança', function () {
    fakeAsaas();

    $charge = AlunoDaLoja::create(['name' => 'Ana', 'email' => 'a@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    expect($charge->account)->toBe('loja-a')->and($charge->customer->account)->toBe('loja-a');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments') && $r->hasHeader('access_token', 'chave_loja_a'));
    Http::assertNotSent(fn ($r) => $r->hasHeader('access_token', 'test_key'));
});

it('sem conta continua usando a chave do config', function () {
    fakeAsaas();

    $charge = Aluno::create(['name' => 'Ana', 'email' => 'a@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    expect($charge->account)->toBeNull();
    Http::assertSent(fn ($r) => $r->hasHeader('access_token', 'test_key'));
});

it('cancelar usa a conta em que a cobrança foi criada', function () {
    fakeAsaas();
    $charge = AlunoDaLoja::create(['name' => 'Ana', 'email' => 'a@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    $charge->cancel();

    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->hasHeader('access_token', 'chave_loja_a'));
});

it('webhook da conta valida com o token dela e atualiza só a cobrança dessa conta', function () {
    fakeAsaas();
    $daLoja = AlunoDaLoja::create(['name' => 'Ana', 'email' => 'a@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    $url = '/cobrancas/webhook/asaas/loja-a';
    $this->postJson($url, $this->fixture('webhook_payment_received'), ['asaas-access-token' => 'segredo-do-webhook'])->assertUnauthorized();
    $this->postJson($url, $this->fixture('webhook_payment_received'), ['asaas-access-token' => 'token-loja-a'])->assertOk();

    expect($daLoja->fresh()->status)->toBe(ChargeStatus::Paid)
        ->and(WebhookCall::first()->account)->toBe('loja-a');
});

it('evento na URL sem conta não toca cobrança de outra conta com o mesmo id', function () {
    fakeAsaas();
    $daLoja = AlunoDaLoja::create(['name' => 'Ana', 'email' => 'a@example.com', 'password' => 'x', 'document' => '24971563792'])
        ->charge(1500)->pix();

    $this->postJson('/cobrancas/webhook/asaas', $this->fixture('webhook_payment_received'), ['asaas-access-token' => 'segredo-do-webhook'])
        ->assertOk();

    expect($daLoja->fresh()->status)->toBe(ChargeStatus::Pending)
        ->and(WebhookCall::first()->status)->toBe('ignored');
});

it('conta desconhecida no webhook devolve 404', function () {
    $this->postJson('/cobrancas/webhook/asaas/nao-existe', $this->fixture('webhook_payment_received'), ['asaas-access-token' => 'x'])
        ->assertNotFound();
});

it('aceita um resolver próprio (credenciais vindas do banco, por exemplo)', function () {
    app()->instance(CredentialsResolver::class, new class implements CredentialsResolver
    {
        public function resolve(string $driver, ?string $account = null): array
        {
            return $account === null ? [] : ['api_key' => "chave_do_banco_{$account}"];
        }
    });
    app(GatewayManager::class)->flush();
    Http::fake(['*' => Http::response(['data' => []])]);

    app(GatewayManager::class)->forAccount('empresa-42')->ping();

    Http::assertSent(fn ($r) => $r->hasHeader('access_token', 'chave_do_banco_empresa-42'));
});

it('a migração de conta pode ser revertida', function () {
    $m = require __DIR__.'/../../packages/core/database/migrations/add_account_to_billing_tables.php.stub';
    $m->down();
    expect(Illuminate\Support\Facades\Schema::hasColumn('billing_charges', 'account'))->toBeFalse();
    $m->up();
    expect(Illuminate\Support\Facades\Schema::hasColumn('billing_charges', 'account'))->toBeTrue();
});
