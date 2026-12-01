<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::useCache('database');

Schedule::command('whatsapp:reconcile-pending --limit=100')
    ->name('whatsapp-recovery')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->when(fn () => config('services.whatsapp.webhook.enabled') === true);
