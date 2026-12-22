<?php

namespace App\Filament\Resources\Plans\Schemas;

use App\Filament\Resources\Services\Schemas\ServiceForm;
use App\Helpers\Helpers;
use App\Models\Service;
use App\Support\Data;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;

class PlanForm
{
    /**
     * Configure the plan form schema.
     */
    public static function configure(Schema $schema, ?Service $fixedService = null): Schema
    {
        $serviceField = $fixedService instanceof Service
            ? [
                Hidden::make('service_id')
                    ->default($fixedService->id)
                    ->dehydrated(),
                TextEntry::make('service_display')
                    ->label(__('app.fields.service'))
                    ->state($fixedService->name)
                    ->columnSpanFull(),
            ]
            : [
                Select::make('service_id')
                    ->label(__('app.fields.service'))
                    ->relationship(name: 'service', titleAttribute: 'name')
                    ->searchable()
                    ->preload()
                    ->placeholder(__('app.placeholders.select_service'))
                    ->required()
                    ->createOptionModalHeading(__('app.actions.new', ['resource' => __('app.resources.services.singular')]))
                    ->createOptionForm(fn (Schema $schema): Schema => ServiceForm::configure($schema))
                    ->createOptionAction(fn (Action $action): Action => $action
                        ->authorize(fn (): bool => Gate::allows('create', Service::class))
                        ->modalWidth(Width::Small))
                    ->createOptionUsing(function (array $data): int {
                        Gate::authorize('create', Service::class);

                        return Data::int(Service::query()->create($data)->getKey());
                    })
                    ->columnSpanFull(),
            ];

        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'sm' => 6])
                    ->schema([
                        TextInput::make('name')
                            ->label(__('app.fields.name'))
                            ->placeholder(__('app.placeholders.plan_name_example'))
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->columnSpan(['default' => 1, 'sm' => 4]),
                        TextInput::make('code')
                            ->label(__('app.fields.code'))
                            ->placeholder(__('app.placeholders.plan_code_example'))
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->columnSpan(['default' => 1, 'sm' => 2]),
                        ...$serviceField,
                        TextInput::make('days')
                            ->label(__('app.fields.duration'))
                            ->placeholder(__('app.placeholders.plan_days'))
                            ->numeric()
                            ->minValue(1)
                            ->suffix(__('app.units.days'))
                            ->required()
                            ->columnSpan(['default' => 1, 'sm' => 3]),
                        TextInput::make('amount')
                            ->label(__('app.fields.price'))
                            ->placeholder(__('app.placeholders.plan_amount'))
                            ->numeric()
                            ->minValue(0)
                            ->prefix(Helpers::getCurrencySymbol())
                            ->required()
                            ->columnSpan(['default' => 1, 'sm' => 3]),
                        Textarea::make('description')
                            ->label(__('app.fields.description'))
                            ->placeholder(__('app.placeholders.plan_description'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
