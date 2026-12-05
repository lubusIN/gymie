<?php

use App\Models\Invoice;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes simultaneous submissions against one unpaid invoice', function (bool $replay): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
            || DB::getDefaultConnection() !== 'mysql'
            || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
            || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    $invoice = Invoice::factory()->create(['paid_amount' => 0, 'subscription_fee' => 100, 'discount_amount' => 0]);
    $amount = round((float) $invoice->due_amount * 0.6, 2);
    $invoiceId = $invoice->id;
    DB::disconnect();

    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parent);
            if (fread($child, 1) !== '1') {
                exit(3);
            }
            fclose($child);

            try {
                app(InvoiceTransactionService::class)->record(Invoice::findOrFail($invoiceId), [
                    'type' => 'payment',
                    'amount' => $amount,
                ], $replay ? 'same-submission' : "submission-{$i}");
                exit(0);
            } catch (ValidationException) {
                exit(2);
            } catch (Throwable) {
                exit(1);
            }
        }
        expect($pid)->toBeGreaterThan(0);
        fclose($child);
        $workers[$pid] = $parent;
    }

    DB::transaction(function () use ($invoiceId, $workers): void {
        Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
        foreach ($workers as $socket) {
            fwrite($socket, '1');
            fclose($socket);
        }
    });

    $outcomes = [];
    foreach (array_keys($workers) as $pid) {
        pcntl_waitpid($pid, $status);
        $outcomes[] = pcntl_wexitstatus($status);
    }
    sort($outcomes);

    expect($outcomes)->toBe($replay ? [0, 0] : [0, 2])
        ->and($invoice->transactions()->count())->toBe(1)
        ->and((float) $invoice->refresh()->paid_amount)->toBe($amount);
})->with(['same submission' => true, 'two competing payments' => false]);
