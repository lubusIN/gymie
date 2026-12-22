<?php

namespace App\Filament\Resources\StaffLeaves\Pages;

use App\Filament\Resources\StaffLeaves\Schemas\StaffLeaveForm;
use App\Filament\Resources\StaffLeaves\StaffLeaveResource;
use Filament\Resources\Pages\CreateRecord;

class CreateStaffLeave extends CreateRecord
{
    protected static string $resource = StaffLeaveResource::class;

    public function getTitle(): string
    {
        return __('app.actions.new', ['resource' => StaffLeaveResource::getModelLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.administration'),
            StaffLeaveResource::getUrl('index') => StaffLeaveResource::getNavigationLabel(),
        ];
    }

    /** @param array<string, mixed> $data */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return StaffLeaveForm::enforceSelfServiceOwnership($data);
    }
}
