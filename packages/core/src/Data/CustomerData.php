<?php

namespace Cobrancas\Core\Data;

final readonly class CustomerData
{
    public function __construct(
        public string $name,
        public string $document, // CPF ou CNPJ, só dígitos
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $externalReference = null,
    ) {}
}
