<?php

namespace App\Services\Payments;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Support\Payments\Money;
use Gymie\PaymentGateways\Contracts\CheckoutOrchestrator;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Exceptions\GatewayRequestException;
use Gymie\PaymentGateways\Exceptions\InvalidProviderResponseException;
use Gymie\PaymentGateways\Support\Checkout\RazorpayOrderRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Throwable;

final readonly class InvoiceCheckoutService
{
    public function __construct(
        private OnlinePaymentConfiguration $configuration,
        private MerchantConnectionResolver $connections,
        private PaymentIntentService $paymentIntents,
        private InvoiceWebhookService $webhooks,
        private StripeClient $stripe,
        private CheckoutOrchestrator $checkout,
    ) {}

    /** Create a signed link that can safely be shared with the invoice recipient. */
    public function paymentLink(Invoice $invoice): string
    {
        $relativeUrl = URL::temporarySignedRoute(
            'invoice-payments.show',
            now()->addMinutes($this->configuration->paymentLinkTtlMinutes()),
            ['invoice' => $invoice],
            absolute: false,
        );

        return url($relativeUrl);
    }

    /** Create a provider checkout for the invoice's full outstanding balance. */
    public function createCheckout(Invoice $invoice): InvoicePaymentAttempt
    {
        return Cache::lock('invoice-checkout:'.$invoice->getKey(), 120)
            ->block(5, fn (): InvoicePaymentAttempt => $this->createOrResumeCheckout($invoice->refresh()));
    }

    private function createOrResumeCheckout(Invoice $invoice): InvoicePaymentAttempt
    {
        $invoice->loadMissing('subscription.member');
        $this->ensurePayable($invoice);

        $provider = $this->configuration->provider();
        $connection = $this->connections->resolve($provider);
        abort_unless($connection->status === 'active' && $connection->disabled_at === null, 404);
        abort_if($invoice->paymentAttempts()->where('status', InvoicePaymentAttempt::StatusReview)->exists(), 409);
        $this->ensureNoOpenCheckoutOnOtherConnections($invoice, $connection->getKey());

        if ($provider === 'stripe') {
            $staleAttempt = $this->reconcileStaleStripeAttempt($invoice, $connection->getKey());

            if ($staleAttempt !== null) {
                return $staleAttempt;
            }
        }

        if ($provider === 'razorpay') {
            $previousOrder = $invoice->paymentAttempts()
                ->where('payment_merchant_connection_id', $connection->getKey())
                ->whereNull('completed_at')
                ->whereNotNull('provider_reference')
                ->latest('id')
                ->first();

            if ($previousOrder !== null) {
                $this->webhooks->reconcileRazorpayAttempt($previousOrder);
                $previousOrder->refresh();

                if ($previousOrder->completed_at !== null || $previousOrder->status === InvoicePaymentAttempt::StatusReview) {
                    return $previousOrder;
                }

                $amount = Money::fromDecimal((string) $invoice->refresh()->due_amount, Helpers::getCurrencyCode());
                abort_if($previousOrder->amount_minor !== $amount->minorAmount || $previousOrder->currency !== $amount->currency, 409);
                abort_if($previousOrder->provider_payment_reference !== null
                    && $previousOrder->status !== InvoicePaymentAttempt::StatusFailed, 409);

                $previousOrder->update(['expires_at' => now()->addMinutes($this->configuration->checkoutTtlMinutes())]);

                return $previousOrder;
            }
        }

        $this->expireStaleAttempts($invoice, $provider);

        $uncertainAttempt = $invoice->paymentAttempts()
            ->where('payment_merchant_connection_id', $connection->getKey())
            ->where('status', InvoicePaymentAttempt::StatusProcessing)
            ->whereNull('completed_at')
            ->latest('id')
            ->first();

        if ($uncertainAttempt !== null) {
            if ($provider === 'stripe' && $uncertainAttempt->provider_reference === null
                && $uncertainAttempt->expires_at?->isFuture()) {
                try {
                    $this->createStripeCheckout(
                        $uncertainAttempt,
                        $invoice,
                        $uncertainAttempt->expires_at ?? now()->addMinutes($this->configuration->checkoutTtlMinutes()),
                    );
                } catch (GatewayRequestException|InvalidProviderResponseException $exception) {
                    $uncertainAttempt->update([
                        'failure_reason' => 'checkout_creation_uncertain',
                        'error_code' => class_basename($exception),
                        'error_category' => 'provider_uncertain',
                    ]);

                    throw $exception;
                }

                return $uncertainAttempt->refresh();
            }

            if ($provider === 'razorpay' && $uncertainAttempt->provider_reference === null) {
                $this->webhooks->reconcileRazorpayAttempt($uncertainAttempt);

                return $uncertainAttempt->refresh();
            }

            return $uncertainAttempt;
        }

        $activeAttemptQuery = $invoice->paymentAttempts()
            ->where('payment_merchant_connection_id', $connection->getKey())
            ->whereIn('status', [InvoicePaymentAttempt::StatusPending, InvoicePaymentAttempt::StatusFailed])
            ->whereNull('completed_at')
            ->where('expires_at', '>', now())
            ->whereNotNull('provider_reference')
            ->latest('id');

        if ($provider === 'stripe') {
            $activeAttemptQuery->whereNotNull('checkout_url');
        }

        $activeAttempt = $activeAttemptQuery->first();

        if ($activeAttempt !== null) {
            return $activeAttempt;
        }

        $currency = strtoupper(Helpers::getCurrencyCode());
        $amount = Money::fromDecimal((string) $invoice->due_amount, $currency);
        $expiresAt = now()->addMinutes($this->configuration->checkoutTtlMinutes());
        $intent = $this->paymentIntents->resolve($invoice, $connection, $amount, $expiresAt);
        $attempt = DB::transaction(function () use ($connection, $expiresAt, $intent, $invoice, $provider): InvoicePaymentAttempt {
            $lockedIntent = $intent->newQuery()->lockForUpdate()->findOrFail($intent->getKey());
            $attemptNumber = ((int) $lockedIntent->attempts()->max('attempt_number')) + 1;

            return $invoice->paymentAttempts()->create([
                'payment_intent_id' => $lockedIntent->getKey(),
                'payment_merchant_connection_id' => $connection->getKey(),
                'provider' => $provider,
                'provider_account_id' => $connection->provider_account_id,
                'mode' => $connection->mode,
                'status' => InvoicePaymentAttempt::StatusProcessing,
                'amount_minor' => $lockedIntent->amount_minor,
                'currency' => $lockedIntent->currency,
                'attempt_number' => $attemptNumber,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        try {
            match ($provider) {
                'stripe' => $this->createStripeCheckout($attempt, $invoice, $expiresAt),
                'razorpay' => $this->createRazorpayCheckout($attempt, $invoice),
                default => throw new InvalidProviderResponseException('Unsupported payment provider.'),
            };
        } catch (GatewayRequestException|InvalidProviderResponseException $exception) {
            $attempt->newQuery()->whereKey($attempt->getKey())
                ->where('status', InvoicePaymentAttempt::StatusProcessing)->update([
                    'failure_reason' => 'checkout_creation_uncertain',
                    'error_code' => class_basename($exception),
                    'error_category' => 'provider_uncertain',
                ]);

            throw $exception;
        } catch (Throwable $exception) {
            $attempt->newQuery()->whereKey($attempt->getKey())
                ->where('status', InvoicePaymentAttempt::StatusProcessing)->update([
                    'status' => InvoicePaymentAttempt::StatusFailed,
                    'failed_at' => now(),
                    'failure_reason' => 'checkout_creation_failed',
                    'error_code' => class_basename($exception),
                    'error_category' => 'application',
                ]);

            throw $exception;
        }

        $attempt->refresh();

        if ($attempt->status === InvoicePaymentAttempt::StatusPending) {
            $this->ensurePayable($invoice->refresh());
            $amount = Money::fromDecimal((string) $invoice->due_amount, $attempt->currency);
            abort_if($amount->minorAmount !== $attempt->amount_minor, 409);
        }

        return $attempt;
    }

    /** Remember a verified Razorpay browser callback while awaiting its webhook. */
    public function recordRazorpayCallback(InvoicePaymentAttempt $attempt, string $paymentReference): void
    {
        $attempt->newQuery()
            ->whereKey($attempt->getKey())
            ->where('provider', 'razorpay')
            ->whereNull('completed_at')
            ->update([
                'provider_payment_reference' => $paymentReference,
                'failed_at' => null,
                'failure_reason' => null,
            ]);
    }

    /** Reject invoices whose balance can no longer be collected online. */
    public function ensurePayable(Invoice $invoice): void
    {
        abort_unless($this->configuration->canAcceptOnlinePayments(), 404);
        abort_if($invoice->trashed(), 404);
        abort_if(in_array($invoice->status?->value, ['cancelled', 'refund', 'paid'], true), 404);
        abort_if(
            Money::fromDecimal((string) $invoice->due_amount, Helpers::getCurrencyCode())->minorAmount <= 0,
            404,
        );
    }

    public function resultUrl(
        InvoicePaymentAttempt $attempt,
        string $result,
        ?\DateTimeInterface $expiresAt = null,
    ): string {
        $expiresAt ??= $attempt->expires_at ?? now()->addMinutes($this->configuration->checkoutTtlMinutes());
        $relativeUrl = URL::temporarySignedRoute(
            'invoice-payments.result',
            Carbon::instance($expiresAt)->addDay(),
            [
                'attempt' => $attempt,
                'result' => $result,
            ],
            absolute: false,
        );

        return url($relativeUrl);
    }

    /** Create the signed Razorpay callback endpoint for this attempt. */
    public function razorpayCallbackUrl(InvoicePaymentAttempt $attempt): string
    {
        $relativeUrl = URL::temporarySignedRoute(
            'invoice-payments.razorpay.callback',
            $attempt->expires_at ?? now()->addMinutes($this->configuration->checkoutTtlMinutes()),
            ['attempt' => $attempt],
            absolute: false,
        );

        return url($relativeUrl);
    }

    /** Close locally stale attempts when an expiry webhook was missed. */
    private function expireStaleAttempts(Invoice $invoice, string $provider): void
    {
        $invoice->paymentAttempts()
            ->where('provider', $provider)
            ->where('status', InvoicePaymentAttempt::StatusPending)
            ->where('expires_at', '<=', now())
            ->whereNull('completed_at')
            ->when(
                $provider === 'stripe',
                fn ($query) => $query->whereNull('provider_reference'),
            )
            ->update([
                'status' => InvoicePaymentAttempt::StatusExpired,
                'failed_at' => now(),
                'failure_reason' => 'checkout_session_expired',
            ]);
    }

    /** Ask Stripe for canonical state before replacing an expired local checkout. */
    private function reconcileStaleStripeAttempt(Invoice $invoice, int $connectionId): ?InvoicePaymentAttempt
    {
        $attempt = $invoice->paymentAttempts()
            ->where('payment_merchant_connection_id', $connectionId)
            ->where('provider', 'stripe')
            ->whereIn('status', [
                InvoicePaymentAttempt::StatusPending,
                InvoicePaymentAttempt::StatusProcessing,
                InvoicePaymentAttempt::StatusFailed,
                InvoicePaymentAttempt::StatusExpired,
            ])
            ->whereNotNull('provider_reference')
            ->whereNotNull('expires_at')
            ->where(fn ($query) => $query->where('expires_at', '<=', now())
                ->orWhere('status', InvoicePaymentAttempt::StatusExpired))
            ->where(fn ($query) => $query->whereNull('failure_reason')
                ->orWhere('failure_reason', '!=', 'checkout_session_expired'))
            ->whereNull('completed_at')
            ->latest('id')
            ->first();

        if ($attempt === null) {
            return null;
        }

        $this->webhooks->reconcileStripeAttempt($attempt);
        $attempt->refresh();

        abort_if($attempt->status === InvoicePaymentAttempt::StatusExpired
            && $attempt->failure_reason !== 'checkout_session_expired', 409);

        return $attempt->status === InvoicePaymentAttempt::StatusExpired ? null : $attempt;
    }

    /** Prevent switching gateways while an earlier checkout can still collect funds. */
    private function ensureNoOpenCheckoutOnOtherConnections(Invoice $invoice, int $connectionId): void
    {
        $openCheckoutExists = $invoice->paymentAttempts()
            ->where('payment_merchant_connection_id', '!=', $connectionId)
            ->whereNull('completed_at')
            ->where(function ($query): void {
                $query->where('status', InvoicePaymentAttempt::StatusProcessing)
                    ->orWhere(fn ($known) => $known->whereNotNull('provider_reference')
                        ->where(fn ($state) => $state->where('provider', '!=', 'stripe')
                            ->orWhereNull('failure_reason')
                            ->orWhere('failure_reason', '!=', 'checkout_session_expired')));
            })
            ->exists();

        abort_if($openCheckoutExists, 409);
    }

    private function createStripeCheckout(
        InvoicePaymentAttempt $attempt,
        Invoice $invoice,
        \DateTimeInterface $expiresAt,
    ): void {
        $metadata = $this->metadata($attempt);
        $successUrl = $this->resultUrl($attempt, 'success', $expiresAt)
            .'&session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->resultUrl($attempt, 'cancelled', $expiresAt);
        $session = $this->stripe->createCheckoutSession(
            [
                'mode' => 'payment',
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'expires_at' => $expiresAt->getTimestamp(),
                'client_reference_id' => $attempt->public_id,
                'customer_email' => $invoice->subscription?->member?->email,
                'metadata' => $metadata,
                'payment_intent_data' => ['metadata' => $metadata],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($attempt->currency),
                        'unit_amount' => $attempt->amount_minor,
                        'product_data' => [
                            'name' => __('app.online_payments.invoice_description', [
                                'number' => $invoice->number,
                            ]),
                        ],
                    ],
                ]],
            ],
            $attempt->provider_request_key,
        );

        $providerReference = $this->scalarString(Arr::get($session, 'id'));
        $checkoutUrl = $this->scalarString(Arr::get($session, 'url'));

        if ($providerReference !== '') {
            $attempt->update(['provider_reference' => $providerReference]);
        }

        if ($providerReference === '' || filter_var($checkoutUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidProviderResponseException('Stripe Checkout session is incomplete.');
        }

        $attempt->newQuery()->whereKey($attempt->getKey())
            ->where('status', InvoicePaymentAttempt::StatusProcessing)->update([
                'checkout_url' => $checkoutUrl,
                'status' => InvoicePaymentAttempt::StatusPending,
                'failure_reason' => null,
                'error_code' => null,
                'error_category' => null,
            ]);
    }

    private function createRazorpayCheckout(InvoicePaymentAttempt $attempt, Invoice $invoice): void
    {
        $order = $this->checkout->createRazorpayOrder(new RazorpayOrderRequest(
            amountCents: $attempt->amount_minor,
            currency: $attempt->currency,
            receipt: $attempt->razorpayReceipt(),
            notes: $this->metadata($attempt),
            includeCheckoutConfig: true,
        ));

        $attempt->newQuery()->whereKey($attempt->getKey())
            ->where('status', InvoicePaymentAttempt::StatusProcessing)->update([
                'provider_reference' => $order->providerReference,
                'status' => InvoicePaymentAttempt::StatusPending,
            ]);
    }

    private function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @return array<string, string> */
    private function metadata(InvoicePaymentAttempt $attempt): array
    {
        return [
            'payment_attempt_id' => $attempt->public_id,
            'invoice_id' => (string) $attempt->invoice_id,
        ];
    }
}
