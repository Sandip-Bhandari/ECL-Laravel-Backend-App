<?php

use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    app(\App\Http\Controllers\Api\NotificationController::class)->sendDeadlineAlerts();
})->name('deadline-alerts')->hourly()->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();
