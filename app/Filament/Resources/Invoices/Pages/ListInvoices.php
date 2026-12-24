<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\Status;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Widgets\InvoiceOverviewWidget;
use App\Models\Invoice;
use App\Services\Reporting\CsvDownloadService;
use App\Support\Filament\HasDateRangeFilters;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Pages\Dashboard\Concerns\HasFilters;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListInvoices extends ListRecordsWithTableTabs
{
    use HasDateRangeFilters;
    use HasFilters;

    protected static string $resource = InvoiceResource::class;

    public function mount(): void
    {
        parent::mount();

        $this->initializeDateRangeFilters();
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.date-range-header', [
            'page' => $this,
            'dateRangeForm' => $this->dateRangeForm,
            'twoRowMobileHeader' => true,
        ]);
    }

    public function dateRangeForm(Schema $schema): Schema
    {
        $schema = $this->configureDateRangeFilters($schema);

        if ($periodSelect = $schema->getComponent('period')) {
            $tooltip = __('app.help.invoice_overview_period');
            $periodSelect
                ->extraFieldWrapperAttributes(['title' => $tooltip], merge: true)
                ->extraAttributes(['title' => $tooltip, 'aria-label' => $tooltip], merge: true);
        }

        return $schema;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label(__('app.actions.export_csv'))
                ->tooltip(__('app.actions.export_csv'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->outlined()
                ->extraAttributes([
                    'class' => 'gymie-mobile-icon-action',
                    'aria-label' => __('app.actions.export_csv'),
                ], merge: true)
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    public function getTabs(): array
    {
        $user = auth()->user();
        $canViewTrashed = $user !== null
            && ($user->can('restoreAny', Invoice::class) || $user->can('forceDeleteAny', Invoice::class));
        $trashedState = $canViewTrashed ? ($this->getTableFilterState('trashed')['value'] ?? null) : null;

        $applyDeletionScope = static function (Builder $query) use ($trashedState): Builder {
            if ($trashedState === '1' || $trashedState === true) {
                return $query->withTrashed();
            }

            if ($trashedState === '0' || $trashedState === false) {
                return $query->onlyTrashed();
            }

            return $query;
        };

        return TableUi::statusTabs(
            Invoice::class,
            [
                Status::Issued,
                Status::Partial,
                Status::Overdue,
                Status::Paid,
                Status::Refund,
                Status::Cancelled,
            ],
            scopeBadgeQuery: $applyDeletionScope,
        );
    }

    /** @return array<class-string> */
    protected function getHeaderWidgets(): array
    {
        return [
            InvoiceOverviewWidget::class,
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.billing'),
            InvoiceResource::getUrl('index') => InvoiceResource::getNavigationLabel(),
        ];
    }

    protected function supportsAllDateRange(): bool
    {
        return true;
    }

    /**
     * Export the invoices represented by the active table state.
     */
    private function exportCsv(): StreamedResponse
    {
        $query = $this->getTableQueryForExport()
            ->with(['subscription.member', 'subscription.plan']);

        return app(CsvDownloadService::class)->download(
            query: $query,
            filename: 'invoices-'.now()->toDateString().'.csv',
            headings: [
                __('app.fields.invoice_number'),
                __('app.fields.member'),
                __('app.fields.plan'),
                __('app.fields.invoice_date'),
                __('app.fields.due_date'),
                __('app.fields.status'),
                __('app.fields.membership_fee'),
                __('app.fields.admission_fee'),
                __('app.fields.discount'),
                __('app.fields.tax'),
                __('app.fields.total'),
                __('app.fields.paid'),
                __('app.fields.due'),
            ],
            row: fn (Invoice $invoice): array => [
                $invoice->number,
                $invoice->subscription?->member?->name,
                $invoice->subscription?->plan?->name,
                $invoice->date?->toDateString(),
                $invoice->due_date?->toDateString(),
                $invoice->status?->getLabel(),
                (float) $invoice->subscription_fee,
                (float) $invoice->admission_fee,
                (float) $invoice->discount_amount,
                (float) $invoice->tax,
                (float) $invoice->total_amount,
                (float) $invoice->paid_amount,
                (float) $invoice->due_amount,
            ],
        );
    }
}
