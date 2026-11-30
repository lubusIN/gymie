<?php

namespace App\Filament\Resources\Invoices\Tables;

use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Payment;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Email\InvoiceEmailService;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Payments\InvoiceCheckoutService;
use App\Services\Payments\OnlinePaymentConfiguration;
use App\Services\Payments\ProviderRefundService;
use App\Support\AppConfig;
use App\Support\Billing\PaymentMethod;
use App\Support\Data;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use App\Support\Payments\Money;
use chillerlan\QRCode\QRCode;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use RuntimeException;

final class InvoiceTableActions
{
    private function __construct() {}

    public static function make(): ActionGroup
    {
        return TableUi::actionGroup(
            primaryLabel: __('app.actions.manage_invoice'),
            primaryActions: self::primaryActions(),
            recordActions: self::recordActions(includeNavigationActions: true),
            primaryVisible: fn (Invoice $record): bool => ! in_array(
                $record->status?->value,
                ['refund', 'cancelled'],
                true,
            ),
        );
    }

    /** @return list<Action|ActionGroup> */
    public static function forViewPage(): array
    {
        return [
            self::sendPaymentRequestAction(),
            self::openPaymentPageAction(),
            self::addPaymentAction(hideForOnline: true),
            self::sendPaymentReminderAction(hideForOnline: true),
            self::downloadInvoiceAction()
                ->visible(fn (Invoice $record): bool => $record->status === Status::Paid
                    && (auth()->user()?->can('view', $record) ?? false)),
            self::emailInvoiceAction()
                ->visible(fn (Invoice $record): bool => $record->status === Status::Paid
                    && (auth()->user()?->can('update', $record) ?? false)),
            ActionGroup::make(self::viewPageMenuActions()),
        ];
    }

    /** @return list<Action> */
    private static function viewPageMenuActions(): array
    {
        return [
            self::addPaymentAction('add_payment_menu', onlyOnline: true),
            EditAction::make()
                ->hidden(fn (Invoice $record): bool => $record->status !== Status::Issued)
                ->url(fn (Invoice $record): string => InvoiceResource::getUrl('edit', ['record' => $record])),
            self::refundAction(),
            self::cancelInvoiceAction(),
            self::emailInvoiceAction('email_invoice_menu')
                ->hidden(fn (Invoice $record): bool => $record->status === Status::Paid),
            self::emailReceiptAction(),
            self::previewInvoiceAction(),
            self::downloadInvoiceAction('download_invoice_menu')
                ->hidden(fn (Invoice $record): bool => $record->status === Status::Paid),
            self::paymentLinkAction(),
        ];
    }

    /** @return list<Action> */
    private static function primaryActions(): array
    {
        return [
            self::addPaymentAction(),
            self::refundAction(),
            self::cancelInvoiceAction(),
        ];
    }

    /** @return list<Action> */
    private static function recordActions(bool $includeNavigationActions): array
    {
        $recordActions = [
            self::sendPaymentReminderAction(),
            self::emailInvoiceAction(),
            self::emailReceiptAction(),
            self::previewInvoiceAction(),
            self::downloadInvoiceAction(),
            self::paymentLinkAction(),
        ];

        if ($includeNavigationActions) {
            $recordActions[] = ViewAction::make()
                ->url(fn (Invoice $record): string => InvoiceResource::getUrl('view', ['record' => $record]));
            $recordActions[] = EditAction::make()
                ->hidden(fn (Invoice $record): bool => $record->status?->value !== 'issued')
                ->url(fn (Invoice $record): string => InvoiceResource::getUrl('edit', ['record' => $record]));
        }

        return $recordActions;
    }

    private static function addPaymentAction(
        string $name = 'add_payment',
        bool $hideForOnline = false,
        bool $onlyOnline = false,
    ): Action {
        return Action::make($name)
            ->label(__('app.actions.add_payment'))
            ->color('info')
            ->icon('heroicon-o-banknotes')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalWidth(Width::Medium)
            ->schema([
                TextInput::make('amount')
                    ->label(__('app.fields.amount_with_currency', ['currency' => Helpers::getCurrencyCode()]))
                    ->required()
                    ->numeric()
                    ->reactive()
                    ->default(fn (Invoice $record): float => (float) ($record->due_amount ?? 0))
                    ->placeholder(__('app.placeholders.enter_amount'))
                    ->validationAttribute('amount')
                    ->helperText(fn (Invoice $record): string => __('app.help.due_amount', ['amount' => Helpers::formatCurrency($record->due_amount)]))
                    ->maxValue(fn (Invoice $record): float => max((float) $record->due_amount, 0))
                    ->minValue(0.01)
                    ->afterStateUpdated(function ($livewire, TextInput $component): void {
                        $livewire->validateOnly($component->getStatePath());
                    }),
                DateTimePicker::make('occurred_at')
                    ->label(__('app.fields.paid_at'))
                    ->seconds(false)
                    ->timezone(AppConfig::timezone())
                    ->default(fn (): string => now()->timezone(AppConfig::timezone())->format('Y-m-d H:i:s'))
                    ->required(),
                Select::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->options(PaymentMethod::options())
                    ->default(fn (Invoice $record): string => $record->payment_method ?: 'cash')
                    ->nullable(),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Invoice $record, array $data, InvoiceTransactionService $transactionService): void {
                $amount = min(
                    max((float) ($data['amount'] ?? 0), 0),
                    (float) ($record->due_amount ?? 0),
                );

                if ($amount <= 0) {
                    Notification::make()
                        ->title(__('app.notifications.invalid_payment_amount'))
                        ->danger()
                        ->send();

                    return;
                }

                $transactionService->record($record, [
                    'type' => 'payment',
                    'amount' => $amount,
                    'occurred_at' => $data['occurred_at'] ?? now()->timezone(AppConfig::timezone()),
                    'payment_method' => $data['payment_method'] ?? null,
                    'note' => $data['note'] ?? null,
                    'created_by' => auth()->id(),
                ]);

                $record->refresh();

                Notification::make()
                    ->title($record->status?->value === 'paid' ? __('app.notifications.invoice_paid') : __('app.notifications.payment_added'))
                    ->success()
                    ->body(__('app.notifications.invoice_paid_total', [
                        'number' => $record->number,
                        'amount' => Helpers::formatCurrency($record->paid_amount),
                    ]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => in_array($record->status?->value, ['issued', 'overdue', 'partial'], true)
                && (float) $record->due_amount > 0
                && (! $hideForOnline || ! PaymentMethod::isOnline($record->payment_method))
                && (! $onlyOnline || PaymentMethod::isOnline($record->payment_method)));
    }

    private static function refundAction(): Action
    {
        return Action::make('refund')
            ->label(__('app.actions.refund'))
            ->color('warning')
            ->icon('heroicon-o-arrow-path')
            ->authorize(fn (): bool => auth()->user()?->can('Refund:Invoice') ?? false)
            ->modalDescription(fn (Invoice $record): ?string => self::hasProviderPayment($record)
                ? __('app.payments.provider_refund_description')
                : null)
            ->modalWidth(Width::Medium)
            ->schema([
                Select::make('payment_id')
                    ->label(__('app.fields.payment'))
                    ->options(fn (Invoice $record): array => self::refundableProviderPaymentOptions($record))
                    ->default(fn (Invoice $record): ?int => array_key_first(self::refundableProviderPaymentOptions($record)))
                    ->required()
                    ->live()
                    ->visible(fn (Invoice $record): bool => self::hasProviderPayment($record)),
                TextInput::make('amount')
                    ->label(__('app.fields.refund_amount_with_currency', ['currency' => Helpers::getCurrencyCode()]))
                    ->numeric()
                    ->required()
                    ->minValue(0.01)
                    ->default(fn (Invoice $record): ?string => self::defaultProviderRefundAmount($record))
                    ->maxValue(fn (Get $get, Invoice $record): float => self::providerRefundMaximum($record, $get('payment_id')))
                    ->helperText(fn (Get $get, Invoice $record): string => __('app.payments.refundable_amount', [
                        'amount' => Helpers::formatCurrency(self::providerRefundMaximum($record, $get('payment_id'))),
                    ]))
                    ->visible(fn (Invoice $record): bool => self::hasProviderPayment($record)),
                TextEntry::make('refund_amount')
                    ->label(__('app.fields.refund_amount_with_currency', ['currency' => Helpers::getCurrencyCode()]))
                    ->state(fn (Invoice $record): string => Helpers::formatCurrency((float) $record->paid_amount))
                    ->visible(fn (Invoice $record): bool => ! self::hasProviderPayment($record)),
                DateTimePicker::make('occurred_at')
                    ->label(__('app.fields.refunded_at'))
                    ->seconds(false)
                    ->timezone(AppConfig::timezone())
                    ->default(fn (): string => now()->timezone(AppConfig::timezone())->format('Y-m-d H:i:s'))
                    ->required()
                    ->visible(fn (Invoice $record): bool => ! self::hasProviderPayment($record)),
                Textarea::make('note')
                    ->label(__('app.payments.refund_reason'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (
                Invoice $record,
                array $data,
                InvoiceTransactionService $transactionService,
                ProviderRefundService $providerRefunds,
            ): void {
                if (self::hasProviderPayment($record)) {
                    $payment = Payment::query()
                        ->whereKey($data['payment_id'] ?? null)
                        ->whereHas('allocations', fn ($query) => $query->where('invoice_id', $record->getKey()))
                        ->firstOrFail();
                    $amountMinor = Money::fromDecimal((string) ($data['amount'] ?? ''), $payment->currency)->minorAmount;
                    $refund = $providerRefunds->request(
                        payment: $payment,
                        invoice: $record,
                        amountMinor: $amountMinor,
                        reason: $data['note'] ?? null,
                        requestedBy: auth()->id(),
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

                    return;
                }

                $refund = $transactionService->refundPaidBalance($record, [
                    'occurred_at' => $data['occurred_at'] ?? now()->timezone(AppConfig::timezone()),
                    'note' => $data['note'] ?? null,
                    'created_by' => auth()->id(),
                ]);

                if (! $refund) {
                    Notification::make()
                        ->title(__('app.notifications.invalid_refund_amount'))
                        ->danger()
                        ->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->title(__('app.notifications.invoice_refunded'))
                    ->warning()
                    ->body(__('app.notifications.invoice_refunded_body', ['number' => $record->number]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => (float) $record->paid_amount > 0
                && ! in_array($record->status?->value, ['refund', 'cancelled'], true));
    }

    /** Determine whether a provider refund must happen before the local ledger is updated. */
    private static function hasProviderPayment(Invoice $invoice): bool
    {
        return $invoice->paymentAllocations()
            ->whereHas('payment', fn ($query) => $query->whereIn('provider', PaymentMethod::providers()))
            ->exists()
            || $invoice->transactions()
                ->where('type', 'payment')
                ->whereIn('payment_method', PaymentMethod::providers())
                ->exists();
    }

    /** @return array<int, string> */
    private static function refundableProviderPaymentOptions(Invoice $invoice): array
    {
        $refunds = app(ProviderRefundService::class);

        return Payment::query()
            ->whereHas('allocations', fn ($query) => $query->where('invoice_id', $invoice->getKey()))
            ->latest('captured_at')
            ->get()
            ->filter(fn (Payment $payment): bool => $refunds->refundableMinor($payment, $invoice) > 0)
            ->mapWithKeys(function (Payment $payment) use ($refunds, $invoice): array {
                $amount = Money::fromMinor($refunds->refundableMinor($payment, $invoice), $payment->currency)->toDecimal();

                return [$payment->getKey() => ucfirst($payment->provider).' · '.Helpers::formatCurrency($amount)];
            })
            ->all();
    }

    private static function defaultProviderRefundAmount(Invoice $invoice): ?string
    {
        $paymentId = array_key_first(self::refundableProviderPaymentOptions($invoice));

        if ($paymentId === null) {
            return null;
        }

        $payment = Payment::query()->find($paymentId);

        return $payment
            ? Money::fromMinor(app(ProviderRefundService::class)->refundableMinor($payment, $invoice), $payment->currency)->toDecimal()
            : null;
    }

    private static function providerRefundMaximum(Invoice $invoice, mixed $paymentId): float
    {
        $payment = Payment::query()
            ->whereKey(is_numeric($paymentId) ? (int) $paymentId : 0)
            ->whereHas('allocations', fn ($query) => $query->where('invoice_id', $invoice->getKey()))
            ->first();

        return $payment
            ? (float) Money::fromMinor(app(ProviderRefundService::class)->refundableMinor($payment, $invoice), $payment->currency)->toDecimal()
            : 0;
    }

    private static function cancelInvoiceAction(): Action
    {
        return StatusAction::make('cancel_invoice', Status::Cancelled)
            ->label(__('app.actions.cancel'))
            ->color('danger')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(function (Invoice $record): void {
                if ($record->transactions()->where('type', 'payment')->exists()) {
                    Notification::make()
                        ->title(__('app.notifications.cannot_cancel'))
                        ->danger()
                        ->body(__('app.notifications.cannot_cancel_body', ['number' => $record->number]))
                        ->send();

                    return;
                }

                $record->update(['status' => 'cancelled']);

                Notification::make()
                    ->title(__('app.notifications.invoice_cancelled'))
                    ->danger()
                    ->body(__('app.notifications.invoice_cancelled_body', ['number' => $record->number]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => ! in_array($record->status?->value, ['cancelled', 'refund'], true)
                && ! $record->transactions()->where('type', 'payment')->exists());
    }

    private static function sendPaymentReminderAction(bool $hideForOnline = false): Action
    {
        return Action::make('send_payment_reminder')
            ->label(__('app.actions.send_payment_reminder'))
            ->icon('heroicon-o-bell-alert')
            ->color('warning')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalHeading(__('app.titles.send_payment_reminder'))
            ->modalDescription(__('app.help.payment_reminder_confirmation'))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel(__('app.actions.send_reminder'))
            ->schema([
                Grid::make(2)
                    ->schema([
                        TextEntry::make('payment_reminder_member')
                            ->label(__('app.fields.member'))
                            ->state(fn (Invoice $record): string => (string) ($record->subscription->member->name ?? __('app.placeholders.na')))
                            ->columnSpanFull(),
                        TextEntry::make('payment_reminder_invoice')
                            ->label(__('app.fields.invoice_number'))
                            ->state(fn (Invoice $record): string => (string) ($record->number ?? __('app.placeholders.na'))),
                        TextEntry::make('payment_reminder_due')
                            ->label(__('app.fields.due_amount'))
                            ->state(fn (Invoice $record): string => Helpers::formatCurrency((float) ($record->due_amount ?? 0))),
                        TextEntry::make('payment_reminder_due_date')
                            ->label(__('app.fields.due_date'))
                            ->state(fn (Invoice $record): string => $record->due_date?->translatedFormat('d M Y') ?? __('app.placeholders.na')),
                        TextEntry::make('payment_reminder_recipient')
                            ->label(__('app.fields.to'))
                            ->state(fn (Invoice $record): string => (string) ($record->subscription->member->email ?? __('app.placeholders.na'))),
                        Textarea::make('note')
                            ->label(__('app.fields.note'))
                            ->rows(2)
                            ->placeholder(__('app.placeholders.optional_note'))
                            ->columnSpanFull(),
                    ]),
            ])
            ->action(function (Invoice $record, array $data, InvoiceEmailService $emailService): void {
                $record->loadMissing('subscription.member');
                $email = Data::string($record->subscription?->member?->email);
                $note = Data::nullableString($data['note'] ?? null);

                $emailService->queuePaymentReminderEmail(
                    invoiceId: Data::int($record->getKey()),
                    toEmail: $email,
                    note: $note,
                    actorId: is_int(auth()->id()) ? auth()->id() : null,
                );

                $record->subscription?->recordActivity(
                    SubscriptionActivityType::PaymentReminderQueued,
                    [
                        'invoice' => $record->number,
                        'amount' => (float) ($record->due_amount ?? 0),
                        'due_date' => $record->due_date?->toDateString(),
                        'note' => $note,
                    ],
                );

                Notification::make()
                    ->title(__('app.notifications.payment_reminder_queued'))
                    ->body(__('app.notifications.payment_reminder_queued_to', ['email' => $email]))
                    ->success()
                    ->send();
            })
            ->disabled(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): bool => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ) !== null)
            ->tooltip(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): ?string => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ))
            ->visible(fn (Invoice $record): bool => (float) ($record->due_amount ?? 0) > 0
                && in_array($record->status?->value, ['issued', 'partial', 'overdue'], true)
                && (! $hideForOnline || ! PaymentMethod::isOnline($record->payment_method)));
    }

    private static function sendPaymentRequestAction(): Action
    {
        return Action::make('send_payment_request')
            ->label(__('app.actions.send_payment_request'))
            ->icon('heroicon-o-paper-airplane')
            ->color('primary')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalHeading(__('app.online_payments.send_payment_request'))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel(__('app.actions.send'))
            ->schema([
                Grid::make(2)
                    ->schema([
                        TextEntry::make('payment_request_member')
                            ->label(__('app.fields.member'))
                            ->state(fn (Invoice $record): string => (string) ($record->subscription?->member?->name ?? __('app.placeholders.na')))
                            ->columnSpanFull(),
                        TextEntry::make('payment_request_invoice')
                            ->label(__('app.fields.invoice_number'))
                            ->state(fn (Invoice $record): string => (string) ($record->number ?? __('app.placeholders.na'))),
                        TextEntry::make('payment_request_due')
                            ->label(__('app.fields.due_amount'))
                            ->state(fn (Invoice $record): string => Helpers::formatCurrency((float) ($record->due_amount ?? 0))),
                        TextInput::make('to_email')
                            ->label(__('app.fields.to'))
                            ->email()
                            ->required()
                            ->default(fn (Invoice $record): string => (string) ($record->subscription?->member?->email ?? ''))
                            ->columnSpanFull(),
                    ]),
            ])
            ->action(function (Invoice $record, array $data, InvoiceEmailService $emailService): void {
                $email = Data::string($data['to_email'] ?? '');

                $emailService->queueInvoiceIssuedEmail(
                    invoiceId: Data::int($record->getKey()),
                    toEmail: $email,
                    actorId: is_int(auth()->id()) ? auth()->id() : null,
                );

                Notification::make()
                    ->title(__('app.notifications.payment_request_queued'))
                    ->body(__('app.notifications.payment_request_queued_to', ['email' => $email]))
                    ->success()
                    ->send();
            })
            ->disabled(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): bool => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ) !== null)
            ->tooltip(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): ?string => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ))
            ->visible(fn (Invoice $record, OnlinePaymentConfiguration $configuration): bool => self::canRequestOnlinePayment($record, $configuration));
    }

    private static function openPaymentPageAction(): Action
    {
        return Action::make('open_payment_page')
            ->label(__('app.actions.open_payment_page'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->color('info')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('view', $record) ?? false)
            ->url(fn (Invoice $record, InvoiceCheckoutService $checkout): string => $checkout->paymentLink($record))
            ->openUrlInNewTab()
            ->visible(fn (Invoice $record, OnlinePaymentConfiguration $configuration): bool => self::canRequestOnlinePayment($record, $configuration));
    }

    private static function emailInvoiceAction(string $name = 'email_invoice'): Action
    {
        return Action::make($name)
            ->label(__('app.actions.email_invoice'))
            ->icon('heroicon-o-envelope')
            ->color('info')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel(__('app.actions.send'))
            ->schema([
                TextInput::make('to_email')
                    ->label(__('app.fields.to'))
                    ->email()
                    ->required()
                    ->default(fn (Invoice $record): string => (string) ($record->subscription->member->email ?? '')),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Invoice $record, array $data, InvoiceEmailService $emailService): void {
                $emailService->queueInvoiceIssuedEmail(
                    invoiceId: Data::int($record->getKey()),
                    toEmail: Data::string($data['to_email'] ?? ''),
                    note: $data['note'] ?? null,
                    actorId: is_int(auth()->id()) ? auth()->id() : null,
                );

                Notification::make()
                    ->title(__('app.notifications.email_queued'))
                    ->body(__('app.notifications.invoice_email_queued_to', ['email' => $data['to_email']]))
                    ->success()
                    ->send();
            })
            ->disabled(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): bool => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ) !== null)
            ->tooltip(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): ?string => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
            ))
            ->visible(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false);
    }

    private static function emailReceiptAction(): Action
    {
        return Action::make('email_receipt')
            ->label(__('app.actions.email_receipt'))
            ->icon('heroicon-o-envelope-open')
            ->color('gray')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel(__('app.actions.send'))
            ->schema([
                TextInput::make('to_email')
                    ->label(__('app.fields.to'))
                    ->email()
                    ->required()
                    ->default(fn (Invoice $record): string => (string) ($record->subscription->member->email ?? '')),
                Select::make('payment_transaction_id')
                    ->label(__('app.fields.payment'))
                    ->required()
                    ->options(function (Invoice $record): array {
                        return InvoiceTransaction::query()
                            ->where('invoice_id', $record->getKey())
                            ->where('type', 'payment')
                            ->latest('occurred_at')
                            ->limit(5)
                            ->get()
                            ->mapWithKeys(function (InvoiceTransaction $transaction): array {
                                $occurredAt = $transaction->occurred_at?->timezone(AppConfig::timezone())->format('d/m/Y H:i') ?? '—';

                                return [
                                    Data::int($transaction->getKey()) => "{$occurredAt} - ".Helpers::formatCurrency((float) ($transaction->amount ?? 0)),
                                ];
                            })
                            ->toArray();
                    })
                    ->default(function (Invoice $record): ?int {
                        return Data::int(InvoiceTransaction::query()
                            ->where('invoice_id', $record->getKey())
                            ->where('type', 'payment')
                            ->latest('occurred_at')
                            ->value('id'), 0) ?: null;
                    }),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Invoice $record, array $data, InvoiceEmailService $emailService): void {
                $emailService->queuePaymentReceiptEmail(
                    invoiceId: Data::int($record->getKey()),
                    transactionId: Data::int($data['payment_transaction_id'] ?? null),
                    toEmail: Data::string($data['to_email'] ?? ''),
                    note: $data['note'] ?? null,
                    actorId: is_int(auth()->id()) ? auth()->id() : null,
                );

                Notification::make()
                    ->title(__('app.notifications.email_queued'))
                    ->body(__('app.notifications.receipt_email_queued_to', ['email' => $data['to_email']]))
                    ->success()
                    ->send();
            })
            ->disabled(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): bool => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
                requiresPayment: true,
            ) !== null)
            ->tooltip(fn (Invoice $record, InvoiceEmailService $emailService, CommunicationPreferenceService $preferenceService): ?string => self::emailUnavailableReason(
                $record,
                $emailService,
                $preferenceService,
                requiresPayment: true,
            ))
            ->visible(fn (Invoice $record): bool => (auth()->user()?->can('update', $record) ?? false) && (float) ($record->paid_amount ?? 0) > 0);
    }

    private static function previewInvoiceAction(): Action
    {
        return Action::make('preview_invoice')
            ->label(__('app.actions.view_pdf'))
            ->icon('heroicon-o-document-text')
            ->url(fn (Invoice $record): string => route('invoices.preview', $record))
            ->openUrlInNewTab()
            ->visible(fn (Invoice $record): bool => auth()->user()?->can('view', $record) ?? false);
    }

    private static function paymentLinkAction(): Action
    {
        return Action::make('payment_link')
            ->label(__('app.actions.payment_qr_and_link'))
            ->icon('heroicon-o-qr-code')
            ->color('gray')
            ->authorize(fn (Invoice $record): bool => auth()->user()?->can('view', $record) ?? false)
            ->modalHeading(__('app.online_payments.share_payment_link'))
            ->modalWidth(Width::Small)
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalContent(function (Invoice $record, InvoiceCheckoutService $checkout): View {
                $url = $checkout->paymentLink($record);
                $qrCode = (new QRCode)->render($url);

                if (! is_string($qrCode)) {
                    throw new RuntimeException('Unable to render the invoice payment QR code.');
                }

                return view('filament.resources.invoices.payment-link', [
                    'invoice' => $record,
                    'qrCode' => $qrCode,
                    'url' => $url,
                ]);
            })
            ->visible(fn (Invoice $record, OnlinePaymentConfiguration $configuration): bool => self::canRequestOnlinePayment($record, $configuration));
    }

    private static function canRequestOnlinePayment(
        Invoice $invoice,
        OnlinePaymentConfiguration $configuration,
    ): bool {
        return $configuration->canAcceptOnlinePayments()
            && in_array($invoice->status?->value, ['issued', 'partial', 'overdue'], true)
            && (float) ($invoice->due_amount ?? 0) > 0;
    }

    private static function downloadInvoiceAction(string $name = 'download_invoice'): Action
    {
        return Action::make($name)
            ->label(__('app.actions.download'))
            ->icon('heroicon-o-arrow-down-tray')
            ->url(fn (Invoice $record): string => route('invoices.download', $record))
            ->openUrlInNewTab()
            ->disabled(fn (Invoice $record): bool => ! filled($record->number) || (float) ($record->total_amount ?? 0) <= 0)
            ->tooltip(function (Invoice $record): ?string {
                if (! filled($record->number)) {
                    return __('app.tooltips.invoice_number_missing');
                }

                if ((float) ($record->total_amount ?? 0) <= 0) {
                    return __('app.tooltips.invoice_total_missing');
                }

                return null;
            })
            ->visible(fn (Invoice $record): bool => auth()->user()?->can('view', $record) ?? false);
    }

    private static function emailUnavailableReason(
        Invoice $invoice,
        InvoiceEmailService $emailService,
        CommunicationPreferenceService $preferenceService,
        bool $requiresPayment = false,
    ): ?string {
        if (! $emailService->isMailDeliveryConfigured()) {
            return __('app.notifications.mail_not_configured');
        }

        if (! filled($invoice->subscription->member->email ?? null)) {
            return __('app.tooltips.member_email_missing');
        }

        if ($reason = $preferenceService->emailOptOutReason($invoice)) {
            return $reason;
        }

        if ($requiresPayment && (float) ($invoice->paid_amount ?? 0) <= 0) {
            return __('app.tooltips.no_payments_recorded');
        }

        if (! filled($invoice->number) || (float) ($invoice->total_amount ?? 0) <= 0) {
            return __('app.tooltips.invoice_document_missing');
        }

        return null;
    }
}
