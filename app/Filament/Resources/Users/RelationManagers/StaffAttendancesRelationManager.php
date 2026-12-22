<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Support\Filament\TableUi;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only staff attendance history embedded in a staff profile.
 */
class StaffAttendancesRelationManager extends RelationManager
{
    protected static string $relationship = 'staffAttendances';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.resources.attendance.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return TableUi::dropdownFilters($table, width: Width::Small, columns: 1)
            ->heading(__('app.ui.attendance_history'))
            ->extraAttributes(['class' => 'gymie-attendance-history-table'], merge: true)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('checkedInBy'))
            ->defaultSort('checked_in_at', 'desc')
            ->content(fn (Table $table): View => view(
                'filament.resources.members.relation-managers.attendance-timeline',
                ['records' => $table->getRecords()],
            ))
            ->filters([
                TableUi::dateRangeFilter('visited_on'),
            ])
            ->paginated([10])
            ->searchable(false)
            ->columnManager(false)
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-calendar-days')
            ->emptyStateHeading(__('app.empty.no_records', ['records' => __('app.resources.attendance.plural')]));
    }
}
