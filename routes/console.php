<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invoices:generate')->dailyAt('06:00')->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('late-fees:assess')->dailyAt('06:15')->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('reminders:send')->dailyAt(config('landpay.reminders_send_time'))->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('contracts:purge-expired')->dailyAt('05:30')->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('announcements:process')->everyMinute()->withoutOverlapping();
Schedule::command('admin-reminders:process')->everyMinute()->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('reports:snapshot')->everyMinute()->timezone(config('app.timezone'))->withoutOverlapping();

Schedule::command('public-payments:process')->everyMinute()->withoutOverlapping();
