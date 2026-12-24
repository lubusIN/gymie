<?php

namespace App\Filament\Resources\Enquiries\Tables;

use App\Enums\Status;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\Service;
use App\Models\User;
use App\Support\AppConfig;
use App\Support\Filament\EnquiryPipelineActions;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

class EnquiryTable
{
    /**
     * Configure the enquiry table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'member',
                'nextFollowUp',
                'user',
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label(__('app.fields.name'))
                    ->weight(FontWeight::Medium)
                    ->searchable(['name', 'contact', 'email'])
                    ->sortable()
                    ->description(function (Enquiry $record): ?HtmlString {
                        $contactLine = filled($record->contact)
                            ? $record->contact
                            : (filled($record->email) ? $record->email : null);
                        $followUpHtml = self::formatNextFollowUp($record)->toHtml();

                        if ($contactLine === null) {
                            return new HtmlString('<span class="block sm:hidden">'.$followUpHtml.'</span>');
                        }

                        return new HtmlString(
                            '<span>'.e($contactLine).'</span><span class="mt-1 block sm:hidden">'.$followUpHtml.'</span>',
                        );
                    })
                    ->extraAttributes(['class' => 'min-w-[10.5rem] sm:min-w-[12.5rem]'])
                    ->wrap(),
                TextColumn::make('interested_in')
                    ->label(__('app.fields.interested_in'))
                    ->state(function (Enquiry $record): ?array {
                        $services = self::selectedServices($record);

                        if ($services === []) {
                            return null;
                        }

                        if (count($services) === 1) {
                            return [$services[0]];
                        }

                        return [$services[0], '+'.(count($services) - 1)];
                    })
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->tooltip(function (Enquiry $record): ?string {
                        $services = self::selectedServices($record);

                        return count($services) > 1 ? implode(', ', $services) : null;
                    })
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label(__('app.fields.source'))
                    ->formatStateUsing(function (?string $state): ?string {
                        if (blank($state)) {
                            return null;
                        }

                        $key = 'app.options.source.'.$state;

                        return Lang::has($key) ? (string) __($key) : Str::headline($state);
                    })
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable()
                    ->visibleFrom('xl'),
                TextColumn::make('user.name')
                    ->label(__('app.fields.lead_owner'))
                    ->formatStateUsing(fn (?string $state, Enquiry $record): ?HtmlString => self::formatLeadOwner($record->user))
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable()
                    ->visibleFrom('lg'),
                TextColumn::make('next_follow_up_display')
                    ->label(__('app.fields.next_follow_up'))
                    ->state(fn (Enquiry $record): HtmlString => self::formatNextFollowUp($record))
                    ->tooltip(fn (Enquiry $record): ?string => $record->nextFollowUp?->schedule_date?->format('d M Y'))
                    ->wrap(false)
                    ->visibleFrom('sm'),
                TextColumn::make('status')
                    ->badge()
                    ->label(__('app.fields.status')),
                TextColumn::make('id')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->wrap(false)
                    ->label(__('app.fields.id')),
                TextColumn::make('date')
                    ->sortable()
                    ->date('d-m-Y')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label(__('app.fields.date')),
                TextColumn::make('start_by')
                    ->date('d-m-Y')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label(__('app.fields.start_by')),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateIcon('heroicon-o-phone')
            ->emptyStateHeading(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.no_matching_enquiries');
                }

                return TableUi::emptyStateHeading($livewire, Enquiry::class, 'enquiries');
            })
            ->emptyStateDescription(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.try_adjusting_filters');
                }

                return TableUi::emptyStateDescription($livewire, Enquiry::class, 'enquiries');
            })
            ->emptyStateActions([
                Action::make('clear_filters')
                    ->label(__('app.actions.clear_filters'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->outlined()
                    ->visible(fn ($livewire): bool => $livewire->getTable()->getActiveFiltersCount() > 0)
                    ->action(fn ($livewire) => $livewire->removeTableFilters()),
                CreateAction::make()
                    ->hidden(fn ($livewire): bool => Enquiry::exists() || $livewire->getTable()->getActiveFiltersCount() > 0),
            ])
            ->filters([
                Filter::make('follow_up_timing')
                    ->schema([
                        Select::make('period')
                            ->label(__('app.fields.next_follow_up'))
                            ->placeholder(__('app.common.all'))
                            ->options([
                                'overdue' => __('app.follow_up_timing.overdue'),
                                'today' => __('app.follow_up_timing.today'),
                                'tomorrow' => __('app.follow_up_timing.tomorrow'),
                                'upcoming' => __('app.follow_up_timing.upcoming'),
                                'not_scheduled' => __('app.placeholders.not_scheduled'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $today = today(AppConfig::timezone());
                        $todayDate = $today->toDateString();
                        $tomorrowDate = $today->copy()->addDay()->toDateString();
                        $period = $data['period'] ?? null;

                        if (! filled($period)) {
                            return $query;
                        }

                        if ($period === 'not_scheduled') {
                            return $query
                                ->whereIn('status', [Status::Lead->value, Status::FollowUpScheduled->value])
                                ->whereDoesntHave('nextFollowUp');
                        }

                        return $query->whereHas(
                            'nextFollowUp',
                            fn (Builder $followUps): Builder => match ($period) {
                                'overdue' => $followUps->whereDate('schedule_date', '<', $todayDate),
                                'today' => $followUps->whereDate('schedule_date', $todayDate),
                                'tomorrow' => $followUps->whereDate('schedule_date', $tomorrowDate),
                                'upcoming' => $followUps->whereDate('schedule_date', '>', $todayDate),
                                default => $followUps,
                            },
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $period = $data['period'] ?? null;

                        if (blank($period)) {
                            return [];
                        }

                        $label = match ($period) {
                            'overdue' => __('app.follow_up_timing.overdue'),
                            'today' => __('app.follow_up_timing.today'),
                            'tomorrow' => __('app.follow_up_timing.tomorrow'),
                            'upcoming' => __('app.follow_up_timing.upcoming'),
                            'not_scheduled' => __('app.placeholders.not_scheduled'),
                            default => null,
                        };

                        return $label !== null
                            ? [Indicator::make(__('app.fields.next_follow_up').': '.$label)->removeField('period')]
                            : [];
                    })
                    ->columnSpanFull(),
                Filter::make('user')
                    ->schema([
                        Select::make('owner')
                            ->label(__('app.fields.lead_owner'))
                            ->placeholder(__('app.common.all'))
                            ->searchable()
                            ->options(fn (): array => [
                                'me' => __('app.fields.assigned_to_me'),
                                ...User::query()->orderBy('name')->pluck('name', 'id')->all(),
                                'unassigned' => __('app.activity.unassigned'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $owner = $data['owner'] ?? null;

                        if (blank($owner)) {
                            return $query;
                        }

                        return match ($owner) {
                            'me' => $query->where('user_id', auth()->id()),
                            'unassigned' => $query->whereNull('user_id'),
                            default => $query->where('user_id', $owner),
                        };
                    })
                    ->indicateUsing(function (array $data): array {
                        $owner = $data['owner'] ?? null;

                        if (blank($owner)) {
                            return [];
                        }

                        $label = match ($owner) {
                            'me' => __('app.fields.assigned_to_me'),
                            'unassigned' => __('app.activity.unassigned'),
                            default => User::query()->whereKey($owner)->value('name'),
                        };

                        return filled($label)
                            ? [Indicator::make(__('app.fields.lead_owner').': '.$label)->removeField('owner')]
                            : [];
                    }),
                SelectFilter::make('source')
                    ->label(__('app.fields.source'))
                    ->placeholder(__('app.common.all'))
                    ->options([
                        'promotions' => __('app.options.source.promotions'),
                        'word_of_mouth' => __('app.options.source.word_of_mouth'),
                        'others' => __('app.options.source.others'),
                    ]),
                Filter::make('interested_in')
                    ->schema([
                        Select::make('services')
                            ->label(__('app.fields.interested_in'))
                            ->placeholder(__('app.placeholders.select_services'))
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => Service::query()->orderBy('name')->pluck('name', 'name')->all()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $services = array_values(array_filter(
                            is_array($data['services'] ?? null) ? $data['services'] : [],
                            fn (mixed $service): bool => is_string($service) && filled($service),
                        ));

                        if ($services === []) {
                            return $query;
                        }

                        return $query->where(function (Builder $query) use ($services): void {
                            foreach ($services as $service) {
                                $query->orWhereJsonContains('interested_in', $service);
                            }
                        });
                    })
                    ->indicateUsing(function (array $data): array {
                        $services = array_values(array_filter(
                            is_array($data['services'] ?? null) ? $data['services'] : [],
                            fn (mixed $service): bool => is_string($service) && filled($service),
                        ));

                        if ($services === []) {
                            return [];
                        }

                        return [
                            Indicator::make('Interested in: '.implode(', ', $services))
                                ->removeField('services'),
                        ];
                    })
                    ->columnSpanFull(),
                TableUi::dateRangeFilter(
                    column: 'date',
                    name: 'date',
                    heading: __('app.fields.enquiry_date'),
                    displayFormat: 'd-m-Y',
                ),
            ])
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        EnquiryPipelineActions::scheduleFollowUp()->color('gray'),
                        EnquiryPipelineActions::convertToMember()->color('gray'),
                        EnquiryPipelineActions::addNote()->color('gray'),
                        EnquiryPipelineActions::markAsLost()->color('gray'),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EnquiryPipelineActions::viewMember()->color('gray'),
                        EditAction::make()->color('gray'),
                        DeleteAction::make()->color('danger'),
                    ])->dropdown(false),
                ]),
            ])->recordUrl(fn ($record): string => route('filament.admin.resources.enquiries.view', $record->id))
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @return list<string>
     */
    private static function selectedServices(Enquiry $record): array
    {
        return array_values(array_filter(
            is_array($record->interested_in) ? $record->interested_in : [],
            fn (mixed $service): bool => is_string($service) && filled($service),
        ));
    }

    private static function formatLeadOwner(?User $user): ?HtmlString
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
                .e(TableUi::initials($name))
                .'</span>';
        }

        return new HtmlString(
            '<span class="inline-flex items-center gap-2">'
                .$avatar
                .'<span class="truncate">'.e($name).'</span>'
                .'</span>',
        );
    }

    private static function formatNextFollowUp(Enquiry $record): HtmlString
    {
        $date = $record->nextFollowUp?->schedule_date;

        if ($date === null && in_array($record->status, [Status::Lead, Status::FollowUpScheduled], true)) {
            return self::formatScheduleAction($record);
        }

        return TableUi::formatFollowUpDate($date);
    }

    private static function formatScheduleAction(Enquiry $record): HtmlString
    {
        $user = auth()->user();
        $canSchedule = ($user?->can('update', $record) ?? false)
            && ($user?->can('create', FollowUp::class) ?? false);

        if (! $canSchedule) {
            return new HtmlString(
                '<span class="text-gray-500 dark:text-gray-400">'.e(__('app.placeholders.not_scheduled')).'</span>',
            );
        }

        $wireClick = 'mountAction(\'schedule_follow_up\', {}, '.Js::from([
            'table' => true,
            'recordKey' => (string) $record->getKey(),
        ]).')';

        $calendarPlusIcon = '<svg class="size-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">'
            .'<path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5m-9-6v4.5m-2.25-2.25h4.5" />'
            .'</svg>';

        return new HtmlString(
            '<button type="button" x-on:click.stop wire:click.prevent.stop="'.e($wireClick).'" class="inline-flex items-center gap-1.5 whitespace-nowrap text-sm font-medium text-primary-600 transition hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300">'
                .$calendarPlusIcon
                .'<span>'.e(__('app.actions.schedule')).'</span>'
                .'</button>',
        );
    }
}
