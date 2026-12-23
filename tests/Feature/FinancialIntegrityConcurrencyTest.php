<?php

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Billing\AdmissionFee;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

it('allows only one admission fee when two concurrent first enrolments run in parallel on MySQL', function (): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
            || DB::getDefaultConnection() !== 'mysql'
            || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
            || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $memberId = $member->id;
    $planId = $plan->id;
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

            Helpers::setTestSettingsOverride([
                'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
                'charges' => ['taxes' => 18, 'admission_fee' => 500],
            ]);

            try {
                DB::transaction(function () use ($memberId, $planId): void {
                    $lockedMember = Member::query()->lockForUpdate()->findOrFail($memberId);
                    $configured = AdmissionFee::applicableForMember($lockedMember);
                    $resolved = AdmissionFee::resolveForInvoice($configured, null, null, null);

                    $subscription = Subscription::create([
                        'member_id' => $lockedMember->id,
                        'plan_id' => $planId,
                        'start_date' => now()->toDateString(),
                        'end_date' => now()->addDays(29)->toDateString(),
                        'status' => Status::Ongoing->value,
                    ]);

                    $subscription->invoices()->create([
                        'date' => now()->toDateString(),
                        'due_date' => now()->addDays(7)->toDateString(),
                        'payment_method' => 'cash',
                        'subscription_fee' => 2000,
                        ...$resolved,
                        'status' => Status::Issued->value,
                    ]);
                });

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

    DB::transaction(function () use ($memberId, $workers): void {
        Member::query()->lockForUpdate()->findOrFail($memberId);
        foreach ($workers as $socket) {
            fwrite($socket, '1');
            fclose($socket);
        }
    });

    foreach (array_keys($workers) as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
    }

    $subscriptions = $member->subscriptions()->with('invoice')->get();
    $invoices = $subscriptions->map(fn ($sub) => $sub->invoice)->filter();

    Helpers::setTestSettingsOverride(null);

    expect($invoices)->toHaveCount(2)
        ->and($invoices->filter(fn (Invoice $inv): bool => (float) $inv->admission_fee === 500.0))->toHaveCount(1)
        ->and($invoices->filter(fn (Invoice $inv): bool => (float) $inv->admission_fee === 0.0))->toHaveCount(1);
});

it('serializes concurrent payment recording against invoice deletion on MySQL', function (): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
            || DB::getDefaultConnection() !== 'mysql'
            || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
            || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    $invoice = Invoice::factory()->create([
        'paid_amount' => 0,
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);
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
                if ($i === 0) {
                    app(InvoiceTransactionService::class)->record(Invoice::findOrFail($invoiceId), [
                        'type' => 'payment',
                        'amount' => 100,
                    ]);
                } else {
                    Invoice::findOrFail($invoiceId)->delete();
                }
                exit(0);
            } catch (ValidationException|ModelNotFoundException) {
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

    $fresh = Invoice::withTrashed()->findOrFail($invoiceId);
    $txCount = $fresh->transactions()->count();

    expect($outcomes)->toBe([0, 2]);
    if ($fresh->trashed()) {
        expect($txCount)->toBe(0)
            ->and((float) $fresh->paid_amount)->toBe(0.0);
    } else {
        expect($txCount)->toBe(1)
            ->and((float) $fresh->paid_amount)->toBe(100.0);
    }
});

it('serializes concurrent subscription deletion against invoice creation on MySQL', function (): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
            || DB::getDefaultConnection() !== 'mysql'
            || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
            || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $subscriptionId = $subscription->id;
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
                if ($i === 0) {
                    Invoice::create([
                        'subscription_id' => $subscriptionId,
                        'date' => now()->toDateString(),
                        'due_date' => now()->addDays(10)->toDateString(),
                        'subscription_fee' => 1000,
                        'paid_amount' => 0,
                        'status' => Status::Issued->value,
                    ]);
                } else {
                    Subscription::findOrFail($subscriptionId)->delete();
                }
                exit(0);
            } catch (ValidationException|ModelNotFoundException) {
                exit(2);
            } catch (Throwable) {
                exit(1);
            }
        }
        expect($pid)->toBeGreaterThan(0);
        fclose($child);
        $workers[$pid] = $parent;
    }

    DB::transaction(function () use ($subscriptionId, $workers): void {
        Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);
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

    $freshSubscription = Subscription::withTrashed()->findOrFail($subscriptionId);
    $invoiceCount = Invoice::withTrashed()->where('subscription_id', $subscriptionId)->count();

    expect($outcomes)->toBe([0, 2]);
    if ($freshSubscription->trashed()) {
        expect($invoiceCount)->toBe(0);
    } else {
        expect($invoiceCount)->toBe(1);
    }
});

it('serializes concurrent subscription plan reassignment against invoice creation on MySQL', function (): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
            || DB::getDefaultConnection() !== 'mysql'
            || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
            || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    $service = Service::factory()->create();
    $planA = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $planB = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 60]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $planA->id]);
    $subscriptionId = $subscription->id;
    $planBId = $planB->id;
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
                if ($i === 0) {
                    Invoice::create([
                        'subscription_id' => $subscriptionId,
                        'date' => now()->toDateString(),
                        'due_date' => now()->addDays(10)->toDateString(),
                        'subscription_fee' => 1000,
                        'paid_amount' => 0,
                        'status' => Status::Issued->value,
                    ]);
                } else {
                    Subscription::findOrFail($subscriptionId)->update(['plan_id' => $planBId]);
                }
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

    DB::transaction(function () use ($subscriptionId, $workers): void {
        Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);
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

    $freshSubscription = Subscription::findOrFail($subscriptionId);
    $invoice = Invoice::where('subscription_id', $subscriptionId)->first();

    expect($invoice)->not->toBeNull();
    if ($outcomes === [0, 2]) {
        // Invoice creation won: plan reassignment was rejected.
        expect($freshSubscription->plan_id)->toBe($planA->id);
    } else {
        // Plan reassignment won before invoice creation.
        expect($outcomes)->toBe([0, 0])
            ->and($freshSubscription->plan_id)->toBe($planB->id);
    }
});
