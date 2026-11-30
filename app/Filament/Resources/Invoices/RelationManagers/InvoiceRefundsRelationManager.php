<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Helpers\Helpers;
use App\Models\PaymentRefund;
use App\Services\Payments\ProviderRefundService;
use App\Support\AppConfig;
use App\Support\Payments\Money;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;

class InvoiceRefundsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentRefunds';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.titles.refunds');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('submitted_at')
                    ->label(__('app.fields.requested_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone())
                    ->placeholder(__('app.placeholders.dash')),
                TextColumn::make('provider')
                    ->label(__('app.fields.provider'))
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('amount_minor')
                    ->label(__('app.fields.amount'))
                    ->formatStateUsing(fn (int $state, PaymentRefund $record): string => Helpers::formatCurrency(
                        Money::fromMinor($state, $record->currency)->toDecimal(),
                    )),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        PaymentRefund::StatusSucceeded => 'success',
                        PaymentRefund::StatusFailed => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('reason')
                    ->label(__('app.payments.refund_reason'))
                    ->wrap()
                    ->placeholder(__('app.placeholders.dash')),
                TextColumn::make('failure_code')
                    ->label(__('app.payments.last_error'))
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? str($state)->headline()->toString()
                        : __('app.placeholders.dash')),
            ])
            ->defaultSort('submitted_at', 'desc')
            ->headerActions([])
            ->recordActions([
                Action::make('recheck_refund')
                    ->label(__('app.payments.recheck_refund'))
                    ->icon('heroicon-o-arrow-path')
                    ->authorize(fn (): bool => auth()->user()?->can('Refund:Invoice') ?? false)
                    ->visible(fn (PaymentRefund $record): bool => $record->status === PaymentRefund::StatusPending)
                    ->requiresConfirmation()
                    ->modalWidth(Width::Small)
                    ->action(function (PaymentRefund $record, ProviderRefundService $refunds): void {
                        try {
                            $refund = $refunds->reconcile($record);
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('app.payments.refund_status_check_failed'))
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(match ($refund->status) {
                                PaymentRefund::StatusSucceeded => __('app.payments.refund_succeeded'),
                                PaymentRefund::StatusFailed => __('app.payments.refund_failed'),
                                default => __('app.payments.refund_still_pending'),
                            })
                            ->color(match ($refund->status) {
                                PaymentRefund::StatusSucceeded => 'success',
                                PaymentRefund::StatusFailed => 'danger',
                                default => 'warning',
                            })
                            ->send();
                    }),
            ])
            ->columnManager(false)
            ->toolbarActions([]);
    }
}
