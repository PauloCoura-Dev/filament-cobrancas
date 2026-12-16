<?php

namespace Cobrancas\Filament\Actions;

use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Exceptions\GatewayException;
use Cobrancas\Core\Models\Customer;
use Cobrancas\Filament\Support\Authorization;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Ação reutilizável. Em qualquer recurso cujo model use Billable (ou seja um Customer do gateway):
 *   CreateChargeAction::make()  // na tabela ou no cabeçalho de uma página de registro
 * Sem registro (cabeçalho da lista de cobranças), use ->askForCustomer().
 */
class CreateChargeAction extends Action
{
    protected bool $askCustomer = false;

    public static function getDefaultName(): ?string
    {
        return 'createCharge';
    }

    public function askForCustomer(): static
    {
        $this->askCustomer = true;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('cobrancas-filament::messages.actions.create_charge'))
            ->icon('heroicon-o-banknotes')
            ->modalWidth('lg')
            ->authorize(fn (?Model $record) => Authorization::allows(Authorization::CREATE, $record))
            ->schema(fn (): array => array_values(array_filter([
                $this->askCustomer
                    ? Select::make('customer_id')
                        ->label(__('cobrancas-filament::messages.fields.customer'))
                        ->options(fn () => Customer::query()->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->required()
                    : null,
                TextInput::make('amount')
                    ->label(__('cobrancas-filament::messages.fields.amount'))
                    ->numeric()->minValue(0.01)->step(0.01)->prefix('R$')->required(),
                Select::make('method')
                    ->label(__('cobrancas-filament::messages.fields.method'))
                    ->options(collect(BillingMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]))
                    ->default(BillingMethod::Pix->value)->required()->native(false),
                DatePicker::make('due_date')
                    ->label(__('cobrancas-filament::messages.fields.due_date'))
                    ->default(now()->addDays(3))->minDate(today())->required(),
                TextInput::make('description')
                    ->label(__('cobrancas-filament::messages.fields.description'))->maxLength(255),
            ])))
            ->action(function (array $data, ?Model $record): void {
                $target = $this->askCustomer ? Customer::query()->findOrFail($data['customer_id']) : $record;
                $cents = (int) round(((float) $data['amount']) * 100);

                try {
                    $builder = $target->charge($cents)->due(new \DateTimeImmutable($data['due_date']));
                    if (! empty($data['description'])) {
                        $builder->description($data['description']);
                    }
                    $builder->create(BillingMethod::from($data['method']));
                } catch (GatewayException $e) {
                    Notification::make()->danger()
                        ->title(__('cobrancas-filament::messages.notifications.gateway_error'))
                        ->body($e->getMessage())->send();

                    $this->halt();

                    return;
                }

                Notification::make()->success()
                    ->title(__('cobrancas-filament::messages.notifications.created'))->send();
            });
    }
}
