<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\StaffLeaves\Schemas\StaffLeaveForm;
use App\Filament\Resources\StaffLeaves\StaffLeaveResource;
use App\Filament\Resources\StaffLeaves\Tables\StaffLeavesTable;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StaffLeavesRelationManager extends RelationManager
{
    protected static string $relationship = 'staffLeaves';

    protected static ?string $relatedResource = StaffLeaveResource::class;

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('app.resources.staff_leaves.plural');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getDefaultActionUrl(Action $action): ?string
    {
        if ($action instanceof CreateAction || $action instanceof EditAction || $action instanceof ViewAction) {
            return null;
        }

        return parent::getDefaultActionUrl($action);
    }

    public function table(Table $table): Table
    {
        return StaffLeavesTable::configure($table, showStaff: false)
            ->heading('')
            ->searchable(false)
            ->columnManager(false)
            ->headerActions([
                CreateAction::make()
                    ->url(null)
                    ->modalHeading(__('app.actions.new', ['resource' => Str::lower(StaffLeaveResource::getModelLabel())]))
                    ->modalWidth(Width::TwoExtraLarge)
                    ->closeModalByClickingAway(false)
                    ->authorize(fn (RelationManager $livewire): bool => StaffLeaveForm::canManageAllLeaves()
                        || $livewire->getOwnerRecord()->getKey() === auth()->id())
                    ->schema(fn (Schema $schema): Schema => StaffLeaveForm::configure($schema))
                    ->mutateDataUsing(fn (array $data): array => StaffLeaveForm::enforceSelfServiceOwnership($data)),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['reviewedBy', 'cancelledBy']));
    }
}
