<?php

namespace App\Services\Payments;

use App\Contracts\SettingsRepository;
use App\Helpers\Helpers;
use App\Support\Data;
use Gymie\PaymentGateways\Contracts\GatewayConfiguration;

final readonly class OnlinePaymentConfiguration
{
    public function __construct(
        private SettingsRepository $settings,
        private GatewayConfiguration $gateways,
    ) {}

    /** Determine whether the gym owner has enabled online invoice payments. */
    public function isEnabled(): bool
    {
        return (bool) config('payments.standalone_enabled', true)
            && (bool) data_get($this->settings->get(), 'payments.enable_online_payments', false);
    }

    /** Return the single gateway selected for this installation. */
    public function provider(): string
    {
        $provider = Data::string(data_get($this->settings->get(), 'payments.provider'));

        return $provider !== '' ? $provider : Data::string(config('payments.provider'), 'stripe');
    }

    /** Determine whether Stripe has all credentials required for checkout and webhooks. */
    public function isStripeConfigured(): bool
    {
        $stripe = $this->gateways->stripe();

        return $stripe->publishableKey !== ''
            && $stripe->secretKey() !== ''
            && $stripe->webhookSecret() !== ''
            && $this->validMerchantConfiguration('stripe', $stripe->publishableKey, $stripe->secretKey());
    }

    /** Determine whether Razorpay has all credentials required for checkout and webhooks. */
    public function isRazorpayConfigured(): bool
    {
        $razorpay = $this->gateways->razorpay();

        return $razorpay->keyId !== ''
            && $razorpay->keySecret() !== ''
            && $razorpay->webhookSecret() !== ''
            && $this->validMerchantConfiguration('razorpay', $razorpay->keyId, $razorpay->keySecret());
    }

    /** Determine whether the selected provider has complete credentials. */
    public function isProviderConfigured(?string $provider = null): bool
    {
        return match ($provider ?? $this->provider()) {
            'stripe' => $this->isStripeConfigured(),
            'razorpay' => $this->isRazorpayConfigured(),
            default => false,
        };
    }

    /** Determine whether this installation can create a new online checkout. */
    public function canAcceptOnlinePayments(): bool
    {
        return $this->isEnabled()
            && $this->isProviderConfigured()
            && in_array(strtoupper(Helpers::getCurrencyCode()), match ($this->provider()) {
                'stripe' => ['INR', 'USD'],
                'razorpay' => ['INR'],
                default => [],
            }, true);
    }

    private function validMerchantConfiguration(string $provider, string $publicKey, string $secretKey): bool
    {
        $mode = $this->providerMode($provider);
        $prefix = $provider === 'stripe' ? 'pk_' : 'rzp_';

        if (! str_starts_with($publicKey, $prefix.$mode.'_')) {
            return false;
        }

        if ($provider === 'stripe' && ! str_starts_with($secretKey, 'sk_'.$mode.'_')
            && ! str_starts_with($secretKey, 'rk_'.$mode.'_')) {
            return false;
        }

        return ! app()->isProduction() || (in_array(config('payments.mode'), ['test', 'live'], true)
            && filled(config("payments.provider_accounts.{$provider}")));
    }

    public function matchesMerchant(string $provider, string $account, string $mode): bool
    {
        if (! app()->isProduction() && blank(config("payments.provider_accounts.{$provider}"))
            && blank(config('payments.mode'))) {
            return true;
        }

        return $this->isProviderConfigured($provider)
            && hash_equals($this->providerAccountId($provider), $account)
            && $this->providerMode($provider) === $mode;
    }

    /** Return the public Razorpay key that is safe to expose to Checkout. */
    public function razorpayKeyId(): string
    {
        return $this->gateways->razorpay()->keyId;
    }

    /** Return a non-secret identifier for the configured provider account. */
    public function providerAccountId(string $provider): string
    {
        $configuredAccountId = Data::string(config("payments.provider_accounts.{$provider}"));

        if ($configuredAccountId !== '') {
            return $configuredAccountId;
        }

        $publicIdentifier = match ($provider) {
            'stripe' => $this->gateways->stripe()->publishableKey,
            'razorpay' => $this->gateways->razorpay()->keyId,
            default => '',
        };

        return 'configured_'.hash('sha256', $publicIdentifier);
    }

    /** Keep provider test and live objects in separate idempotency domains. */
    public function providerMode(string $provider): string
    {
        $configuredMode = Data::string(config('payments.mode'));

        if (in_array($configuredMode, ['test', 'live'], true)) {
            return $configuredMode;
        }

        $publicIdentifier = match ($provider) {
            'stripe' => $this->gateways->stripe()->publishableKey,
            'razorpay' => $this->gateways->razorpay()->keyId,
            default => '',
        };

        return str_contains($publicIdentifier, '_live_') ? 'live' : 'test';
    }

    /** Return the lifespan of a shareable invoice payment link. */
    public function paymentLinkTtlMinutes(): int
    {
        return max((int) config('payments.payment_link_ttl_minutes', 10080), 1);
    }

    /** Return the lifespan of one provider checkout attempt. */
    public function checkoutTtlMinutes(): int
    {
        return min(max((int) config('payments.checkout_ttl_minutes', 31), 30), 1440);
    }
}
