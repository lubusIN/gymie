<?php

namespace App\Support\Filament;

use App\Enums\Status;
use App\Filament\Resources\Attendances\AttendanceResource;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Expenses\Schemas\ExpenseForm;
use App\Filament\Resources\Members\MemberResource;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\AppConfig;
use App\Support\AttendanceAlreadyRecorded;
use App\Support\Billing\PaymentMethod;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Throwable;

/**
 * Dashboard header quick-actions dropdown reusing existing resource forms and services.
 */
final class DashboardQuickActions
{
    public static function make(): ?ActionGroup
    {
        $actions = [
            self::newMemberAction(),
            self::newEnquiryAction(),
            self::checkInAction(),
            self::recordPaymentAction(),
            self::addExpenseAction(),
        ];

        $hasVisibleAction = collect($actions)->contains(
            static fn (Action $action): bool => $action->isVisible() && $action->isAuthorized(),
        );

        if (! $hasVisibleAction) {
            return null;
        }

        return ActionGroup::make($actions)
            ->label(fn (): HtmlString => new HtmlString(
                '<span class="inline-flex items-center gap-1.5">'
                    .'<span>'.e(__('app.actions.quick_actions')).'</span>'
                    .Blade::render('<x-filament::icon icon="heroicon-m-chevron-down" class="size-4" />')
                    .'</span>',
            ))
            ->icon(Heroicon::OutlinedPlus)
            ->color('primary')
            ->button()
            ->dropdownPlacement('bottom-end');
    }

    private static function newMemberAction(): Action
    {
        return Action::make('new_member')
            ->label(__('app.actions.new_member'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->authorize(fn (): bool => MemberResource::canCreate())
            ->visible(fn (): bool => MemberResource::canCreate())
            ->url(fn (): string => MemberResource::getUrl('create'));
    }

    private static function newEnquiryAction(): Action
    {
        return Action::make('new_enquiry')
            ->label(__('app.actions.new_enquiry'))
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->authorize(fn (): bool => EnquiryResource::canCreate())
            ->visible(fn (): bool => EnquiryResource::canCreate())
            ->url(fn (): string => EnquiryResource::getUrl('create'));
    }

    private static function checkInAction(): Action
    {
        return Action::make('check_in')
            ->label(__('app.actions.check_in'))
            ->icon(Heroicon::OutlinedArrowLeftEndOnRectangle)
            ->color('gray')
            ->authorize(fn (): bool => AttendanceResource::canCreate())
            ->visible(fn (): bool => AttendanceResource::canCreate())
            ->modalHeading(__('app.actions.check_in_member'))
            ->modalSubmitActionLabel(__('app.actions.check_in'))
            ->modalWidth(Width::Small)
            ->schema([
                Select::make('member_id')
                    ->label(__('app.resources.members.singular'))
                    ->options(fn (): array => self::activeMemberOptions())
                    ->getSearchResultsUsing(fn (?string $search): array => self::activeMemberOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::memberOptionLabel(
                        Member::query()
                            ->where('status', Status::Active->value)
                            ->find($value),
                    ))
                    ->preload()
                    ->live()
                    ->required(),
                TextEntry::make('membership_status')
                    ->label(__('app.fields.membership_status'))
                    ->state(fn (Get $get): string => self::membershipSummary($get('member_id')))
                    ->badge()
                    ->color(fn (Get $get): string => self::membershipStatusColor($get('member_id')))
                    ->icon('heroicon-o-ticket'),
                TextEntry::make('checked_in_at_display')
                    ->label(__('app.fields.checked_in_at'))
                    ->state(fn (): string => now()->timezone(AppConfig::timezone())->format('d M Y, h:i A')),
            ])
            ->action(function (array $data, AttendanceService $service, Action $action): void {
                $user = auth()->user();
                assert($user instanceof User);

                try {
                    $member = Member::query()->findOrFail($data['member_id']);
                    $service->checkIn($member, $user, now());
                } catch (AttendanceAlreadyRecorded $exception) {
                    AttendanceCheckInNotification::duplicate((string) $member->name, $exception);

                    return;
                } catch (DomainException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    AttendanceCheckInNotification::failed($exception);

                    return;
                }

                Notification::make()
                    ->title(__('app.notifications.member_checked_in'))
                    ->success()
                    ->send();
            });
    }

    private static function recordPaymentAction(): Action
    {
        return Action::make('record_payment')
            ->label(__('app.actions.record_payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('gray')
            ->authorize(fn (): bool => (auth()->user()?->can('ViewAny:Invoice') ?? false)
                && (auth()->user()?->can('Update:Invoice') ?? false))
            ->visible(fn (): bool => (auth()->user()?->can('ViewAny:Invoice') ?? false)
                && (auth()->user()?->can('Update:Invoice') ?? false))
            ->modalHeading(__('app.actions.record_payment'))
            ->modalSubmitActionLabel(__('app.actions.record_payment'))
            ->modalWidth(Width::Medium)
            ->schema([
                Hidden::make('submission_key')
                    ->default(fn (): string => (string) Str::uuid())
                    ->required()
                    ->uuid(),
                Select::make('invoice_id')
                    ->label(__('app.resources.invoices.singular'))
                    ->placeholder(__('app.placeholders.select_invoice'))
                    ->options(fn (): array => self::payableInvoiceOptions())
                    ->getSearchResultsUsing(fn (?string $search): array => self::payableInvoiceOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::invoiceOptionLabel(
                        Invoice::query()->with('subscription.member')->find($value),
                    ))
                    ->preload()
                    ->live()
                    ->required()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        if (! is_numeric($state)) {
                            return;
                        }

                        $invoice = Invoice::query()->find((int) $state);
                        if (! $invoice instanceof Invoice) {
                            return;
                        }

                        $set('amount', (float) ($invoice->due_amount ?? 0));
                        $set(
                            'payment_method',
                            array_key_exists((string) $invoice->payment_method, PaymentMethod::options())
                                ? (string) $invoice->payment_method
                                : 'cash',
                        );
                    }),
                TextInput::make('amount')
                    ->label(function (Get $get): string {
                        $invoice = self::selectedInvoice($get('invoice_id'));

                        return __('app.fields.amount_with_currency', [
                            'currency' => $invoice?->currencyCode() ?? Helpers::getCurrencyCode(),
                        ]);
                    })
                    ->required()
                    ->numeric()
                    ->placeholder(__('app.placeholders.enter_amount'))
                    ->validationAttribute('amount')
                    ->helperText(function (Get $get): ?string {
                        $invoice = self::selectedInvoice($get('invoice_id'));

                        return $invoice instanceof Invoice
                            ? __('app.help.due_amount', ['amount' => $invoice->formatAmount($invoice->due_amount)])
                            : null;
                    })
                    ->minValue(function (Get $get): float {
                        $invoice = self::selectedInvoice($get('invoice_id'));

                        return 10 ** -($invoice?->moneyPrecision() ?? 2);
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
                    ->default('cash')
                    ->nullable(),
                Textarea::make('note')
                    ->label(__('app.fields.note'))
                    ->rows(2)
                    ->placeholder(__('app.placeholders.optional_note')),
            ])
            ->action(function (Action $action, array $data, InvoiceTransactionService $transactionService, ?Component $livewire = null): void {
                $invoice = Invoice::query()->findOrFail($data['invoice_id']);
                Gate::authorize('update', $invoice);

                try {
                    $transactionService->record($invoice, [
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
                        ->body(__('app.help.due_amount', ['amount' => $invoice->formatAmount($invoice->refresh()->due_amount)]))
                        ->warning()
                        ->send();

                    $action->halt();
                }

                $invoice->refresh();
                $livewire?->dispatch('invoices-changed');

                Notification::make()
                    ->title($invoice->status?->value === 'paid' ? __('app.notifications.invoice_paid') : __('app.notifications.payment_added'))
                    ->success()
                    ->body(__('app.notifications.invoice_paid_total', [
                        'number' => $invoice->number,
                        'amount' => $invoice->formatAmount($invoice->paid_amount),
                    ]))
                    ->send();
            });
    }

    private static function addExpenseAction(): CreateAction
    {
        return CreateAction::make('add_expense')
            ->model(Expense::class)
            ->label(__('app.actions.add_expense'))
            ->icon(Heroicon::OutlinedReceiptPercent)
            ->color('gray')
            ->authorize(fn (): bool => ExpenseResource::canCreate())
            ->visible(fn (): bool => ExpenseResource::canCreate())
            ->modalHeading(__('app.actions.add_expense'))
            ->createAnother(false)
            ->modalWidth(Width::FourExtraLarge)
            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->closeModalByClickingAway(false)
            ->schema(fn (Schema $schema): Schema => ExpenseForm::configure($schema));
    }

    /** @return array<int|string, string> */
    private static function activeMemberOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return Member::query()
            ->where('status', Status::Active->value)
            ->when($search !== '', fn (Builder $query): Builder => $query
                ->where(function (Builder $query) use ($search): void {
                    $query
                        ->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('contact', 'like', "%{$search}%");
                }))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (Member $member): array => [
                $member->getKey() => (string) self::memberOptionLabel($member),
            ])
            ->all();
    }

    private static function memberOptionLabel(?Member $member): ?string
    {
        return $member === null ? null : "{$member->code} · {$member->name}";
    }

    private static function membershipSummary(mixed $memberId): string
    {
        if (! is_numeric($memberId)) {
            return __('app.placeholders.select_member');
        }

        $subscription = Member::query()
            ->find((int) $memberId)
            ?->currentSubscriptionAt(CarbonImmutable::now(AppConfig::timezone()));

        if ($subscription === null) {
            return __('app.attendance.no_current_membership');
        }

        return __('app.attendance.membership_summary', [
            'plan' => $subscription->plan?->name ?? __('app.placeholders.na'),
            'date' => $subscription->end_date->format('d M Y'),
        ]);
    }

    private static function membershipStatusColor(mixed $memberId): string
    {
        if (! is_numeric($memberId)) {
            return 'gray';
        }

        $subscription = Member::query()
            ->find((int) $memberId)
            ?->currentSubscriptionAt(CarbonImmutable::now(AppConfig::timezone()));

        return $subscription === null ? 'danger' : 'success';
    }

    /** @return array<int|string, string> */
    private static function payableInvoiceOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return Invoice::query()
            ->with('subscription.member')
            ->where('due_amount', '>', 0)
            ->whereNotIn('status', [Status::Cancelled->value, Status::Refund->value, Status::Paid->value])
            ->when($search !== '', fn (Builder $query): Builder => $query
                ->where(function (Builder $query) use ($search): void {
                    $query
                        ->where('number', 'like', "%{$search}%")
                        ->orWhereHas('subscription.member', fn (Builder $memberQuery): Builder => $memberQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%"));
                }))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Invoice $invoice): array => [
                $invoice->getKey() => (string) self::invoiceOptionLabel($invoice),
            ])
            ->all();
    }

    private static function invoiceOptionLabel(?Invoice $invoice): ?string
    {
        if ($invoice === null) {
            return null;
        }

        $parts = array_filter([
            $invoice->number,
            $invoice->subscription?->member?->name,
            $invoice->formatAmount($invoice->due_amount),
        ]);

        return implode(' · ', $parts);
    }

    private static function selectedInvoice(mixed $invoiceId): ?Invoice
    {
        return is_numeric($invoiceId) ? Invoice::query()->find((int) $invoiceId) : null;
    }
}
