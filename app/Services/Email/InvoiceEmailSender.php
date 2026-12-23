<?php

namespace App\Services\Email;

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\CommunicationRetryHandler;
use App\Enums\CommunicationTemplateKey;
use App\Enums\Status;
use App\Mail\InvoiceIssuedMail;
use App\Mail\InvoicePaymentReceiptMail;
use App\Models\CommunicationDelivery;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Services\Communication\CommunicationDeliveryTracker;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Communication\CommunicationTemplateRenderer;
use App\Services\Communication\EmailDeliveryContext;
use App\Support\Data;
use App\Support\Invoices\InvoiceDocument;
use App\Support\Invoices\InvoicePdfRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Deliver invoice messages and record their final outcome. */
final class InvoiceEmailSender
{
    public function __construct(
        private readonly InvoicePdfRenderer $renderer,
        private readonly EmailDeliveryContext $emailContext,
        private readonly CommunicationTemplateRenderer $templateRenderer,
        private readonly CommunicationDeliveryTracker $deliveryTracker,
        private readonly CommunicationPreferenceService $preferenceService,
    ) {}

    /** Send an "invoice issued" email with its PDF attached. */
    public function sendInvoiceIssuedEmail(int $invoiceId, string $toEmail, ?string $note = null, ?int $deliveryId = null, ?int $attemptVersion = null): void
    {
        $this->sendInvoiceDocumentEmail(
            invoiceId: $invoiceId,
            toEmail: $toEmail,
            note: $note,
            templateKey: CommunicationTemplateKey::InvoiceIssued,
            deliveryId: $deliveryId,
            attemptVersion: $attemptVersion,
        );
    }

    /** Send a payment reminder with the latest invoice PDF attached. */
    public function sendPaymentReminderEmail(int $invoiceId, string $toEmail, ?string $note = null, ?int $deliveryId = null, ?int $attemptVersion = null): void
    {
        $this->sendInvoiceDocumentEmail(
            invoiceId: $invoiceId,
            toEmail: $toEmail,
            note: $note,
            templateKey: CommunicationTemplateKey::PaymentReminder,
            deliveryId: $deliveryId,
            attemptVersion: $attemptVersion,
        );
    }

    /** Send a payment receipt email with its invoice PDF attached. */
    public function sendPaymentReceiptEmail(
        int $invoiceId,
        int $transactionId,
        string $toEmail,
        ?string $note = null,
        ?int $deliveryId = null,
        ?int $attemptVersion = null,
    ): void {
        $invoice = InvoiceDocument::loadForRendering(Invoice::query()->findOrFail($invoiceId));
        $delivery = $this->resolveDelivery(
            $deliveryId,
            CommunicationTemplateKey::PaymentReceipt,
            $toEmail,
            $invoice,
            [
                'handler' => CommunicationRetryHandler::PaymentReceipt->value,
                'invoice_id' => $invoiceId,
                'invoice_transaction_id' => $transactionId,
                'note' => $note,
            ],
            $attemptVersion,
        );

        if ($delivery === null) {
            return;
        }

        $deliveryId = (int) $delivery->getKey();
        $effectiveAttemptVersion = $deliveryId === null ? null : ($attemptVersion ?? (int) ($delivery->attempt_version ?: 1));

        $this->deliveryTracker->withQueuedDeliveryLock($deliveryId, function (CommunicationDelivery $lockedDelivery) use ($invoice, $invoiceId, $transactionId, $toEmail, $note, $deliveryId, $effectiveAttemptVersion): void {
            $transaction = InvoiceTransaction::query()
                ->whereKey($transactionId)
                ->where('invoice_id', $invoice->getKey())
                ->firstOrFail();
            $memberName = $this->memberName($invoice);

            if (! $this->isValidRecipientEmail($toEmail, [
                'invoice_id' => $invoiceId,
                'invoice_transaction_id' => $transactionId,
            ])) {
                $this->deliveryTracker->skipped($deliveryId, 'Recipient email is invalid.', $effectiveAttemptVersion);

                return;
            }

            $settings = $this->emailContext->settings();

            $this->emailContext->withLocale($settings, function () use ($settings, $invoice, $transaction, $toEmail, $note, $memberName, $lockedDelivery, $deliveryId, $effectiveAttemptVersion): void {
                $gym = $this->emailContext->identity($settings);
                $rendered = $this->templateRenderer->render(
                    $lockedDelivery->template,
                    [
                        ...$this->invoiceTemplateVariables($invoice, $gym['name'], $memberName),
                        'payment_amount' => $invoice->formatAmount($transaction->amount),
                    ],
                );

                Mail::to($toEmail)->send(new InvoicePaymentReceiptMail(
                    invoice: $invoice,
                    transaction: $transaction,
                    subjectLine: $rendered['subject'],
                    messageBody: $rendered['body'],
                    fromAddress: $this->emailContext->fromAddress(),
                    gymName: $gym['name'],
                    gymEmail: $gym['email'],
                    gymContact: $gym['contact'],
                    memberName: $memberName,
                    note: $note,
                    pdfBytes: $this->renderer->render($invoice),
                ));

                $this->deliveryTracker->sent($deliveryId, $rendered['subject'], $effectiveAttemptVersion);
            });
        }, $effectiveAttemptVersion);
    }

    /** Send an invoice document email using the requested message purpose. */
    private function sendInvoiceDocumentEmail(
        int $invoiceId,
        string $toEmail,
        ?string $note,
        CommunicationTemplateKey $templateKey,
        ?int $deliveryId = null,
        ?int $attemptVersion = null,
    ): void {
        $invoice = InvoiceDocument::loadForRendering(Invoice::query()->findOrFail($invoiceId));
        $delivery = $this->resolveDelivery(
            $deliveryId,
            $templateKey,
            $toEmail,
            $invoice,
            [
                'handler' => $templateKey === CommunicationTemplateKey::PaymentReminder
                    ? CommunicationRetryHandler::PaymentReminder->value
                    : CommunicationRetryHandler::InvoiceIssued->value,
                'invoice_id' => $invoiceId,
                'note' => $note,
            ],
            $attemptVersion,
        );

        if ($delivery === null) {
            return;
        }

        $deliveryId = (int) $delivery->getKey();
        $effectiveAttemptVersion = $attemptVersion ?? (int) ($delivery->attempt_version ?: 1);

        $this->deliveryTracker->withQueuedDeliveryLock($deliveryId, function (CommunicationDelivery $lockedDelivery) use ($invoiceId, $toEmail, $note, $templateKey, $deliveryId, $effectiveAttemptVersion): void {
            $invoice = InvoiceDocument::loadForRendering(Invoice::query()->findOrFail($invoiceId));
            $memberName = $this->memberName($invoice);

            if ($templateKey === CommunicationTemplateKey::InvoiceIssued && $invoice->status === Status::Cancelled) {
                Log::info('Skipping invoice issued email: invoice has been cancelled.', [
                    'invoice_id' => $invoiceId,
                ]);
                $this->deliveryTracker->skipped($deliveryId, 'Invoice has been cancelled.', $effectiveAttemptVersion);

                return;
            }

            if ($templateKey === CommunicationTemplateKey::PaymentReminder && ! $this->hasOutstandingBalance($invoice)) {
                Log::info('Skipping payment reminder email: invoice no longer has an outstanding balance.', [
                    'invoice_id' => $invoiceId,
                ]);
                $this->deliveryTracker->skipped($deliveryId, 'Invoice no longer has an outstanding balance.', $effectiveAttemptVersion);

                return;
            }

            if (! $this->isValidRecipientEmail($toEmail, ['invoice_id' => $invoiceId])) {
                $this->deliveryTracker->skipped($deliveryId, 'Recipient email is invalid.', $effectiveAttemptVersion);

                return;
            }

            $settings = $this->emailContext->settings();

            $this->emailContext->withLocale($settings, function () use ($settings, $invoice, $toEmail, $note, $memberName, $templateKey, $lockedDelivery, $deliveryId, $effectiveAttemptVersion): void {
                $gym = $this->emailContext->identity($settings);
                $rendered = $this->templateRenderer->render(
                    $lockedDelivery->template,
                    $this->invoiceTemplateVariables($invoice, $gym['name'], $memberName),
                );
                $messageNote = $templateKey === CommunicationTemplateKey::PaymentReminder && blank($note)
                    ? __('app.emails.payment_reminder_note')
                    : $note;

                Mail::to($toEmail)->send(new InvoiceIssuedMail(
                    invoice: $invoice,
                    subjectLine: $rendered['subject'],
                    messageBody: $rendered['body'],
                    fromAddress: $this->emailContext->fromAddress(),
                    gymName: $gym['name'],
                    gymEmail: $gym['email'],
                    gymContact: $gym['contact'],
                    memberName: $memberName,
                    note: $messageNote,
                    pdfBytes: $this->renderer->render($invoice),
                ));

                $this->deliveryTracker->sent($deliveryId, $rendered['subject'], $effectiveAttemptVersion);
            });
        }, $effectiveAttemptVersion);
    }

    /** @param array<string, mixed> $retryPayload */
    private function resolveDelivery(
        ?int $deliveryId,
        CommunicationTemplateKey $templateKey,
        string $toEmail,
        Invoice $invoice,
        array $retryPayload,
        ?int $attemptVersion = null,
    ): ?CommunicationDelivery {
        $delivery = $deliveryId === null
            ? $this->deliveryTracker->queued(
                $templateKey,
                $toEmail,
                $invoice,
                $this->authenticatedUserId(),
                $retryPayload,
            )
            : CommunicationDelivery::query()->with(['template', 'related'])->find($deliveryId);

        if ($delivery === null) {
            return null;
        }

        $expectedVersion = $deliveryId === null ? 1 : ($attemptVersion ?? 1);

        if ((int) ($delivery->attempt_version ?: 1) !== $expectedVersion || ! $this->canDeliver($delivery, $expectedVersion)) {
            return null;
        }

        $delivery->loadMissing('template');

        return $delivery;
    }

    /** Mark a delivery as skipped when it cannot be sent. */
    private function canDeliver(CommunicationDelivery $delivery, int $attemptVersion): bool
    {
        if ($delivery->status === CommunicationDeliveryStatus::Skipped) {
            return false;
        }

        $delivery->loadMissing('related');
        $deliveryId = (int) $delivery->getKey();
        $optOutReason = $this->preferenceService->emailOptOutReason($delivery->related);

        if ($delivery->channel === 'email' && $optOutReason !== null) {
            $this->deliveryTracker->skipped($deliveryId, $optOutReason, $attemptVersion);

            return false;
        }

        if ($this->emailContext->isDeliveryConfigured()) {
            return true;
        }

        $this->deliveryTracker->skipped($deliveryId, $this->emailContext->unavailableReason(), $attemptVersion);

        return false;
    }

    /** @param array<string, mixed> $context */
    private function isValidRecipientEmail(string $toEmail, array $context): bool
    {
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return true;
        }

        Log::warning('Skipping invoice email: invalid recipient email.', [
            ...$context,
            'to_email' => $toEmail,
        ]);

        return false;
    }

    /** @return array<string, string> */
    private function invoiceTemplateVariables(Invoice $invoice, string $gymName, string $memberName): array
    {
        return [
            'invoice_number' => Data::string($invoice->number),
            'status' => $invoice->getDisplayStatusLabel(),
            'total' => $invoice->formatAmount($invoice->total_amount),
            'paid' => $invoice->formatAmount($invoice->paid_amount),
            'due' => $invoice->formatAmount($invoice->due_amount),
            'gym_name' => $gymName,
            'member_name' => $memberName,
            'due_date' => $invoice->due_date?->format('d M Y') ?? '',
        ];
    }

    private function hasOutstandingBalance(Invoice $invoice): bool
    {
        return (float) ($invoice->due_amount ?? 0) > 0
            && in_array($invoice->status?->value, ['issued', 'partial', 'overdue'], true);
    }

    private function memberName(Invoice $invoice): string
    {
        return (string) ($invoice->subscription?->member?->name ?? '');
    }

    private function authenticatedUserId(): ?int
    {
        $userId = auth()->id();

        return is_numeric($userId) ? (int) $userId : null;
    }
}
