<?php

namespace App\Filament\Resources\Invoices\Tables;

use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Email\InvoiceEmailService;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\AppConfig;
use App\Support\Billing\PaymentMethod;
use App\Support\Data;
use App\Support\Filament\StatusAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

final class InvoiceTableActions
{
    private function __construct() {}

    public static function make(): ActionGroup
    {
        return ActionGroup::make([
            ActionGroup::make([
                self::addPaymentAction()->color('gray'),
                self::sendPaymentReminderAction()->color('gray'),
                self::emailInvoiceAction()
                    ->color('gray')
                    ->visible(fn (Invoice $record): bool => ! $record->trashed()
                        && $record->status === Status::Paid
                        && (auth()->user()?->can('update', $record) ?? false)),
                self::emailReceiptAction()->color('gray'),
            ])->dropdown(false),
            ActionGroup::make([
                self::emailInvoiceAction('email_invoice_unpaid')
                    ->color('gray')
                    ->visible(fn (Invoice $record): bool => ! $record->trashed()
                        && $record->status !== Status::Paid
                        && ! in_array($record->status, [Status::Refund, Status::Cancelled], true)
                        && (auth()->user()?->can('update', $record) ?? false)),
                self::previewInvoiceAction()->color('gray'),
                self::downloadInvoiceAction()->color('gray'),
            ])->dropdown(false),
            ActionGroup::make([
                self::editInvoiceAction(),
                self::refundAction()->color('warning'),
                self::cancelInvoiceAction()->color('danger'),
                RestoreAction::make()->color('gray'),
                DeleteAction::make()
                    ->color('danger')
                    ->visible(fn (Invoice $record): bool => ! $record->trashed()
                        && ! $record->hasRecordedFinancialActivity()
                        && ! $record->belongsToSubscription()
                        && (auth()->user()?->can('delete', $record) ?? false)),
                ForceDeleteAction::make()
                    ->color('danger')
                    ->visible(fn (Invoice $record): bool => $record->trashed()
                        && ! $record->hasRecordedFinancialActivity()
                        && ! $record->belongsToSubscription()
                        && (auth()->user()?->can('forceDelete', $record) ?? false)),
            ])->dropdown(false),
        ])
            ->icon(Heroicon::OutlinedEllipsisVertical)
            ->color('gray');
    }

    /** @return list<Action|ActionGroup> */
    public static function forViewPage(): array
    {
        return [
            self::sendPaymentReminderAction()
                ->color('gray')
                ->outlined(),
            self::addPaymentAction()
                ->color('primary'),
            self::downloadInvoiceAction()
                ->color('gray')
                ->outlined()
                ->visible(fn (Invoice $record): bool => $record->status === Status::Paid
                    && (auth()->user()?->can('view', $record) ?? false)),
            self::emailInvoiceAction()
                ->color('primary')
                ->visible(fn (Invoice $record): bool => $record->status === Status::Paid
                    && (auth()->user()?->can('update', $record) ?? false)),
            ActionGroup::make(self::viewPageMenuActions())
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->color('gray'),
        ];
    }

    public static function forMemberRelationManager(): ActionGroup
    {
        return self::make();
    }

    /** @return list<Action|ActionGroup> */
    private static function viewPageMenuActions(): array
    {
        return [
            ActionGroup::make([
                self::emailReceiptAction()->color('gray'),
                self::emailInvoiceAction('email_invoice_menu')
                    ->color('gray')
                    ->hidden(fn (Invoice $record): bool => $record->status === Status::Paid),
                self::previewInvoiceAction()->color('gray'),
                self::downloadInvoiceAction('download_invoice_menu')
                    ->color('gray')
                    ->hidden(fn (Invoice $record): bool => $record->status === Status::Paid),
            ])->dropdown(false),
            ActionGroup::make([
                self::editInvoiceAction(),
                self::refundAction()->color('warning'),
                self::cancelInvoiceAction()->color('danger'),
                RestoreAction::make()->color('gray'),
                DeleteAction::make()
                    ->color('danger')
                    ->visible(fn (Invoice $record): bool => ! $record->trashed()
                        && ! $record->hasRecordedFinancialActivity()
                        && ! $record->belongsToSubscription()
                        && (auth()->user()?->can('delete', $record) ?? false)),
                ForceDeleteAction::make()
                    ->color('danger')
                    ->visible(fn (Invoice $record): bool => $record->trashed()
                        && ! $record->hasRecordedFinancialActivity()
                        && ! $record->belongsToSubscription()
                        && (auth()->user()?->can('forceDelete', $record) ?? false)),
            ])->dropdown(false),
        ];
    }

    private static function editInvoiceAction(): Action
    {
        return Action::make('edit')
            ->label(__('filament-actions::edit.single.label'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(fn (Invoice $record): string => __('app.titles.edit_invoice_number', ['number' => $record->number]))
            ->modalSubmitActionLabel(__('app.actions.save_changes'))
            ->modalWidth(Width::FiveExtraLarge)
            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->fillForm(function (Invoice $record): array {
                $data = $record->attributesToArray();

                if ($record->discount !== null) {
                    $discount = (float) $record->discount;
                    $data['discount'] = $discount == (int) $discount
                        ? (string) (int) $discount
                        : (string) $discount;
                }

                return $data;
            })
            ->schema(InvoiceForm::editSchema())
            ->action(function (Action $action, Invoice $record, array $data, ?Component $livewire = null): void {
                if (! Invoice::query()->whereKey($record->getKey())->exists()) {
                    $action->halt();
                }

                $record->update($data);
                $record->refresh();
                $livewire?->dispatch('invoices-changed');
                $action->success();
            })
            ->successNotificationTitle(__('filament-actions::edit.single.notifications.saved.title'))
            ->authorize(fn (Invoice $record): bool => ! $record->trashed()
                && (auth()->user()?->can('update', $record) ?? false)
                && $record->status === Status::Issued)
            ->hidden(fn (Invoice $record): bool => $record->trashed() || $record->status !== Status::Issued);
    }

    private static function addPaymentAction(): Action
    {
        return Action::make('add_payment')
            ->label(__('app.actions.add_payment'))
            ->color('info')
            ->icon('heroicon-o-banknotes')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
            ->modalWidth(Width::Medium)
            ->schema([
                Hidden::make('submission_key')
                    ->default(fn (): string => (string) Str::uuid())
                    ->required()
                    ->uuid(),
                TextInput::make('amount')
                    ->label(fn (Invoice $record): string => __('app.fields.amount_with_currency', ['currency' => $record->currencyCode()]))
                    ->required()
                    ->numeric()
                    ->live()
                    ->default(fn (Invoice $record): float => (float) ($record->due_amount ?? 0))
                    ->placeholder(__('app.placeholders.enter_amount'))
                    ->validationAttribute('amount')
                    ->helperText(fn (Invoice $record): string => __('app.help.due_amount', ['amount' => $record->formatAmount($record->due_amount)]))
                    ->minValue(fn (Invoice $record): float => 10 ** -$record->moneyPrecision())
                    ->afterStateUpdated(function ($livewire, TextInput $component): void {
                        $livewire->validateOnly($component->getStatePath());
                    }),
                DateTimePicker::make('occurred_at')
                    ->label(__('app.fields.paid_at'))
                    ->seconds(false)
                    ->timezone(AppConfig::timezone())
                    ->default(fn (): string => now()->utc()->toDateTimeString())
                    ->required(),
                Select::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->options(PaymentMethod::options())
                    ->default(fn (Invoice $record): string => array_key_exists((string) $record->payment_method, PaymentMethod::options())
                        ? (string) $record->payment_method
                        : 'cash')
                    ->nullable(),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Action $action, Invoice $record, array $data, InvoiceTransactionService $transactionService, ?Component $livewire = null): void {
                try {
                    $transactionService->record($record, [
                        'type' => 'payment',
                        'amount' => $data['amount'],
                        'occurred_at' => $data['occurred_at'],
                        'payment_method' => $data['payment_method'] ?? null,
                        'note' => $data['note'] ?? null,
                        'created_by' => auth()->id(),
                    ], hash('sha256', $data['submission_key']));
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->body(__('app.help.due_amount', ['amount' => $record->formatAmount($record->refresh()->due_amount)]))
                        ->warning()
                        ->send();

                    $action->halt();
                }

                $record->refresh();
                $livewire?->dispatch('invoices-changed');

                Notification::make()
                    ->title($record->status?->value === 'paid' ? __('app.notifications.invoice_paid') : __('app.notifications.payment_added'))
                    ->success()
                    ->body(__('app.notifications.invoice_paid_total', [
                        'number' => $record->number,
                        'amount' => $record->formatAmount($record->paid_amount),
                    ]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => ! $record->trashed()
                && in_array($record->status?->value, ['issued', 'overdue', 'partial'], true)
                && (float) $record->due_amount > 0);
    }

    private static function refundAction(): Action
    {
        return Action::make('refund')
            ->label(__('app.actions.refund'))
            ->color('warning')
            ->icon('heroicon-o-arrow-path')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
            ->modalWidth(Width::Medium)
            ->schema([
                TextEntry::make('refund_amount')
                    ->label(fn (Invoice $record): string => __('app.fields.refund_amount_with_currency', ['currency' => $record->currencyCode()]))
                    ->state(fn (Invoice $record): string => $record->formatAmount($record->paid_amount)),
                DateTimePicker::make('occurred_at')
                    ->label(__('app.fields.refunded_at'))
                    ->seconds(false)
                    ->timezone(AppConfig::timezone())
                    ->default(fn (): string => now()->utc()->toDateTimeString())
                    ->required(),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Invoice $record, array $data, InvoiceTransactionService $transactionService, ?Component $livewire = null): void {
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
                $livewire?->dispatch('invoices-changed');

                Notification::make()
                    ->title(__('app.notifications.invoice_refunded'))
                    ->warning()
                    ->body(__('app.notifications.invoice_refunded_body', ['number' => $record->number]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => ! $record->trashed()
                && (float) $record->paid_amount > 0
                && ! in_array($record->status?->value, ['refund', 'cancelled'], true));
    }

    private static function cancelInvoiceAction(): Action
    {
        return StatusAction::make('cancel_invoice', Status::Cancelled)
            ->label(__('app.actions.cancel'))
            ->color('danger')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
            ->action(function (Action $action, Invoice $record, InvoiceTransactionService $transactionService, ?Component $livewire = null): void {
                if (! Invoice::query()->whereKey($record->getKey())->exists() || ! $transactionService->cancelUnpaid($record)) {
                    Notification::make()
                        ->title(__('app.notifications.cannot_cancel'))
                        ->danger()
                        ->body(__('app.notifications.cannot_cancel_body', ['number' => $record->number]))
                        ->send();

                    return;
                }

                $record->refresh();
                $livewire?->dispatch('invoices-changed');

                Notification::make()
                    ->title(__('app.notifications.invoice_cancelled'))
                    ->danger()
                    ->body(__('app.notifications.invoice_cancelled_body', ['number' => $record->number]))
                    ->send();
            })
            ->visible(fn (Invoice $record): bool => ! $record->trashed()
                && ! in_array($record->status?->value, ['cancelled', 'refund'], true)
                && ! $record->transactions()->where('type', 'payment')->exists());
    }

    private static function sendPaymentReminderAction(): Action
    {
        return Action::make('send_payment_reminder')
            ->label(__('app.actions.send_payment_reminder'))
            ->icon('heroicon-o-bell-alert')
            ->color('warning')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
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
                            ->state(fn (Invoice $record): string => $record->formatAmount($record->due_amount)),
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
            ->visible(fn (Invoice $record): bool => ! $record->trashed()
                && (float) ($record->due_amount ?? 0) > 0
                && in_array($record->status?->value, ['issued', 'partial', 'overdue'], true));
    }

    private static function emailInvoiceAction(string $name = 'email_invoice'): Action
    {
        return Action::make($name)
            ->label(__('app.actions.email_invoice'))
            ->icon('heroicon-o-envelope')
            ->color('info')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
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
            ->action(function (Action $action, Invoice $record, array $data, InvoiceEmailService $emailService): void {
                if (! Invoice::query()->whereKey($record->getKey())->exists()) {
                    $action->halt();
                }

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
            ->visible(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false));
    }

    private static function emailReceiptAction(): Action
    {
        return Action::make('email_receipt')
            ->label(__('app.actions.email_receipt'))
            ->icon('heroicon-o-envelope-open')
            ->color('gray')
            ->authorize(fn (Invoice $record): bool => ! $record->trashed() && (auth()->user()?->can('update', $record) ?? false))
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
                            ->mapWithKeys(function (InvoiceTransaction $transaction) use ($record): array {
                                $occurredAt = $transaction->occurred_at?->timezone(AppConfig::timezone())->format('d/m/Y H:i') ?? '—';

                                return [
                                    Data::int($transaction->getKey()) => "{$occurredAt} - ".$record->formatAmount($transaction->amount),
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
            ->action(function (Action $action, Invoice $record, array $data, InvoiceEmailService $emailService): void {
                if (! Invoice::query()->whereKey($record->getKey())->exists()) {
                    $action->halt();
                }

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
            ->visible(fn (Invoice $record): bool => ! $record->trashed()
                && (auth()->user()?->can('update', $record) ?? false)
                && (float) ($record->paid_amount ?? 0) > 0);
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
