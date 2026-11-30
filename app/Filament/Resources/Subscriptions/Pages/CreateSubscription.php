<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Invoice;
use App\Services\Payments\OnlinePaymentConfiguration;
use App\Support\Billing\PaymentMethod;
use Filament\Resources\Pages\CreateRecord;

class CreateSubscription extends CreateRecord
{
    protected static string $resource = SubscriptionResource::class;

    protected static bool $canCreateAnother = false;

    protected function afterCreate(): void
    {
        $invoice = $this->createdOnlineInvoice();

        if ($invoice !== null && (float) $invoice->due_amount > 0) {
            $this->record->update(['status' => 'pending']);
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
        return __('app.actions.new', ['resource' => SubscriptionResource::getModelLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            SubscriptionResource::getUrl('index') => SubscriptionResource::getNavigationLabel(),
        ];
    }

    private function createdOnlineInvoice(): ?Invoice
    {
        $invoice = $this->record->invoices()->latest('id')->first();

        return $invoice !== null && PaymentMethod::isOnline($invoice->payment_method)
            ? $invoice
            : null;
    }
}
