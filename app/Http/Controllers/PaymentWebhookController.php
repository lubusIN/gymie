<?php

namespace App\Http\Controllers;

use App\Services\Payments\InvoiceWebhookService;
use Gymie\PaymentGateways\Exceptions\InvalidWebhookPayloadException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentWebhookController extends Controller
{
    /** Receive verified Stripe events and acknowledge safe retries. */
    public function stripe(Request $request, InvoiceWebhookService $webhooks): Response
    {
        try {
            $webhooks->receiveStripe($request);
        } catch (InvalidWebhookPayloadException) {
            return response('Invalid payload', 400);
        }

        return response('ok');
    }

    /** Receive verified Razorpay events and acknowledge safe retries. */
    public function razorpay(Request $request, InvoiceWebhookService $webhooks): Response
    {
        try {
            $webhooks->receiveRazorpay($request);
        } catch (InvalidWebhookPayloadException) {
            return response('Invalid payload', 400);
        }

        return response('ok');
    }
}
