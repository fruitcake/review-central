<?php

use App\Models\OpenPullRequest;
use App\Models\PullRequestImage;
use Illuminate\Support\Facades\Schedule;

Schedule::command('review:sweep-runs')->hourly();
Schedule::command('review:sync-model-prices')->dailyAt('04:30');
Schedule::command('review:sync-exchange-rates')->dailyAt('04:35');
Schedule::command('review:prune-logs')->dailyAt('04:40');
Schedule::command('review:prune-caches')->dailyAt('04:45');
// Merged and declined pull requests, once they are long enough closed, and images never uploaded.
Schedule::command('model:prune', ['--model' => [OpenPullRequest::class, PullRequestImage::class]])->dailyAt('04:50');
// A sandbox snapshot with the newest release of the reviewers' CLIs, made before any review needs it.
Schedule::command('review:refresh-sandbox')->hourly();
// Whose turn the open pull requests are, where a delivery was missed.
Schedule::command('review:sync-pull-requests')->dailyAt('04:50');
Schedule::command('review:check-open-findings')->dailyAt('05:00');
// The lock files against today's advisories, and the pull request with the updates.
Schedule::command('review:audit-dependencies')->dailyAt('05:10');
// Each team's morning overview of those advisories, at nine in its own time zone.
Schedule::command('review:send-security-digests')->hourlyAt(5);
// The numbers behind Horizon's metrics page.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
// What the installation is doing, for the admin panel's capacity figures.
Schedule::command('review:sample-capacity')->everyMinute();
// The reviews no machine of the local runner took, or stopped answering on, and
// the reviews by hand that were not sent back.
Schedule::command('review:hand-on-local')->everyMinute()->withoutOverlapping();
