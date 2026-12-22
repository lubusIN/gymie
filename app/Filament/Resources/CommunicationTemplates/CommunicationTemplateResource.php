<?php

namespace App\Filament\Resources\CommunicationTemplates;

use App\Enums\CommunicationDeliveryStatus;
use App\Filament\Resources\CommunicationTemplates\Pages\ListCommunicationTemplates;
use App\Filament\Resources\CommunicationTemplates\Schemas\CommunicationTemplateForm;
use App\Filament\Resources\CommunicationTemplates\Schemas\CommunicationTemplateInfolist;
use App\Filament\Resources\CommunicationTemplates\Tables\CommunicationTemplatesTable;
use App\Models\CommunicationTemplate;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CommunicationTemplateResource extends Resource
{
    protected static ?string $model = CommunicationTemplate::class;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('app.resources.communication_templates.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('app.resources.communication_templates.plural');
    }

    public static function getNavigationLabel(): string
    {
        return static::getPluralModelLabel();
    }

    public static function form(Schema $schema): Schema
    {
        return CommunicationTemplateForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CommunicationTemplateInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CommunicationTemplatesTable::configure($table);
    }

    /** @return Builder<CommunicationTemplate> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['automations', 'eventConfiguration'])
            ->withCount([
                'deliveries',
                'deliveries as sent_count' => fn (Builder $query): Builder => $query
                    ->where('status', CommunicationDeliveryStatus::Sent->value)
                    ->where('is_test', false),
            ]);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof CommunicationTemplate
            && $record->canBeDeleted()
            && parent::canDelete($record);
    }

    public static function canForceDelete(Model $record): bool
    {
        return $record instanceof CommunicationTemplate
            && $record->canBeDeleted()
            && parent::canForceDelete($record);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCommunicationTemplates::route('/'),
        ];
    }
}
