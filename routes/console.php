<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::command('pembayaran:kirim-outbox')->everyMinute()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('pembayaran:sinkron-pesanan')->everyMinute()->withoutOverlapping();
