<?php

namespace App\Filament\Resources\Subscriptions\Tables;

use App\Enums\Status;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionRenewalForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

class SubscriptionTable
{
    /**
     * Configure the subscription table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'member:id,code,name',
                    'plan:id,code,name,service_id',
                    'plan.service:id,name',
                ])
                ->withCount('renewals'))
            ->columns([
                TableUi::identityColumn('member.name', __('app.fields.member'), fn (Subscription $record): ?string => $record->member?->code)
                    ->searchable(['name', 'code'])
                    ->sortable(),
                TableUi::identityColumn('plan.name', __('app.fields.plan'), fn (Subscription $record): ?string => $record->plan?->code)
                    ->searchable(['name', 'code'])
                    ->sortable()
                    ->visibleFrom('sm'),
                TextColumn::make('start_date')
                    ->label(__('app.fields.start_date'))
                    ->state(fn (Subscription $record): HtmlString|string => TableUi::calendarDate($record->start_date))
                    ->sortable()
                    ->wrap(false)
                    ->visibleFrom('lg'),
                TextColumn::make('end_date')
                    ->label(__('app.fields.end_date'))
                    ->state(fn (Subscription $record): HtmlString|string => TableUi::calendarDate($record->end_date))
                    ->sortable()
                    ->wrap(false)
                    ->visibleFrom('md'),
                TextColumn::make('days_remaining')
                    ->label(__('app.fields.days_left'))
                    ->state(fn (Subscription $record): ?int => in_array($record->status, [Status::Ongoing, Status::Expiring], true)
                        ? $record->daysRemaining()
                        : null)
                    ->formatStateUsing(fn ($state): ?string => $state !== null
                        ? trans_choice('app.staff_leave.days', (int) $state, ['count' => (int) $state])
                        : null)
                    ->color(fn (Subscription $record): ?string => $record->status === Status::Expiring && $record->daysRemaining() !== null
                        ? 'warning'
                        : null)
                    ->placeholder('—')
                    ->wrap(false)
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge(),
                TextColumn::make('plan.service.name')
                    ->label(__('app.fields.service'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('end_date')
            ->emptyStateIcon(
                ! Member::exists()
                    ? 'heroicon-o-user-group'
                    : (! Plan::exists()
                        ? 'heroicon-o-pencil-square'
                        : 'heroicon-o-ticket'
                    )
            )
            ->emptyStateHeading(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.no_matching_subscriptions');
                }

                if (! Member::exists()) {
                    return __('app.empty.no_records', ['records' => __('app.resources.members.plural')]);
                }

                if (! Plan::exists()) {
                    return __('app.empty.no_records', ['records' => __('app.resources.plans.plural')]);
                }

                return TableUi::emptyStateHeading($livewire, Subscription::class, 'subscriptions');
            })
            ->emptyStateDescription(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.try_adjusting_filters');
                }

                if (! Member::exists()) {
                    return __('app.empty.create_to_get_started', ['resource' => __('app.resources.members.singular')]);
                }

                if (! Plan::exists()) {
                    return __('app.empty.create_to_get_started', ['resource' => __('app.resources.plans.singular')]);
                }

                return TableUi::emptyStateDescription($livewire, Subscription::class, 'subscriptions');
            })
            ->emptyStateActions([
                Action::make('clear_filters')
                    ->label(__('app.actions.clear_filters'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->outlined()
                    ->visible(fn ($livewire): bool => $livewire->getTable()->getActiveFiltersCount() > 0)
                    ->action(fn ($livewire) => $livewire->removeTableFilters()),
                SubscriptionForm::configureCreateAction(CreateAction::make())
                    ->visible(fn ($livewire): bool => Member::exists()
                        && Plan::exists()
                        && ! Subscription::exists()
                        && $livewire->getTable()->getActiveFiltersCount() === 0),
                Action::make('create_member')
                    ->icon('heroicon-o-plus')
                    ->label(__('app.actions.new', ['resource' => __('app.resources.members.singular')]))
                    ->url(fn () => route('filament.admin.resources.members.create'))
                    ->hidden(fn ($livewire): bool => Member::exists() || $livewire->getTable()->getActiveFiltersCount() > 0),
                Action::make('create_plan')
                    ->icon('heroicon-o-plus')
                    ->label(__('app.actions.new', ['resource' => __('app.resources.plans.singular')]))
                    ->url(fn (): string => PlanResource::getUrl('index'))
                    ->hidden(fn ($livewire): bool => Plan::exists() || $livewire->getTable()->getActiveFiltersCount() > 0),
            ])
            ->filters([
                SelectFilter::make('member_id')
                    ->label(__('app.fields.member'))
                    ->relationship('member', 'name')
                    ->searchable()
                    ->preload()
                    ->placeholder(__('app.common.all')),
                SelectFilter::make('plan_id')
                    ->label(__('app.fields.plan'))
                    ->relationship('plan', 'name')
                    ->searchable()
                    ->preload()
                    ->placeholder(__('app.common.all')),
                SelectFilter::make('service_id')
                    ->label(__('app.fields.service'))
                    ->options(fn (): array => Service::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->placeholder(__('app.common.all'))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('plan', fn (Builder $plans): Builder => $plans->where('service_id', $data['value']))
                        : $query)
                    ->columnSpanFull(),
                TernaryFilter::make('is_renewal')
                    ->label(__('app.widgets.renewals'))
                    ->placeholder(__('app.common.all'))
                    ->trueLabel(__('app.widgets.renewals'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('renewed_from_subscription_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('renewed_from_subscription_id'),
                    )
                    ->columnSpanFull(),
                TableUi::dateRangeFilter(
                    column: 'start_date',
                    name: 'start_date',
                    heading: __('app.fields.start_date'),
                    fromKey: 'start_from',
                    toKey: 'start_to',
                    displayFormat: 'd-m-Y',
                ),
                TableUi::dateRangeFilter(
                    column: 'end_date',
                    name: 'end_date',
                    heading: __('app.fields.end_date'),
                    fromKey: 'end_from',
                    toKey: 'end_to',
                    displayFormat: 'd-m-Y',
                ),
            ])
            ->recordUrl(fn (Subscription $record): string => SubscriptionResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        self::renewAction()->color('gray'),
                        StatusAction::make('mark_expiring', Status::Expiring)
                            ->label(__('app.actions.mark_as_expiring'))
                            ->color('gray')
                            ->modalHeading(__('app.actions.mark_as_expiring'))
                            ->modalDescription(fn (Subscription $record): string => __('app.ui.confirm_mark_subscription_expiring', [
                                'name' => $record->member?->name ?? __('app.fields.member'),
                            ]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_expiring'))
                            ->action(function (Subscription $record, $livewire): void {
                                $record->update(['status' => Status::Expiring->value]);
                                Notification::make()
                                    ->title(__('app.notifications.subscription_marked_as_expiring'))
                                    ->warning()
                                    ->send();
                                $livewire->dispatch('subscriptions-changed');
                            })
                            ->visible(fn (Subscription $record): bool => $record->status === Status::Ongoing),
                        StatusAction::make('mark_expired', Status::Expired)
                            ->label(__('app.actions.mark_as_expired'))
                            ->color('gray')
                            ->modalHeading(__('app.actions.mark_as_expired'))
                            ->modalDescription(fn (Subscription $record): string => __('app.ui.confirm_mark_subscription_expired', [
                                'name' => $record->member?->name ?? __('app.fields.member'),
                            ]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_expired'))
                            ->action(function (Subscription $record, $livewire): void {
                                $record->update(['status' => Status::Expired->value]);
                                Notification::make()
                                    ->title(__('app.notifications.subscription_marked_as_expired'))
                                    ->danger()
                                    ->send();
                                $livewire->dispatch('subscriptions-changed');
                            })
                            ->visible(fn (Subscription $record): bool => $record->canBeManuallyExpired()),
                    ])->dropdown(false),
                    ActionGroup::make([
                        self::editAction(),
                        DeleteAction::make()
                            ->color('danger')
                            ->visible(fn (Subscription $record): bool => ! $record->trashed()
                                && ! $record->hasAssociatedInvoice()
                                && (auth()->user()?->can('delete', $record) ?? false))
                            ->before(function (Subscription $record, DeleteAction $action): void {
                                if ($record->hasAssociatedInvoice()) {
                                    Notification::make()
                                        ->title(__('app.validation.subscription_has_invoice'))
                                        ->danger()
                                        ->send();

                                    $action->halt();
                                }
                            })
                            ->after(fn ($livewire) => $livewire->dispatch('subscriptions-changed')),
                    ])->dropdown(false),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->before(function (Collection $records, BulkAction $action): void {
                            if (self::bulkSelectionHasInvoices($records)) {
                                Notification::make()
                                    ->title(__('app.validation.subscription_has_invoice'))
                                    ->danger()
                                    ->send();

                                $action->halt();
                            }
                        })
                        ->after(fn ($livewire) => $livewire->dispatch('subscriptions-changed')),
                    ForceDeleteBulkAction::make()
                        ->before(function (Collection $records, BulkAction $action): void {
                            if (self::bulkSelectionHasInvoices($records)) {
                                Notification::make()
                                    ->title(__('app.validation.subscription_has_invoice'))
                                    ->danger()
                                    ->send();

                                $action->halt();
                            }
                        })
                        ->after(fn ($livewire) => $livewire->dispatch('subscriptions-changed')),
                    RestoreBulkAction::make()
                        ->after(fn ($livewire) => $livewire->dispatch('subscriptions-changed')),
                ]),
            ]);
    }

    public static function editAction(): EditAction
    {
        return EditAction::make()
            ->url(null)
            ->color('gray')
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(__('app.actions.edit_subscription'))
            ->modalWidth(Width::ExtraLarge)
            ->schema(SubscriptionForm::editSchema())
            ->hidden(function (?Subscription $record, $livewire): bool {
                $subscription = self::resolveTargetSubscription($record, $livewire);

                return $subscription instanceof Subscription
                    && in_array($subscription->status, [Status::Expired, Status::Renewed], true);
            })
            ->after(fn ($livewire) => $livewire->dispatch('subscriptions-changed'));
    }

    public static function renewAction(): Action
    {
        return Action::make('renew')
            ->authorize(function (?Subscription $record, $livewire): bool {
                $subscription = self::resolveTargetSubscription($record, $livewire);

                return $subscription instanceof Subscription
                    && (auth()->user()?->can('update', $subscription) ?? false);
            })
            ->label(__('app.actions.renew'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->modalHeading(__('app.actions.renew'))
            ->modalSubmitActionLabel(__('app.actions.renew'))
            ->modalWidth(Width::SixExtraLarge)
            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->closeModalByClickingAway(false)
            ->visible(function (?Subscription $record, $livewire): bool {
                $subscription = self::resolveTargetSubscription($record, $livewire);

                if (! $subscription instanceof Subscription) {
                    return false;
                }

                if (! in_array($subscription->status, [Status::Expiring, Status::Expired], true) || $subscription->isDiscardedEnrolment()) {
                    return false;
                }

                $hasRenewals = isset($subscription->renewals_count)
                    ? $subscription->renewals_count > 0
                    : $subscription->renewals()->exists();

                if ($hasRenewals) {
                    return false;
                }

                $today = Carbon::today(AppConfig::timezone());

                return ! Subscription::query()
                    ->where('member_id', $subscription->member_id)
                    ->where('status', '!=', Status::Expired->value)
                    ->where('start_date', '>', $today)
                    ->exists();
            })
            ->schema(function (?Subscription $record, $livewire): array {
                $subscription = self::resolveTargetSubscription($record, $livewire);

                return $subscription instanceof Subscription
                    ? SubscriptionRenewalForm::schema($subscription)
                    : [];
            })
            ->action(function (?Subscription $record, array $data, SubscriptionRenewalService $subscriptionRenewalService, $livewire): void {
                $subscription = self::resolveTargetSubscription($record, $livewire);

                if (! $subscription instanceof Subscription) {
                    return;
                }

                SubscriptionRenewalForm::handle($subscriptionRenewalService, $subscription, $data);
                $livewire->dispatch('subscriptions-changed');
            });
    }

    private static function resolveTargetSubscription(?Subscription $record, mixed $livewire): ?Subscription
    {
        if ($record instanceof Subscription) {
            return $record;
        }

        if (is_object($livewire) && method_exists($livewire, 'getRecord')) {
            $resolved = $livewire->getRecord();

            return $resolved instanceof Subscription ? $resolved : null;
        }

        return null;
    }

    /**
     * Determine whether any selected subscription has an associated invoice (including trashed).
     *
     * @param  Collection<int, Subscription>  $records
     */
    private static function bulkSelectionHasInvoices(Collection $records): bool
    {
        $ids = $records->modelKeys();

        if ($ids === []) {
            return false;
        }

        return Subscription::query()
            ->withTrashed()
            ->whereIn('id', $ids)
            ->whereHas('invoices', fn (Builder $query): Builder => $query->withTrashed())
            ->exists();
    }
}
