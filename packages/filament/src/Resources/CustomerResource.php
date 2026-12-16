<?php

namespace Cobrancas\Filament\Resources;

use Cobrancas\Core\Models\Customer;
use Cobrancas\Filament\Actions\CreateChargeAction;
use Cobrancas\Filament\Resources\CustomerResource\Pages\ListCustomers;
use Cobrancas\Filament\Support\Authorization;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Authorization::allows(Authorization::VIEW_ANY, model: static::getModel());
    }

    public static function getNavigationGroup(): ?string
    {
        return __('cobrancas-filament::messages.group');
    }

    public static function getModelLabel(): string
    {
        return __('cobrancas-filament::messages.customer');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cobrancas-filament::messages.customers');
    }

    public static function canCreate(): bool
    {
        return false; // clientes nascem junto com a primeira cobrança ($model->charge())
    }

    public static function table(Table $table): Table
    {
        $m = 'cobrancas-filament::messages.fields.';

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label(__($m.'name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__($m.'email'))->searchable(),
                TextColumn::make('driver')->label(__($m.'driver'))->badge()->color('gray'),
                TextColumn::make('account')->label(__($m.'account'))->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('charges_count')->counts('charges')->label(__('cobrancas-filament::messages.charges')),
                TextColumn::make('created_at')->label(__($m.'created_at'))->dateTime('d/m/Y')->sortable(),
            ])
            ->recordActions([CreateChargeAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomers::route('/')];
    }
}
