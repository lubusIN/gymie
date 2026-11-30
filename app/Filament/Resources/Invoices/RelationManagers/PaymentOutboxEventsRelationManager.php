<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Models\PaymentOutboxEvent;
use App\Services\Payments\PaymentRecoveryService;
use App\Support\AppConfig;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class PaymentOutboxEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentOutboxEvents';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.payments.membership_activation');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('app.payments.queued_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone()),
                TextColumn::make('state')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('app.payments.fulfillment_states.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'processed' => 'success',
                        'failed' => 'danger',
                        'processing' => 'info',
                        default => 'warning',
                    }),
                TextColumn::make('attempts')
                    ->label(__('app.payments.attempts')),
                TextColumn::make('last_error_code')
                    ->label(__('app.payments.last_error'))
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? str($state)->headline()->toString()
                        : __('app.placeholders.dash'))
                    ->wrap(),
                TextColumn::make('last_retried_at')
                    ->label(__('app.payments.last_retried_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone())
                    ->placeholder(__('app.placeholders.dash')),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated(false)
            ->headerActions([])
            ->recordActions([
                Action::make('retry_fulfillment')
                    ->label(__('app.payments.retry_membership_activation'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->authorize(fn (): bool => auth()->user()?->can('Reconcile:Payment') ?? false)
                    ->visible(fn (PaymentOutboxEvent $record): bool => $record->state === 'failed')
                    ->requiresConfirmation()
                    ->modalWidth(Width::Small)
                    ->action(function (PaymentOutboxEvent $record, PaymentRecoveryService $recovery): void {
                        $recovery->retryFulfillment(
                            $record,
                            is_int(auth()->id()) ? auth()->id() : null,
                        );

                        Notification::make()
                            ->title(__('app.payments.membership_activation_requeued'))
                            ->success()
                            ->send();
                    }),
            ])
            ->columnManager(false)
            ->toolbarActions([]);
    }
}
