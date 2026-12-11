# cobrancas/filament

Plugin Filament (4 e 5) para o [cobrancas/core](https://github.com/PauloCoura-Dev/cobrancas-core): cobranças Pix e boleto, clientes, webhooks recebidos e uma ação reutilizável para cobrar de qualquer recurso.

> Versão 0.x (beta): validada no sandbox do Asaas, ainda sem uso em produção.

```bash
composer require cobrancas/filament
```

```php
// app/Providers/Filament/AdminPanelProvider.php
->plugin(\Cobrancas\Filament\CobrancasPlugin::make())
```

Documentação completa, issues e código-fonte: [PauloCoura-Dev/filament-cobrancas](https://github.com/PauloCoura-Dev/filament-cobrancas).
Este repositório é uma cópia somente leitura gerada a partir dele: abra issues e pull requests lá.

Licença MIT.
