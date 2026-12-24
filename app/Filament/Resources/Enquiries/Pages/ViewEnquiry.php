<?php

namespace App\Filament\Resources\Enquiries\Pages;

use App\Enums\Status;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Models\Enquiry;
use App\Support\AppConfig;
use App\Support\Filament\EnquiryPipelineActions;
use App\Support\Filament\StatusBadge;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;

/**
 * @property-read Enquiry $record
 */
class ViewEnquiry extends ViewRecord
{
    protected static string $resource = EnquiryResource::class;

    #[On('enquiry-follow-ups-changed')]
    public function refreshEnquiry(): void
    {
        $this->record->refresh();
    }

    public function getTitle(): string
    {
        return $this->record->name;
    }

    public function getHeader(): ?View
    {
        $timezone = AppConfig::timezone();
        $createdDate = $this->record->created_at?->copy()->timezone($timezone)->format('d M Y');
        $isModified = $this->record->created_at !== null
            && $this->record->updated_at !== null
            && $this->record->updated_at->gt($this->record->created_at);
        $modifiedDate = $isModified
            ? $this->record->updated_at?->copy()->timezone($timezone)->format('d M Y')
            : null;
        $convertedAt = $this->record->converted_at?->copy()->timezone($timezone);
        $extraMetadata = $convertedAt !== null
            ? [[
                'label' => __('app.ui.converted_at_date', ['date' => $convertedAt->format('d M Y')]),
                'tooltip' => $convertedAt->format('d M Y, h:i A'),
            ]]
            : [];

        return view('filament.components.profile-header', [
            'avatarUrl' => null,
            'badgeText' => 'ID: #'.$this->record->id,
            'createdDate' => $createdDate,
            'extraMetadata' => $extraMetadata,
            'initials' => '',
            'modifiedDate' => $modifiedDate,
            'name' => trim((string) $this->record->name),
            'showAvatar' => false,
            'statusBadge' => $this->record->status instanceof Status
                ? StatusBadge::render($this->record->status, Size::ExtraLarge, 'gymie-record-status-badge')
                : null,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->outlined()
                ->color('gray'),
            EnquiryPipelineActions::scheduleFollowUp()
                ->outlined()
                ->color('primary'),
            EnquiryPipelineActions::convertToMember()
                ->color('primary'),
            EnquiryPipelineActions::viewMember()
                ->color('primary'),
            ActionGroup::make([
                ActionGroup::make([
                    EnquiryPipelineActions::addNote()->color('gray'),
                    EnquiryPipelineActions::markAsLost()->color('gray'),
                ])->dropdown(false),
                ActionGroup::make([
                    DeleteAction::make()->color('danger'),
                ])->dropdown(false),
            ]),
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
