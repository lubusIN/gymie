<?php

namespace App\Filament\Resources\Enquiries\Pages;

use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Models\FollowUp;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;

class CreateEnquiry extends CreateRecord
{
    protected static string $resource = EnquiryResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array{method: string, schedule_date: string}|null */
    private ?array $scheduledFollowUp = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (filled($data['follow_up_date'] ?? null)) {
            Gate::authorize('create', FollowUp::class);
            $this->scheduledFollowUp = [
                'method' => $data['follow_up_method'],
                'schedule_date' => $data['follow_up_date'],
            ];
        }

        unset($data['follow_up_method'], $data['follow_up_date']);

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->scheduledFollowUp === null) {
            return;
        }

        $this->record->scheduleFollowUp(
            $this->scheduledFollowUp['method'],
            $this->scheduledFollowUp['schedule_date'],
        );
    }

    public function getTitle(): string
    {
        return __('app.actions.new', ['resource' => EnquiryResource::getModelLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.sales'),
            EnquiryResource::getUrl('index') => EnquiryResource::getNavigationLabel(),
        ];
    }
}
