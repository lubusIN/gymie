<?php

namespace App\Filament\Resources\FollowUps\Tables;

use App\Enums\Status;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Resources\FollowUps\Schemas\FollowUpForm;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\User;
use App\Support\Data;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component;

class FollowUpTable
{
    public static function createAction(): CreateAction
    {
        return CreateAction::make()
            ->createAnother(false)
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(__('app.actions.new_follow_up'))
            ->modalSubmitActionLabel(__('app.actions.schedule'))
            ->modalWidth(Width::Small)
            ->using(function (array $data): FollowUp {
                $enquiry = Enquiry::query()->findOrFail($data['enquiry_id']);
                Gate::authorize('update', $enquiry);

                return $enquiry->scheduleFollowUp($data['method'], $data['schedule_date']);
            });
    }

    public static function markAsDoneAction(bool $dispatchRefresh = false): Action
    {
        return StatusAction::make('mark_as_done', Status::Done)
            ->color('gray')
            ->label(__('app.actions.mark_as_completed'))
            ->authorize('update')
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(__('app.actions.mark_as_completed'))
            ->modalDescription(fn (FollowUp $record): string => __('app.descriptions.mark_follow_up_done', [
                'name' => $record->enquiry?->name ?? __('app.resources.enquiries.singular'),
            ]))
            ->modalSubmitActionLabel(__('app.actions.mark_as_completed'))
            ->modalWidth(Width::Small)
            ->fillForm(fn (FollowUp $record): array => [
                'user_id' => User::query()->whereKey(auth()->id())->exists() ? auth()->id() : $record->user_id,
                'outcome' => $record->outcome,
            ])
            ->schema([
                Select::make('user_id')
                    ->label(__('app.fields.handled_by'))
                    ->relationship(name: 'user', titleAttribute: 'name')
                    ->placeholder(__('app.placeholders.select_handler'))
                    ->searchable()
                    ->preload()
                    ->required(),
                Textarea::make('outcome')
                    ->label(__('app.fields.outcome'))
                    ->placeholder(__('app.placeholders.follow_up_outcome'))
                    ->rows(4)
                    ->required(),
            ])
            ->action(function (array $data, FollowUp $record, Component $livewire) use ($dispatchRefresh): void {
                $completed = $record->getConnection()->transaction(function () use ($data, $record): bool {
                    $locked = FollowUp::query()->lockForUpdate()->findOrFail($record->getKey());

                    if ($locked->status !== Status::Pending) {
                        return false;
                    }

                    $locked->update([
                        'user_id' => $data['user_id'],
                        'outcome' => $data['outcome'],
                        'status' => Status::Done->value,
                    ]);

                    return true;
                }, 3);

                if (! $completed) {
                    Notification::make()
                        ->title(__('app.notifications.follow_up_already_completed'))
                        ->warning()
                        ->send();

                    return;
                }

                if ($dispatchRefresh) {
                    $livewire->dispatch('enquiry-follow-ups-changed');
                }

                if (method_exists($livewire, 'resetCachedTabs')) {
                    $livewire->resetCachedTabs();
                }

                Notification::make()
                    ->title(__('app.notifications.follow_up_marked_as_done'))
                    ->success()
                    ->send();
            })
            ->visible(fn (FollowUp $record): bool => $record->status === Status::Pending);
    }

    public static function editAction(): EditAction
    {
        return EditAction::make()
            ->color('gray')
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(__('app.actions.edit_follow_up'))
            ->modalWidth(Width::Small)
            ->schema(FollowUpForm::scheduleFields())
            ->after(function (Component $livewire): void {
                if (method_exists($livewire, 'resetCachedTabs')) {
                    $livewire->resetCachedTabs();
                }
            })
            ->hidden(fn (FollowUp $record): bool => $record->status !== Status::Pending);
    }

    public static function viewAction(): ViewAction
    {
        return ViewAction::make()
            ->color('gray')
            ->modalHeading(function (FollowUp $record): HtmlString {
                $badge = '';

                if ($record->status !== null) {
                    $displayStatus = $record->displayStatus();
                    $badge = Blade::render(
                        '<x-filament::badge :color="$color" size="md">{{ $label }}</x-filament::badge>',
                        [
                            'color' => $displayStatus['color'],
                            'label' => $displayStatus['label'],
                        ],
                    );
                }

                return new HtmlString(
                    '<span class="inline-flex flex-wrap items-center gap-2.5">'
                        .'<span>'.e(__('app.titles.follow_up_details')).'</span>'
                        .$badge
                        .'</span>',
                );
            })
            ->modalWidth(Width::Large)
            ->modalCancelAction(false)
            ->schema(fn (Schema $schema): Schema => FollowUpResource::infolist($schema));
    }

    public static function viewEnquiryAction(): Action
    {
        return Action::make('view_enquiry')
            ->label(__('app.actions.view_enquiry'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->authorize(fn (FollowUp $record): bool => $record->enquiry !== null
                && (auth()->user()?->can('view', $record->enquiry) ?? false))
            ->url(fn (FollowUp $record): ?string => $record->enquiry_id
                ? EnquiryResource::getUrl('view', ['record' => $record->enquiry_id])
                : null)
            ->visible(fn (FollowUp $record): bool => $record->enquiry_id !== null);
    }

    /**
     * Get the follow-up table column definitions.
     *
     * @return array<int, Column>
     */
    public static function getColumns(): array
    {
        return [
            TextColumn::make('enquiry.name')
                ->label(__('app.resources.enquiries.singular'))
                ->weight(FontWeight::Medium)
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                    'enquiry',
                    fn (Builder $enquiryQuery): Builder => $enquiryQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('contact', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"),
                ))
                ->description(function (FollowUp $record): HtmlString {
                    $contactLine = filled($record->enquiry?->contact)
                        ? $record->enquiry->contact
                        : (filled($record->enquiry?->email) ? $record->enquiry->email : null);
                    $methodLabel = self::methodLabel($record->method);

                    if ($contactLine === null) {
                        return new HtmlString('<span class="block sm:hidden">'.e($methodLabel).'</span>');
                    }

                    return new HtmlString(
                        '<span>'.e($contactLine).'</span><span class="block sm:hidden">'.e($methodLabel).'</span>',
                    );
                })
                ->url(fn (FollowUp $record): ?string => $record->enquiry_id
                    ? EnquiryResource::getUrl('view', ['record' => $record->enquiry_id])
                    : null)
                ->extraAttributes(['class' => 'min-w-[10.5rem] sm:min-w-[12.5rem]'])
                ->wrap(),
            TextColumn::make('method')
                ->label(__('app.fields.method'))
                ->formatStateUsing(fn (?string $state): string => self::methodLabel($state))
                ->wrap(false)
                ->visibleFrom('sm'),
            TextColumn::make('schedule_date')
                ->label(__('app.fields.schedule_date'))
                ->state(fn (FollowUp $record): HtmlString => self::formatScheduleDate($record))
                ->tooltip(fn (FollowUp $record): ?string => $record->schedule_date?->format('d M Y'))
                ->sortable()
                ->wrap(false),
            TextColumn::make('user.name')
                ->label(__('app.fields.handled_by'))
                ->state(fn (FollowUp $record): ?HtmlString => $record->status === Status::Done
                    ? self::formatStaffOwner($record->user)
                    : null)
                ->placeholder('—')
                ->wrap(false)
                ->visibleFrom('md'),
            TextColumn::make('status')
                ->label(__('app.fields.status'))
                ->badge()
                ->state(fn (FollowUp $record): string => $record->displayStatus()['label'])
                ->color(fn (FollowUp $record): string => $record->displayStatus()['color']),
            TextColumn::make('outcome')
                ->label(__('app.fields.outcome'))
                ->toggleable(isToggledHiddenByDefault: true)
                ->placeholder(__('app.placeholders.na'))
                ->limit(40)
                ->tooltip(function (TextColumn $column): ?string {
                    $state = Data::nullableString($column->getState());

                    if ($state === null || strlen($state) <= $column->getCharacterLimit()) {
                        return null;
                    }

                    return $state;
                }),
        ];
    }

    /**
     * Configure the follow-up table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(function (Builder $query, Component $livewire): Builder {
                $query->with(['enquiry', 'user']);

                $tableSortColumn = data_get($livewire, 'tableSortColumn');
                if (filled($tableSortColumn)) {
                    return $query;
                }

                $activeTab = data_get($livewire, 'activeTab');

                if ($activeTab === 'completed') {
                    return $query->orderBy('updated_at', 'desc')->orderBy('id', 'desc');
                }

                if (in_array($activeTab, ['overdue', 'today', 'upcoming'], true)) {
                    return $query->orderBy('schedule_date', 'asc')->orderBy('id', 'asc');
                }

                return $query
                    ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END ASC', [Status::Done->value])
                    ->orderByRaw('CASE WHEN status = ? THEN schedule_date END ASC', [Status::Pending->value])
                    ->orderByRaw('CASE WHEN status = ? THEN updated_at END DESC', [Status::Done->value])
                    ->orderByRaw('CASE WHEN status = ? THEN id END ASC', [Status::Pending->value])
                    ->orderBy('id', 'desc');
            })
            ->columns(static::getColumns())
            ->emptyStateIcon('heroicon-o-calendar')
            ->emptyStateHeading(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.no_matching_follow_ups');
                }

                return static::emptyStateHeadingForTab(data_get($livewire, 'activeTab'));
            })
            ->emptyStateDescription(function ($livewire): ?string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.try_adjusting_filters');
                }

                return null;
            })
            ->emptyStateActions([
                Action::make('clear_filters')
                    ->label(__('app.actions.clear_filters'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->outlined()
                    ->visible(fn ($livewire): bool => $livewire->getTable()->getActiveFiltersCount() > 0)
                    ->action(fn ($livewire) => $livewire->removeTableFilters()),
            ])
            ->filters(static::getTableFilters())
            ->recordAction('view')
            ->recordActions(static::getTableActions())
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(function (Component $livewire): void {
                            if (method_exists($livewire, 'resetCachedTabs')) {
                                $livewire->resetCachedTabs();
                            }
                        }),
                ]),
            ]);
    }

    /**
     * Get table filter definitions.
     *
     * @return array<int, Filter|SelectFilter>
     */
    public static function getTableFilters(): array
    {
        return [
            SelectFilter::make('user_id')
                ->label(__('app.fields.handled_by'))
                ->placeholder(__('app.common.all'))
                ->searchable()
                ->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all())
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    filled($data['value'] ?? null),
                    fn (Builder $query): Builder => $query
                        ->where('status', Status::Done->value)
                        ->where('user_id', $data['value']),
                )),
            SelectFilter::make('method')
                ->label(__('app.fields.method'))
                ->placeholder(__('app.common.all'))
                ->options(FollowUpForm::methodOptions()),
            TableUi::dateRangeFilter(
                column: 'schedule_date',
                name: 'schedule_date_range',
                heading: __('app.fields.schedule_date'),
                displayFormat: 'd-m-Y',
            ),
        ];
    }

    /**
     * Get table action definitions.
     *
     * @return array<int, Action|ActionGroup>
     */
    public static function getTableActions(): array
    {
        return [
            self::viewAction()->extraAttributes(['class' => 'hidden'], merge: true),
            ActionGroup::make([
                ActionGroup::make([
                    self::markAsDoneAction(),
                    self::viewEnquiryAction(),
                ])->dropdown(false),
                ActionGroup::make([
                    self::editAction(),
                    DeleteAction::make()
                        ->color('danger')
                        ->after(function (Component $livewire): void {
                            if (method_exists($livewire, 'resetCachedTabs')) {
                                $livewire->resetCachedTabs();
                            }
                        }),
                ])->dropdown(false),
            ]),
        ];
    }

    public static function emptyStateHeadingForTab(?string $activeTab): string
    {
        return match ($activeTab) {
            'overdue' => __('app.empty.no_overdue_follow_ups'),
            'today' => __('app.empty.no_today_follow_ups'),
            'upcoming' => __('app.empty.no_upcoming_follow_ups'),
            'completed' => __('app.empty.no_done_follow_ups'),
            default => __('app.empty.no_follow_ups'),
        };
    }

    public static function methodLabel(?string $state): string
    {
        if (blank($state)) {
            return __('app.placeholders.na');
        }

        $key = 'app.options.follow_up_method.'.$state;

        return Lang::has($key) ? __($key) : Str::headline($state);
    }

    private static function formatScheduleDate(FollowUp $record): HtmlString
    {
        return TableUi::formatFollowUpDate(
            $record->schedule_date,
            showUrgency: false,
        );
    }

    private static function formatStaffOwner(?User $user): ?HtmlString
    {
        if (! $user) {
            return null;
        }

        $name = trim((string) $user->name);
        $avatarUrl = $user->getFilamentAvatarUrl();

        if ($avatarUrl !== null) {
            $avatar = Blade::render(
                '<x-filament::avatar :src="$src" :alt="$alt" size="sm" class="shrink-0" />',
                ['src' => $avatarUrl, 'alt' => $name],
            );
        } else {
            $avatar = '<span class="fi-avatar fi-circular fi-size-sm inline-flex shrink-0 items-center justify-center bg-gray-200 text-xs font-medium text-gray-700 dark:bg-gray-700 dark:text-gray-200">'
                .e(self::userInitials($name))
                .'</span>';
        }

        return new HtmlString(
            '<span class="inline-flex items-center gap-2">'
                .$avatar
                .'<span class="truncate">'.e($name).'</span>'
                .'</span>',
        );
    }

    private static function userInitials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return '?';
        }

        if (count($parts) === 1) {
            return Str::upper(Str::substr($parts[0], 0, 2));
        }

        return Str::upper(Str::substr($parts[0], 0, 1).Str::substr($parts[count($parts) - 1], 0, 1));
    }
}
