<?php

namespace App\Filament\Widgets\Analytics;

use App\Filament\Resources\Subscriptions\Schemas\SubscriptionRenewalForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Helpers\Helpers;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use App\Support\Filament\TableUi;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Dashboard widget to monitor memberships that need attention.
 *
 * This widget is date-driven (not status-driven) so it stays accurate even if
 * the scheduled status-sync command hasn't run yet.
 */
class MembershipOverviewSubscriptionsTableWidget extends TableWidget
{
    protected static ?int $sort = -39;

    /**
     * @var int | string | array<string, int | null>
     */
    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 5,
    ];

    /**
     * Active tab key.
     *
     * @var 'expiring'|'expired'
     */
    public string $activeTab = 'expiring';

    /**
     * Reset pagination whenever the active tab changes.
     */
    public function updatedActiveTab(string $activeTab): void
    {
        if (! in_array($activeTab, ['expiring', 'expired'], true)) {
            $this->activeTab = 'expiring';

            return;
        }

        $this->resetPage();
    }

    /**
     * Render the table header including expiring/expired toggles.
     */
    private function tableHeader(): HtmlString
    {
        return new HtmlString(view('filament.widgets.analytics.tabbed-table-header', [
            'activeTab' => $this->activeTab,
            'title' => __('app.navigation.groups.memberships'),
            'tabs' => [
                'expiring' => __('app.status.expiring'),
                'expired' => __('app.status.expired'),
            ],
        ])->render());
    }

    /**
     * Build the query for the currently selected tab.
     *
     * @return Builder<Subscription>
     */
    protected function getActiveTabQuery(): Builder
    {
        return match ($this->activeTab) {
            'expired' => $this->getExpiredQuery(),
            default => $this->getExpiringSoonQuery(),
        };
    }

    /**
     * Query memberships that are expiring within the configured window.
     *
     * @return Builder<Subscription>
     */
    protected function getExpiringSoonQuery(): Builder
    {
        $today = CarbonImmutable::today(AppConfig::timezone());
        $end = $today->addDays(Helpers::getSubscriptionExpiringDays());

        return Subscription::query()
            ->with(['member', 'plan'])
            ->where('start_date', '<=', $today->toDateString())
            ->whereBetween('end_date', [$today->toDateString(), $end->toDateString()])
            ->orderBy('end_date');
    }

    /**
     * Query memberships that are already expired.
     *
     * @return Builder<Subscription>
     */
    protected function getExpiredQuery(): Builder
    {
        $today = CarbonImmutable::today(AppConfig::timezone());

        return Subscription::query()
            ->with(['member', 'plan'])
            ->where('end_date', '<', $today->toDateString())
            ->orderByDesc('end_date');
    }

    public function table(Table $table): Table
    {
        $today = CarbonImmutable::today(AppConfig::timezone())->toDateString();

        return $table
            ->heading(null)
            ->header(fn (): HtmlString => $this->tableHeader())
            ->columnManager(false)
            ->paginated(false)
            ->query(fn (): Builder => $this->getActiveTabQuery()->limit(5))
            ->columns([
                TextColumn::make('member.name')
                    ->label(__('app.fields.member'))
                    ->weight(FontWeight::Medium)
                    ->description(fn (Subscription $record): string => collect([
                        $record->member?->code,
                        $record->plan?->name,
                    ])->filter()->implode(' · '))
                    ->wrap()
                    ->extraCellAttributes(['class' => 'w-full']),
                TextColumn::make('expiry_summary')
                    ->label(__('app.fields.end_date'))
                    ->alignEnd()
                    ->state(fn (Subscription $record): string => $this->expiryLabel($record))
                    ->color(fn (Subscription $record): ?string => $this->calendarDaysUntilExpiry($record) === 0 ? 'warning' : null)
                    ->description(fn (Subscription $record): string => TableUi::calendarDate($record->end_date, showIcon: false))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap']),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('renew')
                        ->authorize(fn (Subscription $record): bool => auth()->user()?->can('update', $record) ?? false)
                        ->label(__('app.actions.renew'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('success')
                        ->modalHeading(__('app.titles.renew_subscription'))
                        ->modalSubmitActionLabel(__('app.actions.renew'))
                        ->modalWidth(Width::SixExtraLarge)
                        ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                        ->stickyModalHeader()
                        ->stickyModalFooter()
                        ->closeModalByClickingAway(false)
                        ->visible(function (Subscription $record) use ($today): bool {
                            if ($record->renewals()->exists()) {
                                return false;
                            }

                            return ! Subscription::query()
                                ->where('member_id', $record->member_id)
                                ->where('start_date', '>', $today)
                                ->exists();
                        })
                        ->schema(fn (Subscription $record): array => SubscriptionRenewalForm::schema($record))
                        ->action(function (Subscription $record, array $data, SubscriptionRenewalService $subscriptionRenewalService): void {
                            SubscriptionRenewalForm::handle($subscriptionRenewalService, $record, $data);
                        }),
                    ViewAction::make()
                        ->url(fn (Subscription $record): string => SubscriptionResource::getUrl('view', ['record' => $record])),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray'),
            ])
            ->emptyStateHeading(fn (): string => $this->activeTab === 'expired'
                ? __('app.widgets.no_expired_memberships')
                : __('app.widgets.no_expiring_memberships'))
            ->emptyStateDescription(fn (): string => $this->activeTab === 'expired'
                ? __('app.widgets.no_expired_memberships_description')
                : __('app.widgets.no_expiring_memberships_description'))
            ->defaultPaginationPageOption(5);
    }

    public function tableFooter(): ?View
    {
        if (! SubscriptionResource::canViewAny()) {
            return null;
        }

        return view('filament.widgets.analytics.memberships-footer', [
            'url' => SubscriptionResource::getUrl('index', ['tab' => $this->activeTab]),
            'label' => __('app.actions.view_subscriptions'),
        ]);
    }

    private function calendarDaysUntilExpiry(Subscription $record): int
    {
        $today = CarbonImmutable::today(AppConfig::timezone());
        $endDate = CarbonImmutable::createFromFormat('Y-m-d', $record->end_date->toDateString(), AppConfig::timezone())
            ->startOfDay();

        return (int) $today->diffInDays($endDate, false);
    }

    private function expiryLabel(Subscription $record): string
    {
        $days = $this->calendarDaysUntilExpiry($record);

        if ($days === 0) {
            return __('app.ui.expires_today');
        }

        if ($days === 1) {
            return __('app.follow_up_timing.tomorrow');
        }

        if ($days > 1) {
            return trans_choice('app.ui.days_left_count', $days, ['count' => $days]);
        }

        $elapsed = abs($days);

        return trans_choice('app.ui.days_ago_count', $elapsed, ['count' => $elapsed]);
    }
}
