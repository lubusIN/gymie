<?php

namespace App\Filament\Resources\FollowUps\Pages;

use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Resources\FollowUps\Tables\FollowUpTable;
use App\Models\Enquiry;
use App\Support\AppConfig;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ListFollowUps extends ListRecordsWithTableTabs
{
    protected static string $resource = FollowUpResource::class;

    #[On('follow-ups-changed')]
    public function resetCachedTabs(): void
    {
        unset($this->cachedTabs);
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    protected function getHeaderActions(): array
    {
        return [
            FollowUpTable::createAction()
                ->after(fn () => $this->resetCachedTabs())
                ->hidden(! Enquiry::exists()),
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.sales'),
            FollowUpResource::getNavigationLabel(),
        ];
    }

    public function getTabs(): array
    {
        $today = today(AppConfig::timezone())->toDateString();
        $baseQuery = FollowUpResource::getEloquentQuery();

        $allCount = (clone $baseQuery)->operational()->count();
        $overdueCount = (clone $baseQuery)->overdue($today)->count();
        $todayCount = (clone $baseQuery)->dueToday($today)->count();
        $upcomingCount = (clone $baseQuery)->upcoming($today)->count();
        $completedCount = (clone $baseQuery)->completed()->count();

        return [
            'all' => Tab::make(__('app.common.all'))
                ->badge($allCount)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->operational()),
            'overdue' => Tab::make(__('app.follow_up_status.overdue'))
                ->badge($overdueCount)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->overdue($today)),
            'today' => Tab::make(__('app.follow_up_timing.today'))
                ->badge($todayCount)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->dueToday($today)),
            'upcoming' => Tab::make(__('app.follow_up_status.upcoming'))
                ->badge($upcomingCount)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->upcoming($today)),
            'completed' => Tab::make(__('app.follow_up_status.completed'))
                ->badge($completedCount)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->completed()),
        ];
    }
}
