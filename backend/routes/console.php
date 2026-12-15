<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Removes activity log entries older than two years. Runs once the server's cron calls `php artisan schedule:run`.
Schedule::command('model:prune', ['--model' => [\App\Models\ActivityLog::class]])->daily();
