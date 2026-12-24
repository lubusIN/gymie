<?php

namespace App\Filament\Resources\Members\RelationManagers;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionRenewalForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use App\Support\Filament\TableUi;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.resources.subscriptions.plural');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    #[On('members-changed')]
    public function refreshSubscriptions(): void
    {
        $this->resetTable();
    }

    public function form(Schema $schema): Schema
    {
        return SubscriptionResource::form($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'plan:id,code,name',
                    'invoice:id,subscription_id',
                ])
                ->withCount('renewals'))
            ->defaultSort('end_date', 'desc')
            ->columns([
                TextColumn::make('plan.name')
                    ->label(__('app.fields.plan'))
                    ->description(fn (Subscription $record): ?string => $record->plan?->code)
                    ->extraAttributes(['class' => 'min-w-[10.5rem]'])
                    ->wrap()
                    ->toggleable(false),
                TextColumn::make('start_date')
                    ->label(__('app.fields.start_date'))
                    ->state(fn (Subscription $record): HtmlString|string => TableUi::calendarDate($record->start_date))
                    ->sortable()
                    ->toggleable(false),
                TextColumn::make('end_date')
                    ->label(__('app.fields.end_date'))
                    ->state(fn (Subscription $record): HtmlString|string => TableUi::calendarDate($record->end_date))
                    ->sortable()
                    ->toggleable(false),
                TextColumn::make('days_remaining')
                    ->label(__('app.widgets.days_left'))
                    ->state(fn (Subscription $record): ?int => $record->daysRemaining())
                    ->placeholder(__('app.placeholders.na'))
                    ->wrap(false)
                    ->toggleable(false),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->toggleable(false),
            ])
            ->recordUrl(fn (Subscription $record): ?string => (auth()->user()?->can('view', $record) ?? false)
                ? SubscriptionResource::getUrl('view', ['record' => $record])
                : null)
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        Action::make('renew')
                            ->authorize(fn (Subscription $record): bool => auth()->user()?->can('update', $record) ?? false)
                            ->label(__('app.actions.renew'))
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->color('gray')
                            ->modalHeading(__('app.actions.renew'))
                            ->modalSubmitActionLabel(__('app.actions.renew'))
                            ->modalWidth(Width::SixExtraLarge)
                            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                            ->stickyModalHeader()
                            ->stickyModalFooter()
                            ->closeModalByClickingAway(false)
                            ->visible(function (Subscription $record): bool {
                                if (! in_array($record->status?->value, ['expiring', 'expired'], true)) {
                                    return false;
                                }

                                if ($record->renewals_count > 0) {
                                    return false;
                                }

                                $today = Carbon::today(AppConfig::timezone());

                                return ! Subscription::query()
                                    ->where('member_id', $record->member_id)
                                    ->where('start_date', '>', $today)
                                    ->exists();
                            })
                            ->schema(fn (Subscription $record): array => SubscriptionRenewalForm::schema($record))
                            ->action(function (Subscription $record, array $data, SubscriptionRenewalService $subscriptionRenewalService, $livewire): void {
                                SubscriptionRenewalForm::handle($subscriptionRenewalService, $record, $data);
                                $livewire->dispatch('members-changed');
                            }),
                        Action::make('view_invoice')
                            ->label(__('app.actions.view_invoice'))
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->color('gray')
                            ->visible(fn (Subscription $record): bool => $record->invoice !== null
                                && (auth()->user()?->can('view', $record->invoice) ?? false))
                            ->url(fn (Subscription $record): string => InvoiceResource::getUrl('view', ['record' => $record->invoice])),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EditAction::make()
                            ->color('gray')
                            ->hidden(fn (Subscription $record): bool => in_array($record->status?->value, ['expired', 'renewed'], true))
                            ->url(fn (Subscription $record): string => SubscriptionResource::getUrl('edit', ['record' => $record])),
                        DeleteAction::make()
                            ->color('danger')
                            ->visible(fn (Subscription $record): bool => ! $record->trashed()
                                && ! $record->hasAssociatedInvoice()
                                && (auth()->user()?->can('delete', $record) ?? false))
                            ->after(fn ($livewire) => $livewire->dispatch('members-changed')),
                    ])->dropdown(false),
                ]),
            ])
            ->paginated([10])
            ->columnManager(false)
            ->headerActions([])
            ->filters([])
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-ticket')
            ->emptyStateHeading(__('app.empty.no_records', ['records' => __('app.resources.subscriptions.plural')]));
    }
}
