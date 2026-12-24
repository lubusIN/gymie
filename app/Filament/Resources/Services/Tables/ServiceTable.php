<?php

namespace App\Filament\Resources\Services\Tables;

use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Plans\Schemas\PlanForm;
use App\Models\Plan;
use App\Models\Service;
use App\Support\AppConfig;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ServiceTable
{
    /**
     * Configure the service table schema.
     */
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('plans'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('app.fields.name'))
                    ->weight(FontWeight::Medium)
                    ->extraAttributes(['class' => 'min-w-[9rem]'])
                    ->searchable()
                    ->sortable(),
                TextColumn::make('description')
                    ->label(__('app.fields.description'))
                    ->limit(60)
                    ->placeholder('—')
                    ->extraAttributes(['class' => 'min-w-[12rem]'])
                    ->searchable()
                    ->wrap(),
                TextColumn::make('plans_count')
                    ->label(__('app.resources.plans.plural'))
                    ->state(fn (Service $record): string => self::formatPlansCount($record))
                    ->icon(fn (Service $record): ?Heroicon => self::canInlineAddPlan($record)
                        ? Heroicon::OutlinedPlusCircle
                        : null)
                    ->color(fn (Service $record): string => ((int) ($record->plans_count ?? 0) > 0 || self::canInlineAddPlan($record))
                        ? 'primary'
                        : 'gray')
                    ->url(fn (Service $record): ?string => (int) ($record->plans_count ?? 0) > 0
                        ? self::filteredPlansUrl($record)
                        : null)
                    ->action(function (Service $record, $livewire): void {
                        if ((int) ($record->plans_count ?? 0) === 0 && (auth()->user()?->can('create', Plan::class) ?? false)) {
                            $livewire->mountAction('add_plan', [], [
                                'table' => true,
                                'recordKey' => (string) $record->getKey(),
                            ]);
                        }
                    })
                    ->disabledClick(fn (Service $record): bool => (int) ($record->plans_count ?? 0) === 0
                        && ! (auth()->user()?->can('create', Plan::class) ?? false))
                    ->visible(fn (): bool => auth()->user()?->can('viewAny', Plan::class) ?? false)
                    ->sortable()
                    ->wrap(false),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->date('d M Y', AppConfig::timezone())
                    ->sortable()
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('id')
                    ->label(__('app.fields.id'))
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateIcon('heroicon-o-cog-8-tooth')
            ->emptyStateHeading(__('app.empty.no_records', ['records' => __('app.resources.services.plural')]))
            ->emptyStateDescription(__('app.empty.create_to_get_started', ['resource' => __('app.resources.services.singular')]))
            ->emptyStateActions([
                CreateAction::make()
                    ->modalHeading(__('app.actions.new', ['resource' => __('app.resources.services.singular')]))
                    ->modalWidth(Width::Small)
                    ->createAnother(false)
                    ->hidden(fn (): bool => Service::exists()),
            ])
            ->recordAction(null)
            ->recordUrl(null)
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        self::addPlanAction(),
                        Action::make('view_plans')
                            ->label(__('app.actions.view_plans'))
                            ->icon(Heroicon::OutlinedQueueList)
                            ->color('gray')
                            ->visible(fn (Service $record): bool => (int) $record->plans_count > 0
                                && (auth()->user()?->can('viewAny', Plan::class) ?? false))
                            ->url(fn (Service $record): string => self::filteredPlansUrl($record)),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EditAction::make()
                            ->color('gray')
                            ->modalWidth(Width::Small),
                        DeleteAction::make()
                            ->color('danger'),
                    ])->dropdown(false),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function addPlanAction(): Action
    {
        return Action::make('add_plan')
            ->label(__('app.actions.add_plan'))
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('gray')
            ->modalHeading(__('app.actions.add_plan'))
            ->modalSubmitActionLabel(__('filament-actions::create.single.modal.actions.create.label'))
            ->modalWidth(Width::ExtraLarge)
            ->closeModalByClickingAway(false)
            ->authorize(fn (): bool => auth()->user()?->can('create', Plan::class) ?? false)
            ->visible(fn (): bool => auth()->user()?->can('create', Plan::class) ?? false)
            ->schema(function (Schema $schema, Service $record): Schema {
                $configured = PlanForm::configure($schema->model(Plan::class), $record);

                return $configured->components([
                    Hidden::make('submission_key')
                        ->default(fn (): string => (string) Str::uuid()),
                    ...$configured->getComponents(withHidden: true),
                ]);
            })
            ->action(function (Action $action, array $data, Service $record, $livewire): void {
                $service = Service::query()->find($record->id);

                if (! $service instanceof Service || ! (auth()->user()?->can('create', Plan::class) ?? false)) {
                    $action->halt();
                }

                $submissionKey = $data['submission_key'] ?? null;
                unset($data['submission_key']);

                if (is_string($submissionKey) && $submissionKey !== '' && ! Cache::add("plan_modal_submission:{$submissionKey}", true, now()->addMinutes(5))) {
                    $action->halt();
                }

                $data['service_id'] = $service->id;

                DB::transaction(function () use ($data): void {
                    Plan::query()->create($data);
                });

                Notification::make()
                    ->title(__('filament-actions::create.single.notifications.created.title'))
                    ->success()
                    ->send();

                $livewire->resetTable();
            });
    }

    private static function canInlineAddPlan(Service $record): bool
    {
        return (int) ($record->plans_count ?? 0) === 0
            && (auth()->user()?->can('create', Plan::class) ?? false);
    }

    private static function formatPlansCount(Service $record): string
    {
        $count = (int) ($record->plans_count ?? 0);

        if ($count > 0) {
            return trans_choice('app.ui.plans_count', $count, ['count' => $count]);
        }

        if (self::canInlineAddPlan($record)) {
            return __('app.actions.add_plan');
        }

        return trans_choice('app.ui.plans_count', 0, ['count' => 0]);
    }

    private static function filteredPlansUrl(Service $record): string
    {
        return PlanResource::getUrl('index', [
            'filters' => [
                'service_id' => [
                    'value' => $record->id,
                ],
            ],
        ]);
    }
}
