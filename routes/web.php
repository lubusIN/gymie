<?php

use App\Http\Controllers\AttendanceCheckInController;
use App\Http\Controllers\ExpenseReceiptController;
use App\Http\Controllers\InvoiceDocumentController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\PaymentWebhookController;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;

Route::get('/attendance/check-in', [AttendanceCheckInController::class, 'create'])
    ->middleware('signed:relative')
    ->name('attendance.check-in.create');

Route::post('/attendance/check-in', [AttendanceCheckInController::class, 'store'])
    ->middleware(['signed:relative', 'throttle:attendance-check-in'])
    ->name('attendance.check-in.store');

if (config('payments.standalone_enabled', true)) {
    Route::get('/pay/invoices/{invoice}', [InvoicePaymentController::class, 'show'])
        ->middleware('signed:relative')
        ->name('invoice-payments.show');

    Route::post('/pay/invoices/{invoice}/checkout', [InvoicePaymentController::class, 'checkout'])
        ->middleware(['signed:relative', 'throttle:invoice-payment'])
        ->name('invoice-payments.checkout');

    Route::post('/pay/attempts/{attempt}/razorpay/callback', [InvoicePaymentController::class, 'razorpayCallback'])
        ->middleware(['signed:relative', 'throttle:invoice-payment'])
        ->name('invoice-payments.razorpay.callback');

    Route::get('/pay/results/{attempt}', [InvoicePaymentController::class, 'result'])
        ->middleware('signed:relative,session_id')
        ->name('invoice-payments.result');

    Route::post('/payments/webhooks/stripe', [PaymentWebhookController::class, 'stripe'])
        ->middleware('throttle:payment-webhooks')
        ->name('payments.webhooks.stripe');

    Route::post('/payments/webhooks/razorpay', [PaymentWebhookController::class, 'razorpay'])
        ->middleware('throttle:payment-webhooks')
        ->name('payments.webhooks.razorpay');
}

Route::middleware([Authenticate::class])
    ->group(function (): void {
        Route::get('/expenses/{expense}/receipt/preview', [ExpenseReceiptController::class, 'preview'])
            ->name('expenses.receipts.preview');

        Route::get('/expenses/{expense}/receipt/download', [ExpenseReceiptController::class, 'download'])
            ->name('expenses.receipts.download');

        Route::get('/invoices/{invoice}/preview', [InvoiceDocumentController::class, 'preview'])
            ->name('invoices.preview');

        Route::get('/invoices/{invoice}/download', [InvoiceDocumentController::class, 'download'])
            ->name('invoices.download');
    });
