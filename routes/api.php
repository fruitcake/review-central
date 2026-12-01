<?php

use App\Http\Controllers\Api\GitHubAppWebhookController;
use App\Http\Controllers\Api\RunnerController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Middleware\AuthenticateRunner;
use Illuminate\Support\Facades\Route;

// Before the connection's own: "github-app" is never a connection's key, which is 32 letters and digits.
Route::post('/webhooks/github-app', GitHubAppWebhookController::class)->name('api.webhooks.github-app');
Route::post('/webhooks/{key}', WebhookController::class)->name('api.webhooks');

// The local runner: a machine of a tenant's own asks for a review, runs it and
// leaves its report. Let in by the token an admin gave it, not as a user.
Route::middleware([AuthenticateRunner::class, 'throttle:240,1'])->prefix('runner')->name('api.runner.')->group(function (): void {
    Route::get('/', [RunnerController::class, 'status'])->name('status');
    Route::post('/claim', [RunnerController::class, 'claim'])->name('claim');
    Route::get('/skill', [RunnerController::class, 'skill'])->name('skill');
    Route::post('/runs/{run}/heartbeat', [RunnerController::class, 'heartbeat'])->name('heartbeat');
    Route::post('/runs/{run}/report', [RunnerController::class, 'report'])->name('report');
    Route::post('/runs/{run}/fail', [RunnerController::class, 'fail'])->name('fail');
});
