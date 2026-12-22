<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\Status;
use App\Filament\Exports\MemberExporter;
use App\Filament\Imports\MemberImporter;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Member;
use App\Support\Filament\TableUi;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Livewire\Attributes\On;

class ListMembers extends ListRecordsWithTableTabs
{
    protected static string $resource = MemberResource::class;

    #[On('members-changed')]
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
            ImportAction::make()
                ->importer(MemberImporter::class)
                ->label(__('app.actions.import'))
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->maxRows(5000)
                ->authorize('Import:Member')
                ->after(fn () => $this->resetCachedTabs()),
            ExportAction::make()
                ->exporter(MemberExporter::class)
                ->label(__('app.actions.export'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->maxRows(10000)
                ->authorize('Export:Member')
                ->columnMappingColumns(3),
            CreateAction::make()
                ->hidden(! Member::exists())
                ->after(fn () => $this->resetCachedTabs()),
        ];
    }

    public function getTabs(): array
    {
        return TableUi::statusTabs(Member::class, [Status::Active, Status::Inactive]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            MemberResource::getUrl('index') => MemberResource::getNavigationLabel(),
        ];
    }
}
