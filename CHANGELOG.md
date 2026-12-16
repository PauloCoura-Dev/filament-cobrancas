# Changelog

Mudanças relevantes dos pacotes `cobrancas/core` e `cobrancas/filament`, que saem sempre com a mesma versão.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/). Enquanto o pacote estiver na série 0.x, uma versão menor (0.1 → 0.2) pode ter mudanças incompatíveis, sempre explicadas aqui e no README.

## [Não lançado]

### Adicionado
- Controle de acesso no plugin (#4): as abilities `viewAny`, `create`, `edit`, `cancel`, `refund`, `reprocessWebhook` e `settings`, decididas pela policy do model, por `CobrancasPlugin::make()->authorize(...)` ou pelo Gate (`cobrancas.<ability>`).

- Multa, juros e desconto na cobrança (#1): `->fine()`, `->interest()`, `->discount()` e `->withoutFees()` no `ChargeBuilder`, padrões `COBRANCAS_FINE_PERCENT` e `COBRANCAS_INTEREST_PERCENT`, campos no modal "Nova cobrança" e resumo no detalhe. Migração nova: coluna `fees` em `billing_charges`.

- Estorno parcial (#3): `$charge->refund(5000)`, coluna `refunded_cents` (migração nova), evento `ChargePartiallyRefunded`, o webhook `PAYMENT_PARTIALLY_REFUNDED` e o `cobrancas:sync` passam a atualizar o valor devolvido, e o painel ganha o campo de valor na ação "Estornar" e o valor devolvido no detalhe.

- Edição de cobrança em aberto (#2): `$charge->edit(amountCents:, dueDate:, description:, fees:)`, ação "Editar" no painel (ability `edit`), evento `ChargeUpdated`, e o webhook `PAYMENT_UPDATED` busca a cobrança de novo, com o Pix e a linha digitável novos.

### Mudado
- **Incompatível para drivers próprios:** `Gateway::refund()` ganhou o parâmetro `?int $amountCents = null` (#3); `Gateway::fetchCharge()` ganhou `bool $withPaymentData = false` e há o método novo `updateCharge()` (#2).
- **Incompatível:** sem nenhuma configuração de acesso, editar, cancelar, estornar e a página de configurações ficam bloqueados fora do ambiente `local` (#4).

## [0.1.2] - 2026-12-11

### Corrigido
- O status dos webhooks recebidos aparece traduzido no painel.

## [0.1.1] - 2026-12-11

### Adicionado
- O detalhe da cobrança mostra o QR Code do Pix e se atualiza sozinho enquanto a cobrança está em aberto.

## [0.1.0] - 2026-12-11

Primeira versão beta: cobrança avulsa por Pix e boleto pelo Asaas, webhook idempotente, eventos, `cobrancas:sync`, várias contas e o plugin do Filament.
