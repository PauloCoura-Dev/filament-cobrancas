# Cobranças para Filament

[![Packagist](https://img.shields.io/packagist/v/cobrancas/filament.svg)](https://packagist.org/packages/cobrancas/filament)
[![Testes](https://github.com/PauloCoura-Dev/filament-cobrancas/actions/workflows/tests.yml/badge.svg)](https://github.com/PauloCoura-Dev/filament-cobrancas/actions/workflows/tests.yml)
[![Licença MIT](https://img.shields.io/badge/licen%C3%A7a-MIT-blue.svg)](LICENSE)

Cobrança avulsa por **Pix** e **boleto** no Laravel, pelo **Asaas**, com webhook idempotente e painel pronto no **Filament**.

```php
$cliente->charge(15000)->due(now()->addDays(3))->pix(); // R$ 150,00
```

> **Beta (0.x).** O fluxo completo (criação, pagamento, cancelamento e estorno) foi validado no sandbox do Asaas, mas o pacote ainda não roda em produção. A API pode mudar até a 1.0. Use, teste e [conte o que falta](https://github.com/PauloCoura-Dev/filament-cobrancas/issues).

| Pacote | Para quê |
|---|---|
| [`cobrancas/core`](https://packagist.org/packages/cobrancas/core) | Qualquer app Laravel: driver Asaas, modelos, migrações, webhook, eventos e `cobrancas:sync` |
| [`cobrancas/filament`](https://packagist.org/packages/cobrancas/filament) | Plugin do Filament: telas de cobranças, clientes e webhooks, ação "Nova cobrança" e página de configurações. Instala o core junto |

**Requisitos:** PHP 8.3+, Laravel 12 ou 13 e, para o plugin, Filament 4 ou 5.

## Instalação

```bash
composer require cobrancas/filament   # ou só cobrancas/core, sem o painel
php artisan vendor:publish --tag=cobrancas-migrations
php artisan migrate
```

No `.env`:

```dotenv
ASAAS_ENV=sandbox            # production quando for para valer
ASAAS_API_KEY=...
ASAAS_WEBHOOK_TOKEN=...      # o mesmo token cadastrado no webhook do Asaas
```

Para mudar o prefixo das tabelas (`billing_`) ou a rota do webhook, publique a configuração com `php artisan vendor:publish --tag=cobrancas-config`.

## Cobrando

Qualquer model pode ser cliente:

```php
use Cobrancas\Core\Concerns\Billable;

class Aluno extends Model
{
    use Billable; // usa name, document (ou cpf_cnpj) e email; sobrescreva billingName(), billingDocument() e billingEmail() se precisar
}
```

```php
$charge = $aluno->charge(15000)->description('Mensalidade de março')->pix(); // valores em centavos
$charge->pix_payload;  // Pix copia e cola
$charge->pix_qr_code;  // QR Code em PNG (base64)

$charge = $aluno->charge(9990)->due(now()->addDays(5))->boleto();
$charge->boleto_line;  // linha digitável
$charge->invoice_url;  // página de pagamento do Asaas

// Só cobrança pendente ou vencida. O que não for passado fica como está.
$charge->edit(amountCents: 12000, dueDate: now()->addDays(10), description: 'Mensalidade de dezembro');

$charge->cancel();
$charge->refund();     // estorno integral
$charge->refund(5000); // estorno parcial de R$ 50,00 (Pix); a cobrança continua paga
```

O cliente é criado no Asaas na primeira cobrança e reaproveitado nas seguintes.

Ao editar, o Asaas gera de novo o Pix copia e cola, o QR Code e a linha digitável, e o pacote grava os novos. `edit()` também aceita `fees:` para trocar multa, juros e desconto; sem ele, os combinados na criação continuam valendo. Uma cobrança vencida com vencimento novo volta a ficar pendente.

### Multa, juros e desconto

```php
$aluno->charge(15000)
    ->due(now()->addDays(10))
    ->fine(2)                  // multa de 2% (ou ->fine(500, fixed: true) para R$ 5,00)
    ->interest(1)              // juros de 1% ao mês
    ->discount(1000, days: 5)  // R$ 10,00 de desconto até 5 dias antes do vencimento (ou ->discount(5, percent: true))
    ->boleto();
```

Para aplicar multa e juros em toda cobrança, use o `.env`:

```dotenv
COBRANCAS_FINE_PERCENT=2      # o CDC limita a multa a 2% em relação de consumo
COBRANCAS_INTEREST_PERCENT=1  # % ao mês
```

`->fine(0)` e `->interest(0)` tiram o padrão de uma cobrança, e `->withoutFees()` tira tudo. O modal "Nova cobrança" do painel traz esses campos já preenchidos com o padrão, e o detalhe da cobrança mostra o que foi combinado.

## Webhook

1. No Asaas, em **Integrações → Webhooks**, cadastre a URL `https://seu-app.com/cobrancas/webhook/asaas`, o mesmo token do `ASAAS_WEBHOOK_TOKEN` e os eventos de cobrança.
2. Ouça os eventos para liberar ou bloquear o seu produto:

```php
use Cobrancas\Core\Events\ChargePaid;

Event::listen(function (ChargePaid $event) {
    $event->charge->customer->billable->liberarAcesso();
});
```

Eventos: `ChargePaid`, `ChargeOverdue`, `ChargeRefunded`, `ChargePartiallyRefunded` (com o total já devolvido em `$event->refundedCents`), `ChargeCanceled` e `ChargeUpdated` (com as colunas alteradas em `$event->changed`).

Como o webhook é tratado:

- Cada chamada é gravada como chegou em `billing_webhook_calls`, com índice único por evento, antes de ser processada. Um evento repetido não é processado duas vezes, e um evento atrasado nunca desfaz um pagamento.
- Requisição sem o token certo recebe 401.
- Cobrança editada no painel do Asaas (`PAYMENT_UPDATED`) é buscada de novo, com o Pix e a linha digitável novos.
- Por padrão o processamento vai para a fila (`COBRANCAS_WEBHOOK_QUEUE=true`), então rode um worker.
- Agende o `cobrancas:sync`: ele confere no Asaas as cobranças em aberto e cobre um webhook que se perca.

```php
// routes/console.php
Schedule::command('cobrancas:sync')->hourly();
```

## Painel Filament

```php
// app/Providers/Filament/AdminPanelProvider.php
->plugin(\Cobrancas\Filament\CobrancasPlugin::make())
```

O plugin traz:

- **Cobranças:** filtros, link de pagamento, edição de valor, vencimento e descrição, cancelamento e estorno. O detalhe mostra o QR Code do Pix e se atualiza sozinho enquanto a cobrança está em aberto: quando o webhook chega, o status muda na tela sem recarregar.
- **Clientes:** com a ação "Nova cobrança".
- **Webhooks recebidos:** com reprocessamento.
- **Configurações:** mostra a chave mascarada e testa a conexão.

Para cobrar a partir de um recurso seu, use a mesma ação:

```php
use Cobrancas\Filament\Actions\CreateChargeAction;

// na tabela de um recurso cujo model usa Billable
->recordActions([CreateChargeAction::make()])
```

Os textos vêm em português e inglês.

### Controle de acesso

Cada tela e ação do plugin pergunta por uma *ability*:

| Ability | O que libera |
|---|---|
| `viewAny` | Ver as telas de cobranças, clientes e webhooks |
| `create` | A ação "Nova cobrança" |
| `edit` | Editar uma cobrança em aberto (método `update` na policy) |
| `cancel` | Cancelar uma cobrança |
| `refund` | Estornar uma cobrança |
| `reprocessWebhook` | Reprocessar um webhook |
| `settings` | A página de configurações |

O jeito mais simples de decidir é no próprio plugin:

```php
->plugin(
    CobrancasPlugin::make()
        ->authorize(fn (string $ability, $user, $record = null) => $user->is_admin)
)
```

A resposta é procurada nesta ordem, e a primeira que existir vale:

1. **Policy do model:** um método `viewAny`, `create`, `update`, `cancel` ou `refund` numa policy de `Charge`, ou `reprocess` numa policy de `WebhookCall`.
2. **`->authorize()` do plugin.**
3. **`Gate::define('cobrancas.refund', ...)`** e equivalentes.
4. **Padrão do pacote:** tudo liberado, **menos `edit`, `cancel`, `refund` e `settings`, que ficam bloqueadas fora do ambiente `local`**. Quem esquecer de configurar não deixa o estorno aberto para qualquer usuário do painel.

## Várias contas (SaaS multiempresa)

Por padrão há uma conta Asaas por app, configurada no `.env`. Quando cada cliente do seu SaaS cobra na própria conta, informe a conta no model:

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

As credenciais de cada conta vêm de um `CredentialsResolver`. O padrão lê `cobrancas.accounts.{conta}.asaas` no config. Para guardá-las no banco, implemente a interface:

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

Guarde essas chaves com o cast `encrypted` do Laravel. O webhook de cada conta fica em `/cobrancas/webhook/asaas/{conta}` e é validado com o token dessa conta. Cobrança, cancelamento, estorno e `cobrancas:sync` usam a conta em que a cobrança foi criada.

## Atualizando

Depois de `composer update`, rode de novo `php artisan vendor:publish --tag=cobrancas-migrations` e `php artisan migrate`. Só as migrações novas são publicadas.

### Da 0.1 para a 0.2

- Rode `php artisan vendor:publish --tag=cobrancas-migrations` e `php artisan migrate`: a 0.2 traz duas migrações novas (as colunas `fees` e `refunded_cents` em `billing_charges`).
- Quem implementou um driver próprio: `Gateway::refund()` ganhou o parâmetro `?int $amountCents = null`, `Gateway::fetchCharge()` ganhou `bool $withPaymentData = false`, e há um método novo, `updateCharge(string $gatewayId, ChargeUpdate $update): ChargeData`.
- As ações de editar, cancelar e estornar e a página de configurações passam a exigir autorização fora do ambiente `local`. Configure o `->authorize()` do plugin, uma policy ou o Gate, como explicado em [Controle de acesso](#controle-de-acesso).

O que mudou em cada versão está no [CHANGELOG](CHANGELOG.md).

## Limitações conhecidas

- O único gateway por enquanto é o Asaas. Não há assinatura recorrente, Pix Automático nem régua de cobrança.
- Estorno parcial vale para Pix (é o que o Asaas aceita); a soma dos estornos não passa do valor da cobrança. Todo estorno pode ficar pendente no Asaas: o valor devolvido (`refunded_cents`) só é atualizado, e a cobrança só vira "Estornada", quando o Asaas conclui. No sandbox, a conclusão é feita por `POST /v3/sandbox/payment/{id}/refund/confirm`.
- Não existe "reenviar cobrança": a API v3 do Asaas não tem esse endpoint. O painel mostra o link de pagamento, e o reenvio é feito pelo painel do Asaas.
- O bloqueio cautelar do Pix (MED) ainda não é tratado.

## Desenvolvimento

Este é o monorepo dos dois pacotes (`packages/core` e `packages/filament`). A cada push na `main` e a cada tag, o CI copia cada pasta para o repositório próprio do pacote ([cobrancas-core](https://github.com/PauloCoura-Dev/cobrancas-core) e [cobrancas-filament](https://github.com/PauloCoura-Dev/cobrancas-filament)), que são os repositórios lidos pelo Packagist. Issues e pull requests ficam aqui.

```bash
composer install
vendor/bin/pest
```

O CI roda os testes em PHP 8.3 e 8.4, Laravel 12 e 13 e Filament 4 e 5. As fixtures do Asaas ficam em `tests/Fixtures/asaas`. A maioria foi capturada do sandbox; as escritas à mão estão listadas no [README das fixtures](tests/Fixtures/asaas/README.md).

## Licença

MIT. Veja [LICENSE](LICENSE).
