<?php

namespace Cobrancas\Filament\Resources;

use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Filament\Resources\WebhookCallResource\Pages\ListWebhookCalls;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Cobrancas\Filament\Support\Authorization;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WebhookCallResource extends Resource
{
    protected static ?string $model = WebhookCall::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bolt';

    protected static ?int $navigationSort = 3;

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
        return __('cobrancas-filament::messages.webhook');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cobrancas-filament::messages.webhooks');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $m = 'cobrancas-filament::messages.';

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('event_type')->label(__($m.'fields.event_type'))->searchable(),
                TextColumn::make('charge_gateway_id')->label(__($m.'charge'))->searchable()->copyable(),
                TextColumn::make('status')->badge()->label(__($m.'fields.status'))
                    ->formatStateUsing(fn (string $state) => __($m.'webhook_status.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'processed' => 'success', 'failed' => 'danger', 'ignored' => 'gray', default => 'warning',
                    }),
                TextColumn::make('attempts')->label(__($m.'fields.attempts')),
                TextColumn::make('error')->label(__($m.'fields.error'))->limit(40)->tooltip(fn (WebhookCall $r) => $r->error),
                TextColumn::make('created_at')->label(__($m.'fields.created_at'))->dateTime('d/m/Y H:i:s')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__($m.'fields.status'))
                    ->options(collect(['received', 'processed', 'ignored', 'failed'])->mapWithKeys(fn (string $s) => [$s => __($m.'webhook_status.'.$s)])->all()),
            ])
            ->recordActions([
                Action::make('reprocess')
                    ->authorize(fn (WebhookCall $record) => Authorization::allows(Authorization::REPROCESS_WEBHOOK, $record))
                    ->label(__($m.'actions.reprocess'))->icon('heroicon-o-arrow-path')
                    ->action(function (WebhookCall $record) use ($m) {
                        try {
                            $record->process();
                        } catch (\Throwable $e) {
                            Notification::make()->danger()->title(__($m.'notifications.gateway_error'))->body($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()->title(__($m.'notifications.reprocessed'))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListWebhookCalls::route('/')];
    }
}
