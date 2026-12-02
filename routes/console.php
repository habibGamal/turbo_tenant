<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule command to send scheduled bulk notifications every minute
Schedule::command('notifications:send-scheduled')->everyMinute();

// Reconcile pending online payments against Paymob every 5 minutes (recovery for lost webhooks)
Schedule::command('payments:reconcile')->everyFiveMinutes()->withoutOverlapping();

// Email the platform owner a digest of website orders stuck before reaching branch POS
Schedule::command('pos:alert-stuck-orders')->everyFiveMinutes()->withoutOverlapping();
