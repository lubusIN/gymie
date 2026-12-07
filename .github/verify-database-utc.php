<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

try {
    require __DIR__.'/../vendor/autoload.php';

    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $session = DB::selectOne(
        'SELECT @@session.time_zone AS session_timezone, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset',
        useReadPdo: false,
    );
} catch (Throwable) {
    fwrite(STDERR, 'GYMIE_DB_SESSION_QUERY_FAILED'.PHP_EOL);
    exit(1);
}

if ($session?->session_timezone !== '+00:00' || $session?->utc_offset !== '00:00:00') {
    fwrite(STDERR, 'GYMIE_DB_SESSION_NOT_UTC'.PHP_EOL);
    exit(1);
}

echo 'GYMIE_DB_SESSION_UTC'.PHP_EOL;
