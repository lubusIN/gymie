<?php

namespace App\Filament\Widgets\Analytics;

use App\Enums\Status;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Member;
use App\Models\Subscription;
use App\Services\Analytics\AnalyticsService;
use App\Support\Analytics\AnalyticsDateRange;
use App\Support\Filament\AuthorizesFinancialWidget;
use App\Support\Filament\MetricTrend;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Membership insights widget.
 */
class MembershipMetricsWidget extends StatsOverviewWidget
{
    use AuthorizesFinancialWidget;
    use InteractsWithPageFilters;

    protected static ?int $sort = -41;

    protected int|string|array $columnSpan = 'full';

    /**
     * @var int | array<string, ?int> | null
     */
    protected int|array|null $columns = 4;

    protected static function financialModels(): array
    {
        return [
            Member::class,
            Subscription::class,
        ];
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $range = AnalyticsDateRange::fromFilters($this->pageFilters);
        $service = app(AnalyticsService::class);
        $metrics = $service->membershipMetrics($range);

        $previous = $service->membershipMetrics($range->previous());
        $countFormatter = static fn (float $change): string => ($change > 0 ? '+' : '').(int) round($change);

        $activeDelta = MetricTrend::delta(
            $metrics['active_members'],
            $previous['active_members'],
            MetricTrend::HIGHER_IS_BETTER,
            $countFormatter,
        );
        $signupDelta = MetricTrend::delta(
            $metrics['new_signups'],
            $previous['new_signups'],
            MetricTrend::HIGHER_IS_BETTER,
            $countFormatter,
        );
        $renewalDelta = MetricTrend::delta(
            $metrics['renewals'],
            $previous['renewals'],
            MetricTrend::HIGHER_IS_BETTER,
            $countFormatter,
        );
        $expiredDelta = MetricTrend::delta(
            $metrics['expired_not_renewed'],
            $previous['expired_not_renewed'],
            MetricTrend::LOWER_IS_BETTER,
            $countFormatter,
        );

        $startDate = $range->start->toDateString();
        $endDate = $range->end->toDateString();
        $canViewMembers = MemberResource::canViewAny();
        $canViewSubscriptions = SubscriptionResource::canViewAny();

        $cardAttributes = ['class' => 'cursor-pointer transition hover:ring-primary-500/30 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500/40'];

        $activeComparison = __('app.widgets.vs_previous_period', ['count' => (string) $previous['active_members']]);
        $signupComparison = __('app.widgets.vs_previous_period', ['count' => (string) $previous['new_signups']]);
        $renewalComparison = __('app.widgets.vs_previous_period', ['count' => (string) $previous['renewals']]);
        $expiredComparison = __('app.widgets.vs_previous_period', ['count' => (string) $previous['expired_not_renewed']]);

        return [
            Stat::make(
                __('app.widgets.active_members'),
                MetricTrend::inlineValue((string) $metrics['active_members'], $activeDelta, $activeComparison),
            )
                ->icon('heroicon-o-user-group')
                ->description($activeComparison)
                ->descriptionColor('gray')
                ->url($canViewMembers ? MemberResource::getUrl('index', ['tab' => Status::Active->value]) : null)
                ->extraAttributes($canViewMembers ? $cardAttributes : []),
            Stat::make(
                __('app.widgets.new_members'),
                MetricTrend::inlineValue((string) $metrics['new_signups'], $signupDelta, $signupComparison),
            )
                ->icon('heroicon-o-user-plus')
                ->description($signupComparison)
                ->descriptionColor('gray')
                ->url($canViewMembers ? MemberResource::getUrl('index', [
                    'filters' => [
                        'date' => [
                            'date_from' => $startDate,
                            'date_to' => $endDate,
                        ],
                    ],
                ]) : null)
                ->extraAttributes($canViewMembers ? $cardAttributes : []),
            Stat::make(
                __('app.widgets.renewals'),
                MetricTrend::inlineValue((string) $metrics['renewals'], $renewalDelta, $renewalComparison),
            )
                ->icon('heroicon-o-arrow-path')
                ->description($renewalComparison)
                ->descriptionColor('gray')
                ->url($canViewSubscriptions ? SubscriptionResource::getUrl('index', [
                    'filters' => [
                        'is_renewal' => ['value' => true],
                        'start_date' => [
                            'start_from' => $startDate,
                            'start_to' => $endDate,
                        ],
                    ],
                ]) : null)
                ->extraAttributes($canViewSubscriptions ? $cardAttributes : []),
            Stat::make(
                __('app.widgets.expired_not_renewed'),
                MetricTrend::inlineValue((string) $metrics['expired_not_renewed'], $expiredDelta, $expiredComparison),
            )
                ->icon('heroicon-o-x-circle')
                ->description($expiredComparison)
                ->descriptionColor('gray')
                ->url($canViewSubscriptions ? SubscriptionResource::getUrl('index', [
                    'tab' => Status::Expired->value,
                    'filters' => [
                        'end_date' => [
                            'end_from' => $startDate,
                            'end_to' => $endDate,
                        ],
                    ],
                ]) : null)
                ->extraAttributes($canViewSubscriptions ? $cardAttributes : []),
        ];
    }
}
