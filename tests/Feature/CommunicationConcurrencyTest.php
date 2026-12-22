<?php

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\CommunicationRetryHandler;
use App\Enums\CommunicationTemplateKey;
use App\Jobs\SendCommunicationEmail;
use App\Models\CommunicationDelivery;
use App\Models\CommunicationTemplate;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\RetryCommunicationDelivery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

function skipUnlessIsolatedMysqlConcurrencyEnvironment(): void
{
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
        || DB::getDefaultConnection() !== 'mysql'
        || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
        || ! function_exists('pcntl_fork')
    ) {
        test()->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }
}

function configureCaptureMailer(string $logFile, bool $failNext = false): void
{
    config([
        'queue.default' => 'database',
        'cache.default' => 'database',
        'mail.default' => 'capture',
        'mail.mailers.capture' => ['transport' => 'capture'],
        'mail.from.address' => 'notifications@gymie.test',
    ]);

    Mail::purge('capture');
    Mail::extend('capture', function () use ($logFile, $failNext): AbstractTransport {
        return new class($logFile, $failNext) extends AbstractTransport
        {
            public function __construct(
                private readonly string $logFile,
                private readonly bool $failNext,
            ) {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                if ($this->failNext) {
                    throw new RuntimeException('Simulated SMTP transport failure');
                }

                file_put_contents($this->logFile, $message->getOriginalMessage()->getTo()[0]->getAddress()."\n", FILE_APPEND | LOCK_EX);
            }

            public function __toString(): string
            {
                return 'capture';
            }
        };
    });
}

function resetCommunicationConcurrencyTables(): void
{
    DB::table('jobs')->delete();
    DB::table('failed_jobs')->delete();
    DB::table('cache')->delete();
    DB::table('cache_locks')->delete();
    DB::table('communication_deliveries')->delete();
}

it('processes a delivery once across concurrent database queue workers', function (): void {
    skipUnlessIsolatedMysqlConcurrencyEnvironment();
    resetCommunicationConcurrencyTables();

    $logFile = tempnam(sys_get_temp_dir(), 'gymie_mail_');
    configureCaptureMailer($logFile);

    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $delivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->getKey(),
        'status' => CommunicationDeliveryStatus::Queued,
        'recipient' => 'concurrent@example.com',
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => ['member_name' => 'Alex'],
        ],
    ]);

    SendCommunicationEmail::dispatch((int) $delivery->getKey());
    SendCommunicationEmail::dispatch((int) $delivery->getKey());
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
            configureCaptureMailer($logFile);
            $exit = Artisan::call('queue:work', [
                'connection' => 'database',
                '--once' => true,
                '--tries' => 3,
                '--sleep' => 0,
            ]);
            exit($exit);
        }
        fclose($child);
        $workers[$pid] = $parent;
    }

    foreach ($workers as $socket) {
        fwrite($socket, '1');
        fclose($socket);
    }

    foreach (array_keys($workers) as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
    }

    $sentLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    @unlink($logFile);

    expect($sentLines)->toHaveCount(1)
        ->and($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Sent)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('handles duplicate dispatch during automatic backoff without premature failure or duplicate send', function (): void {
    skipUnlessIsolatedMysqlConcurrencyEnvironment();
    resetCommunicationConcurrencyTables();

    $logFile = tempnam(sys_get_temp_dir(), 'gymie_mail_');
    configureCaptureMailer($logFile, failNext: true);

    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $delivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->getKey(),
        'status' => CommunicationDeliveryStatus::Queued,
        'recipient' => 'backoff@example.com',
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => ['member_name' => 'Sam'],
        ],
    ]);

    SendCommunicationEmail::dispatch((int) $delivery->getKey());

    Artisan::call('queue:work', [
        'connection' => 'database',
        '--once' => true,
        '--tries' => 3,
        '--sleep' => 0,
    ]);

    expect($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Queued)
        ->and($delivery->canBeRetried())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1);

    DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
    SendCommunicationEmail::dispatch((int) $delivery->getKey());
    configureCaptureMailer($logFile, failNext: false);

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0]);
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0]);

    $sentLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    @unlink($logFile);

    expect($sentLines)->toHaveCount(1)
        ->and($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Sent);
});

it('serializes simultaneous manual retries across processes', function (): void {
    skipUnlessIsolatedMysqlConcurrencyEnvironment();
    resetCommunicationConcurrencyTables();

    $logFile = tempnam(sys_get_temp_dir(), 'gymie_mail_');
    configureCaptureMailer($logFile);

    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $delivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->getKey(),
        'status' => CommunicationDeliveryStatus::Failed,
        'failed_at' => now(),
        'recipient' => 'retry@example.com',
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => ['member_name' => 'Jordan'],
        ],
    ]);
    $deliveryId = (int) $delivery->getKey();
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
            configureCaptureMailer($logFile);

            try {
                app(RetryCommunicationDelivery::class)->handle(CommunicationDelivery::findOrFail($deliveryId));
                exit(0);
            } catch (ValidationException) {
                exit(2);
            } catch (Throwable) {
                exit(1);
            }
        }
        fclose($child);
        $workers[$pid] = $parent;
    }

    foreach ($workers as $socket) {
        fwrite($socket, '1');
        fclose($socket);
    }

    $outcomes = [];
    foreach (array_keys($workers) as $pid) {
        pcntl_waitpid($pid, $status);
        $outcomes[] = pcntl_wexitstatus($status);
    }
    sort($outcomes);
    @unlink($logFile);

    expect($outcomes)->toBe([0, 2])
        ->and($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Queued)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('prevents a delayed failed callback and stale job execution from affecting a queued manual retry', function (): void {
    skipUnlessIsolatedMysqlConcurrencyEnvironment();
    resetCommunicationConcurrencyTables();

    $logFile = tempnam(sys_get_temp_dir(), 'gymie_mail_');
    configureCaptureMailer($logFile);

    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $delivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->getKey(),
        'status' => CommunicationDeliveryStatus::Failed,
        'attempt_version' => 1,
        'failed_at' => now()->subMinute(),
        'recipient' => 'stale-failed@example.com',
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => ['member_name' => 'Casey'],
        ],
    ]);

    app(RetryCommunicationDelivery::class)->handle($delivery);
    expect($delivery->refresh())
        ->status->toBe(CommunicationDeliveryStatus::Queued)
        ->attempt_version->toBe(2);

    // Older attempt (version 1) and pre-upgrade legacy job (null) must not fail or send on behalf of version 2.
    (new SendCommunicationEmail((int) $delivery->getKey(), 1))->failed(new RuntimeException('Stale job failure'));
    (new SendCommunicationEmail((int) $delivery->getKey(), null))->failed(new RuntimeException('Legacy job failure'));
    (new SendCommunicationEmail((int) $delivery->getKey(), 1))->handle(app(CommunicationService::class));
    (new SendCommunicationEmail((int) $delivery->getKey(), null))->handle(app(CommunicationService::class));

    expect($delivery->refresh())
        ->status->toBe(CommunicationDeliveryStatus::Queued)
        ->attempt_version->toBe(2);

    // The newly queued version 2 job runs via a real database queue worker and delivers once.
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0]);

    $sentLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    @unlink($logFile);

    expect($sentLines)->toHaveCount(1)
        ->and($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Sent)
        ->and($delivery->attempt_version)->toBe(2);
});

it('recovers and delivers after cache lock expiry from an interrupted worker', function (): void {
    skipUnlessIsolatedMysqlConcurrencyEnvironment();
    resetCommunicationConcurrencyTables();

    $logFile = tempnam(sys_get_temp_dir(), 'gymie_mail_');
    configureCaptureMailer($logFile);

    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $delivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->getKey(),
        'status' => CommunicationDeliveryStatus::Queued,
        'recipient' => 'expired-lock@example.com',
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => ['member_name' => 'Riley'],
        ],
    ]);

    $lock = Cache::lock("communication-delivery-send:{$delivery->getKey()}", 1);
    expect($lock->get())->toBeTrue();

    app(CommunicationService::class)->send((int) $delivery->getKey());
    expect($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Queued);

    sleep(2);

    app(CommunicationService::class)->send((int) $delivery->getKey());

    $sentLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    @unlink($logFile);

    expect($sentLines)->toHaveCount(1)
        ->and($delivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Sent);
});
