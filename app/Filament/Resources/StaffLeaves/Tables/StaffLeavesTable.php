<?php

namespace App\Filament\Resources\StaffLeaves\Tables;

use App\Enums\StaffLeaveType;
use App\Enums\Status;
use App\Filament\Resources\StaffLeaves\Schemas\StaffLeaveForm;
use App\Filament\Resources\StaffLeaves\Schemas\StaffLeaveInfolist;
use App\Filament\Resources\StaffLeaves\StaffLeaveResource;
use App\Models\StaffLeave;
use App\Support\Filament\StaffLeaveActions;
use App\Support\Filament\StatusBadge;
use App\Support\Filament\TableUi;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class StaffLeavesTable
{
    public static function configure(Table $table, bool $showStaff = true): Table
    {
        return TableUi::dropdownFilters($table)
            ->defaultSort('start_date', 'desc')
            ->recordAction('view')
            ->recordUrl(null)
            ->columns([
                TextColumn::make('staff.name')
                    ->label(__('app.staff_leave.staff_member'))
                    ->searchable()
                    ->visible($showStaff),
                TextColumn::make('type')
                    ->label(__('app.fields.leave_type')),
                TextColumn::make('start_date')
                    ->label(__('app.fields.start_date'))
                    ->state(fn (StaffLeave $record): ?string => TableUi::calendarDate($record->start_date))
                    ->html()
                    ->sortable(),
                TextColumn::make('end_date')
                    ->label(__('app.fields.end_date'))
                    ->state(fn (StaffLeave $record): ?string => TableUi::calendarDate($record->end_date))
                    ->html()
                    ->sortable(),
                TextColumn::make('duration')
                    ->label(__('app.fields.duration'))
                    ->state(fn (StaffLeave $record): string => trans_choice(
                        'app.staff_leave.days',
                        $record->durationInDays(),
                        ['count' => $record->durationInDays()],
                    )),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->color(fn (Status $state): string => $state->getColor()),
                TextColumn::make('reviewedBy.name')
                    ->label(__('app.fields.reviewed_by'))
                    ->placeholder(__('app.placeholders.na'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->dateTime('d M Y, h:i A')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('staff_id')
                    ->label(__('app.staff_leave.staff_member'))
                    ->relationship('staff', 'name')
                    ->searchable()
                    ->preload()
                    ->visible($showStaff),
                SelectFilter::make('type')
                    ->label(__('app.fields.leave_type'))
                    ->options(StaffLeaveType::class),
                TableUi::dateRangeFilter(
                    column: 'start_date',
                    endColumn: 'end_date',
                    heading: __('app.staff_leave.leave_period'),
                ),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modal()
                    ->url(null)
                    ->modalIcon(null)
                    ->modalAlignment(Alignment::Start)
                    ->modalHeading(fn (StaffLeave $record): HtmlString => new HtmlString(
                        '<span class="inline-flex flex-wrap items-center gap-2.5">'
                            .'<span>'.e($record->staff?->name ?? __('app.resources.staff_leaves.singular')).'</span>'
                            .StatusBadge::render($record->status)
                        .'</span>',
                    ))
                    ->modalCancelAction(false)
                    ->modalWidth(Width::ExtraLarge)
                    ->modalFooterActions(fn (StaffLeave $record): array => [
                        StaffLeaveActions::approve()->record($record),
                        StaffLeaveActions::reject()->record($record),
                        StaffLeaveActions::cancel()->color('gray')->record($record),
                    ])
                    ->schema(fn ($livewire, StaffLeave $record): array => StaffLeaveInfolist::configure(
                        Schema::make($livewire)->model($record)->record($record),
                    )->getComponents(withActions: false))
                    ->extraAttributes(['class' => 'hidden'], merge: true),
                TableUi::actionGroup(
                    primaryLabel: __('app.staff_leave.manage_request'),
                    primaryActions: [
                        StaffLeaveActions::approve(),
                        StaffLeaveActions::reject(),
                        StaffLeaveActions::cancel()->color('gray'),
                    ],
                    recordActions: [
                        EditAction::make()
                            ->color('gray')
                            ->modal()
                            ->url(null)
                            ->modalHeading(__('app.actions.edit', ['resource' => Str::lower(StaffLeaveResource::getModelLabel())]))
                            ->modalWidth(Width::TwoExtraLarge)
                            ->closeModalByClickingAway(false)
                            ->schema(fn (Schema $schema): Schema => StaffLeaveForm::configure($schema))
                            ->mutateDataUsing(fn (array $data, StaffLeave $record): array => StaffLeaveForm::enforceSelfServiceOwnership($data, $record)),
                        DeleteAction::make()->color('danger'),
                    ],
                    primaryVisible: fn (StaffLeave $record): bool => StaffLeaveActions::canManage($record),
                )
                    ->label(__('app.actions.record_actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->dropdown(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-calendar-days')
            ->emptyStateHeading(__('app.staff_leave.no_requests'))
            ->emptyStateDescription(__('app.staff_leave.no_requests_description'));
    }
}
