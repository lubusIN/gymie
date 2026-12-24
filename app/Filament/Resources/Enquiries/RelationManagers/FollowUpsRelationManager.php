<?php

namespace App\Filament\Resources\Enquiries\RelationManagers;

use App\Enums\Status;
use App\Filament\Resources\FollowUps\Schemas\FollowUpForm;
use App\Filament\Resources\FollowUps\Tables\FollowUpTable;
use App\Models\FollowUp;
use App\Support\Filament\TableUi;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

class FollowUpsRelationManager extends RelationManager
{
    protected static string $relationship = 'followUps';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.resources.follow_ups.plural');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    #[On('enquiry-follow-ups-changed')]
    public function refreshEnquiryFollowUps(): void
    {
        $this->resetTable();
    }

    /**
     * Configure the fields used to create or edit a follow-up.
     */
    public function form(Schema $schema): Schema
    {
        return $schema->schema(FollowUpForm::scheduleFields())->columns(1);
    }

    /**
     * Configure the enquiry's follow-up table.
     */
    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->columns([
                TextColumn::make('schedule_date')
                    ->label(__('app.fields.schedule_date'))
                    ->state(fn (FollowUp $record): HtmlString => TableUi::formatFollowUpDate($record->schedule_date, showUrgency: false))
                    ->description(function (FollowUp $record): ?HtmlString {
                        if (blank($record->method)) {
                            return null;
                        }

                        $key = 'app.options.follow_up_method.'.$record->method;
                        $label = Lang::has($key) ? __($key) : Str::headline($record->method);

                        return new HtmlString('<span class="block sm:hidden">'.e($label).'</span>');
                    })
                    ->tooltip(fn (FollowUp $record): ?string => $record->schedule_date?->format('d M Y'))
                    ->toggleable(false),
                TextColumn::make('method')
                    ->label(__('app.fields.method'))
                    ->formatStateUsing(function (?string $state): string {
                        if (blank($state)) {
                            return __('app.placeholders.na');
                        }

                        $key = 'app.options.follow_up_method.'.$state;

                        return Lang::has($key) ? __($key) : Str::headline($state);
                    })
                    ->wrap(false)
                    ->visibleFrom('sm')
                    ->toggleable(false),
                TextColumn::make('user.name')
                    ->label(__('app.fields.handled_by'))
                    ->placeholder(__('app.placeholders.na'))
                    ->wrap(false)
                    ->visibleFrom('md')
                    ->toggleable(false),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->state(fn (FollowUp $record): string => $record->displayStatus()['label'])
                    ->color(fn (FollowUp $record): string => $record->displayStatus()['color'])
                    ->toggleable(false),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([10])
            ->columnManager(false)
            ->headerActions([])
            ->filters([])
            ->recordAction('view')
            ->recordActions([
                FollowUpTable::viewAction()->extraAttributes(['class' => 'hidden'], merge: true),
                ActionGroup::make([
                    ActionGroup::make([
                        FollowUpTable::markAsDoneAction(dispatchRefresh: true),
                    ])
                        ->dropdown(false)
                        ->visible(fn (FollowUp $record): bool => $record->status === Status::Pending),
                    ActionGroup::make([
                        FollowUpTable::editAction(),
                        DeleteAction::make()
                            ->color('danger')
                            ->after(fn (Component $livewire) => $livewire->dispatch('enquiry-follow-ups-changed')),
                    ])->dropdown(false),
                ]),
            ])
            ->toolbarActions([])
            ->emptyStateIcon('heroicon-o-calendar')
            ->emptyStateHeading(__('app.empty.no_follow_ups'))
            ->emptyStateDescription(__('app.empty.no_follow_ups_description'));
    }
}
