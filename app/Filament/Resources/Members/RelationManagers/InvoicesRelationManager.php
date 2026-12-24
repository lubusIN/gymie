<?php

namespace App\Filament\Resources\Members\RelationManagers;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Tables\InvoiceTableActions;
use App\Models\Invoice;
use App\Support\Billing\InvoiceDisplay;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class InvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'invoices';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.resources.invoices.plural');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('viewAny', Invoice::class) ?? false;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    #[On('members-changed')]
    #[On('invoices-changed')]
    public function refreshInvoices(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('number')
                    ->label(__('app.fields.invoice_number'))
                    ->wrap(false)
                    ->toggleable(false),
                TextColumn::make('date')
                    ->label(__('app.fields.invoice_date'))
                    ->date('d M Y')
                    ->wrap(false)
                    ->sortable()
                    ->toggleable(false),
                TextColumn::make('due_date')
                    ->label(__('app.fields.due_date'))
                    ->date('d M Y')
                    ->description(fn (Invoice $record): ?string => InvoiceDisplay::overdueAge($record))
                    ->color(fn (Invoice $record): ?string => InvoiceDisplay::overdueAge($record) === null ? null : 'danger')
                    ->wrap(false)
                    ->sortable()
                    ->toggleable(false),
                TextColumn::make('total_amount')
                    ->label(__('app.fields.total'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(false),
                TextColumn::make('paid_amount')
                    ->label(__('app.fields.paid'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(false),
                TextColumn::make('due_amount')
                    ->label(__('app.fields.due'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(false),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->toggleable(false),
            ])
            ->recordUrl(fn (Invoice $record): ?string => (auth()->user()?->can('view', $record) ?? false)
                ? InvoiceResource::getUrl('view', ['record' => $record])
                : null)
            ->paginated([10])
            ->columnManager(false)
            ->headerActions([])
            ->filters([])
            ->recordActions([
                InvoiceTableActions::forMemberRelationManager(),
            ])
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-document-text')
            ->emptyStateHeading(__('app.empty.no_records', ['records' => __('app.resources.invoices.plural')]));
    }
}
