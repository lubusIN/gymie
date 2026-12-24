<?php

namespace App\Filament\Resources\Plans\Tables;

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Plan;
use App\Models\Service;
use App\Support\AppConfig;
use App\Support\Filament\StatusAction;
use App\Support\Filament\StatusBadge;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class PlanTable
{
    /**
     * Configure the plan table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('service:id,name'))
            ->columns([
                TableUi::identityColumn('name', __('app.fields.name'), fn (Plan $record): string => $record->code)
                    ->searchable(['name', 'code'])
                    ->sortable(),
                TextColumn::make('service.name')
                    ->label(__('app.fields.service'))
                    ->placeholder('—')
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(),
                TextColumn::make('days')
                    ->label(__('app.fields.duration'))
                    ->formatStateUsing(fn ($state): ?string => filled($state)
                        ? trans_choice('app.staff_leave.days', (int) $state, ['count' => (int) $state])
                        : null)
                    ->placeholder('—')
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(),
                TextColumn::make('amount')
                    ->label(__('app.fields.price'))
                    ->money(Helpers::getCurrencyCode())
                    ->alignEnd()
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->label(__('app.fields.status')),
                TextColumn::make('description')
                    ->label(__('app.fields.description'))
                    ->limit(50)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->date('d M Y', AppConfig::timezone())
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('id')
                    ->label(__('app.fields.id'))
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateIcon(
                ! Service::exists() ? 'heroicon-o-cog-8-tooth' : 'heroicon-o-pencil-square'
            )
            ->emptyStateHeading(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.no_matching_plans');
                }

                if (! Service::exists()) {
                    return __('app.empty.no_records', ['records' => __('app.resources.services.plural')]);
                }

                return TableUi::emptyStateHeading($livewire, Plan::class, 'plans');
            })
            ->emptyStateDescription(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.try_adjusting_filters');
                }

                if (! Service::exists()) {
                    return __('app.empty.go_to_services_to_create');
                }

                return TableUi::emptyStateDescription($livewire, Plan::class, 'plans');
            })
            ->emptyStateActions([
                Action::make('clear_filters')
                    ->label(__('app.actions.clear_filters'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->outlined()
                    ->visible(fn ($livewire): bool => $livewire->getTable()->getActiveFiltersCount() > 0)
                    ->action(fn ($livewire) => $livewire->removeTableFilters()),
                Action::make('manage_service')
                    ->label(__('app.actions.manage_services'))
                    ->url(fn () => route('filament.admin.resources.services.index'))
                    ->icon('heroicon-o-arrow-right')
                    ->iconPosition('after')
                    ->hidden(fn ($livewire): bool => Service::exists() || $livewire->getTable()->getActiveFiltersCount() > 0),
                CreateAction::make()
                    ->modalWidth(Width::ExtraLarge)
                    ->modalHeading(__('app.actions.new', ['resource' => __('app.resources.plans.singular')]))
                    ->createAnother(false)
                    ->visible(fn ($livewire): bool => Service::exists()
                        && ! Plan::exists()
                        && $livewire->getTable()->getActiveFiltersCount() === 0),
            ])
            ->filters([
                SelectFilter::make('service_id')
                    ->label(__('app.fields.service'))
                    ->relationship('service', 'name')
                    ->searchable()
                    ->preload()
                    ->placeholder(__('app.common.all'))
                    ->columnSpanFull(),
                TableUi::numericRangeFilter(
                    name: 'duration',
                    column: 'days',
                    heading: __('app.fields.duration'),
                    minKey: 'min_duration',
                    maxKey: 'max_duration',
                    suffix: __('app.units.days'),
                    minBound: 1,
                    integer: true,
                    formatValue: fn (int|float $value): string => trans_choice('app.staff_leave.days', (int) $value, ['count' => (int) $value]),
                ),
                TableUi::numericRangeFilter(
                    name: 'price',
                    column: 'amount',
                    heading: __('app.fields.price'),
                    minKey: 'min_price',
                    maxKey: 'max_price',
                    prefix: Helpers::getCurrencySymbol(),
                    formatValue: fn (int|float $value): string => Helpers::formatCurrency((float) $value),
                ),
            ])
            ->recordAction('view')
            ->recordUrl(null)
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(['class' => 'hidden'], merge: true)
                    ->modalHeading(fn (Plan $record): HtmlString => new HtmlString(
                        '<span class="inline-flex flex-wrap items-center gap-2.5">'
                            .'<span>'.e($record->name).'</span>'
                            .($record->status instanceof Status
                                ? StatusBadge::render($record->status, Size::Medium)
                                : '')
                            .'</span>',
                    ))
                    ->modalWidth(Width::ExtraLarge)
                    ->modalCancelAction(false),
                ActionGroup::make([
                    ActionGroup::make([
                        StatusAction::make('mark_as_active', Status::Active)
                            ->color('gray')
                            ->label(__('app.actions.mark_as_active'))
                            ->modalHeading(__('app.actions.mark_as_active'))
                            ->modalDescription(fn (Plan $record): string => __('app.ui.confirm_mark_active', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_active'))
                            ->action(function (Plan $record, $livewire): void {
                                $record->update(['status' => Status::Active->value]);
                                Notification::make()
                                    ->title(__('app.notifications.plan_activated'))
                                    ->success()
                                    ->send();
                                $livewire->dispatch('plans-changed');
                            })
                            ->visible(fn (Plan $record): bool => $record->status === Status::Inactive),
                        StatusAction::make('mark_as_inactive', Status::Inactive)
                            ->color('gray')
                            ->label(__('app.actions.mark_as_inactive'))
                            ->modalHeading(__('app.actions.mark_as_inactive'))
                            ->modalDescription(fn (Plan $record): string => __('app.ui.confirm_mark_inactive', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_inactive'))
                            ->action(function (Plan $record, $livewire): void {
                                $record->update(['status' => Status::Inactive->value]);
                                Notification::make()
                                    ->title(__('app.notifications.plan_deactivated'))
                                    ->danger()
                                    ->send();
                                $livewire->dispatch('plans-changed');
                            })
                            ->visible(fn (Plan $record): bool => $record->status === Status::Active),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EditAction::make()
                            ->color('gray')
                            ->modalWidth(Width::ExtraLarge)
                            ->after(fn ($livewire) => $livewire->dispatch('plans-changed')),
                        DeleteAction::make()
                            ->color('danger')
                            ->after(fn ($livewire) => $livewire->dispatch('plans-changed')),
                    ])->dropdown(false),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(fn ($livewire) => $livewire->dispatch('plans-changed')),
                ]),
            ]);
    }
}
