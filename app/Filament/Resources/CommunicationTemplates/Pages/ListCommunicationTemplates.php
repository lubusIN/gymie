<?php

namespace App\Filament\Resources\CommunicationTemplates\Pages;

use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\CommunicationTemplates\Schemas\CommunicationTemplateForm;
use Filament\Actions\CreateAction;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ListCommunicationTemplates extends ListRecordsWithTableTabs
{
    protected static string $resource = CommunicationTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modal()
                ->url(null)
                ->modalIcon(null)
                ->modalAlignment(Alignment::Start)
                ->modalHeading(__('app.actions.new', ['resource' => Str::lower(CommunicationTemplateResource::getModelLabel())]))
                ->modalWidth(Width::ThreeExtraLarge)
                ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->closeModalByClickingAway(false)
                ->schema(fn (Schema $schema): Schema => CommunicationTemplateForm::configure($schema)),
        ];
    }

    public function getTabs(): array
    {
        $baseQuery = CommunicationTemplateResource::getEloquentQuery();

        return [
            'all' => Tab::make(__('app.common.all'))
                ->badge((clone $baseQuery)->count())
                ->badgeColor('primary'),
            'in_use' => Tab::make(__('app.communication.template_in_use'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->inUse())
                ->badge((clone $baseQuery)->inUse()->count())
                ->badgeColor('success'),
            'available' => Tab::make(__('app.communication.template_available'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->available())
                ->badge((clone $baseQuery)->available()->count())
                ->badgeColor('gray'),
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.communication'),
            CommunicationTemplateResource::getNavigationLabel(),
        ];
    }
}
