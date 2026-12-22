<?php

namespace App\Filament\Resources\Enquiries\Pages;

use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Models\Enquiry;
use App\Support\AppConfig;
use App\Support\Filament\EnquiryPipelineActions;
use App\Support\Filament\HasStatusHeading;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Livewire\Attributes\On;

/**
 * @property-read Enquiry $record
 */
class ViewEnquiry extends ViewRecord
{
    use HasStatusHeading;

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

    public function getSubheading(): string|Htmlable|null
    {
        $timezone = AppConfig::timezone();
        $createdDate = $this->record->created_at?->copy()->timezone($timezone)->format('d M Y');
        $isModified = $this->record->created_at !== null
            && $this->record->updated_at !== null
            && $this->record->updated_at->gt($this->record->created_at);
        $modifiedDate = $isModified
            ? $this->record->updated_at?->copy()->timezone($timezone)->format('d M Y')
            : null;

        $calendarIcon = Blade::render(
            '<x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />',
        );

        $parts = [
            '<span class="inline-flex items-center rounded-full border border-gray-200 bg-gray-50/50 px-2.5 py-0.5 text-xs font-medium text-gray-600 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">ID: #'
                .e((string) $this->record->id)
                .'</span>',
        ];

        if ($createdDate !== null) {
            $parts[] = '<span class="inline-flex items-center gap-1.5">'
                .$calendarIcon
                .'<span>'.e(__('app.ui.created_at_date', ['date' => $createdDate])).'</span>'
                .'</span>';
        }

        if ($modifiedDate !== null) {
            $parts[] = '<span class="inline-flex items-center gap-1.5">'
                .$calendarIcon
                .'<span>'.e(__('app.ui.modified_at_date', ['date' => $modifiedDate])).'</span>'
                .'</span>';
        }

        $convertedAt = $this->record->converted_at?->copy()->timezone($timezone);

        if ($convertedAt !== null) {
            $convertedDate = $convertedAt->format('d M Y');
            $convertedTimestamp = $convertedAt->format('d M Y, h:i A');

            $parts[] = '<span class="inline-flex items-center gap-1.5" title="'.e($convertedTimestamp).'" x-tooltip="{ content: '.e(Js::from($convertedTimestamp)->toHtml()).', theme: $store.theme }">'
                .$calendarIcon
                .'<span>'.e(__('app.ui.converted_at_date', ['date' => $convertedDate])).'</span>'
                .'</span>';
        }

        return new HtmlString(
            '<div class="flex flex-wrap items-center gap-x-4 gap-y-1 pt-1 text-sm text-gray-500 dark:text-gray-400">'
                .implode('', $parts)
                .'</div>',
        );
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
