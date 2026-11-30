<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\Status;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Enquiry;
use App\Models\Invoice;
use App\Services\Payments\OnlinePaymentConfiguration;
use App\Support\Billing\PaymentMethod;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;

class CreateMember extends CreateRecord
{
    protected static string $resource = MemberResource::class;

    protected static bool $canCreateAnother = false;

    public ?int $enquiryId = null;

    public function mount(): void
    {
        parent::mount();

        $enquiryId = request()->integer('enquiry_id');

        if ($enquiryId === 0) {
            return;
        }

        $enquiry = Enquiry::query()
            ->whereKey($enquiryId)
            ->whereIn('status', [
                Status::Lead->value,
                Status::FollowUpScheduled->value,
            ])
            ->whereDoesntHave('member')
            ->first();

        if (! $enquiry) {
            return;
        }

        Gate::authorize('view', $enquiry);

        $this->enquiryId = $enquiry->id;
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

    protected function afterCreate(): void
    {
        if ($this->enquiryId) {
            Enquiry::findOrFail($this->enquiryId)->convertTo($this->record);

            Notification::make()
                ->title(__('app.notifications.member_created'))
                ->body(__('app.notifications.enquiry_converted_to_member'))
                ->success()
                ->send();
        }

        $invoice = $this->createdOnlineInvoice();

        if ($invoice !== null && (float) $invoice->due_amount > 0) {
            $invoice->subscription?->update(['status' => 'pending']);
        }
    }

    protected function getRedirectUrl(): string
    {
        $invoice = $this->createdOnlineInvoice();

        if ($invoice !== null && app(OnlinePaymentConfiguration::class)->canAcceptOnlinePayments()) {
            return InvoiceResource::getUrl('view', ['record' => $invoice]);
        }

        return parent::getRedirectUrl();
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

    private function createdOnlineInvoice(): ?Invoice
    {
        $invoice = Invoice::query()
            ->whereHas('subscription', fn ($query) => $query->where('member_id', $this->record->getKey()))
            ->latest('id')
            ->first();

        return $invoice !== null && PaymentMethod::isOnline($invoice->payment_method)
            ? $invoice
            : null;
    }
}
