<?php

namespace App\Filament\Resources\CommunicationDeliveries\Tables;

use App\Filament\Resources\CommunicationDeliveries\CommunicationDeliveryResource;
use App\Models\CommunicationDelivery;
use App\Services\Communication\EmailDeliveryContext;
use App\Services\Communication\RetryCommunicationDelivery;
use App\Support\AppConfig;
use App\Support\Filament\CommunicationRelatedRecord;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class CommunicationDeliveriesTable
{
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->columns([
                TableUi::identityColumn(
                    'template.name',
                    __('app.communication.fields.template'),
                    fn (CommunicationDelivery $record): ?string => $record->is_test
                        ? __('app.communication.test_delivery')
                        : null,
                )
                    ->placeholder('—'),
                TextColumn::make('recipient')
                    ->label(__('app.communication.fields.recipient'))
                    ->searchable()
                    ->extraAttributes(['class' => 'min-w-[12rem] max-w-[18rem] [overflow-wrap:anywhere]'])
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->state(function (CommunicationDelivery $record): HtmlString {
                        $badge = Blade::render(
                            '<x-filament::badge size="sm" :color="$color">{{ $label }}</x-filament::badge>',
                            [
                                'color' => $record->status->getColor(),
                                'label' => $record->status->getLabel(),
                            ],
                        );

                        if (! $record->isStaleQueued()) {
                            return new HtmlString($badge);
                        }

                        $warning = __('app.communication.stale_queued_warning');
                        $icon = Blade::render(
                            '<x-filament::icon icon="heroicon-o-exclamation-triangle" :size="$size" />',
                            ['size' => IconSize::Small],
                        );

                        return new HtmlString(
                            '<span class="inline-flex items-center gap-2 whitespace-nowrap align-middle">'
                                .$badge
                                .'<span role="img" tabindex="0" x-data x-on:click.stop x-tooltip.raw="'.e($warning).'" aria-label="'.e($warning).'" title="'.e($warning).'" class="inline-flex shrink-0 items-center justify-center rounded text-warning-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-warning-500 dark:text-warning-400">'
                                .$icon
                                .'</span>'
                            .'</span>',
                        );
                    }),
                TextColumn::make('related')
                    ->label(__('app.communication.fields.related'))
                    ->state(fn (CommunicationDelivery $record): ?string => $record->related !== null
                        ? CommunicationRelatedRecord::label($record)
                        : null)
                    ->url(fn (CommunicationDelivery $record): ?string => CommunicationRelatedRecord::url($record))
                    ->placeholder('—'),
                TextColumn::make('actor.name')
                    ->label(__('app.communication.fields.actor'))
                    ->placeholder(__('app.placeholders.system'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('queued_at')
                    ->label(__('app.communication.fields.queued_at'))
                    ->state(fn (CommunicationDelivery $record): HtmlString|string => TableUi::calendarDate(
                        $record->queued_at,
                        'd M Y, h:i A',
                        AppConfig::timezone(),
                    ))
                    ->sortable(),
                TextColumn::make('sent_at')
                    ->label(__('app.communication.fields.sent_at'))
                    ->state(fn (CommunicationDelivery $record): HtmlString|string => TableUi::calendarDate(
                        $record->sent_at,
                        'd M Y, h:i A',
                        AppConfig::timezone(),
                    ))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('communication_template_id')
                    ->label(__('app.communication.fields.template'))
                    ->relationship('template', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('delivery_type')
                    ->label(__('app.communication.fields.delivery_type'))
                    ->options([
                        'standard' => __('app.communication.delivery_types.standard'),
                        'test' => __('app.communication.test_delivery'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'standard' => $query->where('is_test', false),
                        'test' => $query->where('is_test', true),
                        default => $query,
                    }),
                TableUi::dateRangeFilter(
                    column: 'queued_at',
                    heading: __('app.communication.fields.queued_at'),
                    query: function (Builder $query, array $data): Builder {
                        $timezone = AppConfig::timezone();

                        return $query
                            ->when(
                                $data['date_from'] ?? null,
                                fn (Builder $q, string $date): Builder => $q->where(
                                    'queued_at',
                                    '>=',
                                    Carbon::parse($date, $timezone)->startOfDay()->utc(),
                                ),
                            )
                            ->when(
                                $data['date_to'] ?? null,
                                fn (Builder $q, string $date): Builder => $q->where(
                                    'queued_at',
                                    '<=',
                                    Carbon::parse($date, $timezone)->endOfDay()->utc(),
                                ),
                            );
                    },
                ),
                SelectFilter::make('actor_id')
                    ->label(__('app.communication.fields.actor'))
                    ->relationship('actor', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modal()
                    ->url(null)
                    ->modalIcon(null)
                    ->modalAlignment(Alignment::Start)
                    ->modalHeading(fn (CommunicationDelivery $record): HtmlString => new HtmlString(
                        '<span class="inline-flex flex-wrap items-center gap-2.5">'
                            .'<span>'.e($record->template?->name ?? __('app.communication.fields.template')).'</span>'
                            .Blade::render(
                                '<x-filament::badge :color="$color" size="lg">{{ $label }}</x-filament::badge>',
                                [
                                    'color' => $record->status->getColor(),
                                    'label' => $record->status->getLabel(),
                                ],
                            )
                        .'</span>',
                    ))
                    ->modalCancelAction(false)
                    ->modalWidth(Width::TwoExtraLarge)
                    ->extraAttributes(['class' => 'hidden'], merge: true),
                TableUi::actionGroup(
                    primaryLabel: __('app.communication.delivery_actions'),
                    primaryActions: [
                        Action::make('retry')
                            ->label(__('app.actions.retry'))
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->color('gray')
                            ->requiresConfirmation()
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalHeading(__('app.actions.retry'))
                            ->modalDescription(__('app.communication.retry_confirmation'))
                            ->modalSubmitActionLabel(__('app.actions.retry'))
                            ->authorize(fn (CommunicationDelivery $record): bool => auth()->user()?->can('update', $record) ?? false)
                            ->visible(fn (CommunicationDelivery $record): bool => $record->canBeRetried())
                            ->disabled(fn (EmailDeliveryContext $emailContext): bool => ! $emailContext->isDeliveryConfigured())
                            ->tooltip(fn (EmailDeliveryContext $emailContext): string => $emailContext->isDeliveryConfigured()
                                ? __('app.actions.retry')
                                : $emailContext->unavailableReason())
                            ->action(function (CommunicationDelivery $record, RetryCommunicationDelivery $retryDelivery): void {
                                $retryDelivery->handle($record);

                                Notification::make()
                                    ->title(__('app.communication.delivery_requeued'))
                                    ->success()
                                    ->send();
                            }),
                    ],
                    recordActions: [
                        DeleteAction::make()
                            ->authorize(fn (CommunicationDelivery $record): bool => CommunicationDeliveryResource::canDelete($record))
                            ->visible(fn (CommunicationDelivery $record): bool => CommunicationDeliveryResource::canDelete($record))
                            ->using(function (CommunicationDelivery $record): bool {
                                return DB::transaction(function () use ($record): bool {
                                    $locked = CommunicationDelivery::query()
                                        ->lockForUpdate()
                                        ->find($record->getKey());

                                    if (! $locked instanceof CommunicationDelivery || ! $locked->canBeDeleted()) {
                                        throw new AuthorizationException(__('app.communication.validation.delivery_not_deletable'));
                                    }

                                    return (bool) $locked->delete();
                                });
                            }),
                    ],
                    primaryVisible: fn (CommunicationDelivery $record): bool => $record->canBeRetried()
                        && (auth()->user()?->can('update', $record) ?? false),
                )
                    ->label(__('app.actions.record_actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->dropdown()
                    ->visible(fn (CommunicationDelivery $record): bool => ($record->canBeRetried() && (auth()->user()?->can('update', $record) ?? false))
                        || CommunicationDeliveryResource::canDelete($record)),
            ])
            ->recordAction('view')
            ->recordUrl(null)
            ->defaultSort('created_at', 'desc')
            ->emptyStateIcon('heroicon-o-paper-airplane')
            ->emptyStateHeading(__('app.communication.empty_deliveries'));
    }
}
