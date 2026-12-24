<?php

namespace App\Filament\Resources\Members\Tables;

use App\Enums\Status;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionFormSupport;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\AppConfig;
use App\Support\Filament\MemberCommunicationActions;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberTable
{
    /**
     * Configure the member table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['currentSubscriptions.plan:id,name'])
                ->withMax('attendances as last_visit_at', 'checked_in_at')
                ->withCount([
                    'attendances as visits_last_30_days' => fn (Builder $query): Builder => $query
                        ->where('visited_on', '>=', Carbon::now(AppConfig::timezone())->subDays(29)->toDateString()),
                ]))
            ->columns([
                TableUi::identityColumn(
                    'name',
                    __('app.resources.members.singular'),
                    fn (Member $record): HtmlString => new HtmlString(
                        filled($record->contact)
                            ? '<span>'.e($record->code).'</span><span class="block sm:hidden">'.e($record->contact).'</span>'
                            : e($record->code),
                    ),
                )
                    ->searchable(['name', 'code', 'contact', 'email'])
                    ->sortable(),
                TextColumn::make('contact')
                    ->label(__('app.fields.phone'))
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable()
                    ->visibleFrom('sm'),
                TextColumn::make('subscription_summary')
                    ->label(__('app.resources.subscriptions.singular'))
                    ->state(fn (Member $record): HtmlString|string|null => self::subscriptionSummary($record))
                    ->description(fn (Member $record): ?string => self::subscriptionDescription($record))
                    ->placeholder(__('app.ui.no_active_subscription'))
                    ->visible(fn (): bool => auth()->user()?->can('viewAny', Subscription::class) ?? false)
                    ->extraAttributes(['class' => 'min-w-[11rem]'])
                    ->wrap()
                    ->toggleable()
                    ->visibleFrom('md'),
                TextColumn::make('last_visit_at')
                    ->label(__('app.fields.last_visit'))
                    ->state(fn (Member $record): ?HtmlString => self::formatLastVisit($record->last_visit_at))
                    ->tooltip(fn (Member $record): ?string => self::formatLastVisitTooltip($record->last_visit_at))
                    ->placeholder(__('app.attendance.never_visited'))
                    ->sortable()
                    ->wrap(false)
                    ->toggleable()
                    ->visibleFrom('md'),
                TextColumn::make('visits_last_30_days')
                    ->label(__('app.fields.visits_last_30_days'))
                    ->numeric()
                    ->sortable()
                    ->toggleable()
                    ->visibleFrom('xl'),
                TextColumn::make('status')
                    ->badge()
                    ->label(__('app.fields.status')),
                TextColumn::make('email')
                    ->label(__('app.fields.email'))
                    ->placeholder('—')
                    ->extraAttributes(['class' => 'min-w-[13rem] max-w-[20rem]'])
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('gender')
                    ->label(__('app.fields.gender'))
                    ->formatStateUsing(fn (?string $state): ?string => self::translatedOption('gender', $state))
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dob')
                    ->label(__('app.fields.dob'))
                    ->date('d M Y')
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label(__('app.fields.source'))
                    ->formatStateUsing(fn (?string $state): ?string => self::translatedOption('source', $state))
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('emergency_contact')
                    ->label(__('app.fields.emergency_contact'))
                    ->placeholder('—')
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->date('d M Y', AppConfig::timezone())
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('id')
                    ->label(__('app.fields.id'))
                    ->searchable()
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateIcon('heroicon-o-users')
            ->emptyStateHeading(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.no_matching_members');
                }

                return TableUi::emptyStateHeading($livewire, Member::class, 'members');
            })
            ->emptyStateDescription(function ($livewire): string {
                if ($livewire->getTable()->getActiveFiltersCount() > 0) {
                    return __('app.empty.try_adjusting_filters');
                }

                return TableUi::emptyStateDescription($livewire, Member::class, 'members');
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
                    ->hidden(fn ($livewire): bool => Member::exists() || $livewire->getTable()->getActiveFiltersCount() > 0),
            ])
            ->filters([
                SelectFilter::make('subscription_status')
                    ->label(__('app.fields.subscription_status'))
                    ->placeholder(__('app.common.all'))
                    ->visible(fn (): bool => auth()->user()?->can('viewAny', Subscription::class) ?? false)
                    ->options([
                        Status::Ongoing->value => Status::Ongoing->getLabel(),
                        Status::Expiring->value => Status::Expiring->getLabel(),
                        Status::Expired->value => Status::Expired->getLabel(),
                        'none' => __('app.ui.no_active_subscription'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;

                        if (blank($status)) {
                            return $query;
                        }

                        if ($status === 'none') {
                            $today = today(AppConfig::timezone());

                            return $query->whereDoesntHave(
                                'subscriptions',
                                fn (Builder $subscriptions): Builder => $subscriptions->currentAt($today),
                            );
                        }

                        return $query->whereHas(
                            'subscriptions',
                            fn (Builder $subscriptions): Builder => $subscriptions->where('status', $status),
                        );
                    }),
                SelectFilter::make('plan_id')
                    ->label(__('app.fields.plan'))
                    ->placeholder(__('app.common.all'))
                    ->visible(fn (): bool => auth()->user()?->can('viewAny', Subscription::class) ?? false)
                    ->searchable()
                    ->options(fn (): array => Plan::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): Builder {
                        $planId = $data['value'] ?? null;

                        if (blank($planId)) {
                            return $query;
                        }

                        $today = today(AppConfig::timezone());

                        return $query->whereHas(
                            'subscriptions',
                            fn (Builder $subscriptions): Builder => $subscriptions
                                ->currentAt($today)
                                ->where('plan_id', $planId),
                        );
                    }),
                SelectFilter::make('attendance_recency')
                    ->label(__('app.fields.last_visit'))
                    ->placeholder(__('app.common.all'))
                    ->options([
                        'today' => __('app.follow_up_timing.today'),
                        'last_7' => __('app.attendance.last_7_days'),
                        '7' => __('app.attendance.no_visit_for_days', ['days' => 7]),
                        '15' => __('app.attendance.no_visit_for_days', ['days' => 15]),
                        '30' => __('app.attendance.no_visit_for_days', ['days' => 30]),
                        'never' => __('app.attendance.never_visited'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (blank($value)) {
                            return $query;
                        }

                        $today = Carbon::now(AppConfig::timezone());

                        if ($value === 'never') {
                            return $query->whereDoesntHave('attendances');
                        }

                        if ($value === 'today') {
                            return $query->whereHas(
                                'attendances',
                                fn (Builder $attendanceQuery): Builder => $attendanceQuery
                                    ->where('visited_on', $today->toDateString()),
                            );
                        }

                        if ($value === 'last_7') {
                            return $query->whereHas(
                                'attendances',
                                fn (Builder $attendanceQuery): Builder => $attendanceQuery
                                    ->where('visited_on', '>=', $today->copy()->subDays(6)->toDateString()),
                            );
                        }

                        if (! is_numeric($value)) {
                            return $query;
                        }

                        $cutoff = $today->copy()->subDays((int) $value)->toDateString();

                        return $query
                            ->whereHas('attendances')
                            ->whereDoesntHave(
                                'attendances',
                                fn (Builder $attendanceQuery): Builder => $attendanceQuery
                                    ->where('visited_on', '>=', $cutoff),
                            );
                    })
                    ->columnSpanFull(),
                SelectFilter::make('source')
                    ->label(__('app.fields.source'))
                    ->placeholder(__('app.common.all'))
                    ->options([
                        'promotions' => __('app.options.source.promotions'),
                        'word_of_mouth' => __('app.options.source.word_of_mouth'),
                        'others' => __('app.options.source.others'),
                    ]),
                SelectFilter::make('gender')
                    ->label(__('app.fields.gender'))
                    ->placeholder(__('app.common.all'))
                    ->options([
                        'male' => __('app.options.gender.male'),
                        'female' => __('app.options.gender.female'),
                        'other' => __('app.options.gender.other'),
                    ]),
                TableUi::dateRangeFilter(
                    column: 'created_at',
                    name: 'date',
                    heading: __('app.fields.created_at'),
                    displayFormat: 'd-m-Y',
                ),
            ])
            ->recordActions([
                ViewAction::make()->hidden(),
                ActionGroup::make([
                    ActionGroup::make([
                        self::addSubscriptionAction()
                            ->color('gray'),
                        MemberCommunicationActions::sendWelcome()
                            ->color('gray'),
                        StatusAction::make('mark_as_active', Status::Active)
                            ->color('gray')
                            ->label(__('app.actions.mark_as_active'))
                            ->modalHeading(__('app.actions.mark_as_active'))
                            ->modalDescription(fn (Member $record): string => __('app.ui.confirm_mark_active', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_active'))
                            ->action(function (Member $record, $livewire): void {
                                $record->update(['status' => Status::Active->value]);
                                Notification::make()
                                    ->title(__('app.notifications.member_activated'))
                                    ->success()
                                    ->send();
                                $livewire->dispatch('members-changed');
                            })
                            ->visible(fn (Member $record): bool => $record->status === Status::Inactive),
                        StatusAction::make('mark_as_inactive', Status::Inactive)
                            ->color('gray')
                            ->label(__('app.actions.mark_as_inactive'))
                            ->modalHeading(__('app.actions.mark_as_inactive'))
                            ->modalDescription(fn (Member $record): string => __('app.ui.confirm_mark_inactive', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_inactive'))
                            ->action(function (Member $record, $livewire): void {
                                $record->update(['status' => Status::Inactive->value]);
                                Notification::make()
                                    ->title(__('app.notifications.member_deactivated'))
                                    ->danger()
                                    ->send();
                                $livewire->dispatch('members-changed');
                            })
                            ->visible(fn (Member $record): bool => $record->status === Status::Active),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EditAction::make()->color('gray'),
                        DeleteAction::make()
                            ->color('danger')
                            ->after(fn ($livewire) => $livewire->dispatch('members-changed')),
                    ])->dropdown(false),
                ]),
            ])
            ->recordUrl(fn (Member $record): string => MemberResource::getUrl('view', ['record' => $record]))
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(fn ($livewire) => $livewire->dispatch('members-changed')),
                    ForceDeleteBulkAction::make()
                        ->after(fn ($livewire) => $livewire->dispatch('members-changed')),
                    RestoreBulkAction::make()
                        ->after(fn ($livewire) => $livewire->dispatch('members-changed')),
                ]),
            ]);
    }

    public static function addSubscriptionAction(): Action
    {
        return Action::make('add_subscription')
            ->label(__('app.actions.add_subscription'))
            ->icon(Heroicon::OutlinedPlusCircle)
            ->modalHeading(__('app.actions.add_subscription'))
            ->modalSubmitActionLabel(__('filament-actions::create.single.modal.actions.create.label'))
            ->modalWidth(Width::SixExtraLarge)
            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->closeModalByClickingAway(false)
            ->authorize(fn (): bool => auth()->user()?->can('create', Subscription::class) ?? false)
            ->visible(function (?Member $record, $livewire): bool {
                $member = self::resolveTargetMember($record, $livewire);

                return $member instanceof Member && self::canAddSubscriptionFor($member);
            })
            ->schema(function (Schema $schema, ?Member $record, $livewire): Schema {
                $member = self::resolveTargetMember($record, $livewire);

                return SubscriptionForm::configure(
                    $schema->model(Subscription::class),
                    $member,
                );
            })
            ->action(function (Action $action, array $data, Schema $schema, ?Member $record, $livewire): void {
                $targetMember = self::resolveTargetMember($record, $livewire);
                $memberId = $targetMember instanceof Member ? $targetMember->id : ($data['member_id'] ?? null);

                $member = is_numeric($memberId)
                    ? MemberResource::getEloquentQuery()
                        ->whereKey((int) $memberId)
                        ->where('status', Status::Active->value)
                        ->first()
                    : null;

                if (! $member instanceof Member || ! (auth()->user()?->can('create', Subscription::class) ?? false)) {
                    $action->halt();
                }

                $submissionKey = $data['submission_key'] ?? null;
                unset($data['submission_key']);

                if (is_string($submissionKey) && $submissionKey !== '' && ! Cache::add("subscription_modal_submission:{$submissionKey}", true, now()->addMinutes(5))) {
                    $action->halt();
                }

                $data['member_id'] = $member->id;

                try {
                    SubscriptionFormSupport::createSubscriptionWithAuthoritativeInvoice($data, $schema, $member);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->warning()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title(__('filament-actions::create.single.notifications.created.title'))
                    ->success()
                    ->send();

                $livewire->dispatch('members-changed');
            });
    }

    private static function resolveTargetMember(?Member $record, mixed $livewire): ?Member
    {
        if ($record instanceof Member) {
            return $record;
        }

        if (is_object($livewire) && method_exists($livewire, 'getRecord')) {
            $resolved = $livewire->getRecord();

            return $resolved instanceof Member ? $resolved : null;
        }

        return null;
    }

    private static function canAddSubscriptionFor(Member $member): bool
    {
        return $member->status === Status::Active
            && (auth()->user()?->can('create', Subscription::class) ?? false);
    }

    private static function subscriptionSummary(Member $record): HtmlString|string|null
    {
        $subscriptions = $record->currentSubscriptions;

        if ($subscriptions->isEmpty()) {
            if (! self::canAddSubscriptionFor($record)) {
                return new HtmlString(
                    '<span class="text-gray-500 dark:text-gray-400">'.e(__('app.ui.no_active_subscription')).'</span>',
                );
            }

            $icon = Blade::render(
                '<x-filament::icon :icon="$icon" class="size-4 shrink-0" />',
                ['icon' => Heroicon::OutlinedPlusCircle],
            );

            $wireClick = 'mountAction(\'add_subscription\', {}, '.Js::from([
                'table' => true,
                'recordKey' => (string) $record->getKey(),
            ]).')';

            return new HtmlString(
                '<button type="button" x-on:click.stop wire:click.prevent.stop="'.e($wireClick).'" class="inline-flex items-center gap-1.5 whitespace-nowrap text-sm font-medium text-primary-600 transition hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300">'
                    .$icon
                    .'<span>'.e(__('app.actions.add_subscription')).'</span>'
                    .'</button>',
            );
        }

        if ($subscriptions->count() === 1) {
            return $subscriptions->first()?->plan?->name;
        }

        return __('app.ui.active_subscriptions_count', ['count' => $subscriptions->count()]);
    }

    private static function subscriptionDescription(Member $record): ?string
    {
        $subscriptions = $record->currentSubscriptions;

        if ($subscriptions->count() !== 1) {
            return null;
        }

        $endDate = $subscriptions->first()?->end_date;

        return $endDate ? __('app.fields.ends_on').' '.$endDate->format('d M Y') : null;
    }

    private static function formatLastVisit(?string $timestamp): ?HtmlString
    {
        if (blank($timestamp)) {
            return null;
        }

        $formatted = TableUi::calendarDate(
            Carbon::parse($timestamp),
            'd M Y',
            AppConfig::timezone(),
        );

        return $formatted instanceof HtmlString ? $formatted : null;
    }

    private static function formatLastVisitTooltip(?string $timestamp): ?string
    {
        if (blank($timestamp)) {
            return null;
        }

        return Carbon::parse($timestamp)
            ->timezone(AppConfig::timezone())
            ->format('d M Y, h:i A');
    }

    private static function translatedOption(string $group, ?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        $key = "app.options.{$group}.{$value}";

        return Lang::has($key) ? (string) __($key) : Str::headline($value);
    }
}
