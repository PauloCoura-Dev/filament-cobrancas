<?php

use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\Customer;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Filament\Actions\CreateChargeAction;
use Cobrancas\Filament\Pages\Settings;
use Cobrancas\Filament\Resources\ChargeResource;
use Cobrancas\Filament\Resources\ChargeResource\Pages\ListCharges;
use Cobrancas\Filament\Resources\CustomerResource\Pages\ListCustomers;
use Cobrancas\Filament\Resources\WebhookCallResource\Pages\ListWebhookCalls;
use Cobrancas\Filament\Support\Authorization;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;

use function Pest\Livewire\livewire;

function pagador(): Customer
{
    return Customer::create(['driver' => 'asaas', 'gateway_id' => 'cus_auth', 'name' => 'Maria Souza']);
}

function cobranca(Customer $c, string $id, ChargeStatus $s): Charge
{
    return $c->charges()->create([
        'driver' => 'asaas', 'gateway_id' => $id, 'method' => 'pix', 'status' => $s,
        'amount_cents' => 15000, 'due_date' => today()->addDays(2),
    ]);
}

class ChargePolicyDeTeste
{
    public function viewAny($user): bool
    {
        return true;
    }

    public function cancel($user, Charge $charge): bool
    {
        return false;
    }
}

describe('sem configuração', function () {
    beforeEach(function () {
        $this->plugin()->authorize(null);
    });

    it('fora do ambiente local, esconde cancelar, estornar e configurações', function () {
        $c = pagador();
        $pendente = cobranca($c, 'pay_a', ChargeStatus::Pending);
        $paga = cobranca($c, 'pay_b', ChargeStatus::Paid);

        livewire(ListCharges::class)
            ->assertCanSeeTableRecords([$pendente, $paga])
            ->assertActionHidden(TestAction::make('editCharge')->table($pendente))
            ->assertActionHidden(TestAction::make('cancelCharge')->table($pendente))
            ->assertActionHidden(TestAction::make('refundCharge')->table($paga))
            ->assertActionVisible(CreateChargeAction::getDefaultName());

        expect(Settings::canAccess())->toBeFalse();
        $this->get('/admin/cobrancas-configuracoes')->assertForbidden();
    });

    it('a ação negada também não autoriza a execução', function () {
        $pendente = cobranca(pagador(), 'pay_a', ChargeStatus::Pending);

        expect(Authorization::allows(Authorization::CANCEL, $pendente))->toBeFalse()
            ->and(Authorization::allows(Authorization::EDIT, $pendente))->toBeFalse()
            ->and(Authorization::allows(Authorization::VIEW_ANY, model: Charge::class))->toBeTrue()
            ->and(Authorization::allows(Authorization::CREATE))->toBeTrue();
    });

    it('libera tudo em ambiente local', function () {
        app()->detectEnvironment(fn () => 'local');
        $paga = cobranca(pagador(), 'pay_b', ChargeStatus::Paid);

        livewire(ListCharges::class)->assertActionVisible(TestAction::make('refundCharge')->table($paga));
        expect(Settings::canAccess())->toBeTrue();
    });

    it('respeita abilities definidas no Gate', function () {
        Gate::define('cobrancas.refund', fn ($user, Charge $charge) => $charge->amount_cents < 20000);
        $paga = cobranca(pagador(), 'pay_b', ChargeStatus::Paid);

        livewire(ListCharges::class)->assertActionVisible(TestAction::make('refundCharge')->table($paga));
    });
});

it('authorize() do plugin decide por ability e registro', function () {
    $vistos = [];
    $this->plugin()->authorize(function (string $ability, $user, $record) use (&$vistos) {
        $vistos[] = $ability;

        return $ability !== Authorization::REFUND && $ability !== Authorization::REPROCESS_WEBHOOK;
    });
    $c = pagador();
    $pendente = cobranca($c, 'pay_a', ChargeStatus::Pending);
    $paga = cobranca($c, 'pay_b', ChargeStatus::Paid);
    $call = WebhookCall::create(['driver' => 'asaas', 'event_id' => 'evt_1', 'event_type' => 'PAYMENT_RECEIVED', 'payload' => [], 'status' => 'failed']);

    livewire(ListCharges::class)
        ->assertActionVisible(TestAction::make('cancelCharge')->table($pendente))
        ->assertActionHidden(TestAction::make('refundCharge')->table($paga));
    livewire(ListCustomers::class)->assertActionVisible(TestAction::make('createCharge')->table($c));
    livewire(ListWebhookCalls::class)->assertActionHidden(TestAction::make('reprocess')->table($call));

    expect($vistos)->toContain('viewAny', 'cancel', 'refund', 'create', 'reprocessWebhook');
});

it('nega a tela inteira quando viewAny é negado', function () {
    $this->plugin()->authorize(fn (string $ability) => $ability !== Authorization::VIEW_ANY);

    expect(ChargeResource::canViewAny())->toBeFalse();
    $this->get('/admin/charges')->assertForbidden();
});

it('a policy do model tem prioridade sobre o authorize() do plugin', function () {
    Gate::policy(Charge::class, ChargePolicyDeTeste::class);
    $this->plugin()->authorize(fn () => true);
    $pendente = cobranca(pagador(), 'pay_a', ChargeStatus::Pending);

    livewire(ListCharges::class)->assertActionHidden(TestAction::make('cancelCharge')->table($pendente));
});

it('sem usuário autenticado nega tudo', function () {
    auth()->logout();

    expect(Authorization::allows(Authorization::VIEW_ANY))->toBeFalse();
});
