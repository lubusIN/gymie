<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Helpers\Helpers;
use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentReconciliationException;
use App\Services\Payments\InvoiceWebhookService;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\ProviderRefundService;
use App\Support\AppConfig;
use App\Support\Data;
use App\Support\Payments\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;

class InvoicePaymentAttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentAttempts';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.titles.payment_processing');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with([
                'payments.allocations',
                'payments.refunds',
                'reconciliationExceptions.payment.allocations',
                'reconciliationExceptions.payment.refunds',
            ]))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone()),
                TextColumn::make('provider')
                    ->label(__('app.fields.provider'))
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('amount')
                    ->label(__('app.payments.requested'))
                    ->formatStateUsing(fn ($state, InvoicePaymentAttempt $record): string => self::formatAmount(
                        (float) $state,
                        $record->currency,
                    )),
                TextColumn::make('received_amount')
                    ->label(__('app.payments.received'))
                    ->formatStateUsing(fn ($state, InvoicePaymentAttempt $record): string => self::formatAmount(
                        (float) $state,
                        $record->received_currency ?? $record->currency,
                    ))
                    ->placeholder(__('app.placeholders.dash')),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state, InvoicePaymentAttempt $record): string => $state === InvoicePaymentAttempt::StatusPaid
                        && $record->failure_reason === 'provider_payment_failed'
                            ? __('app.payments.paid_after_retry')
                            : __('app.status.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        InvoicePaymentAttempt::StatusPaid => 'success',
                        InvoicePaymentAttempt::StatusRefunded => 'gray',
                        InvoicePaymentAttempt::StatusPending => 'info',
                        InvoicePaymentAttempt::StatusReview => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('payment_reference')
                    ->label(__('app.fields.payment_reference'))
                    ->state(fn (InvoicePaymentAttempt $record): ?string => $record->provider_payment_reference
                        ?? $record->provider_reference)
                    ->copyable()
                    ->placeholder(__('app.placeholders.dash')),
                TextColumn::make('failure_reason')
                    ->label(__('app.payments.reason'))
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? __('app.payments.reasons.'.$state)
                        : __('app.placeholders.dash'))
                    ->wrap(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated(false)
            ->headerActions([])
            ->recordActions([
                Action::make('recheck_provider_status')
                    ->label(__('app.payments.recheck_provider_status'))
                    ->icon('heroicon-o-arrow-path')
                    ->authorize(fn (): bool => auth()->user()?->can('Reconcile:Payment') ?? false)
                    ->visible(fn (InvoicePaymentAttempt $record): bool => in_array($record->provider, ['stripe', 'razorpay'], true)
                        && ($record->provider_reference !== null || $record->provider_payment_reference !== null)
                        && in_array($record->status, [
                            InvoicePaymentAttempt::StatusPending,
                            InvoicePaymentAttempt::StatusProcessing,
                            ...($record->provider === 'razorpay'
                                ? [InvoicePaymentAttempt::StatusExpired]
                                : []),
                        ], true))
                    ->action(function (
                        InvoicePaymentAttempt $record,
                        InvoiceWebhookService $webhooks,
                    ): void {
                        try {
                            match ($record->provider) {
                                'stripe' => $webhooks->reconcileStripeAttempt($record->refresh()),
                                'razorpay' => $webhooks->reconcileRazorpayAttempt($record->refresh()),
                            };
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('app.payments.provider_status_check_failed'))
                                ->danger()
                                ->send();

                            return;
                        }

                        $status = $record->refresh()->status;
                        $notification = Notification::make()->title(match ($status) {
                            InvoicePaymentAttempt::StatusPaid => __('app.payments.payment_confirmed'),
                            InvoicePaymentAttempt::StatusReview => __('app.payments.payment_requires_review'),
                            InvoicePaymentAttempt::StatusExpired => __('app.payments.checkout_confirmed_expired'),
                            default => __('app.payments.provider_status_checked'),
                        });

                        match ($status) {
                            InvoicePaymentAttempt::StatusPaid => $notification->success(),
                            InvoicePaymentAttempt::StatusReview,
                            InvoicePaymentAttempt::StatusExpired => $notification->warning(),
                            default => $notification->info(),
                        };

                        $notification->send();
                    }),
                Action::make('approve_reconciliation')
                    ->label(__('app.payments.approve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (): bool => auth()->user()?->can('Reconcile:Payment') ?? false)
                    ->visible(fn (
                        InvoicePaymentAttempt $record,
                        PaymentReconciliationService $reconciliation,
                    ): bool => $reconciliation->canApprove($record))
                    ->modalWidth(Width::Small)
                    ->schema([
                        Textarea::make('review_note')
                            ->label(__('app.fields.note'))
                            ->rows(2)
                            ->placeholder(__('app.placeholders.optional_note')),
                    ])
                    ->action(function (
                        InvoicePaymentAttempt $record,
                        array $data,
                        PaymentReconciliationService $reconciliation,
                    ): void {
                        $reconciliation->approve(
                            $record,
                            Data::nullableString($data['review_note'] ?? null),
                            is_int(auth()->id()) ? auth()->id() : null,
                        );

                        Notification::make()
                            ->title(__('app.payments.review_approved'))
                            ->success()
                            ->send();
                    }),
                Action::make('refund_unallocated_payment')
                    ->label(__('app.payments.refund_unallocated_payment'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->authorize(fn (): bool => (auth()->user()?->can('Reconcile:Payment') ?? false)
                        && (auth()->user()?->can('Refund:Invoice') ?? false))
                    ->visible(fn (
                        InvoicePaymentAttempt $record,
                        ProviderRefundService $refunds,
                    ): bool => self::openCapturedException($record) !== null
                        && self::unallocatedMinor($record, $refunds) > 0)
                    ->modalDescription(__('app.payments.refund_unallocated_description'))
                    ->modalWidth(Width::Small)
                    ->schema([
                        TextEntry::make('unallocated_amount')
                            ->label(__('app.payments.unallocated_amount'))
                            ->state(fn (
                                InvoicePaymentAttempt $record,
                                ProviderRefundService $refunds,
                            ): string => self::formatAmount(
                                (float) Money::fromMinor(
                                    self::unallocatedMinor($record, $refunds),
                                    $record->received_currency ?? $record->currency,
                                )->toDecimal(),
                                $record->received_currency ?? $record->currency,
                            )),
                        Textarea::make('review_note')
                            ->label(__('app.payments.refund_reason'))
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (
                        InvoicePaymentAttempt $record,
                        array $data,
                        ProviderRefundService $refunds,
                    ): void {
                        $exception = self::openCapturedException($record);

                        if (! $exception instanceof PaymentReconciliationException) {
                            return;
                        }

                        $refund = $refunds->requestUnallocated(
                            $exception,
                            Data::nullableString($data['review_note'] ?? null),
                            is_int(auth()->id()) ? auth()->id() : null,
                        );

                        Notification::make()
                            ->title(match ($refund->status) {
                                'succeeded' => __('app.payments.refund_succeeded'),
                                'failed' => __('app.payments.refund_failed'),
                                default => __('app.payments.refund_pending'),
                            })
                            ->color(match ($refund->status) {
                                'succeeded' => 'success',
                                'failed' => 'danger',
                                default => 'warning',
                            })
                            ->send();
                    }),
                Action::make('reject_reconciliation')
                    ->label(__('app.payments.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize(fn (): bool => auth()->user()?->can('Reconcile:Payment') ?? false)
                    ->visible(fn (
                        InvoicePaymentAttempt $record,
                        PaymentReconciliationService $reconciliation,
                    ): bool => $reconciliation->canReject($record))
                    ->modalWidth(Width::Small)
                    ->schema([
                        Textarea::make('review_note')
                            ->label(__('app.fields.note'))
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (
                        InvoicePaymentAttempt $record,
                        array $data,
                        PaymentReconciliationService $reconciliation,
                    ): void {
                        $reconciliation->reject(
                            $record,
                            Data::nullableString($data['review_note'] ?? null),
                            is_int(auth()->id()) ? auth()->id() : null,
                        );

                        Notification::make()
                            ->title(__('app.payments.review_rejected'))
                            ->warning()
                            ->send();
                    }),
            ])
            ->columnManager(false)
            ->toolbarActions([]);
    }

    private static function formatAmount(float $amount, string $currency): string
    {
        if (strtoupper($currency) === Helpers::getCurrencyCode()) {
            return Helpers::formatCurrency($amount);
        }

        return number_format($amount, 2).' '.strtoupper($currency);
    }

    private static function openCapturedException(
        InvoicePaymentAttempt $attempt,
    ): ?PaymentReconciliationException {
        return $attempt->reconciliationExceptions
            ->first(fn (PaymentReconciliationException $exception): bool => $exception->status === 'open'
                && $exception->payment_id !== null);
    }

    private static function unallocatedMinor(
        InvoicePaymentAttempt $attempt,
        ProviderRefundService $refunds,
    ): int {
        $exception = self::openCapturedException($attempt);
        $payment = $exception?->payment;

        return $payment === null
            ? 0
            : $refunds->unallocatedMinor($payment);
    }
}
