<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Support\AppConfig;
use App\Support\Billing\PaymentMethod;
use App\Support\Filament\TableUi;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

class InvoiceTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.titles.payment_history');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    #[On('invoices-changed')]
    public function refreshTransactions(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('app.titles.payment_history_heading'))
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('app.fields.date'))
                    ->state(fn (InvoiceTransaction $record): HtmlString|string => TableUi::calendarDate(
                        $record->occurred_at,
                        'd M Y',
                        AppConfig::timezone(),
                    ))
                    ->description(fn (InvoiceTransaction $record): ?string => $record->occurred_at
                        ?->copy()
                        ->timezone(AppConfig::timezone())
                        ->format('h:i A')),
                TextColumn::make('payment_method')
                    ->label(__('app.fields.method'))
                    ->wrap(false)
                    ->formatStateUsing(fn (?string $state): string => $state ? PaymentMethod::channelLabel($state) : __('app.placeholders.dash')),
                TextColumn::make('amount')
                    ->label(__('app.fields.amount'))
                    ->alignEnd()
                    ->wrap(false)
                    ->formatStateUsing(fn ($state, InvoiceTransaction $record): string => ($record->type === 'refund' ? '−' : '+').$this->invoice()->formatAmount(abs((float) $state)))
                    ->color(fn (InvoiceTransaction $record): string => $record->type === 'refund' ? 'danger' : 'success')
                    ->weight(FontWeight::SemiBold),
                TextColumn::make('note')
                    ->label(__('app.fields.note'))
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'Initial payment' => __('app.transactions.initial_payment'),
                        default => (string) $state,
                    })
                    ->extraAttributes(['class' => 'min-w-[10rem]'])
                    ->wrap()
                    ->placeholder(__('app.placeholders.dash')),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->paginated(fn (): array|bool => $this->invoice()->transactions()->count() > 10 ? [10] : false)
            ->headerActions([])
            ->recordActions([])
            ->columnManager(false)
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-banknotes')
            ->emptyStateHeading(__('app.empty.no_records', ['records' => __('app.titles.payment_history')]));
    }

    private function invoice(): Invoice
    {
        /** @var Invoice $invoice */
        $invoice = $this->getOwnerRecord();

        return $invoice;
    }
}
