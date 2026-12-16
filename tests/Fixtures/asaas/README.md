Fixtures da API do Asaas.

Capturadas do sandbox em 2026-12-11 (ids de conta, transações e e-2-e anonimizados):
`webhook_payment_received`, `webhook_payment_created` (boleto), `webhook_payment_deleted`, `webhook_payment_refunded`,
`payment_pix_refunded`, `payment_boleto_deleted`, `boleto_line`.

Derivadas de respostas reais (mesmo formato, status trocado): `payment_pix`, `payment_boleto`.

Escritas à mão, **ainda não vistas no sandbox**: `customer`, `pix_qrcode`,
`webhook_payment_overdue`, `webhook_payment_updated` (o `payment` segue o formato de `payment_pix`).
