<?php

namespace App\Filament\Widgets\Analytics;

use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Services\Analytics\AnalyticsService;
use App\Support\Analytics\AnalyticsDateRange;
use App\Support\Filament\AuthorizesFinancialWidget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Cashflow trend chart (net collected vs expenses) for the selected date range.
 *
 * - Net collected is derived from `invoice_transactions` (payments - refunds).
 * - Expenses are derived from `expenses.amount`.
 */
class CashflowTrendChartWidget extends ChartWidget
{
    use AuthorizesFinancialWidget;
    use InteractsWithPageFilters;

    protected static function financialModels(): array
    {
        return [Expense::class, Invoice::class];
    }

    protected static ?int $sort = -37;

    protected ?string $maxHeight = '100%';

    /**
     * @var view-string
     */
    protected string $view = 'filament.widgets.analytics.cashflow-trend-chart';

    /**
     * @var int | string | array<string, int | null>
     */
    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 6,
    ];

    protected function getType(): string
    {
        return 'line';
    }

    public function getHeading(): string|Htmlable|null
    {
        return __('app.widgets.cashflow');
    }

    /**
     * Chart.js options.
     *
     * - Formats y-axis and tooltips with the configured currency symbol.
     * - Ensures tooltip dataset markers match the dataset color.
     * - Adds spacing between tooltip items for readability.
     * - Adds a bit more vertical breathing room via padding and axis styling.
     * - Omits the year from compact axis labels while retaining it in tooltips.
     */
    protected function getOptions(): array|RawJs|null
    {
        $currencySymbol = Helpers::getCurrencySymbol();
        $currencySymbol = str_replace("'", "\\'", $currencySymbol);

        return RawJs::make(<<<JS
{
    responsive: true,
    maintainAspectRatio: false,
    layout: {
        padding: { top: 4, right: 8, bottom: 0, left: 4 },
    },
    interaction: {
        mode: 'index',
        intersect: false,
        axis: 'x',
    },
    scales: {
        x: {
            border: {
                display: false,
                dash: [4, 4],
            },
            ticks: {
                align: 'inner',
                autoSkip: true,
                autoSkipPadding: 20,
                maxTicksLimit: 8,
                minRotation: 0,
                maxRotation: 0,
                padding: 4,
                callback: function (value) {
                    const label = this.getLabelForValue(value);

                    return typeof label === 'string'
                        ? label.replace(/\s+\d{4}$/, '')
                        : label;
                },
            },
            grid: {
                display: true,
                color: 'rgba(148, 163, 184, 0.14)',
                drawTicks: false,
            },
        },
        y: {
            beginAtZero: true,
            grace: '10%',
            border: {
                display: false,
            },
            grid: {
                color: 'rgba(148, 163, 184, 0.10)',
                drawTicks: false,
            },
            ticks: {
                padding: 8,
                callback: (value) => {
                    const num = Number(value);
                    const abs = Math.abs(num);
                    const sign = num < 0 ? '-' : '';

                    if (abs >= 1000000) {
                        const scaled = abs / 1000000;
                        return sign + '{$currencySymbol}' + (Number.isInteger(scaled) ? scaled : scaled.toFixed(1).replace(/\.0$/, '')) + 'M';
                    }

                    if (abs >= 1000) {
                        const scaled = abs / 1000;
                        return sign + '{$currencySymbol}' + (Number.isInteger(scaled) ? scaled : scaled.toFixed(1).replace(/\.0$/, '')) + 'k';
                    }

                    return sign + '{$currencySymbol}' + abs.toLocaleString();
                },
            },
        },
    },
    plugins: {
        gymieCashflow: {
            areaGradient: true,
            crosshair: true,
        },
        tooltip: {
            enabled: false,
            external: (context) => window.gymieCashflowTooltip?.(context, '{$currencySymbol}'),
        },
        legend: {
            display: false,
        },
    },
}
JS);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $range = AnalyticsDateRange::fromFilters($this->pageFilters);
        $useDaily = $range->start->startOfDay()->diffInDays($range->end->startOfDay()) < 31;

        $service = app(AnalyticsService::class);

        $collectedTrend = $useDaily
            ? $service->collectedTrendByDate($range)
            : $service->collectedTrendByMonth($range);

        $expenseTrend = $useDaily
            ? $service->expenseTrendByDate($range)
            : $service->expenseTrendByMonth($range);

        $labels = [];
        $collected = [];
        $expenses = [];

        if ($useDaily) {
            $period = CarbonPeriod::create($range->start->toDateString(), $range->end->toDateString());

            foreach ($period as $date) {
                if (! $date instanceof CarbonInterface) {
                    continue;
                }

                $dayKey = $date->toDateString();

                $labels[] = CarbonImmutable::parse($date)->translatedFormat('j M Y');
                $collected[] = (float) ($collectedTrend[$dayKey] ?? 0);
                $expenses[] = (float) ($expenseTrend[$dayKey] ?? 0);
            }
        } else {
            $start = $range->start->startOfMonth();
            $end = $range->end->startOfMonth();

            $period = CarbonPeriod::create($start, '1 month', $end);
            foreach ($period as $date) {
                if (! $date instanceof CarbonInterface) {
                    continue;
                }

                $monthKey = $date->format('Y-m');

                $labels[] = CarbonImmutable::parse($date)->translatedFormat('M Y');
                $collected[] = (float) ($collectedTrend[$monthKey] ?? 0);
                $expenses[] = (float) ($expenseTrend[$monthKey] ?? 0);
            }
        }

        $primaryColor = $this->collectedColor();
        $expensesColor = $this->expensesColor();

        return [
            'datasets' => [
                [
                    'label' => __('app.analytics.collected'),
                    'data' => $collected,
                    'borderColor' => $primaryColor,
                    'backgroundColor' => 'rgba(14, 92, 90, 0.10)',
                    'tension' => 0.18,
                    'cubicInterpolationMode' => 'monotone',
                    'fill' => 'origin',
                    'borderWidth' => 2,
                    'pointRadius' => 0,
                    'pointHitRadius' => 12,
                    'pointHoverRadius' => 4,
                    'pointHoverBorderWidth' => 6,
                    'pointHoverBackgroundColor' => $primaryColor,
                    'pointHoverBorderColor' => 'rgba(14, 92, 90, 0.22)',
                ],
                [
                    'label' => __('app.analytics.expenses'),
                    'data' => $expenses,
                    'borderColor' => $expensesColor,
                    'backgroundColor' => 'rgba(200, 122, 75, 0.10)',
                    'tension' => 0.18,
                    'cubicInterpolationMode' => 'monotone',
                    'fill' => 'origin',
                    'borderWidth' => 2,
                    'pointRadius' => 0,
                    'pointHitRadius' => 12,
                    'pointHoverRadius' => 4,
                    'pointHoverBorderWidth' => 6,
                    'pointHoverBackgroundColor' => $expensesColor,
                    'pointHoverBorderColor' => 'rgba(200, 122, 75, 0.25)',
                ],
            ],
            'labels' => $labels,
        ];
    }

    public function collectedColor(): string
    {
        $primaryPalette = FilamentColor::getColor('primary');
        $primary600 = is_array($primaryPalette) ? ($primaryPalette[600] ?? null) : null;

        return is_string($primary600) && preg_match('/^#[0-9a-f]{6}$/i', $primary600) === 1
            ? $primary600
            : '#0e5c5a';
    }

    public function expensesColor(): string
    {
        return '#C87A4B';
    }
}
