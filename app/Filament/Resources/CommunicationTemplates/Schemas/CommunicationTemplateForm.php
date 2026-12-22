<?php

namespace App\Filament\Resources\CommunicationTemplates\Schemas;

use App\Enums\CommunicationTemplateKey;
use App\Models\CommunicationTemplate;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class CommunicationTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextInput::make('name')
                            ->label(__('app.fields.name'))
                            ->required()
                            ->maxLength(255)
                            ->disabled(fn (?CommunicationTemplate $record): bool => $record?->isSystem() ?? false)
                            ->dehydrated(fn (?CommunicationTemplate $record): bool => ! ($record?->isSystem() ?? false)),
                        Select::make('event')
                            ->label(__('app.communication.fields.event'))
                            ->options(CommunicationTemplateKey::class)
                            ->required()
                            ->live()
                            ->disabled(fn (?CommunicationTemplate $record): bool => self::isEventLocked($record))
                            ->dehydrated(fn (?CommunicationTemplate $record): bool => ! self::isEventLocked($record)),
                        TextInput::make('subject')
                            ->label(__('app.communication.fields.subject'))
                            ->required()
                            ->maxLength(150)
                            ->extraInputAttributes(['data-template-field' => 'subject'])
                            ->columnSpanFull(),
                        MarkdownEditor::make('body')
                            ->label(__('app.communication.fields.body'))
                            ->required()
                            ->toolbarButtons([
                                ['bold', 'italic', 'strike', 'link'],
                                ['heading'],
                                ['blockquote', 'bulletList', 'orderedList'],
                                ['undo', 'redo'],
                            ])
                            ->minHeight('14rem')
                            ->maxHeight('28rem')
                            ->extraFieldWrapperAttributes(['data-template-field' => 'body'])
                            ->columnSpanFull(),
                        View::make('filament.communication.variable-picker')
                            ->viewData(fn (Get $get): array => [
                                'variables' => self::eventFromState($get('event'))?->variables() ?? [],
                            ])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function isEventLocked(?CommunicationTemplate $record): bool
    {
        return $record !== null
            && ($record->isSystem() || $record->automations->isNotEmpty());
    }

    private static function eventFromState(mixed $state): ?CommunicationTemplateKey
    {
        if ($state instanceof CommunicationTemplateKey) {
            return $state;
        }

        return is_string($state) ? CommunicationTemplateKey::tryFrom($state) : null;
    }
}
