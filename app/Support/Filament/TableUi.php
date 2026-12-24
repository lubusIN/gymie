<?php

namespace App\Support\Filament;

use App\Enums\Status;
use App\Support\AppConfig;
use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\FiltersResetActionPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

final class TableUi
{
    private function __construct() {}

    public static function dropdownFilters(
        Table $table,
        Width $width = Width::Medium,
        array|int $columns = ['default' => 1, 'sm' => 2],
        bool $defer = true,
    ): Table {
        return $table
            ->filtersLayout(FiltersLayout::Dropdown)
            ->filtersFormWidth($width)
            ->filtersFormColumns($columns)
            ->deferFilters($defer)
            ->filtersResetActionPosition(FiltersResetActionPosition::Footer)
            ->filtersResetAction(fn (Action $action): Action => $action
                ->label(__('app.actions.reset_filters'))
                ->color('gray')
                ->link()
                ->extraAttributes(['class' => 'order-1 ms-auto self-center'], merge: true))
            ->filtersApplyAction(fn (Action $action): Action => $action
                ->label(__('app.actions.apply_filters'))
                ->extraAttributes(['class' => 'order-2 whitespace-nowrap'], merge: true));
    }

    public static function calendarDate(
        ?CarbonInterface $date,
        string $format = 'd M Y',
        ?string $timezone = null,
        bool $showIcon = true,
    ): HtmlString|string {
        if (! $date) {
            return '—';
        }

        $displayDate = $timezone !== null
            ? $date->copy()->timezone($timezone)
            : $date;

        if (! $showIcon) {
            return $displayDate->format($format);
        }

        $icon = Blade::render(
            '<x-filament::icon :icon="$icon" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />',
            ['icon' => Heroicon::OutlinedCalendar],
        );

        return new HtmlString(
            '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                .$icon
                .'<span>'.e($displayDate->format($format)).'</span>'
                .'</span>',
        );
    }

    public static function identityColumn(string $name, string $label, Closure $subtitle): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->weight(FontWeight::Medium)
            ->description($subtitle)
            ->extraAttributes(['class' => 'min-w-[11.5rem] sm:min-w-[13rem] [&_.fi-ta-text-description]:mt-1'])
            ->wrap();
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<BackedEnum&HasColor&HasLabel>  $statuses
     * @param  (Closure(Builder): Builder)|null  $scopeBadgeQuery
     * @return array<string, Tab>
     */
    public static function statusTabs(
        string $model,
        array $statuses,
        ?Closure $scopeBadgeQuery = null,
    ): array {
        $badgeQuery = $model::query();

        if ($scopeBadgeQuery) {
            $badgeQuery = $scopeBadgeQuery($badgeQuery);
        }

        $badgeCounts = $badgeQuery
            ->select('status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $tabs = [
            'all' => Tab::make(__('app.common.all'))
                ->badge((int) $badgeCounts->sum())
                ->badgeColor('primary'),
        ];

        foreach ($statuses as $status) {
            $value = (string) $status->value;
            $tabs[$value] = Tab::make($status->getLabel())
                ->badge((int) ($badgeCounts[$value] ?? 0))
                ->badgeColor($status->getColor())
                ->modifyQueryUsing(
                    fn (Builder $query): Builder => $query->where('status', $value),
                );
        }

        return $tabs;
    }

    public static function dateRangeFilter(
        string $column = 'created_at',
        ?string $endColumn = null,
        string $name = 'date',
        ?string $heading = null,
        string $fromKey = 'date_from',
        string $toKey = 'date_to',
        ?Closure $query = null,
        string $displayFormat = 'd M Y',
    ): Filter {
        $endColumn ??= $column;
        $indicatorHeading = $heading ?? __('app.fields.date');

        $fields = [
            DatePicker::make($fromKey)
                ->label(__('app.fields.from'))
                ->placeholder(__('app.placeholders.select_date'))
                ->displayFormat($displayFormat)
                ->maxDate(fn (Get $get): mixed => $get($toKey) ?: null)
                ->extraFieldWrapperAttributes(self::rangeFieldLabelAttributes(), merge: true)
                ->extraAttributes(['aria-label' => __('app.filters.range_from_accessible', ['field' => $indicatorHeading])], merge: true),
            DatePicker::make($toKey)
                ->label(__('app.fields.to'))
                ->placeholder(__('app.placeholders.select_date'))
                ->displayFormat($displayFormat)
                ->minDate(fn (Get $get): mixed => $get($fromKey) ?: null)
                ->rule("after_or_equal:{$fromKey}")
                ->extraFieldWrapperAttributes(self::rangeFieldLabelAttributes(), merge: true)
                ->extraAttributes(['aria-label' => __('app.filters.range_to_accessible', ['field' => $indicatorHeading])], merge: true),
        ];

        $schema = self::rangeFilterSchema($heading, $fields);

        $customQuery = $query;

        return Filter::make($name)
            ->columnSpanFull()
            ->schema($schema)
            ->query(function (Builder $query, array $data) use ($column, $endColumn, $fromKey, $toKey, $customQuery): Builder {
                if ($customQuery !== null) {
                    return $customQuery($query, $data);
                }

                return $query
                    ->when(
                        $data[$fromKey] ?? null,
                        fn (Builder $q, string $date): Builder => $q->whereDate($endColumn, '>=', $date),
                    )
                    ->when(
                        $data[$toKey] ?? null,
                        fn (Builder $q, string $date): Builder => $q->whereDate($column, '<=', $date),
                    );
            })
            ->indicateUsing(function (array $data) use ($fromKey, $toKey, $indicatorHeading, $displayFormat): array {
                $from = $data[$fromKey] ?? null;
                $to = $data[$toKey] ?? null;

                if (filled($from) && filled($to)) {
                    return [
                        Indicator::make(__('app.filters.range_between_indicator', [
                            'field' => $indicatorHeading,
                            'from' => Carbon::parse((string) $from)->format($displayFormat),
                            'to' => Carbon::parse((string) $to)->format($displayFormat),
                        ])),
                    ];
                }

                if (filled($from)) {
                    return [
                        Indicator::make(__('app.filters.range_from_indicator', [
                            'field' => $indicatorHeading,
                            'from' => Carbon::parse((string) $from)->format($displayFormat),
                        ]))->removeField($fromKey),
                    ];
                }

                if (filled($to)) {
                    return [
                        Indicator::make(__('app.filters.range_to_indicator', [
                            'field' => $indicatorHeading,
                            'to' => Carbon::parse((string) $to)->format($displayFormat),
                        ]))->removeField($toKey),
                    ];
                }

                return [];
            });
    }

    public static function numericRangeFilter(
        string $name,
        string $column,
        string $heading,
        string $minKey,
        string $maxKey,
        ?string $prefix = null,
        ?string $suffix = null,
        int|float $minBound = 0,
        bool $integer = false,
        ?Closure $formatValue = null,
    ): Filter {
        $fields = [
            TextInput::make($minKey)
                ->label(__('app.fields.minimum'))
                ->numeric()
                ->minValue($minBound)
                ->maxValue(fn (Get $get): int|float|null => is_numeric($get($maxKey))
                    ? ($integer ? (int) $get($maxKey) : (float) $get($maxKey))
                    : null)
                ->prefix($prefix)
                ->suffix($suffix)
                ->extraFieldWrapperAttributes(self::rangeFieldLabelAttributes(), merge: true)
                ->extraAttributes(['aria-label' => __('app.filters.range_min_accessible', ['field' => $heading])], merge: true),
            TextInput::make($maxKey)
                ->label(__('app.fields.maximum'))
                ->numeric()
                ->minValue(fn (Get $get): int|float => is_numeric($get($minKey))
                    ? max($minBound, $integer ? (int) $get($minKey) : (float) $get($minKey))
                    : $minBound)
                ->gte($minKey)
                ->prefix($prefix)
                ->suffix($suffix)
                ->extraFieldWrapperAttributes(self::rangeFieldLabelAttributes(), merge: true)
                ->extraAttributes(['aria-label' => __('app.filters.range_max_accessible', ['field' => $heading])], merge: true),
        ];

        return Filter::make($name)
            ->columnSpanFull()
            ->schema(self::rangeFilterSchema($heading, $fields))
            ->query(fn (Builder $query, array $data): Builder => $query
                ->when(
                    is_numeric($data[$minKey] ?? null),
                    fn (Builder $q): Builder => $q->where($column, '>=', $integer ? (int) $data[$minKey] : (float) $data[$minKey]),
                )
                ->when(
                    is_numeric($data[$maxKey] ?? null),
                    fn (Builder $q): Builder => $q->where($column, '<=', $integer ? (int) $data[$maxKey] : (float) $data[$maxKey]),
                ))
            ->indicateUsing(function (array $data) use ($minKey, $maxKey, $heading, $integer, $formatValue): array {
                $min = $data[$minKey] ?? null;
                $max = $data[$maxKey] ?? null;
                $format = $formatValue ?? fn (int|float $value): string => (string) $value;

                if (is_numeric($min) && is_numeric($max)) {
                    return [
                        Indicator::make(__('app.filters.range_between_indicator', [
                            'field' => $heading,
                            'from' => $format($integer ? (int) $min : (float) $min),
                            'to' => $format($integer ? (int) $max : (float) $max),
                        ])),
                    ];
                }

                if (is_numeric($min)) {
                    return [
                        Indicator::make(__('app.filters.range_min_indicator', [
                            'field' => $heading,
                            'value' => $format($integer ? (int) $min : (float) $min),
                        ]))->removeField($minKey),
                    ];
                }

                if (is_numeric($max)) {
                    return [
                        Indicator::make(__('app.filters.range_max_indicator', [
                            'field' => $heading,
                            'value' => $format($integer ? (int) $max : (float) $max),
                        ]))->removeField($maxKey),
                    ];
                }

                return [];
            });
    }

    /**
     * @param  list<Component>  $fields
     * @return list<Component>
     */
    private static function rangeFilterSchema(?string $heading, array $fields): array
    {
        $inputsGrid = Grid::make(['default' => 1, 'sm' => 2])
            ->gap(true)
            ->dense()
            ->extraAttributes(['class' => '[&>.fi-grid]:gap-4'], merge: true)
            ->schema($fields);

        if ($heading === null) {
            return [$inputsGrid];
        }

        return [
            Grid::make(1)
                ->gap(false)
                ->schema([
                    Text::make($heading)
                        ->weight(FontWeight::Medium)
                        ->extraAttributes(['class' => 'mb-2 text-gray-950 dark:text-white'], merge: true),
                    $inputsGrid,
                ]),
        ];
    }

    /** @return array{class: string} */
    private static function rangeFieldLabelAttributes(): array
    {
        return [
            'class' => '[&_.fi-fo-field-label-content]:font-normal [&_.fi-fo-field-label-content]:text-gray-500 [&_.fi-fo-field-label-content]:dark:text-gray-400',
        ];
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $statusLabels
     */
    public static function emptyStateHeading(
        HasTable $livewire,
        string $model,
        string $resource,
        array $statusLabels = [],
    ): string {
        [$from, $to] = self::dateRange($livewire);
        $tab = self::activeTab($livewire);
        $records = (string) __("app.resources.{$resource}.plural");
        $status = self::statusLabel($tab, $statusLabels);

        if (! $from && ! $to) {
            return $status
                ? __('app.empty.no_status_records', compact('status', 'records'))
                : __('app.empty.no_records', compact('records'));
        }

        if ($tab === 'all') {
            return __('app.empty.no_records_in_range', compact('records'));
        }

        return $model::query()->where('status', $tab)->exists()
            ? __('app.empty.no_status_records_in_range', compact('status', 'records'))
            : __('app.empty.no_status_records', compact('status', 'records'));
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $statusLabels
     */
    public static function emptyStateDescription(
        HasTable $livewire,
        string $model,
        string $resource,
        array $statusLabels = [],
    ): string {
        [$fromRaw, $toRaw] = self::dateRange($livewire);
        $tab = self::activeTab($livewire);
        $records = (string) __("app.resources.{$resource}.plural");
        $record = (string) __("app.resources.{$resource}.singular");
        $status = self::statusLabel($tab, $statusLabels);

        if (! $fromRaw && ! $toRaw) {
            return $status
                ? __('app.empty.no_records_marked_as', compact('records', 'status'))
                : __('app.empty.create_to_get_started', ['resource' => $record]);
        }

        $from = $fromRaw
            ? Carbon::parse($fromRaw)->format('d-m-Y')
            : (string) __('app.common.the_beginning');
        $to = $toRaw
            ? Carbon::parse($toRaw)->format('d-m-Y')
            : (string) __('app.common.today');

        if ($tab === 'all') {
            return __('app.empty.found_none_between', compact('records', 'from', 'to'));
        }

        if (! $model::query()->where('status', $tab)->exists()) {
            return __('app.empty.no_records_marked_as', compact('records', 'status'));
        }

        return __('app.empty.found_none_status_between', compact('status', 'records', 'from', 'to'));
    }

    /**
     * @param  list<Action|ActionGroup>  $primaryActions
     * @param  list<Action|ActionGroup>  $recordActions
     */
    public static function actionGroup(
        string $primaryLabel,
        array $primaryActions,
        array $recordActions,
        bool|Closure $primaryVisible = true,
    ): ActionGroup {
        return ActionGroup::make([
            ActionGroup::make($primaryActions)
                ->dropdown(false)
                ->visible($primaryVisible),
            ActionGroup::make($recordActions)
                ->dropdown(false),
        ]);
    }

    /** @return array{mixed, mixed} */
    private static function dateRange(HasTable $livewire): array
    {
        $pageFilters = data_get($livewire, 'filters');

        if (is_array($pageFilters)) {
            $from = $pageFilters['startDate'] ?? null;
            $to = $pageFilters['endDate'] ?? null;

            if ($from || $to) {
                return [$from, $to];
            }
        }

        $dates = $livewire->getTableFilterState('date') ?? [];

        return [$dates['date_from'] ?? null, $dates['date_to'] ?? null];
    }

    private static function activeTab(HasTable $livewire): string
    {
        $activeTab = data_get($livewire, 'activeTab');

        return is_string($activeTab) && filled($activeTab) ? $activeTab : 'all';
    }

    /** @param array<string, string> $statusLabels */
    private static function statusLabel(string $tab, array $statusLabels): ?string
    {
        if ($tab === 'all') {
            return null;
        }

        return $statusLabels[$tab] ?? Status::tryFrom($tab)?->getLabel() ?? (string) __("app.status.{$tab}");
    }

    public static function formatFollowUpDate(?Carbon $date, bool $showUrgency = true): HtmlString
    {
        if ($date === null) {
            return new HtmlString('<span class="text-gray-400 dark:text-gray-500">—</span>');
        }

        $icon = Blade::render(
            '<x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />',
        );

        if (! $showUrgency) {
            return new HtmlString(
                '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                    .$icon
                    .'<span>'.e($date->format('d-m-Y')).'</span>'
                    .'</span>',
            );
        }

        $today = today(AppConfig::timezone());

        if ($date->isBefore($today)) {
            $badge = Blade::render(
                '<x-filament::badge color="danger" size="sm">{{ $label }}</x-filament::badge>',
                ['label' => __('app.follow_up_timing.overdue')],
            );

            return new HtmlString(
                '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                    .$icon
                    .'<span>'.e($date->format('d-m-Y')).'</span>'
                    .$badge
                    .'</span>',
            );
        }

        if ($date->isSameDay($today)) {
            return new HtmlString(
                '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                    .$icon
                    .'<span class="font-medium text-warning-600 dark:text-warning-400">'.e(__('app.follow_up_timing.today')).'</span>'
                    .'</span>',
            );
        }

        if ($date->isSameDay($today->copy()->addDay())) {
            return new HtmlString(
                '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                    .$icon
                    .'<span class="text-gray-700 dark:text-gray-300">'.e(__('app.follow_up_timing.tomorrow')).'</span>'
                    .'</span>',
            );
        }

        return new HtmlString(
            '<span class="inline-flex items-center gap-1.5 whitespace-nowrap">'
                .$icon
                .'<span>'.e($date->format('d-m-Y')).'</span>'
                .'</span>',
        );
    }

    public static function avatarIdentity(
        ?string $avatarUrl,
        string $name,
        ?string $subtitle = null,
        int $sizePx = 34,
    ): HtmlString {
        $trimmedName = trim($name);
        $sizeStyle = "width: {$sizePx}px; height: {$sizePx}px;";

        if ($avatarUrl !== null) {
            $avatar = '<img src="'.e($avatarUrl).'" alt="'.e($trimmedName).'" style="'.$sizeStyle.'" class="shrink-0 rounded-full object-cover ring-1 ring-gray-950/5 dark:ring-white/10" />';
        } else {
            $avatar = '<span style="'.$sizeStyle.'" class="inline-flex shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-medium text-gray-700 ring-1 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">'
                .e(self::initials($trimmedName))
                .'</span>';
        }

        $subtitleHtml = filled($subtitle)
            ? '<span class="mt-1 block truncate text-xs text-gray-500 dark:text-gray-400">'.e((string) $subtitle).'</span>'
            : '';

        return new HtmlString(
            '<div class="flex min-w-0 items-center gap-3">'
                .$avatar
                .'<div class="min-w-0">'
                .'<span class="block truncate font-medium text-gray-950 dark:text-white">'.e($trimmedName).'</span>'
                .$subtitleHtml
                .'</div>'
                .'</div>',
        );
    }

    public static function initials(string $name): string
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
