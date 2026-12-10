<?php

use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    app(\App\Http\Controllers\Api\NotificationController::class)->sendDeadlineAlerts();
})->name('deadline-alerts')->hourly()->withoutOverlapping();

Schedule::call(function () {
    app(\App\Http\Controllers\Api\NotificationController::class)->sendActiveTaskReminders();
})->name('active-task-reminders')->hourlyAt(30)->between('09:30', '18:00')
    ->timezone('Asia/Kolkata')->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();
