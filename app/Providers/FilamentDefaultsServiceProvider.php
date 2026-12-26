<?php

namespace App\Providers;

use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Widgets\Analytics\FollowUpsOverviewTableWidget;
use App\Filament\Widgets\Analytics\MembershipOverviewSubscriptionsTableWidget;
use App\Helpers\Helpers;
use App\Support\Data;
use App\Support\Filament\RevalidateFormErrors;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\BasePage;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Assets\Js;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js as BladeJs;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\LivewireManager;

final class FilamentDefaultsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(LivewireManager::class)->componentHook(RevalidateFormErrors::class);
    }

    /** Configure shared Filament assets and component defaults. */
    public function boot(): void
    {
        FilamentAsset::register([
            Js::make('form-validation', resource_path('js/filament/form-validation.js')),
            Js::make('cashflow-chart', resource_path('js/filament/cashflow-chart.js')),
            Js::make('header-breadcrumbs', resource_path('js/filament/header-breadcrumbs.js')),
            Js::make('table-dropdown-containment', resource_path('js/filament/table-dropdown-containment.js')),
        ], 'filament/gymie');

        $this->configureActions();
        $this->configurePages();
        $this->configureFormsAndTables();
        $this->configureInfolists();
        $this->configureDeletionPrevention();
        $this->configureTableTabs();
    }

    private function configureActions(): void
    {
        FilamentIcon::register([
            ActionsIconAlias::MODAL_CONFIRMATION => '',
        ]);

        Action::configureUsing(function (Action $action): void {
            $action
                ->modalIcon(null)
                ->modalAlignment(Alignment::Start)
                ->modalFooterActionsAlignment(Alignment::End);
        });

        CreateAction::configureUsing(function (CreateAction $action): void {
            $action
                ->label(fn (): string => __('app.actions.new_label'))
                ->icon(Heroicon::OutlinedPlus)
                ->createAnother(false)
                ->modalSubmitActionLabel(fn (): string => __('filament-actions::create.single.modal.actions.create.label'))
                ->modalCancelActionLabel(fn (): string => __('app.actions.cancel'));
        });

        EditAction::configureUsing(function (EditAction $action): void {
            $action
                ->icon(Heroicon::OutlinedPencilSquare)
                ->modalSubmitActionLabel(fn (): string => __('app.actions.save_changes'))
                ->modalCancelActionLabel(fn (): string => __('app.actions.cancel'));
        });

        DeleteAction::configureUsing(function (DeleteAction $action): void {
            $action
                ->icon(Heroicon::OutlinedTrash)
                ->modalIcon(null);
        });

        ForceDeleteAction::configureUsing(function (ForceDeleteAction $action): void {
            $action
                ->icon(Heroicon::OutlinedTrash)
                ->modalIcon(null);
        });

        RestoreAction::configureUsing(function (RestoreAction $action): void {
            $action
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->modalIcon(null);
        });

        DeleteBulkAction::configureUsing(function (DeleteBulkAction $action): void {
            $action->modalIcon(null);
        });

        ForceDeleteBulkAction::configureUsing(function (ForceDeleteBulkAction $action): void {
            $action->modalIcon(null);
        });

        RestoreBulkAction::configureUsing(function (RestoreBulkAction $action): void {
            $action->modalIcon(null);
        });

        ViewAction::configureUsing(function (ViewAction $action): void {
            $action->icon(Heroicon::OutlinedEye);
        });
    }

    private function configurePages(): void
    {
        BasePage::stickyFormActions();
        BasePage::alignFormActionsEnd();
        CreateRecord::disableCreateAnother();
    }

    private function configureFormsAndTables(): void
    {
        Field::configureUsing(function (Field $field): void {
            $field->afterStateUpdatedJs(function (Field $component): ?string {
                $path = $component->getRootContainer()->getStatePath();

                return filled($path)
                    ? 'window.gymieSyncInvalidForm($wire, '.BladeJs::from($path).')'
                    : null;
            });
        });

        Table::configureUsing(function (Table $table): void {
            $table
                ->defaultSort('id', 'desc')
                ->filtersLayout(FiltersLayout::Dropdown)
                ->searchPlaceholder(__('app.placeholders.search'))
                ->filtersTriggerAction(fn (Action $action): Action => $action
                    ->button()
                    ->label(__('app.actions.filter'))
                    ->tooltip(__('app.actions.filter'))
                    ->icon(Heroicon::OutlinedFunnel)
                    ->color('gray')
                    ->extraAttributes(function (Action $action): array {
                        $hasActiveFilters = $action->getTable()->getActiveFiltersCount() > 0;
                        $classes = $hasActiveFilters
                            ? 'gymie-table-trigger-compact'
                            : 'gymie-table-trigger-compact [&_.fi-btn-badge-ctn]:hidden';

                        return ['class' => $classes];
                    }, merge: true))
                ->columnManagerTriggerAction(fn (Action $action): Action => $action
                    ->button()
                    ->label(__('app.actions.columns'))
                    ->tooltip(__('app.actions.columns'))
                    ->icon(Heroicon::OutlinedViewColumns)
                    ->color('gray')
                    ->extraAttributes(['class' => 'gymie-table-trigger-compact'], merge: true));
        });

        Select::configureUsing(function (Select $select): void {
            $select
                ->searchable()
                ->native(false);
        });

        DatePicker::configureUsing(function (DatePicker $datePicker): void {
            $datePicker
                ->native(false)
                ->placeholder(__('app.placeholders.date_example'))
                ->displayFormat('d/m/Y')
                ->prefixIcon('heroicon-o-calendar-days');
        });

        DateTimePicker::configureUsing(function (DateTimePicker $datePicker): void {
            $datePicker
                ->native(false)
                ->placeholder(__('app.placeholders.date_time_example'))
                ->displayFormat('d/m/Y H:i A')
                ->prefixIcon('heroicon-o-calendar-days');
        });

        TextColumn::configureUsing(function (TextColumn $column): void {
            $column->toggleable(isToggledHiddenByDefault: false);
        });

        TextInput::configureUsing(function (TextInput $component): void {
            $component->placeholder(function (TextInput $component): ?string {
                return $component->isTel()
                    ? Helpers::getPhonePlaceholder()
                    : null;
            });

            if ($component->getName() === 'guard_name') {
                $component
                    ->hidden(fn ($livewire): bool => $livewire instanceof CreateRole
                        || $livewire instanceof EditRole)
                    ->dehydratedWhenHidden();
            }
        });
    }

    private function configureInfolists(): void
    {
        TextEntry::configureUsing(function (TextEntry $entry): void {
            $entry
                ->size('text-[15px]')
                ->weight(FontWeight::Medium);
        });
    }

    private function configureTableTabs(): void
    {
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_GROUPING_SELECTOR_BEFORE,
            function (LivewireManager $livewireManager): View|HtmlString {
                $page = $livewireManager->current();

                if (! $page instanceof ListRecordsWithTableTabs) {
                    return new HtmlString('');
                }

                return view('filament.tables.status-tabs', compact('page'));
            },
        );

        FilamentView::registerRenderHook(
            TablesRenderHook::CONTENT_AFTER,
            function (LivewireManager $livewireManager): View|HtmlString {
                $component = $livewireManager->current();

                if (! $component instanceof MembershipOverviewSubscriptionsTableWidget
                    && ! $component instanceof FollowUpsOverviewTableWidget) {
                    return new HtmlString('');
                }

                return $component->tableFooter() ?? new HtmlString('');
            },
            scopes: [
                MembershipOverviewSubscriptionsTableWidget::class,
                FollowUpsOverviewTableWidget::class,
            ],
        );
    }

    /** Prevent deletion of records that still have configured related data. */
    private function configureDeletionPrevention(): void
    {
        $map = $this->deletionPreventionMap();

        DeleteAction::configureUsing(function (DeleteAction $action) use ($map): DeleteAction {
            return $action
                ->requiresConfirmation(function (Action $action, mixed $record) use ($map): Action {
                    if (! is_object($record)) {
                        return $action;
                    }

                    foreach ($map[$record::class] ?? [] as $relation) {
                        if (! $record->{$relation}()->exists()) {
                            continue;
                        }

                        $action
                            ->modalHeading(__('app.deletion_prevention.cannot_delete_title', [
                                'module' => class_basename($record),
                            ]))
                            ->modalDescription(__('app.deletion_prevention.cannot_delete_description', [
                                'count' => $record->{$relation}()->count(),
                                'relation' => Str::kebab($relation),
                            ]))
                            ->modalCancelAction(false)
                            ->modalSubmitAction(false);

                        break;
                    }

                    return $action;
                });
        }, isImportant: true);

        DeleteBulkAction::configureUsing(function (DeleteBulkAction $action) use ($map): DeleteBulkAction {
            return $action
                ->requiresConfirmation(function (DeleteBulkAction $action, Collection $records) use ($map): DeleteBulkAction {
                    foreach ($records as $record) {
                        if (! is_object($record)) {
                            continue;
                        }

                        foreach ($map[$record::class] ?? [] as $relation) {
                            if (! $record->{$relation}()->exists()) {
                                continue;
                            }

                            $moduleName = Str::pluralStudly(class_basename($record));
                            $action
                                ->modalHeading(__('app.deletion_prevention.cannot_delete_title', [
                                    'module' => $moduleName,
                                ]))
                                ->modalDescription(__('app.deletion_prevention.cannot_delete_bulk_description', [
                                    'module' => $moduleName,
                                    'count' => $record->{$relation}()->count(),
                                    'relation' => Str::kebab($relation),
                                ]))
                                ->modalCancelAction(false)
                                ->modalSubmitAction(false);

                            break 2;
                        }
                    }

                    return $action;
                });
        }, isImportant: true);
    }

    /** @return array<class-string, list<string>> */
    private function deletionPreventionMap(): array
    {
        $map = [];

        foreach ((array) config('prevent-deletion', []) as $class => $relations) {
            if (! is_string($class) || ! is_array($relations)) {
                continue;
            }

            $map[$class] = array_values(array_filter(array_map(
                static fn (mixed $relation): string => Data::string($relation),
                $relations,
            )));
        }

        return $map;
    }
}
