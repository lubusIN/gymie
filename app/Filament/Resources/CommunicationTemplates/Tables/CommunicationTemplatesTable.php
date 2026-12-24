<?php

namespace App\Filament\Resources\CommunicationTemplates\Tables;

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\CommunicationTemplateKey;
use App\Filament\Resources\CommunicationDeliveries\CommunicationDeliveryResource;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\CommunicationTemplates\Schemas\CommunicationTemplateForm;
use App\Models\CommunicationTemplate;
use App\Services\Communication\CommunicationAutomationService;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\CommunicationTemplateRenderer;
use App\Services\Communication\EmailDeliveryContext;
use App\Support\AppConfig;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class CommunicationTemplatesTable
{
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->columns([
                TableUi::identityColumn(
                    'name',
                    __('app.communication.fields.template'),
                    function (CommunicationTemplate $record): ?string {
                        $eventLabel = $record->eventKey()?->getLabel();

                        if (blank($eventLabel) || Str::lower(trim($record->name)) === Str::lower(trim((string) $eventLabel))) {
                            return null;
                        }

                        return $eventLabel;
                    },
                )
                    ->searchable(),
                TextColumn::make('event_template_status')
                    ->label(__('app.fields.status'))
                    ->state(fn (CommunicationTemplate $record): string => $record->isUsedForEvent()
                        ? __('app.communication.template_in_use')
                        : __('app.communication.template_available'))
                    ->badge()
                    ->color(fn (CommunicationTemplate $record): string => $record->isUsedForEvent() ? 'success' : 'gray'),
                TextColumn::make('delivery_mode')
                    ->label(__('app.communication.fields.delivery_mode'))
                    ->state(fn (CommunicationTemplate $record): ?string => match (true) {
                        ! $record->isUsedForEvent() => null,
                        $record->isAutomaticDeliveryEnabled() => __('app.communication.modes.automatic'),
                        default => __('app.communication.modes.manual'),
                    })
                    ->badge()
                    ->color(fn (CommunicationTemplate $record): string => $record->isAutomaticDeliveryEnabled() ? 'info' : 'gray')
                    ->placeholder('—'),
                TextColumn::make('sent_count')
                    ->label(__('app.communication.status.sent'))
                    ->numeric()
                    ->sortable()
                    ->url(function (CommunicationTemplate $record): ?string {
                        if ((int) ($record->sent_count ?? 0) <= 0 || ! CommunicationDeliveryResource::canViewAny()) {
                            return null;
                        }

                        return CommunicationDeliveryResource::getUrl('index', [
                            'tab' => CommunicationDeliveryStatus::Sent->value,
                            'filters' => [
                                'communication_template_id' => ['value' => (string) $record->getKey()],
                                'delivery_type' => ['value' => 'standard'],
                            ],
                        ]);
                    }),
                TextColumn::make('channel')
                    ->label(__('app.communication.fields.channel'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deliveries_count')
                    ->label(__('app.resources.communication_deliveries.plural'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('app.fields.last_updated'))
                    ->state(fn (CommunicationTemplate $record): HtmlString|string => TableUi::calendarDate(
                        $record->updated_at,
                        'd M Y, h:i A',
                        AppConfig::timezone(),
                    ))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label(__('app.communication.fields.event'))
                    ->options(CommunicationTemplateKey::class),
                SelectFilter::make('delivery_mode')
                    ->label(__('app.communication.fields.delivery_mode'))
                    ->options([
                        'automatic' => __('app.communication.modes.automatic'),
                        'manual' => __('app.communication.modes.manual'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'automatic' => $query
                                ->inUse()
                                ->whereHas('eventConfiguration', fn (Builder $q): Builder => $q->where('is_enabled', true)),
                            'manual' => $query
                                ->inUse()
                                ->where(function (Builder $manualQuery): void {
                                    $manualQuery
                                        ->whereDoesntHave('eventConfiguration')
                                        ->orWhereHas('eventConfiguration', fn (Builder $q): Builder => $q->where('is_enabled', false));
                                }),
                            default => $query,
                        };
                    }),
                SelectFilter::make('template_type')
                    ->label(__('app.communication.fields.template_type'))
                    ->options([
                        'system' => __('app.communication.template_types.system'),
                        'custom' => __('app.communication.template_types.custom'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'system' => $query->system(),
                        'custom' => $query->custom(),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modal()
                    ->url(null)
                    ->modalIcon(null)
                    ->modalAlignment(Alignment::Start)
                    ->modalHeading(fn (CommunicationTemplate $record): HtmlString => new HtmlString(
                        '<span class="inline-flex flex-wrap items-center gap-2.5">'
                            .'<span>'.e($record->name).'</span>'
                            .Blade::render(
                                '<x-filament::badge :color="$color" size="lg">{{ $label }}</x-filament::badge>',
                                [
                                    'color' => $record->isUsedForEvent() ? 'success' : 'gray',
                                    'label' => $record->isUsedForEvent()
                                        ? __('app.communication.template_in_use')
                                        : __('app.communication.template_available'),
                                ],
                            )
                        .'</span>',
                    ))
                    ->modalCancelAction(false)
                    ->modalWidth(Width::TwoExtraLarge)
                    ->extraAttributes(['class' => 'hidden'], merge: true),
                TableUi::actionGroup(
                    primaryLabel: __('app.communication.template_actions'),
                    primaryActions: [
                        Action::make('preview_and_test')
                            ->label(__('app.communication.preview_and_test'))
                            ->icon(Heroicon::OutlinedBeaker)
                            ->color('gray')
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalDescription(__('app.communication.preview_help'))
                            ->modalSubmitActionLabel(__('app.communication.send_test'))
                            ->modalWidth(Width::ThreeExtraLarge)
                            ->fillForm(fn (): array => [
                                'recipient' => auth()->user()?->email,
                            ])
                            ->schema([
                                TextEntry::make('preview_subject')
                                    ->label(__('app.communication.fields.subject'))
                                    ->state(fn (CommunicationTemplate $record, CommunicationTemplateRenderer $renderer): string => __('app.communication.test_subject', [
                                        'subject' => $renderer->render(
                                            $record,
                                            $record->eventKey()?->sampleVariables() ?? [],
                                        )['subject'],
                                    ])),
                                TextEntry::make('preview_body')
                                    ->label(__('app.communication.fields.body'))
                                    ->state(fn (CommunicationTemplate $record, CommunicationTemplateRenderer $renderer): string => $renderer->render(
                                        $record,
                                        $record->eventKey()?->sampleVariables() ?? [],
                                    )['body'])
                                    ->markdown(),
                                TextInput::make('recipient')
                                    ->label(__('app.communication.fields.test_recipient'))
                                    ->email()
                                    ->required(),
                            ])
                            ->authorize(fn (CommunicationTemplate $record): bool => auth()->user()?->can('update', $record) ?? false)
                            ->visible(fn (CommunicationTemplate $record): bool => $record->eventKey() !== null)
                            ->action(function (
                                CommunicationTemplate $record,
                                array $data,
                                CommunicationService $communicationService,
                                EmailDeliveryContext $emailContext,
                            ): void {
                                if (! $emailContext->isDeliveryConfigured()) {
                                    Notification::make()
                                        ->title(__('app.notifications.failed'))
                                        ->body($emailContext->unavailableReason())
                                        ->danger()
                                        ->send();

                                    return;
                                }

                                $recipient = (string) $data['recipient'];

                                $communicationService->queue(
                                    templateKey: $record->key,
                                    recipient: $recipient,
                                    variables: $record->eventKey()?->sampleVariables() ?? [],
                                    actorId: is_numeric(auth()->id()) ? (int) auth()->id() : null,
                                    isTest: true,
                                );

                                Notification::make()
                                    ->title(__('app.communication.test_delivery_queued'))
                                    ->body(__('app.communication.test_delivery_queued_for', ['email' => $recipient]))
                                    ->success()
                                    ->send();
                            }),
                        Action::make('use_for_event')
                            ->label(__('app.communication.use_for_event'))
                            ->icon(Heroicon::OutlinedCheckCircle)
                            ->color('gray')
                            ->requiresConfirmation()
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalHeading(__('app.communication.use_for_event'))
                            ->modalDescription(fn (CommunicationTemplate $record): string => __('app.communication.use_for_event_confirmation', [
                                'event' => $record->eventKey()?->getLabel(),
                            ]))
                            ->modalSubmitActionLabel(__('app.communication.use_for_event'))
                            ->authorize(fn (CommunicationTemplate $record): bool => auth()->user()?->can('update', $record) ?? false)
                            ->visible(fn (CommunicationTemplate $record): bool => ! $record->isUsedForEvent())
                            ->action(function (CommunicationTemplate $record, CommunicationAutomationService $automationService): void {
                                $automationService->useTemplate($record);

                                Notification::make()
                                    ->title(__('app.communication.template_selected'))
                                    ->success()
                                    ->send();
                            }),
                        Action::make('delivery_settings')
                            ->label(__('app.communication.delivery_settings'))
                            ->icon(Heroicon::OutlinedBolt)
                            ->color('gray')
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalWidth(Width::Small)
                            ->modalSubmitActionLabel(__('app.actions.save'))
                            ->fillForm(fn (CommunicationTemplate $record): array => [
                                'send_automatically' => $record->isAutomaticDeliveryEnabled(),
                            ])
                            ->schema([
                                Toggle::make('send_automatically')
                                    ->label(__('app.communication.send_automatically'))
                                    ->helperText(__('app.communication.automatic_delivery_help')),
                            ])
                            ->authorize(fn (CommunicationTemplate $record): bool => auth()->user()?->can('update', $record) ?? false)
                            ->visible(fn (CommunicationTemplate $record): bool => $record->isUsedForEvent()
                                && ($record->eventKey()?->isAutomatic() ?? false))
                            ->action(function (CommunicationTemplate $record, array $data, CommunicationAutomationService $automationService): void {
                                $automationService->setAutomaticDelivery($record, (bool) $data['send_automatically']);

                                Notification::make()
                                    ->title(__('app.communication.delivery_settings_saved'))
                                    ->success()
                                    ->send();
                            }),
                    ],
                    recordActions: [
                        EditAction::make()
                            ->color('gray')
                            ->modal()
                            ->url(null)
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalHeading(__('app.actions.edit', ['resource' => Str::lower(CommunicationTemplateResource::getModelLabel())]))
                            ->modalWidth(Width::ThreeExtraLarge)
                            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                            ->stickyModalHeader()
                            ->stickyModalFooter()
                            ->closeModalByClickingAway(false)
                            ->schema(fn (Schema $schema): Schema => CommunicationTemplateForm::configure($schema)),
                        DeleteAction::make()
                            ->visible(fn (CommunicationTemplate $record): bool => $record->canBeDeleted()),
                    ],
                )
                    ->label(__('app.actions.record_actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->dropdown(),
            ])
            ->recordAction('view')
            ->recordUrl(null)
            ->emptyStateIcon('heroicon-o-document-text')
            ->emptyStateHeading(__('app.communication.empty_templates'));
    }
}
