<?php

namespace App\Support\Filament;

use App\Helpers\Helpers;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

final class MetricTrend
{
    public const string HIGHER_IS_BETTER = 'positive';

    public const string LOWER_IS_BETTER = 'negative';

    public const string NEUTRAL = 'neutral';

    /**
     * Build a percentage comparison with the preceding date range.
     *
     * @param  'positive'|'negative'|'neutral'|'higher_is_better'|'lower_is_better'  $polarity
     * @return array{label: string, icon: string|null, color: 'gray'|'success'|'danger', class: string}
     */
    public static function percentage(float $current, ?float $previous, string $polarity = self::HIGHER_IS_BETTER): array
    {
        return self::delta(
            current: $current,
            previous: $previous,
            polarity: $polarity,
            minPercentageBaseline: 0.000001,
        );
    }

    /**
     * Build a comparison trend with optional absolute-change formatting when the baseline is zero, negative, or tiny.
     *
     * @param  'positive'|'negative'|'neutral'|'higher_is_better'|'lower_is_better'  $polarity
     * @param  (callable(float): string)|null  $fallbackFormatter
     * @return array{label: string, icon: string|null, color: 'gray'|'success'|'danger', class: string}
     */
    public static function delta(
        float $current,
        ?float $previous,
        string $polarity = self::HIGHER_IS_BETTER,
        ?callable $fallbackFormatter = null,
        float $minPercentageBaseline = 1.0,
    ): array {
        if ($previous === null) {
            return [
                'label' => '',
                'icon' => null,
                'color' => 'gray',
                'class' => 'text-gray-500 dark:text-gray-400',
            ];
        }

        $change = round($current - $previous, 2);

        if ($change === 0.0) {
            return [
                'label' => '0%',
                'icon' => 'heroicon-o-minus',
                'color' => 'gray',
                'class' => 'text-gray-500 dark:text-gray-400',
            ];
        }

        if ($previous <= 0.0 || $previous < $minPercentageBaseline) {
            if ($fallbackFormatter === null) {
                return [
                    'label' => '',
                    'icon' => null,
                    'color' => 'gray',
                    'class' => 'text-gray-500 dark:text-gray-400',
                ];
            }

            return self::formatTrend(
                label: $fallbackFormatter($change),
                isIncrease: $change > 0,
                polarity: $polarity,
            );
        }

        $percentage = round(($change / $previous) * 100, 1);

        if ($percentage === 0.0) {
            return [
                'label' => '0%',
                'icon' => 'heroicon-o-minus',
                'color' => 'gray',
                'class' => 'text-gray-500 dark:text-gray-400',
            ];
        }

        $isIncrease = $percentage > 0;

        return self::formatTrend(
            label: $isIncrease ? "+{$percentage}%" : $percentage.'%',
            isIncrease: $isIncrease,
            polarity: $polarity,
        );
    }

    /**
     * @return array{label: string, icon: string, color: 'gray'|'success'|'danger', class: string}
     */
    private static function formatTrend(string $label, bool $isIncrease, string $polarity): array
    {
        $normalizedPolarity = match ($polarity) {
            'higher_is_better', self::HIGHER_IS_BETTER => self::HIGHER_IS_BETTER,
            'lower_is_better', self::LOWER_IS_BETTER => self::LOWER_IS_BETTER,
            default => self::NEUTRAL,
        };

        $color = match ($normalizedPolarity) {
            self::NEUTRAL => 'gray',
            self::LOWER_IS_BETTER => $isIncrease ? 'danger' : 'success',
            default => $isIncrease ? 'success' : 'danger',
        };

        $class = match ($color) {
            'success' => 'text-success-600 dark:text-success-400',
            'danger' => 'text-danger-600 dark:text-danger-400',
            default => 'text-gray-500 dark:text-gray-400',
        };

        return [
            'label' => $label,
            'icon' => $isIncrease ? 'heroicon-o-arrow-trending-up' : 'heroicon-o-arrow-trending-down',
            'color' => $color,
            'class' => $class,
        ];
    }

    /**
     * Create a currency card with an optional previous-period comparison.
     *
     * @param  'positive'|'negative'|'neutral'  $polarity
     */
    public static function currencyStat(
        string $label,
        float $current,
        ?float $previous,
        string $icon,
        ?string $color = null,
        string $polarity = 'positive',
    ): Stat {
        $stat = Stat::make($label, Helpers::formatCurrency($current))
            ->icon($icon)
            ->extraAttributes(['class' => 'gymie-workspace-overview-stat'])
            ->color($color);

        if ($previous === null) {
            return $stat;
        }

        $description = __('app.widgets.vs_previous_period', [
            'count' => Helpers::formatCurrency($previous),
        ]);

        return $stat
            ->value(self::inlineValue(
                Helpers::formatCurrency($current),
                self::percentage($current, $previous, $polarity),
                $description,
            ))
            ->description($description)
            ->descriptionColor('gray');
    }

    /**
     * Render a metric value with its trend on the same baseline.
     *
     * @param  array{label: string, icon: string|null, color?: 'gray'|'success'|'danger', class: string}  $trend
     */
    public static function inlineValue(string $value, array $trend, ?string $tooltip = null): HtmlString
    {
        $value = e($value);
        $trendLabel = e($trend['label']);
        $trendClass = e($trend['class']);
        $titleAttribute = filled($tooltip) ? ' title="'.e($tooltip).'"' : '';

        if ($trendLabel === '' && blank($trend['icon'])) {
            return new HtmlString(<<<HTML
<div class="my-1 flex items-baseline gap-2">
    <span>{$value}</span>
</div>
HTML);
        }

        $trendIcon = null;

        if (filled($trend['icon'])) {
            $trendIcon = Blade::render(
                '<x-filament::icon :icon="$icon" class="size-4 text-current" />',
                ['icon' => $trend['icon']],
            );
        }

        return new HtmlString(<<<HTML
<div class="my-1 flex items-baseline gap-2">
    <span>{$value}</span>
    <span class="inline-flex items-center gap-1 text-sm font-semibold {$trendClass}"{$titleAttribute}>{$trendLabel}{$trendIcon}</span>
</div>
HTML);
    }
}
