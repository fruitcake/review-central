<?php

use App\Http\Controllers\Api\GitHubAppWebhookController;
use App\Http\Controllers\Api\RunnerController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\PullRequestImageController;
use App\Http\Middleware\AuthenticateRunner;
use Illuminate\Support\Facades\Route;

// Before the connection's own: "github-app" is never a connection's key, which is 32 letters and digits.
Route::post('/webhooks/github-app', GitHubAppWebhookController::class)->name('api.webhooks.github-app');
Route::post('/webhooks/{key}', WebhookController::class)->name('api.webhooks');

// An image for a pull request's description: uploaded once to the address
// upload-image signed, then shown to anyone with its own long, random address,
// as the host's image proxy fetches it without signing in.
Route::put('/pull-request-images/{key}', [PullRequestImageController::class, 'upload'])->where('key', '[A-Za-z0-9]{40}')->middleware(['signed', 'throttle:30,1,pull-request-image-uploads'])->name('api.pull-request-images.upload');
Route::get('/pull-request-images/{key}', [PullRequestImageController::class, 'show'])->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:600,1,pull-request-images')->name('api.pull-request-images.show');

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
