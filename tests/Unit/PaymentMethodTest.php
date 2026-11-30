<?php

use App\Support\Billing\PaymentMethod;

it('normalizes and classifies payment methods', function (): void {
    expect(PaymentMethod::normalize(' Stripe '))->toBe('stripe');
    expect(PaymentMethod::isOnline('stripe'))->toBeTrue();
    expect(PaymentMethod::isOnline('online'))->toBeTrue();
    expect(PaymentMethod::isOnline('cash'))->toBeFalse();
    expect(PaymentMethod::isProvider('stripe'))->toBeTrue();
    expect(PaymentMethod::isProvider('razorpay'))->toBeTrue();
    expect(PaymentMethod::isProvider('online'))->toBeFalse();
    expect(PaymentMethod::providers())->toBe(['stripe', 'razorpay']);
    expect(PaymentMethod::channelLabel('stripe'))->toBe(__('app.payment_methods.stripe'));
    expect(PaymentMethod::channelLabel('razorpay'))->toBe(__('app.payment_methods.razorpay'));
    expect(PaymentMethod::channelLabel('cash'))->toBe(__('app.payment_methods.cash'));
});

it('exposes stable payment method options for forms', function (): void {
    expect(PaymentMethod::options())->toMatchArray([
        'cash' => __('app.payment_methods.cash'),
        'online' => __('app.payment_methods.online'),
        'cheque' => __('app.payment_methods.cheque'),
    ]);
});
