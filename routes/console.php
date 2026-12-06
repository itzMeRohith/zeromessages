<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('campaigns:dispatch-scheduled')
    ->everyMinute()
    ->withoutOverlapping(5);

if (config('whatsapp.template_sync_enabled')) {
    Schedule::command('whatsapp:sync-templates')->cron(config('whatsapp.template_sync_cron'))->withoutOverlapping();
}

if (config('deployment.backup.enabled') && config('database.default') === 'sqlite') {
    Schedule::command('zeromsg:backup')->dailyAt('02:00')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/database-backups.log'))
        ->onFailure(fn () => Log::error('Scheduled database backup failed. Check the restricted database-backups.log.'));
}
