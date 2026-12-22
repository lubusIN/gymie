<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Support\Data;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class CreateMember extends CreateRecord
{
    protected static string $resource = MemberResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    #[Locked]
    public ?int $enquiryId = null;

    protected ?Enquiry $conversionEnquiry = null;

    public function mount(): void
    {
        parent::mount();

        $enquiryId = request()->integer('enquiry_id');

        if ($enquiryId === 0) {
            return;
        }

        $enquiry = Enquiry::query()->findOrFail($enquiryId);
        Gate::authorize('view', $enquiry);
        Gate::authorize('update', $enquiry);

        $this->enquiryId = $enquiry->id;

        if (! $enquiry->canConvertToMember()) {
            $this->notifyConversionUnavailable($enquiry);

            return;
        }

        $this->form->fill([
            ...($this->data ?? []),
            'name' => $enquiry->name,
            'email' => $enquiry->email,
            'contact' => $enquiry->contact,
            'gender' => $enquiry->gender,
            'dob' => $enquiry->dob,
            'address' => $enquiry->address,
            'country' => $enquiry->country,
            'city' => $enquiry->city,
            'state' => $enquiry->state,
            'pincode' => $enquiry->pincode,
            'source' => $enquiry->source,
            'goal' => $enquiry->goal,
        ]);
    }

    protected function beforeValidate(): void
    {
        if (! $this->enquiryId) {
            return;
        }

        $enquiry = Enquiry::query()->lockForUpdate()->findOrFail($this->enquiryId);
        Gate::authorize('view', $enquiry);
        Gate::authorize('update', $enquiry);

        if (! $enquiry->canConvertToMember()) {
            $this->notifyConversionUnavailable($enquiry);
            $this->halt(shouldRollbackDatabaseTransaction: true);
        }

        $this->conversionEnquiry = $enquiry;
    }

    protected function beforeCreate(): void
    {
        $configured = Helpers::getAdmissionFee();
        $subscriptions = is_array($this->data['subscriptions'] ?? null) ? $this->data['subscriptions'] : [];

        foreach ($subscriptions as $subscription) {
            if (! is_array($subscription) || ! is_array($subscription['invoices'] ?? null)) {
                continue;
            }

            foreach ($subscription['invoices'] as $invoice) {
                if (! is_array($invoice) || ! array_key_exists('expected_configured_admission_fee', $invoice)) {
                    continue;
                }

                $expected = Data::float($invoice['expected_configured_admission_fee']);

                if (abs($configured - $expected) > 0.0001) {
                    Notification::make()
                        ->title(__('app.validation.admission_fee_changed'))
                        ->warning()
                        ->send();

                    $this->halt(shouldRollbackDatabaseTransaction: true);
                }
            }
        }
    }

    protected function afterCreate(): void
    {
        if (! $this->conversionEnquiry) {
            return;
        }

        $this->conversionEnquiry->convertTo($this->record);

        Notification::make()
            ->title(__('app.notifications.member_created'))
            ->body(__('app.notifications.enquiry_converted_to_member'))
            ->success()
            ->send();
    }

    private function notifyConversionUnavailable(Enquiry $enquiry): void
    {
        $member = $enquiry->member;
        $notification = Notification::make()
            ->title(__($member ? 'app.notifications.enquiry_already_converted' : 'app.notifications.enquiry_conversion_unavailable'))
            ->warning();

        if ($member && Gate::allows('view', $member)) {
            $notification->actions([
                Action::make('view_member')
                    ->label(__('app.actions.view_member'))
                    ->url(MemberResource::getUrl('view', ['record' => $member])),
            ]);
        }

        $notification->send();
    }

    public function getTitle(): string
    {
        return __('app.actions.new', ['resource' => MemberResource::getModelLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            MemberResource::getUrl('index') => MemberResource::getNavigationLabel(),
        ];
    }
}
