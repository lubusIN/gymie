<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\StaffActivities\Tables\StaffActivitiesTable;
use App\Support\Filament\TableUi;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff profile activity timeline with date, module, and action filters.
 */
class StaffActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'staffActivities';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.activity.title');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return TableUi::dropdownFilters($table, width: Width::Small, columns: 1)
            ->heading('')
            ->extraAttributes(['class' => 'gymie-attendance-history-table'], merge: true)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('subject'))
            ->defaultSort('created_at', 'desc')
            ->content(fn (Table $table): View => view(
                'filament.resources.users.relation-managers.staff-activity-timeline',
                ['records' => $table->getRecords()],
            ))
            ->filters([
                SelectFilter::make('event')
                    ->label(__('app.staff_activity.action'))
                    ->options([
                        'created' => __('app.staff_activity.events.created'),
                        'updated' => __('app.staff_activity.events.updated'),
                        'deleted' => __('app.staff_activity.events.deleted'),
                        'restored' => __('app.staff_activity.events.restored'),
                        'force_deleted' => __('app.staff_activity.events.force_deleted'),
                    ]),
                SelectFilter::make('subject_type')
                    ->label(__('app.staff_activity.module'))
                    ->options(StaffActivitiesTable::moduleOptions()),
                TableUi::dateRangeFilter(
                    column: 'created_at',
                    name: 'created_at',
                    heading: __('app.fields.created_at'),
                ),
            ])
            ->paginated([10])
            ->searchable(false)
            ->columnManager(false)
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-clock')
            ->emptyStateHeading(__('app.activity.empty_title'))
            ->emptyStateDescription(__('app.staff_activity.empty'));
    }
}
