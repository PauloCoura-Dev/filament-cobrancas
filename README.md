# Filament Cobranças

Cobrança avulsa por **Pix** e **boleto** no Laravel, com painel **Filament**. MVP: gateway Asaas.

| Pacote | O que é |
|---|---|
| `packages/core` (`cobrancas/core`) | Contrato `Gateway`, driver Asaas, modelos, migração, webhook idempotente, eventos, `cobrancas:sync` |
| `packages/filament` (`cobrancas/filament`) | Plugin: recursos de Cobranças, Clientes e Webhooks, `CreateChargeAction`, página de configurações |

## Uso

```bash
php artisan vendor:publish --tag=cobrancas-migrations && php artisan migrate
```

```dotenv
ASAAS_ENV=sandbox
ASAAS_API_KEY=...
ASAAS_WEBHOOK_TOKEN=...   # o mesmo valor cadastrado no webhook do Asaas (header asaas-access-token)
```

```php
class Aluno extends Model { use \Cobrancas\Core\Concerns\Billable; }

$charge = $aluno->charge(15000)->description('Mensalidade')->pix();   // valor em centavos
$charge->pix_payload;   // copia e cola
$charge->pix_qr_code;   // PNG em base64
$aluno->charge(9990)->due(now()->addDays(5))->boleto()->boleto_line;
```

Webhook: `POST /cobrancas/webhook/asaas`. Escute `ChargePaid`, `ChargeOverdue`, `ChargeRefunded`, `ChargeCanceled` para liberar o produto.
Cada chamada é gravada bruta em `billing_webhook_calls` (índice único por evento) antes de processar. Um evento atrasado nunca desfaz um pagamento.
Rode `cobrancas:sync` agendado (ex.: de hora em hora) como rede de segurança.

Painel: `->plugin(\Cobrancas\Filament\CobrancasPlugin::make())`. As telas não trazem policies: proteja-as com as do seu app.

## Várias contas (SaaS multiempresa)

Por padrão há uma conta Asaas por app, vinda do `.env`. Quando cada cliente do seu SaaS
cobra na própria conta, diga a conta no model:

```php
class Aluno extends Model
{
    use Billable;

    public function billingAccount(): ?string
    {
        return (string) $this->empresa_id;
    }
}
```

As credenciais de cada conta vêm de um `CredentialsResolver`. O padrão lê
`cobrancas.accounts.{conta}.asaas` no config; para guardar no banco, implemente a interface:

```php
use Cobrancas\Core\Contracts\CredentialsResolver;

class EmpresaCredentials implements CredentialsResolver
{
    public function resolve(string $driver, ?string $account = null): array
    {
        if ($account === null) {
            return []; // conta única do .env
        }
        $empresa = Empresa::findOrFail($account);

        return ['api_key' => $empresa->asaas_api_key, 'webhook_token' => $empresa->asaas_webhook_token];
    }
}

// AppServiceProvider::register()
$this->app->bind(CredentialsResolver::class, EmpresaCredentials::class);
```

Guarde essas chaves com o cast `encrypted` do Laravel. O webhook de cada conta fica em
`/cobrancas/webhook/asaas/{conta}`, validado com o token dessa conta. Cobrança, cancelamento,
estorno e `cobrancas:sync` usam a conta em que a cobrança foi criada.

Ao atualizar o pacote, rode de novo `php artisan vendor:publish --tag=cobrancas-migrations`
e `php artisan migrate`: só as migrações novas são publicadas (a coluna `account` veio assim).

## Desenvolvimento

```bash
composer install && vendor/bin/pest
```

## Limitações do MVP
- Só Asaas. Sem assinaturas, Pix Automático nem régua (Pro).
- Fixtures em `tests/Fixtures/asaas`: parte capturada do sandbox (ver `tests/Fixtures/asaas/README.md`); `customer`, `pix_qrcode`, `PAYMENT_OVERDUE` e `PAYMENT_REFUNDED` ainda são escritas à mão.
- O evento `PixBlocked` (MED 2.0) não está implementado: o Asaas não tem mapeamento confirmado.
- “Reenviar link” virou “Abrir link de pagamento”: a API v3 do Asaas não tem endpoint para reenviar a notificação de uma cobrança (conferido no índice de docs.asaas.com em 11/12/2026). O reenvio é feito pelo painel do Asaas.
- Estorno é sempre integral. Estorno Pix ou boleto pode ficar pendente: a cobrança só vira Estornada quando o Asaas conclui (`PAYMENT_REFUNDED` ou `cobrancas:sync`). No sandbox, o estorno pendente é concluído por `POST /v3/sandbox/payment/{id}/refund/confirm`.
- A matriz do CI (PHP 8.3/8.4 × Laravel 12/13 × Filament 4/5) não foi executada; local só Laravel 13 + Filament 5.
