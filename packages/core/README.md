# cobrancas/core

Cobrança avulsa por **Pix** e **boleto** no Laravel, pelo Asaas, com webhook idempotente. Funciona em qualquer app Laravel 12 ou 13; para o painel pronto, veja [cobrancas/filament](https://github.com/PauloCoura-Dev/cobrancas-filament).

> Versão 0.x (beta): validada no sandbox do Asaas, ainda sem uso em produção.

```bash
composer require cobrancas/core
php artisan vendor:publish --tag=cobrancas-migrations
php artisan migrate
```

```php
$charge = $aluno->charge(15000)->description('Mensalidade')->pix(); // centavos
$charge->pix_payload; // copia e cola
```

Documentação completa, issues e código-fonte: [PauloCoura-Dev/filament-cobrancas](https://github.com/PauloCoura-Dev/filament-cobrancas).
Este repositório é uma cópia somente leitura gerada a partir dele: abra issues e pull requests lá.

Licença MIT.
