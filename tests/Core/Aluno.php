<?php

namespace Cobrancas\Tests\Core;

use Illuminate\Database\Eloquent\Model;
use Cobrancas\Core\Concerns\Billable;

class Aluno extends Model
{
    use Billable;

    protected $table = 'users';

    protected $guarded = [];
}
