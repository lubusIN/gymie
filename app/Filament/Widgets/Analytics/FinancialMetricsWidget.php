<?php

namespace App\Filament\Widgets\Analytics;

use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Services\Analytics\AnalyticsService;
use App\Support\Analytics\AnalyticsDateRange;
use App\Support\Filament\AuthorizesFinancialWidget;
use App\Support\Filament\MetricTrend;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/**
 * Financial overview widget for key revenue and expense KPIs.
 */
class FinancialMetricsWidget extends Widget
{
    use AuthorizesFinancialWidget;
    use InteractsWithPageFilters;

    protected static function financialModels(): array
    {
        return [Expense::class, Invoice::class];
    }

    protected static ?int $sort = -40;

    /** @var view-string */
    protected string $view = 'filament.widgets.analytics.financial-metrics';

    /**
     * @var int | string | array<string, int | null>
     */
    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 5,
    ];

    /**
     * @return array{
     *     heading: string,
     *     metrics: array<int, array{
     *         label: string,
     *         value: string,
     *         icon: string,
     *         trend: array{label: string, icon: string|null, color: 'gray'|'success'|'danger', class: string}|null,
     *         trendTitle: string,
     *         snapshotLabel: string|null
     *     }>
     * }
     */
    protected function getViewData(): array
    {
        $range = AnalyticsDateRange::fromFilters($this->pageFilters);
        $service = app(AnalyticsService::class);
        $metrics = $service->financialMetrics($range);

        $previous = $service->financialMetrics($range->previous());
        $currencyFallback = static fn (float $change): string => $change > 0
            ? '+'.Helpers::formatCurrency($change)
            : '-'.Helpers::formatCurrency(abs($change));

        $definitions = [
            ['key' => 'net_revenue', 'label' => __('app.widgets.net_revenue'), 'icon' => 'heroicon-o-banknotes'],
            ['key' => 'collected', 'label' => __('app.widgets.total_collected'), 'icon' => 'heroicon-o-arrow-down-tray'],
            ['key' => 'outstanding', 'label' => __('app.widgets.outstanding_payments'), 'icon' => 'heroicon-o-clock'],
            ['key' => 'profit', 'label' => __('app.widgets.profit'), 'icon' => 'heroicon-o-chart-bar-square'],
        ];

        return [
            'heading' => __('app.widgets.financial_overview'),
            'metrics' => array_map(fn (array $definition): array => [
                'label' => $definition['label'],
                'value' => Helpers::formatCurrency($metrics[$definition['key']]),
                'icon' => $definition['icon'],
                'trend' => $definition['key'] === 'outstanding' ? null : MetricTrend::delta(
                    current: $metrics[$definition['key']],
                    previous: $previous[$definition['key']],
                    polarity: MetricTrend::HIGHER_IS_BETTER,
                    fallbackFormatter: $currencyFallback,
                ),
                'trendTitle' => __('app.widgets.vs_previous_period', [
                    'count' => Helpers::formatCurrency($previous[$definition['key']]),
                ]),
                'snapshotLabel' => $definition['key'] === 'outstanding'
                    ? __('app.widgets.current_balance')
                    : null,
            ], $definitions),
        ];
    }
}
