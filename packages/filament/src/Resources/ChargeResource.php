<?php

namespace Cobrancas\Filament\Resources;

use Cobrancas\Core\Enums\BillingMethod;
use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Exceptions\GatewayException;
use Cobrancas\Core\Models\Charge;
use Cobrancas\Filament\Resources\ChargeResource\Pages\ListCharges;
use Cobrancas\Filament\Resources\ChargeResource\Pages\ViewCharge;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Cobrancas\Filament\Support\Authorization;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ChargeResource extends Resource
{
    protected static ?string $model = Charge::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 1;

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
        return __('cobrancas-filament::messages.charge');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cobrancas-filament::messages.charges');
    }

    public static function canCreate(): bool
    {
        return false; // criação pela ação CreateChargeAction (passa pelo gateway)
    }

    public static function infolist(Schema $schema): Schema
    {
        $m = 'cobrancas-filament::messages.fields.';

        return $schema->components([
            TextEntry::make('customer.name')->label(__($m.'customer')),
            TextEntry::make('amount_cents')->label(__($m.'amount'))
                ->state(fn (Charge $r) => $r->amountFormatted()),
            TextEntry::make('method')->label(__($m.'method'))->formatStateUsing(fn (BillingMethod $state) => $state->label()),
            TextEntry::make('status')->label(__($m.'status'))->badge()
                ->formatStateUsing(fn (ChargeStatus $state) => $state->label())
                ->color(fn (ChargeStatus $state) => $state->color()),
            TextEntry::make('due_date')->label(__($m.'due_date'))->date('d/m/Y'),
            TextEntry::make('paid_at')->label(__($m.'paid_at'))->dateTime('d/m/Y H:i')->placeholder('—'),
            TextEntry::make('description')->label(__($m.'description'))->placeholder('—'),
            TextEntry::make('refunded_cents')->label(__($m.'refunded'))
                ->state(fn (Charge $r) => static::brl((int) $r->refunded_cents))
                ->visible(fn (Charge $r) => (int) $r->refunded_cents > 0),
            TextEntry::make('fees')->label(__($m.'fees'))
                ->state(fn (Charge $r) => static::feesSummary($r))
                ->visible(fn (Charge $r) => ! $r->fees()->isEmpty())->columnSpanFull(),
            ImageEntry::make('pix_qr_code')->label(__($m.'pix_qr_code'))
                ->state(fn (Charge $r) => filled($r->pix_qr_code) ? 'data:image/png;base64,'.$r->pix_qr_code : null)
                ->imageSize(200)->visible(fn (Charge $r) => filled($r->pix_qr_code) && $r->status->isOpen())->columnSpanFull(),
            TextEntry::make('pix_payload')->label(__($m.'pix_payload'))->copyable()->visible(fn (Charge $r) => filled($r->pix_payload))->columnSpanFull(),
            TextEntry::make('boleto_line')->label(__($m.'boleto_line'))->copyable()->visible(fn (Charge $r) => filled($r->boleto_line))->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        $m = 'cobrancas-filament::messages.';

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('customer.name')->label(__($m.'fields.customer'))->searchable(),
                TextColumn::make('amount_cents')->label(__($m.'fields.amount'))
                    ->state(fn (Charge $r) => $r->amountFormatted())->sortable(),
                TextColumn::make('method')->label(__($m.'fields.method'))
                    ->formatStateUsing(fn (BillingMethod $state) => $state->label())->badge()->color('gray'),
                TextColumn::make('status')->label(__($m.'fields.status'))->badge()
                    ->formatStateUsing(fn (ChargeStatus $state) => $state->label())
                    ->color(fn (ChargeStatus $state) => $state->color())->sortable(),
                TextColumn::make('due_date')->label(__($m.'fields.due_date'))->date('d/m/Y')->sortable(),
                TextColumn::make('pix_payload')->label(__($m.'fields.pix_payload'))->copyable()->limit(20)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label(__($m.'fields.created_at'))->dateTime('d/m/Y H:i')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('account')->label(__($m.'fields.account'))->placeholder('—')->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__($m.'fields.status'))->multiple()
                    ->options(collect(ChargeStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                SelectFilter::make('method')->label(__($m.'fields.method'))
                    ->options(collect(BillingMethod::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                Filter::make('overdue_window')->label(__($m.'fields.due_date').' < hoje')
                    ->query(fn (Builder $q) => $q->whereDate('due_date', '<', today())
                        ->whereIn('status', [ChargeStatus::Pending, ChargeStatus::Overdue])),
            ])
            ->recordActions([
                Action::make('openLink')
                    ->label(__($m.'actions.open_link'))->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Charge $r) => $r->invoice_url ?: $r->boleto_url, shouldOpenInNewTab: true)
                    ->visible(fn (Charge $r) => filled($r->invoice_url ?: $r->boleto_url)),
                Action::make('editCharge')
                    ->label(__($m.'actions.edit'))->icon('heroicon-o-pencil-square')
                    ->modalDescription(__($m.'actions.edit_help'))
                    ->fillForm(fn (Charge $r) => [
                        'amount' => $r->amount_cents / 100,
                        'due_date' => $r->due_date?->toDateString(),
                        'description' => $r->description,
                    ])
                    ->schema([
                        TextInput::make('amount')->label(__($m.'fields.amount'))
                            ->numeric()->minValue(0.01)->step(0.01)->prefix('R$')->required(),
                        DatePicker::make('due_date')->label(__($m.'fields.due_date'))->minDate(today())->required(),
                        TextInput::make('description')->label(__($m.'fields.description'))->maxLength(255),
                    ])
                    ->visible(fn (Charge $r) => $r->status->isOpen())
                    ->authorize(fn (Charge $record) => Authorization::allows(Authorization::EDIT, $record))
                    ->action(fn (Charge $r, array $data) => static::callGateway(fn () => $r->edit(
                        amountCents: (int) round(((float) $data['amount']) * 100),
                        dueDate: new \DateTimeImmutable($data['due_date']),
                        description: filled($data['description'] ?? null) ? $data['description'] : null,
                    ), 'updated')),
                Action::make('cancelCharge')
                    ->label(__($m.'actions.cancel'))->icon('heroicon-o-x-circle')->color('danger')
                    ->requiresConfirmation()->modalDescription(__($m.'actions.cancel_confirm'))
                    ->visible(fn (Charge $r) => $r->status->isOpen())
                    ->authorize(fn (Charge $record) => Authorization::allows(Authorization::CANCEL, $record))
                    ->action(fn (Charge $r) => static::callGateway($r->cancel(...), 'canceled')),
                Action::make('refundCharge')
                    ->label(__($m.'actions.refund'))->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->modalDescription(__($m.'actions.refund_confirm'))
                    ->schema(fn (Charge $r) => [
                        TextInput::make('amount')
                            ->label(__($m.'fields.refund_amount'))
                            ->helperText(__($m.'fields.refund_amount_help', ['value' => static::brl($r->amount_cents - (int) $r->refunded_cents)]))
                            ->numeric()->minValue(0.01)->maxValue(($r->amount_cents - (int) $r->refunded_cents) / 100)->step(0.01)->prefix('R$'),
                    ])
                    ->visible(fn (Charge $r) => $r->status === ChargeStatus::Paid && (int) $r->refunded_cents < $r->amount_cents)
                    ->authorize(fn (Charge $record) => Authorization::allows(Authorization::REFUND, $record))
                    ->action(function (Charge $r, array $data) {
                        $cents = filled($data['amount'] ?? null) ? (int) round(((float) $data['amount']) * 100) : null;

                        static::callGateway(fn () => $r->refund($cents), $cents === null ? 'refunded' : 'partially_refunded');
                    }),
            ]);
    }

    public static function brl(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }

    /** "Multa de 2% · Juros de 1% ao mês · Desconto de R$ 10,00 até 5 dias antes do vencimento" */
    public static function feesSummary(Charge $charge): string
    {
        $f = $charge->fees();
        $t = fn (string $key, array $replace = []) => __("cobrancas-filament::messages.fees.{$key}", $replace);
        $pct = fn (float $v) => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',').'%';
        $brl = static::brl(...);

        $parts = [];
        if ($f->hasFine()) {
            $parts[] = $t('fine', ['value' => $f->fineCents !== null ? $brl($f->fineCents) : $pct($f->finePercent)]);
        }
        if ($f->hasInterest()) {
            $parts[] = $t('interest', ['value' => $pct($f->interestPercent)]);
        }
        if ($f->hasDiscount()) {
            $value = $f->discountCents !== null ? $brl($f->discountCents) : $pct($f->discountPercent);
            $parts[] = $f->discountDays > 0
                ? $t('discount_until', ['value' => $value, 'days' => $f->discountDays])
                : $t('discount', ['value' => $value]);
        }

        return implode(' · ', $parts);
    }

    protected static function callGateway(\Closure $call, string $successKey): void
    {
        try {
            $call();
        } catch (GatewayException $e) {
            Notification::make()->danger()
                ->title(__('cobrancas-filament::messages.notifications.gateway_error'))
                ->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title(__("cobrancas-filament::messages.notifications.{$successKey}"))->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCharges::route('/'),
            'view' => ViewCharge::route('/{record}'),
        ];
    }
}
