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
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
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
                Section::make(__('cobrancas-filament::messages.fields.fees'))
                    ->collapsible()->collapsed()->compact()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('fine_percent')
                                ->label(__('cobrancas-filament::messages.fields.fine_percent'))
                                ->numeric()->minValue(0)->step(0.01)->suffix('%')
                                ->default(fn () => config('cobrancas.fees.fine_percent')),
                            TextInput::make('interest_percent')
                                ->label(__('cobrancas-filament::messages.fields.interest_percent'))
                                ->numeric()->minValue(0)->step(0.01)->suffix('% a.m.')
                                ->default(fn () => config('cobrancas.fees.interest_percent')),
                            TextInput::make('discount')
                                ->label(__('cobrancas-filament::messages.fields.discount'))
                                ->numeric()->minValue(0)->step(0.01)->prefix('R$'),
                            TextInput::make('discount_days')
                                ->label(__('cobrancas-filament::messages.fields.discount_days'))
                                ->numeric()->integer()->minValue(0)->default(0),
                        ]),
                    ]),
            ])))
            ->action(function (array $data, ?Model $record): void {
                $target = $this->askCustomer ? Customer::query()->findOrFail($data['customer_id']) : $record;
                $cents = (int) round(((float) $data['amount']) * 100);

                try {
                    $builder = $target->charge($cents)->due(new \DateTimeImmutable($data['due_date']));
                    if (! empty($data['description'])) {
                        $builder->description($data['description']);
                    }
                    $builder->fine((float) ($data['fine_percent'] ?? 0))
                        ->interest((float) ($data['interest_percent'] ?? 0));
                    if ((float) ($data['discount'] ?? 0) > 0) {
                        $builder->discount((int) round(((float) $data['discount']) * 100), days: (int) ($data['discount_days'] ?? 0));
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
