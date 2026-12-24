<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\InvoiceTransactionsRelationManager;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Invoice;
use App\Models\User;
use App\Support\AppConfig;
use App\Support\Billing\AdmissionFee;
use App\Support\Billing\InvoiceBreakdown;
use App\Support\Billing\InvoiceDisplay;
use App\Support\Billing\PaymentMethod;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\HtmlString;

class InvoiceInfolist
{
    /**
     * Configure the invoice view workspace.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make(__('app.resources.invoices.singular'))
                    ->key('invoice_sections')
                    ->contained(false)
                    ->extraAttributes(['class' => 'gymie-enquiry-tabs'])
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make(__('app.ui.details'))
                            ->key('details_tab')
                            ->schema([
                                Grid::make([
                                    'default' => 1,
                                    'xl' => 3,
                                ])->schema([
                                    self::detailsSection(),
                                    self::summarySection(),
                                ]),
                            ]),
                        Tab::make(__('app.titles.payment_history'))
                            ->key('payment_history_tab')
                            ->visible(fn (Invoice $record): bool => InvoiceTransactionsRelationManager::canViewForRecord(
                                $record,
                                ViewInvoice::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    InvoiceTransactionsRelationManager::class,
                                    fn (Invoice $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewInvoice::class,
                                    ],
                                )->key('invoice_transactions_relation_manager'),
                            ]),
                    ]),
            ]);
    }

    private static function detailsSection(): Section
    {
        return Section::make(__('app.titles.invoice_details'))
            ->key('invoice_details')
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 2])
            ->columnSpan([
                'default' => 1,
                'xl' => 2,
            ])
            ->schema([
                TextEntry::make('subscription.member.name')
                    ->label(__('app.fields.member'))
                    ->helperText(fn (Invoice $record): ?string => $record->subscription?->member?->code)
                    ->url(fn (Invoice $record): ?string => ($record->subscription?->member && (auth()->user()?->can('view', $record->subscription->member) ?? false))
                        ? MemberResource::getUrl('view', ['record' => $record->subscription->member])
                        : null),
                TextEntry::make('subscription.plan.name')
                    ->label(__('app.fields.plan'))
                    ->helperText(fn (Invoice $record): ?string => $record->subscription?->plan?->code)
                    ->url(fn (Invoice $record): ?string => ($record->subscription && (auth()->user()?->can('view', $record->subscription) ?? false))
                        ? SubscriptionResource::getUrl('view', ['record' => $record->subscription])
                        : null),
                TextEntry::make('date')
                    ->label(__('app.fields.invoice_date'))
                    ->date('d M Y'),
                TextEntry::make('due_date')
                    ->label(__('app.fields.due_date'))
                    ->date('d M Y')
                    ->helperText(fn (Invoice $record): ?HtmlString => self::overdueHelperText($record))
                    ->placeholder(__('app.placeholders.na')),
                TextEntry::make('membership_period')
                    ->label(__('app.fields.membership_period'))
                    ->state(function (Invoice $record): string {
                        $startDate = $record->subscription?->start_date;
                        $endDate = $record->subscription?->end_date;

                        if ($startDate === null || $endDate === null) {
                            return __('app.placeholders.na');
                        }

                        return $startDate->format('d M Y').' – '.$endDate->format('d M Y');
                    }),
                TextEntry::make('payment_method')
                    ->label(__('app.fields.payment_channel'))
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? PaymentMethod::channelLabel($state)
                        : __('app.placeholders.na')),
                TextEntry::make('discount_note')
                    ->label(__('app.fields.discount_note'))
                    ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                    ->columnSpanFull()
                    ->visible(fn (Invoice $record): bool => filled($record->discount_note)),
                TextEntry::make('admission_fee_adjustment')
                    ->label(__('app.fields.admission_fee_adjustment'))
                    ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                    ->columnSpanFull()
                    ->visible(fn (Invoice $record): bool => AdmissionFee::canAdjust(auth()->user())
                        && $record->admission_fee_adjusted_at !== null)
                    ->state(function (Invoice $record): string {
                        $actor = User::query()->find($record->admission_fee_adjusted_by)?->name ?? __('app.placeholders.system');

                        return __('app.invoices.pdf.adjusted_from_to', [
                            'configured' => $record->formatAmount($record->configured_admission_fee),
                            'applied' => $record->formatAmount($record->admission_fee),
                            'actor' => $actor,
                            'date' => $record->admission_fee_adjusted_at?->timezone(AppConfig::timezone())->format('d M Y, h:i A') ?? __('app.placeholders.dash'),
                            'reason' => (string) ($record->admission_fee_adjustment_reason ?? ''),
                        ]);
                    }),
            ]);
    }

    private static function overdueHelperText(Invoice $record): ?HtmlString
    {
        $message = InvoiceDisplay::overdueAge($record);

        if ($message === null) {
            return null;
        }

        return new HtmlString(
            '<span class="text-danger-600 dark:text-danger-400">'.e($message).'</span>',
        );
    }

    private static function summarySection(): Section
    {
        return Section::make(__('app.titles.payment_summary'))
            ->key('invoice_summary')
            ->columns(1)
            ->inlineLabel()
            ->columnSpan(1)
            ->extraAttributes(['class' => 'gymie-payment-summary'])
            ->schema([
                TextEntry::make('subscription_fee')
                    ->label(__('app.fields.membership_fee'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd(),
                TextEntry::make('admission_fee')
                    ->label(__('app.fields.admission_fee'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd()
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showAdmissionFee()),
                TextEntry::make('summary_subtotal')
                    ->label(__('app.invoices.pdf.subtotal'))
                    ->state(fn (Invoice $record): string => $record->formatAmount(InvoiceBreakdown::fromInvoice($record)->subtotal))
                    ->alignEnd()
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showSubtotal()),
                TextEntry::make('discount_amount')
                    ->label(fn (Invoice $record): string => InvoiceBreakdown::fromInvoice($record)->discountLabel())
                    ->formatStateUsing(fn ($state, Invoice $record): string => '−'.$record->formatAmount($state))
                    ->alignEnd()
                    ->color('gray')
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showDiscount()),
                TextEntry::make('summary_taxable_amount')
                    ->label(__('app.fields.taxable_amount'))
                    ->state(fn (Invoice $record): string => $record->formatAmount(InvoiceBreakdown::fromInvoice($record)->taxableAmount))
                    ->alignEnd()
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showTaxableAmount()),
                TextEntry::make('tax')
                    ->label(fn (Invoice $record): string => InvoiceBreakdown::fromInvoice($record)->taxLabel())
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd()
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showTax()),
                TextEntry::make('total_amount')
                    ->label(__('app.fields.total'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd()
                    ->weight(FontWeight::SemiBold)
                    ->size(TextSize::Medium)
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement']),
                TextEntry::make('paid_amount')
                    ->label(__('app.invoices.pdf.amount_paid'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd()
                    ->weight(FontWeight::Medium)
                    ->visible(fn (Invoice $record): bool => InvoiceBreakdown::fromInvoice($record)->showPaidAmount())
                    ->color(fn ($state): string => (float) $state > 0 ? 'success' : 'gray'),
                TextEntry::make('due_amount')
                    ->label(__('app.fields.amount_due'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->size(TextSize::Large)
                    ->helperText(fn (Invoice $record): ?string => InvoiceBreakdown::fromInvoice($record)->isComplimentary()
                        ? __('app.invoices.pdf.no_payment_required')
                        : null)
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement'])
                    ->color(function ($state, Invoice $record): string {
                        if (in_array($record->status, [Status::Cancelled, Status::Refund], true)) {
                            return 'gray';
                        }

                        if ((float) $state <= 0) {
                            return 'success';
                        }

                        if ($record->status === Status::Overdue || InvoiceDisplay::overdueAge($record) !== null) {
                            return 'danger';
                        }

                        return 'warning';
                    }),
            ]);
    }
}
