<?php

namespace App\Filament\Widgets\Analytics;

use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Resources\FollowUps\Tables\FollowUpTable;
use App\Models\FollowUp;
use App\Support\AppConfig;
use App\Support\Filament\AuthorizesFinancialWidget;
use App\Support\Filament\TableUi;
use Carbon\CarbonImmutable;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Dashboard widget for monitoring pending enquiry follow-ups across Today, Overdue, and Upcoming tabs.
 */
class FollowUpsOverviewTableWidget extends TableWidget
{
    use AuthorizesFinancialWidget;

    protected static ?int $sort = -38;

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
     * @var 'today'|'overdue'|'upcoming'
     */
    public string $activeTab = 'today';

    protected static function financialModels(): array
    {
        return [FollowUp::class];
    }

    public function updatedActiveTab(string $activeTab): void
    {
        if (! in_array($activeTab, ['today', 'overdue', 'upcoming'], true)) {
            $this->activeTab = 'today';

            return;
        }

        $this->resetPage();
    }

    private function tableHeader(): HtmlString
    {
        return new HtmlString(view('filament.widgets.analytics.tabbed-table-header', [
            'activeTab' => $this->activeTab,
            'title' => __('app.resources.follow_ups.plural'),
            'tabs' => [
                'today' => __('app.follow_up_timing.today'),
                'overdue' => __('app.follow_up_status.overdue'),
                'upcoming' => __('app.follow_up_status.upcoming'),
            ],
        ])->render());
    }

    /**
     * @return Builder<FollowUp>
     */
    protected function getActiveTabQuery(): Builder
    {
        $today = CarbonImmutable::today(AppConfig::timezone())->toDateString();

        return FollowUpResource::getEloquentQuery()
            ->with(['enquiry', 'user'])
            ->when($this->activeTab === 'overdue', fn (Builder $query): Builder => $query->overdue($today))
            ->when($this->activeTab === 'upcoming', fn (Builder $query): Builder => $query->upcoming($today))
            ->when($this->activeTab === 'today', fn (Builder $query): Builder => $query->dueToday($today))
            ->orderBy('schedule_date')
            ->orderBy('id');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->header(fn (): HtmlString => $this->tableHeader())
            ->columnManager(false)
            ->paginated(false)
            ->query(fn (): Builder => $this->getActiveTabQuery()->limit(5))
            ->columns([
                TextColumn::make('enquiry.name')
                    ->label(__('app.resources.enquiries.singular'))
                    ->weight(FontWeight::Medium)
                    ->description(fn (FollowUp $record): string => collect([
                        $record->enquiry_id ? "#{$record->enquiry_id}" : null,
                        FollowUpTable::methodLabel($record->method),
                    ])->filter()->implode(' · '))
                    ->wrap()
                    ->extraCellAttributes(['class' => 'w-full']),
                TextColumn::make('schedule_summary')
                    ->label(__('app.fields.schedule_date'))
                    ->alignEnd()
                    ->state(fn (FollowUp $record): string => $this->scheduleLabel($record))
                    ->color(fn (FollowUp $record): ?string => $this->calendarDaysUntilSchedule($record) < 0 ? 'warning' : null)
                    ->description(fn (FollowUp $record): string => TableUi::calendarDate($record->schedule_date, showIcon: false))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap']),
            ])
            ->recordActions(FollowUpTable::getTableActions())
            ->emptyStateIcon('heroicon-o-calendar')
            ->emptyStateHeading(fn (): string => FollowUpTable::emptyStateHeadingForTab($this->activeTab))
            ->emptyStateDescription(null)
            ->defaultPaginationPageOption(5);
    }

    public function tableFooter(): ?View
    {
        if (! FollowUpResource::canViewAny()) {
            return null;
        }

        return view('filament.widgets.analytics.memberships-footer', [
            'url' => FollowUpResource::getUrl('index', ['tab' => $this->activeTab]),
            'label' => __('app.actions.view_follow_ups'),
        ]);
    }

    private function calendarDaysUntilSchedule(FollowUp $record): int
    {
        if ($record->schedule_date === null) {
            return 0;
        }

        $today = CarbonImmutable::today(AppConfig::timezone());
        $scheduleDate = CarbonImmutable::createFromFormat('Y-m-d', $record->schedule_date->toDateString(), AppConfig::timezone())
            ->startOfDay();

        return (int) $today->diffInDays($scheduleDate, false);
    }

    private function scheduleLabel(FollowUp $record): string
    {
        $days = $this->calendarDaysUntilSchedule($record);

        if ($days === 0) {
            return __('app.follow_up_timing.today');
        }

        if ($days === 1) {
            return __('app.follow_up_timing.tomorrow');
        }

        if ($days > 1) {
            return trans_choice('app.ui.days_left_count', $days, ['count' => $days]);
        }

        $overdueDays = abs($days);

        return trans_choice('app.help.days_overdue', $overdueDays, ['count' => $overdueDays]);
    }
}
