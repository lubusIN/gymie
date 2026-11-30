<?php

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Payments\InvoiceCheckoutService;
use App\Services\Payments\MerchantConnectionResolver;
use App\Services\Payments\OnlinePaymentConfiguration;
use Gymie\PaymentGateways\Contracts\CheckoutOrchestrator;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Exceptions\GatewayRequestException;
use Gymie\PaymentGateways\Exceptions\InvalidProviderResponseException;
use Gymie\PaymentGateways\Support\Checkout\RazorpayOrder;
use Gymie\PaymentGateways\Support\Checkout\RazorpayOrderRequest;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;
use Mockery\MockInterface;

use function Pest\Laravel\mock;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'gym_name' => 'Test Gym'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => [
            'provider' => 'stripe',
            'enable_online_payments' => true,
        ],
        'notifications' => ['email' => ['enabled' => false]],
    ]);

    config()->set([
        'gymie-payment-gateways.stripe.publishable_key' => 'pk_test_online',
        'gymie-payment-gateways.stripe.secret_key' => 'sk_test_online',
        'gymie-payment-gateways.stripe.webhook_secret' => 'whsec_online',
        'payments.payment_link_ttl_minutes' => 60,
        'payments.checkout_ttl_minutes' => 31,
    ]);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('rejects mixed payment modes and limits checkout to supported currencies', function (): void {
    $configuration = app(OnlinePaymentConfiguration::class);
    expect($configuration->canAcceptOnlinePayments())->toBeTrue();

    config()->set('payments.mode', 'live');
    expect($configuration->isStripeConfigured())->toBeFalse();

    config()->set('payments.mode', 'test');
    expect($configuration->isStripeConfigured())->toBeTrue();
    config()->set('payments.provider_accounts.stripe', 'acct_gymie_invoice');
    expect($configuration->matchesMerchant('stripe', 'acct_gymie_invoice', 'test'))->toBeTrue()
        ->and($configuration->matchesMerchant('stripe', 'acct_different', 'test'))->toBeFalse()
        ->and($configuration->matchesMerchant('stripe', 'acct_gymie_invoice', 'live'))->toBeFalse();

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'KWD'],
        'payments' => ['provider' => 'stripe', 'enable_online_payments' => true],
    ]);

    expect($configuration->canAcceptOnlinePayments())->toBeFalse();
});

it('does not allow checkout when standalone payments are disabled', function (): void {
    config()->set('payments.standalone_enabled', false);

    expect(app(OnlinePaymentConfiguration::class)->canAcceptOnlinePayments())->toBeFalse();
});

it('shows only a valid signed payment link for an outstanding invoice', function (): void {
    $invoice = payableInvoice();
    $paymentLink = app(InvoiceCheckoutService::class)->paymentLink($invoice);

    $this->get($paymentLink)
        ->assertOk()
        ->assertSee('Pay invoice')
        ->assertSee('INV-ONLINE-100')
        ->assertSee('Test Gym');

    $this->get(route('invoice-payments.show', $invoice))
        ->assertForbidden();

    $invoice->update(['status' => 'cancelled']);

    $this->get($paymentLink)->assertNotFound();
});

it('creates a hosted checkout for the exact outstanding balance', function (): void {
    $invoice = payableInvoice();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->withArgs(function (array $payload, string $idempotencyKey): bool {
                return $payload['mode'] === 'payment'
                    && $payload['line_items'][0]['price_data']['unit_amount'] === 10000
                    && $payload['line_items'][0]['price_data']['currency'] === 'inr'
                    && $payload['metadata']['invoice_id'] !== ''
                    && $payload['metadata']['payment_attempt_id'] === $payload['client_reference_id']
                    && $idempotencyKey !== '';
            })
            ->andReturn([
                'id' => 'cs_test_invoice_100',
                'url' => 'https://checkout.stripe.test/session/100',
            ]);
    });

    $checkoutUrl = URL::temporarySignedRoute(
        'invoice-payments.checkout',
        now()->addHour(),
        ['invoice' => $invoice],
        absolute: false,
    );

    $this->post($checkoutUrl)
        ->assertRedirect('https://checkout.stripe.test/session/100');

    $attempt = InvoicePaymentAttempt::query()->sole();

    expect($attempt->invoice_id)->toBe($invoice->getKey())
        ->and($attempt->amount)->toBe('100.00')
        ->and($attempt->currency)->toBe('INR')
        ->and($attempt->provider_reference)->toBe('cs_test_invoice_100')
        ->and($attempt->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($invoice->transactions()->count())->toBe(0);
});

it('reuses an active hosted checkout instead of creating another attempt', function (): void {
    $invoice = payableInvoice();
    $connection = app(MerchantConnectionResolver::class)->resolve('stripe');
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_active_checkout',
        'checkout_url' => 'https://checkout.stripe.test/session/active',
        'expires_at' => now()->addMinutes(20),
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('createCheckoutSession');
    });

    $returnedAttempt = app(InvoiceCheckoutService::class)->createCheckout($invoice);

    expect($returnedAttempt->is($attempt))->toBeTrue()
        ->and($invoice->paymentAttempts()->count())->toBe(1);
});

it('closes a stale checkout before creating a replacement', function (): void {
    $invoice = payableInvoice();
    $connection = app(MerchantConnectionResolver::class)->resolve('stripe');
    $staleAttempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_stale_checkout',
        'checkout_url' => 'https://checkout.stripe.test/session/stale',
        'expires_at' => now()->subMinute(),
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrieveCheckoutSession')
            ->once()
            ->with('cs_stale_checkout')
            ->andReturn([
                'id' => 'cs_stale_checkout',
                'status' => 'expired',
                'payment_status' => 'unpaid',
            ]);
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->andReturn([
                'id' => 'cs_replacement_checkout',
                'url' => 'https://checkout.stripe.test/session/replacement',
            ]);
    });

    $replacement = app(InvoiceCheckoutService::class)->createCheckout($invoice);

    expect($staleAttempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusExpired)
        ->and($staleAttempt->fresh()->failure_reason)->toBe('checkout_session_expired')
        ->and($replacement->provider_reference)->toBe('cs_replacement_checkout')
        ->and($invoice->paymentAttempts()->count())->toBe(2);
});

it('safely retries an uncertain Stripe request with the same attempt and idempotency key', function (): void {
    $invoice = payableInvoice();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->andThrow(new GatewayRequestException(
                message: 'Stripe request timed out.',
                provider: 'stripe',
                operation: 'POST /checkout/sessions',
            ));
    });

    expect(fn () => app(InvoiceCheckoutService::class)->createCheckout($invoice))
        ->toThrow(GatewayRequestException::class);

    $attempt = InvoicePaymentAttempt::query()->sole();
    $providerRequestKey = $attempt->provider_request_key;

    expect($attempt->status)->toBe(InvoicePaymentAttempt::StatusProcessing)
        ->and($attempt->failure_reason)->toBe('checkout_creation_uncertain');

    mock(StripeClient::class, function (MockInterface $mock) use ($providerRequestKey): void {
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->withArgs(fn (array $payload, string $idempotencyKey): bool => $idempotencyKey === $providerRequestKey)
            ->andReturn([
                'id' => 'cs_recovered_checkout',
                'url' => 'https://checkout.stripe.test/session/recovered',
            ]);
    });

    $recoveredAttempt = app(InvoiceCheckoutService::class)->createCheckout($invoice);

    expect($recoveredAttempt->is($attempt))->toBeTrue()
        ->and($recoveredAttempt->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($recoveredAttempt->provider_reference)->toBe('cs_recovered_checkout')
        ->and($recoveredAttempt->provider_request_key)->toBe($providerRequestKey)
        ->and(InvoicePaymentAttempt::query()->count())->toBe(1);
});

it('preserves a Stripe session reference when its checkout URL is missing', function (): void {
    $invoice = payableInvoice();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->andReturn([
                'id' => 'cs_incomplete_checkout',
                'url' => null,
            ]);
    });

    expect(fn () => app(InvoiceCheckoutService::class)->createCheckout($invoice))
        ->toThrow(InvalidProviderResponseException::class);

    $attempt = InvoicePaymentAttempt::query()->sole();

    expect($attempt->status)->toBe(InvoicePaymentAttempt::StatusProcessing)
        ->and($attempt->provider_reference)->toBe('cs_incomplete_checkout')
        ->and($attempt->checkout_url)->toBeNull();
});

it('does not expose online checkout when the owner disables it', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'payments' => [
            'provider' => 'stripe',
            'enable_online_payments' => false,
        ],
    ]);
    $invoice = payableInvoice();
    $paymentLink = app(InvoiceCheckoutService::class)->paymentLink($invoice);

    $this->get($paymentLink)->assertNotFound();
});

it('allows a configured gateway to collect any outstanding invoice', function (): void {
    $invoice = payableInvoice();
    $invoice->update(['payment_method' => 'cash']);

    $this->get(app(InvoiceCheckoutService::class)->paymentLink($invoice))
        ->assertOk()
        ->assertSee('Pay invoice');
});

it('renders direct, copy, and QR controls for a payment request', function (): void {
    $invoice = payableInvoice();

    $this->view('filament.resources.invoices.payment-link', [
        'invoice' => $invoice,
        'qrCode' => 'data:image/svg+xml;base64,dGVzdA==',
        'url' => 'https://gymie.test/pay/invoices/100',
    ])
        ->assertSee('Let the member scan this QR code')
        ->assertSee('Open payment page')
        ->assertSee('Copy link')
        ->assertSee('Download QR');
});

it('does not settle an invoice from the browser success callback', function (): void {
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_browser_callback',
    ]);
    $resultUrl = URL::temporarySignedRoute(
        'invoice-payments.result',
        now()->addHour(),
        [
            'attempt' => $attempt,
            'result' => 'success',
        ],
        absolute: false,
    ).'&session_id=cs_browser_callback';

    $this->get($resultUrl)
        ->assertOk()
        ->assertSee('Payment processing');

    expect($invoice->transactions()->count())->toBe(0)
        ->and($invoice->fresh()->status?->value)->toBe('issued')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending);
});

it('does not close a provider attempt from a browser cancellation alone', function (): void {
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_browser_cancelled',
    ]);
    $resultUrl = URL::temporarySignedRoute(
        'invoice-payments.result',
        now()->addHour(),
        [
            'attempt' => $attempt,
            'result' => 'cancelled',
        ],
        absolute: false,
    );

    $this->get($resultUrl)
        ->assertOk()
        ->assertSee('Payment cancelled');

    expect($invoice->transactions()->count())->toBe(0)
        ->and($invoice->fresh()->status?->value)->toBe('issued')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($attempt->fresh()->failure_reason)->toBeNull();
});

it('keeps delayed results readable after checkout expires and displays a confirmed refund', function (): void {
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'status' => InvoicePaymentAttempt::StatusProcessing,
        'created_at' => now()->subMinutes(20),
        'expires_at' => now()->subMinute(),
    ]);
    $resultUrl = app(InvoiceCheckoutService::class)->resultUrl($attempt, 'success');

    $this->get($resultUrl)->assertOk()->assertSee('Payment confirmation delayed');

    $attempt->update(['status' => InvoicePaymentAttempt::StatusRefunded]);

    $this->get($resultUrl)->assertOk()->assertSee('Payment refunded');
});

it('shows a captured payment as refunded only after the full refund is confirmed', function (): void {
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'status' => InvoicePaymentAttempt::StatusPaid,
        'provider_payment_reference' => 'pi_invoice_refund',
    ]);
    $payment = Payment::factory()->for($attempt, 'attempt')->create([
        'payment_merchant_connection_id' => $attempt->payment_merchant_connection_id,
        'provider_payment_id' => $attempt->provider_payment_reference,
        'amount_minor' => 10000,
    ]);
    $refund = PaymentRefund::factory()->for($invoice)->for($payment)->create([
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'amount_minor' => 10000,
    ]);
    $resultUrl = app(InvoiceCheckoutService::class)->resultUrl($attempt, 'success');

    $this->get($resultUrl)->assertOk()->assertSee('Payment received');
    $refund->update(['status' => PaymentRefund::StatusSucceeded]);
    $this->get($resultUrl)->assertOk()->assertSee('Payment refunded');
});

it('creates a Razorpay order and opens checkout on the payment page', function (): void {
    configureRazorpayPayments();
    $invoice = payableInvoice();

    mock(CheckoutOrchestrator::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRazorpayOrder')
            ->once()
            ->withArgs(fn (RazorpayOrderRequest $request): bool => $request->amountCents === 10000
                && $request->currency === 'INR'
                && $request->notes['invoice_id'] !== '')
            ->andReturn(new RazorpayOrder(
                providerReference: 'order_invoice_100',
                status: 'created',
                keyId: 'rzp_test_online',
                checkoutConfigId: '',
                providerPayload: [],
            ));
    });

    $checkoutUrl = URL::temporarySignedRoute(
        'invoice-payments.checkout',
        now()->addHour(),
        ['invoice' => $invoice],
        absolute: false,
    );

    $this->post($checkoutUrl)
        ->assertOk()
        ->assertSee('Continue to Razorpay')
        ->assertSee('order_invoice_100')
        ->assertSee('checkout.razorpay.com/v1/checkout.js');

    $attempt = InvoicePaymentAttempt::query()->sole();

    expect($attempt->provider)->toBe('razorpay')
        ->and($attempt->provider_reference)->toBe('order_invoice_100')
        ->and($attempt->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($attempt->checkout_url)->toBeNull();
});

it('blocks a provider switch while the previous checkout can still collect', function (): void {
    $invoice = payableInvoice();
    $stripeAttempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'provider' => 'stripe',
        'provider_reference' => 'cs_previous_provider',
        'checkout_url' => 'https://checkout.stripe.test/session/previous',
        'amount' => 100,
        'currency' => 'INR',
        'expires_at' => now()->addMinutes(20),
    ]);
    configureRazorpayPayments();

    mock(CheckoutOrchestrator::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('createRazorpayOrder');
    });

    $checkoutUrl = URL::temporarySignedRoute(
        'invoice-payments.checkout',
        now()->addHour(),
        ['invoice' => $invoice],
        absolute: false,
    );
    $this->post($checkoutUrl)->assertSessionHas('payment_error');

    expect($stripeAttempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($invoice->paymentAttempts()->where('provider', 'razorpay')->count())->toBe(0);
});

it('accepts a verified Razorpay callback without settling before its webhook', function (): void {
    configureRazorpayPayments();
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'provider' => 'razorpay',
        'provider_reference' => 'order_callback_100',
        'amount' => 100,
        'currency' => 'INR',
        'expires_at' => now()->addMinutes(30),
    ]);

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyCheckoutOrderSignature')
            ->once()
            ->with('pay_callback_100', 'order_callback_100', 'verified_signature')
            ->andReturnTrue();
    });

    $callbackUrl = app(InvoiceCheckoutService::class)->razorpayCallbackUrl($attempt);

    $this->post($callbackUrl, [
        'razorpay_payment_id' => 'pay_callback_100',
        'razorpay_order_id' => 'order_callback_100',
        'razorpay_signature' => 'verified_signature',
    ])->assertRedirectContains('/pay/results/');

    expect($attempt->fresh()->provider_payment_reference)->toBe('pay_callback_100')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($invoice->transactions()->count())->toBe(0);
});

it('rejects a Razorpay callback whose order reference or signature is invalid', function (): void {
    configureRazorpayPayments();
    $invoice = payableInvoice();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'provider' => 'razorpay',
        'provider_reference' => 'order_expected_100',
        'amount' => 100,
        'currency' => 'INR',
        'expires_at' => now()->addMinutes(30),
    ]);

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('verifyCheckoutOrderSignature');
    });

    $callbackUrl = app(InvoiceCheckoutService::class)->razorpayCallbackUrl($attempt);

    $this->post($callbackUrl, [
        'razorpay_payment_id' => 'pay_untrusted_100',
        'razorpay_order_id' => 'order_wrong_100',
        'razorpay_signature' => 'untrusted_signature',
    ])->assertRedirectContains('/pay/results/');

    expect($attempt->fresh()->provider_payment_reference)->toBeNull()
        ->and($invoice->transactions()->count())->toBe(0);
});

function payableInvoice(): Invoice
{
    return Invoice::factory()->create([
        'number' => 'INV-ONLINE-100',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'payment_method' => 'online',
        'due_date' => now()->addMonth(),
        'status' => 'issued',
    ])->refresh();
}

function configureRazorpayPayments(): void
{
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'gym_name' => 'Test Gym'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => [
            'provider' => 'razorpay',
            'enable_online_payments' => true,
        ],
        'notifications' => ['email' => ['enabled' => false]],
    ]);

    config()->set([
        'gymie-payment-gateways.razorpay.key_id' => 'rzp_test_online',
        'gymie-payment-gateways.razorpay.key_secret' => 'razorpay_secret_online',
        'gymie-payment-gateways.razorpay.webhook_secret' => 'razorpay_webhook_online',
    ]);
}
