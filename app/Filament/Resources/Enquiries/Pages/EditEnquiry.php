<?php

namespace App\Filament\Resources\Enquiries\Pages;

use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Support\Filament\RecordPageActions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;

/**
 * @property-read Enquiry $record
 */
class EditEnquiry extends EditRecord
{
    protected static string $resource = EnquiryResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array{method: string, schedule_date: string}|null */
    private ?array $scheduledFollowUp = null;

    protected function authorizeAccess(): void
    {
        abort_unless(EnquiryResource::canEdit($this->getRecord()), 403);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['follow_up_method'] = 'call';
        $data['follow_up_date'] = null;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        abort_unless(EnquiryResource::canEdit($this->getRecord()), 403);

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

    protected function afterSave(): void
    {
        if ($this->scheduledFollowUp === null) {
            return;
        }

        $this->record->scheduleFollowUp(
            $this->scheduledFollowUp['method'],
            $this->scheduledFollowUp['schedule_date'],
        );

        $this->data['follow_up_date'] = null;
        $this->scheduledFollowUp = null;
    }

    public function getTitle(): string
    {
        return __('app.actions.edit', ['resource' => EnquiryResource::getModelLabel()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            RecordPageActions::view(),
            RecordPageActions::delete(),
            RecordPageActions::forceDelete(),
            RecordPageActions::restore(),
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.sales'),
            EnquiryResource::getUrl('index') => EnquiryResource::getNavigationLabel(),
            $this->record->name,
        ];
    }
}
