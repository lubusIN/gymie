<?php

namespace App\Filament\Widgets\Analytics;

use App\Filament\Resources\Plans\PlanResource;
use App\Helpers\Helpers;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Analytics\AnalyticsService;
use App\Support\Filament\AuthorizesFinancialWidget;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Dashboard bar chart highlighting the most popular plans by currently active subscriptions.
 */
class TopMembershipPlansWidget extends Widget
{
    use AuthorizesFinancialWidget;

    protected static ?int $sort = -36;

    /**
     * @var int | string | array<string, int | null>
     */
    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 4,
    ];

    /**
     * @var view-string
     */
    protected string $view = 'filament.widgets.analytics.top-membership-plans';

    protected static function financialModels(): array
    {
        return [Plan::class, Subscription::class];
    }

    /**
     * @return array{
     *     heading: string,
     *     totalActiveSubscriptions: int,
     *     labelReserve: string,
     *     viewPlansUrl: string|null,
     *     plans: Collection<int, array{name: string, formatted_price: string, count: int, share_percent: float, width_percent: float, is_top: bool}>,
     *     ticks: list<array{value: int, position: float}>
     * }
     */
    protected function getViewData(): array
    {
        $result = app(AnalyticsService::class)->popularPlans(5);
        $rows = $result['plans'];
        $totalActiveSubscriptions = $result['total_active_subscriptions'];

        $maxCount = (int) ($rows->max('count') ?? 0);
        $axis = $this->buildAxis($maxCount);
        $axisMax = $axis['max'];

        $plans = $rows->values()->map(static function (array $row, int $index) use ($axisMax, $totalActiveSubscriptions): array {
            $widthPercent = $axisMax > 0
                ? round(($row['count'] / $axisMax) * 100, 2)
                : 0.0;
            $sharePercent = $totalActiveSubscriptions > 0
                ? round(($row['count'] / $totalActiveSubscriptions) * 100, 1)
                : 0.0;

            return [
                'name' => $row['name'],
                'formatted_price' => Helpers::formatCurrency($row['amount']),
                'count' => $row['count'],
                'share_percent' => $sharePercent,
                'width_percent' => $widthPercent,
                'is_top' => $index === 0,
            ];
        });

        return [
            'heading' => __('app.widgets.popular_plans'),
            'totalActiveSubscriptions' => $totalActiveSubscriptions,
            'labelReserve' => $this->buildLabelReserve($plans),
            'viewPlansUrl' => PlanResource::canViewAny() ? PlanResource::getUrl('index') : null,
            'plans' => $plans,
            'ticks' => $axis['ticks'],
        ];
    }

    /**
     * Calculate the minimum right-side reserve needed for endpoint price labels.
     *
     * @param  Collection<int, array{name: string, formatted_price: string, width_percent: float, is_top: bool}>  $plans
     */
    private function buildLabelReserve(Collection $plans): string
    {
        $terms = [];

        foreach ($plans as $plan) {
            if ($plan['width_percent'] <= 0) {
                continue;
            }

            $labelWidthRem = $this->estimateLabelWidthRem($plan['formatted_price']);
            $fraction = round($plan['width_percent'] / 100, 4);
            $remainingPercent = round(100 - $plan['width_percent'], 2);

            $terms[] = $remainingPercent <= 0
                ? "{$labelWidthRem}rem"
                : "calc(({$labelWidthRem}rem - {$remainingPercent}%) / {$fraction})";
        }

        if ($terms === []) {
            return '0px';
        }

        return 'min(max(0.25rem, '.implode(', ', $terms).'), 45%)';
    }

    private function estimateLabelWidthRem(string $label): float
    {
        $chars = preg_split('//u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $widthRem = 0.5;

        foreach ($chars as $char) {
            $widthRem += in_array($char, ['.', ',', ' '], true) ? 0.25 : 0.5;
        }

        return round($widthRem, 2);
    }

    /**
     * Build zero-based integer axis ticks scaled cleanly to the maximum count.
     *
     * @return array{max: int, ticks: list<array{value: int, position: float}>}
     */
    private function buildAxis(int $maxCount): array
    {
        if ($maxCount <= 0) {
            return [
                'max' => 0,
                'ticks' => [],
            ];
        }

        $targetIntervals = 4;
        $rawStep = max(1, (int) ceil($maxCount / $targetIntervals));
        $magnitude = (int) pow(10, (int) floor(log10($rawStep)));
        $normalized = $rawStep / $magnitude;

        $niceNormalized = match (true) {
            $normalized <= 1 => 1,
            $normalized <= 2 => 2,
            $normalized <= 5 => 5,
            default => 10,
        };

        $step = $niceNormalized * $magnitude;
        $axisMax = max($step, (int) ceil($maxCount / $step) * $step);

        $ticks = [];
        foreach (range(0, $axisMax, $step) as $value) {
            $ticks[] = [
                'value' => $value,
                'position' => round(($value / $axisMax) * 100, 4),
            ];
        }

        return [
            'max' => $axisMax,
            'ticks' => $ticks,
        ];
    }
}
