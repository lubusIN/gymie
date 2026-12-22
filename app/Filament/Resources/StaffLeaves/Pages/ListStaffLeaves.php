<?php

namespace App\Filament\Resources\StaffLeaves\Pages;

use App\Enums\Status;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\StaffLeaves\Schemas\StaffLeaveForm;
use App\Filament\Resources\StaffLeaves\StaffLeaveResource;
use App\Models\StaffLeave;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ListStaffLeaves extends ListRecordsWithTableTabs
{
    protected static string $resource = StaffLeaveResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->url(null)
                ->modalHeading(__('app.actions.new', ['resource' => Str::lower(StaffLeaveResource::getModelLabel())]))
                ->modalWidth(Width::TwoExtraLarge)
                ->closeModalByClickingAway(false)
                ->schema(fn (Schema $schema): Schema => StaffLeaveForm::configure($schema))
                ->mutateDataUsing(fn (array $data): array => StaffLeaveForm::enforceSelfServiceOwnership($data)),
        ];
    }

    public function getDefaultActionUrl(Action $action): ?string
    {
        if ($action instanceof CreateAction || $action instanceof EditAction || $action instanceof ViewAction) {
            return null;
        }

        return parent::getDefaultActionUrl($action);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.administration'),
            StaffLeaveResource::getNavigationLabel(),
        ];
    }

    public function getTabs(): array
    {
        return TableUi::statusTabs(
            StaffLeave::class,
            [Status::Pending, Status::Approved, Status::Rejected, Status::Cancelled],
            fn (Builder $query): Builder => auth()->user()?->can('ViewAny:StaffLeave')
                ? $query
                : $query->where('staff_id', auth()->id()),
        );
    }
}
