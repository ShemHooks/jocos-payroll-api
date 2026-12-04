<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('hris:detect --dry-run --chunk=200')
    ->name('hris-change-detection')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(
        storage_path('logs/hris-detection.log')
    );

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
