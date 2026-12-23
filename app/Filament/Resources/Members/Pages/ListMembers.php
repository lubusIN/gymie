<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\Status;
use App\Filament\Exports\MemberExporter;
use App\Filament\Imports\MemberImporter;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Member;
use App\Support\Filament\TableUi;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Filament\Support\Icons\Heroicon;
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
            $this->makeImportAction('import')
                ->extraAttributes(['class' => 'hidden sm:inline-flex'], merge: true),
            $this->makeExportAction('export')
                ->extraAttributes(['class' => 'hidden sm:inline-flex'], merge: true),
            CreateAction::make()
                ->hidden(! Member::exists())
                ->after(fn () => $this->resetCachedTabs()),
            ActionGroup::make([
                $this->makeImportAction('mobile_import'),
                $this->makeExportAction('mobile_export'),
            ])
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->label(__('filament::components/dropdown.trigger.label'))
                ->color('gray')
                ->iconButton()
                ->extraAttributes(['class' => 'sm:hidden gymie-members-mobile-actions ring-1 ring-gray-950/10 rounded-lg bg-white size-9'], merge: true),
        ];
    }

    private function makeImportAction(string $name): ImportAction
    {
        return ImportAction::make($name)
            ->importer(MemberImporter::class)
            ->label(__('app.actions.import'))
            ->icon('heroicon-o-arrow-up-tray')
            ->color('gray')
            ->maxRows(5000)
            ->authorize('Import:Member')
            ->after(fn () => $this->resetCachedTabs());
    }

    private function makeExportAction(string $name): ExportAction
    {
        return ExportAction::make($name)
            ->exporter(MemberExporter::class)
            ->label(__('app.actions.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->maxRows(10000)
            ->authorize('Export:Member')
            ->columnMappingColumns(3);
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
