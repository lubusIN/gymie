<?php

namespace App\Filament\Resources\Attendances\Tables;

use App\Models\Attendance;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\AppConfig;
use App\Support\AttendanceAlreadyRecorded;
use App\Support\Data;
use App\Support\Filament\TableUi;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/**
 * Shared attendance table configuration for the workspace and member profile.
 */
class AttendanceTable
{
    /**
     * Configure attendance history and optionally include member identity columns.
     */
    public static function configure(Table $table, bool $showMember = true): Table
    {
        return $table
            ->defaultSort('checked_in_at', 'desc')
            ->columns([
                TextColumn::make('member.code')
                    ->label(__('app.fields.member_code'))
                    ->searchable()
                    ->wrap(false)
                    ->visible($showMember),
                TextColumn::make('member.name')
                    ->label(__('app.resources.members.singular'))
                    ->extraAttributes(['class' => 'min-w-[10.5rem] sm:min-w-[12rem]'])
                    ->searchable()
                    ->visible($showMember),
                TextColumn::make('checked_in_at')
                    ->label(__('app.fields.checked_in_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone())
                    ->wrap(false)
                    ->sortable(),
                TextColumn::make('checkedInBy.name')
                    ->label(__('app.fields.checked_in_by'))
                    ->placeholder(__('app.placeholders.na'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                ...($showMember ? [] : [TableUi::dateRangeFilter('visited_on')]),
                SelectFilter::make('member')
                    ->relationship('member', 'name')
                    ->searchable()
                    ->preload()
                    ->visible($showMember),
            ])
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        EditAction::make()
                            ->color('gray')
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalWidth(Width::Small)
                            ->schema([
                                TextEntry::make('member_display')
                                    ->label(__('app.resources.members.singular'))
                                    ->state(fn (Attendance $record): string => "{$record->member->code} · {$record->member->name}"),
                                DateTimePicker::make('checked_in_at')
                                    ->label(__('app.fields.checked_in_at'))
                                    ->timezone(AppConfig::timezone())
                                    ->seconds(false)
                                    ->required(),
                                Textarea::make('reason')
                                    ->label(__('app.fields.reason'))
                                    ->rows(2)
                                    ->required(),
                            ])
                            ->using(function (Attendance $record, array $data, AttendanceService $service, EditAction $action): Attendance {
                                $user = auth()->user();
                                assert($user instanceof User);

                                try {
                                    return $service->correct(
                                        $record,
                                        Carbon::parse(Data::string($data['checked_in_at'] ?? null), config('app.timezone')),
                                        $user,
                                        Data::string($data['reason'] ?? null),
                                    );
                                } catch (AttendanceAlreadyRecorded|DomainException $exception) {
                                    Notification::make()
                                        ->title($exception->getMessage())
                                        ->danger()
                                        ->send();

                                    $action->halt();
                                }
                            }),
                    ])->dropdown(false),
                    ActionGroup::make([
                        DeleteAction::make()
                            ->color('danger')
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalWidth(Width::Small)
                            ->schema([
                                Textarea::make('reason')
                                    ->label(__('app.fields.reason'))
                                    ->rows(2)
                                    ->required(),
                            ])
                            ->using(function (Attendance $record, array $data, AttendanceService $service): bool {
                                $user = auth()->user();
                                assert($user instanceof User);

                                $service->delete($record, $user, Data::string($data['reason'] ?? null));

                                return true;
                            }),
                    ])->dropdown(false),
                ])->color('gray'),
            ])
            ->emptyStateIcon('heroicon-o-clipboard-document-check')
            ->emptyStateHeading(__('app.attendance.no_visits'))
            ->emptyStateDescription(__('app.attendance.no_visits_description'));
    }

    /**
     * Build the shared membership and outstanding-dues summary blocks for manual check-in modals.
     *
     * @return list<Component>
     */
    public static function checkInModalSections(): array
    {
        return [
            Group::make([
                Flex::make([
                    Text::make(__('app.fields.membership_status'))
                        ->size(TextSize::Small)
                        ->color('gray'),
                    TextEntry::make('membership_status')
                        ->hiddenLabel()
                        ->grow(false)
                        ->badge()
                        ->extraAttributes(['class' => '[&_.fi-badge]:!text-xs [&_.fi-badge]:!leading-4 [&_.fi-badge]:!font-medium [&_.fi-badge]:!px-2 [&_.fi-badge]:!py-[3px]'])
                        ->state(function (Get $get): string {
                            $memberId = $get('member_id');

                            if (! is_numeric($memberId)) {
                                return __('app.placeholders.select_member');
                            }

                            $subscription = self::currentSubscription($memberId);

                            return $subscription === null
                                ? __('app.attendance.no_current_membership')
                                : $subscription->status->getLabel();
                        })
                        ->color(function (Get $get): string {
                            $memberId = $get('member_id');

                            if (! is_numeric($memberId)) {
                                return 'gray';
                            }

                            $subscription = self::currentSubscription($memberId);

                            return $subscription === null
                                ? 'danger'
                                : $subscription->status->getColor();
                        }),
                ])
                    ->from('default')
                    ->verticallyAlignCenter()
                    ->extraAttributes(['class' => 'justify-between gap-3']),
                TextEntry::make('membership_plan')
                    ->hiddenLabel()
                    ->visible(fn (Get $get): bool => self::currentSubscription($get('member_id')) !== null)
                    ->size(TextSize::Small)
                    ->weight(FontWeight::Medium)
                    ->state(fn (Get $get): ?string => self::currentSubscription($get('member_id'))?->plan?->name ?? __('app.placeholders.na')),
                TextEntry::make('membership_expiry')
                    ->hiddenLabel()
                    ->visible(fn (Get $get): bool => self::currentSubscription($get('member_id')) !== null)
                    ->size('text-[13px] leading-5')
                    ->weight('font-normal')
                    ->color('gray')
                    ->state(function (Get $get): ?string {
                        $subscription = self::currentSubscription($get('member_id'));

                        return $subscription === null
                            ? null
                            : __('app.attendance.ends_on', [
                                'date' => $subscription->end_date->format('d M Y'),
                            ]);
                    }),
            ])->gap(false)->extraAttributes(['class' => '[&>.fi-grid]:gap-1.5']),
            Group::make([
                Flex::make([
                    Text::make(__('app.fields.outstanding_dues'))
                        ->size(TextSize::Small)
                        ->color('gray'),
                    TextEntry::make('outstanding_dues_warning')
                        ->hiddenLabel()
                        ->grow(false)
                        ->size(TextSize::Small)
                        ->weight(FontWeight::Medium)
                        ->color('warning')
                        ->state(fn (Get $get): ?string => self::outstandingDuesSummary($get('member_id'))),
                ])
                    ->from('default')
                    ->verticallyAlignCenter()
                    ->extraAttributes(['class' => 'justify-between gap-3']),
                Text::make(__('app.attendance.check_in_allowed_with_dues'))
                    ->color('gray')
                    ->extraAttributes(['class' => 'text-[13px] leading-5 font-normal']),
            ])
                ->visible(fn (Get $get): bool => (auth()->user()?->can('ViewAny:Invoice') ?? false)
                    && self::outstandingDuesSummary($get('member_id')) !== null)
                ->extraAttributes(['class' => '-mt-2 border-t border-gray-200 pt-4 dark:border-white/10 [&>.fi-grid]:gap-1.5'])
                ->gap(false),
        ];
    }

    private static function currentSubscription(mixed $memberId): ?Subscription
    {
        if (! is_numeric($memberId)) {
            return null;
        }

        return Member::query()
            ->find((int) $memberId)
            ?->currentSubscriptionAt(CarbonImmutable::now(AppConfig::timezone()));
    }

    private static function outstandingDuesSummary(mixed $memberId): ?string
    {
        if (! is_numeric($memberId)) {
            return null;
        }

        return Member::query()
            ->find((int) $memberId)
            ?->outstandingDuesSummary();
    }
}
