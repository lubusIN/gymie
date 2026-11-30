<?php

namespace App\Http\Controllers;

use App\Contracts\SettingsRepository;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentRefund;
use App\Services\Payments\InvoiceCheckoutService;
use App\Services\Payments\OnlinePaymentConfiguration;
use App\Support\AppConfig;
use App\Support\Data;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Throwable;

class InvoicePaymentController extends Controller
{
    public function __construct(private readonly SettingsRepository $settingsRepository) {}

    /** Show the signed, member-facing invoice payment page. */
    public function show(
        Invoice $invoice,
        InvoiceCheckoutService $checkout,
        OnlinePaymentConfiguration $configuration,
    ): View {
        $checkout->ensurePayable($invoice);
        $invoice->loadMissing('subscription.member');

        return view('payments.invoice', [
            'invoice' => $invoice,
            'gymName' => $this->gymName(),
            'checkoutUrl' => $this->derivedSignedUrl($invoice, $configuration),
        ]);
    }

    /** Redirect the member to a provider-hosted checkout. */
    public function checkout(
        Invoice $invoice,
        InvoiceCheckoutService $checkout,
        OnlinePaymentConfiguration $configuration,
    ): RedirectResponse|View {
        try {
            $attempt = $checkout->createCheckout($invoice);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('payment_error', __('app.online_payments.unavailable'));
        }

        if (in_array($attempt->status, [
            InvoicePaymentAttempt::StatusProcessing,
            InvoicePaymentAttempt::StatusPaid,
            InvoicePaymentAttempt::StatusReview,
            InvoicePaymentAttempt::StatusRefunded,
        ], true)) {
            return redirect()->to($checkout->resultUrl($attempt, 'success'));
        }

        if ($attempt->provider === 'razorpay') {
            $attempt->loadMissing('invoice.subscription.member');

            return view('payments.razorpay', [
                'attempt' => $attempt,
                'invoice' => $attempt->invoice,
                'member' => $attempt->invoice->subscription?->member,
                'gymName' => $this->gymName(),
                'keyId' => $configuration->razorpayKeyId(),
                'amountMinor' => $attempt->amount_minor,
                'callbackUrl' => $checkout->razorpayCallbackUrl($attempt),
                'cancelUrl' => $checkout->resultUrl($attempt, 'cancelled'),
                'failedUrl' => $checkout->resultUrl($attempt, 'failed'),
            ]);
        }

        return redirect()->away((string) $attempt->checkout_url);
    }

    /** Verify Razorpay's signed browser response before awaiting the webhook. */
    public function razorpayCallback(
        Request $request,
        InvoicePaymentAttempt $attempt,
        InvoiceCheckoutService $checkout,
        RazorpayClient $razorpay,
    ): RedirectResponse {
        $validated = $request->validate([
            'razorpay_payment_id' => ['required', 'string', 'max:255'],
            'razorpay_order_id' => ['required', 'string', 'max:255'],
            'razorpay_signature' => ['required', 'string', 'max:255'],
        ]);

        abort_unless($attempt->provider === 'razorpay', 404);

        $paymentId = $validated['razorpay_payment_id'];
        $orderId = $validated['razorpay_order_id'];
        $signature = $validated['razorpay_signature'];
        $expectedOrderId = (string) $attempt->provider_reference;
        $isVerified = $expectedOrderId !== ''
            && hash_equals($expectedOrderId, $orderId)
            && $razorpay->verifyCheckoutOrderSignature($paymentId, $orderId, $signature);

        if (! $isVerified) {
            return redirect()->to($checkout->resultUrl($attempt, 'failed'));
        }

        $checkout->recordRazorpayCallback($attempt, $paymentId);

        return redirect()->to($checkout->resultUrl($attempt, 'success'));
    }

    /** Show checkout status while settlement remains webhook-controlled. */
    public function result(
        Request $request,
        InvoicePaymentAttempt $attempt,
    ): View {
        $wasCancelled = $request->string('result')->toString() === 'cancelled';

        $attempt->refresh();
        $invoice = $attempt->invoice()->withTrashed()->firstOrFail();

        return view('payments.result', [
            'attempt' => $attempt,
            'invoiceNumber' => $invoice->number,
            'gymName' => $this->gymName(),
            'wasCancelled' => $wasCancelled,
            'confirmationDelayed' => $attempt->created_at?->lte(now()->subMinutes(5)),
            'fullyRefunded' => $this->isFullyRefunded($attempt),
        ]);
    }

    private function isFullyRefunded(InvoicePaymentAttempt $attempt): bool
    {
        if ($attempt->status === InvoicePaymentAttempt::StatusRefunded) {
            return true;
        }

        if ($attempt->status !== InvoicePaymentAttempt::StatusPaid || blank($attempt->provider_payment_reference)) {
            return false;
        }

        $payment = $attempt->payments()->where('provider_payment_id', $attempt->provider_payment_reference)->first();

        return $payment !== null && $payment->refunds()
            ->where('status', PaymentRefund::StatusSucceeded)
            ->sum('amount_minor') >= $payment->amount_minor;
    }

    /** Return the configured business name without exposing other settings. */
    private function gymName(): string
    {
        return Data::string(
            data_get($this->settingsRepository->get(), 'general.gym_name'),
            AppConfig::string('app.name', 'Gymie'),
        );
    }

    private function derivedSignedUrl(
        Invoice $invoice,
        OnlinePaymentConfiguration $configuration,
    ): string {
        $incomingExpiry = request()->integer('expires');
        $expiresAt = $incomingExpiry > now()->timestamp
            ? $incomingExpiry
            : now()->addMinutes($configuration->paymentLinkTtlMinutes());

        $relativeUrl = URL::temporarySignedRoute(
            'invoice-payments.checkout',
            $expiresAt,
            ['invoice' => $invoice],
            absolute: false,
        );

        return url($relativeUrl);
    }
}
