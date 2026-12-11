<?php

use Cobrancas\Tests\Filament\FilamentTestCase;
use Cobrancas\Tests\TestCase;

pest()->extend(TestCase::class)->in('Core');
pest()->extend(FilamentTestCase::class)->in('Filament');
