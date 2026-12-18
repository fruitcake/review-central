<?php

use App\Filament\App\Pages\LocalRunners;
use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
use App\Jobs\RunDiffReview;
use App\Models\OpenPullRequest;
use App\Models\PersonalConnection;
use App\Models\Repository;
use App\Models\ReviewInstruction;
use App\Models\ReviewRun;
use App\Models\RunnerMachine;
use App\Models\User;
use App\Runners\Local\LocalReviews;
use App\Runners\Local\SkillArchive;
use App\Runners\LocalRunner;
use App\Runners\Runners;
use App\Services\PlatformSettings;
use App\Services\ReviewLock;
use App\Services\ReviewStops;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

use function Pest\Livewire\livewire;

beforeEach(function () {
    app(PlatformSettings::class)->save([PlatformSettings::LOCAL_ENABLED => true, PlatformSettings::LOCAL_FALLBACK => 'diff']);

    config([
        'review.container.work_directory' => storage_path('framework/testing/review-work'),
    ]);

    Queue::fake();

    $this->sha = str_repeat('a', 40);
    $this->repository = Repository::factory()->create(['slug' => 'shop', 'review_runner' => 'local']);
    $this->user = User::factory()->create(['name' => 'Robin Reviewer']);
    $this->repository->tenant->users()->attach($this->user, ['role' => 'member']);

    [$this->machine, $this->token] = RunnerMachine::register($this->repository->tenant, $this->user, 'Robin\'s laptop');

    ReviewInstruction::query()->create(['key' => 'method', 'title' => 'Method', 'position' => 10, 'body' => 'Review carefully.']);
    $this->fakeTicket("# SHOP-12\n\nThe export has to be per company.");

    $pullRequest = [
        'id' => 570, 'title' => 'SHOP-12 Add the export', 'description' => 'Adds the export.', 'state' => 'OPEN', 'draft' => false,
        'source' => ['branch' => ['name' => 'feature/export'], 'commit' => ['hash' => $this->sha]],
        'destination' => ['branch' => ['name' => 'main']],
    ];

    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => [$pullRequest]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570/comments*' => Http::response(['values' => [], 'id' => 900]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570/tasks*' => Http::response(['values' => []]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570' => Http::response($pullRequest),
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/*/reports/ai-review/annotations*' => Http::response(['size' => 1]),
        'api.bitbucket.org/*' => Http::response([]),
    ]);

    // As the machine, by its token.
    $this->as = fn (string $method, string $path, array $data = [], ?string $token = null): TestResponse => $this
        ->withHeader('Authorization', 'Bearer '.($token ?? $this->token))
        ->json($method, "/api/runner{$path}", $data);

    // Someone else in the team a repository is of.
    $this->member = function (Repository $repository): User {
        $user = User::factory()->create();
        $repository->tenant->users()->attach($user, ['role' => 'member']);

        return $user;
    };

    // A machine that asked for work a moment ago, so a review waits for it.
    $this->seen = fn () => $this->machine->forceFill(['last_seen_at' => now()])->save();

    $this->queue = function (): ReviewRun {
        ($this->seen)();
        app(LocalRunner::class)->start($this->repository, 'feature/export', $this->sha);

        return ReviewRun::query()->sole();
    };

    $this->finding = ['id' => 'F1', 'severity' => 'MEDIUM', 'status' => 'new', 'confidence' => 9, 'path' => 'app/Export.php', 'line' => 12, 'title' => 'Export shows other companies\' invoices', 'details' => 'Every invoice is exported.'];
});

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/review-work')));

it('queues a review for a machine that is there, and starts no job', function () {
    $run = ($this->queue)();

    expect($run->only(['status', 'runner', 'commit', 'pull_request_id']))->toBe(['status' => ReviewRun::STATUS_QUEUED, 'runner' => 'local', 'commit' => $this->sha, 'pull_request_id' => 570]);

    Queue::assertNothingPushed();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/commit/{$this->sha}/statuses/build") && $request['description'] === 'Waiting for a local runner');
});

it('starts on the fallback runner at once when no machine asked for work lately', function () {
    $this->machine->forceFill(['last_seen_at' => now()->subHour()])->save();

    app(LocalRunner::class)->start($this->repository, 'feature/export', $this->sha);

    Queue::assertPushed(RunDiffReview::class);
    expect(ReviewRun::query()->sole()->runner)->toBe('diff');
});

it('hands a machine the review with what its reviewer reads, and locks it', function () {
    $run = ($this->queue)();

    $job = ($this->as)('POST', '/claim')->assertOk()->json();

    expect($job)->toMatchArray([
        'id' => $run->uuid, 'repository' => 'acme/shop', 'clone_url' => 'https://bitbucket.org/acme/shop.git',
        'branch' => 'feature/export', 'commit' => $this->sha, 'destination' => 'main', 'pull_request' => 570,
        'reviewer' => 'claude-code', 'skill' => SkillArchive::version(), 'timeout' => 1800,
    ])
        ->and($job['environment'])->toMatchArray(['BITBUCKET_BRANCH' => 'feature/export', 'BITBUCKET_COMMIT' => $this->sha, 'REVIEW_REVIEWER' => 'claude-code', 'REVIEW_PR_ID' => '570', 'REVIEW_DESTINATION_BRANCH' => 'main'])
        ->and(array_keys($job['files']))->toEqualCanonicalizing(['review-context.json', 'review-ticket.md', '.review-instructions/method.md'])
        ->and(json_decode($job['files']['review-context.json'], true)['settings']['agent'])->toBe('claude-code')
        // No credential travels: not this server's, not the host's, not a provider's.
        ->and(json_encode($job))->not->toContain('secret', 'x-token-auth');

    $run->refresh();

    expect($run->only(['status', 'runner', 'runner_machine_id', 'agent']))->toBe(['status' => ReviewRun::STATUS_RUNNING, 'runner' => 'local', 'runner_machine_id' => $this->machine->id, 'agent' => 'claude-code'])
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBe((string) $run->build_number)
        ->and(app(LocalRunner::class)->isRunning($this->repository, (string) $run->build_number))->toBeTrue();

    // Taken: there is nothing left to hand out.
    ($this->as)('POST', '/claim')->assertNoContent();
});

it('reviews without a key of the tenant\'s: the machine has its own login', function () {
    ($this->queue)();

    expect($this->repository->tenant->connections()->where('kind', 'llm')->count())->toBe(0);

    ($this->as)('POST', '/claim')->assertOk()->assertJsonPath('reviewer', 'claude-code');
});

it('hands a machine the review of its own user\'s pull request too', function () {
    ($this->queue)();

    PersonalConnection::query()->create(['user_id' => $this->user->id, 'host' => 'bitbucket', 'account_id' => '{robin}', 'access_token' => 'token']);
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 570])->forceFill(['author_id' => '{robin}'])->save();

    ($this->as)('GET', '/')->assertOk()->assertJsonPath('waiting', 1);
    ($this->as)('POST', '/claim')->assertOk();
});

it('hands a review only to a machine of its own tenant', function () {
    ($this->queue)();

    $elsewhere = Repository::factory()->create(['slug' => 'other']);
    [, $token] = RunnerMachine::register($elsewhere->tenant, ($this->member)($elsewhere), 'A laptop elsewhere');

    ($this->as)('GET', '/', token: $token)->assertOk()->assertJsonPath('waiting', 0);
    ($this->as)('POST', '/claim', token: $token)->assertNoContent();
});

it('runs the reviewer the machine is logged in for', function () {
    ($this->queue)();

    ($this->as)('POST', '/claim', ['reviewers' => ['codex-cli']])->assertOk()->assertJsonPath('reviewer', 'codex-cli');
    ($this->as)('POST', '/claim', ['reviewers' => ['pi']])->assertUnprocessable();
});

it('files the report a machine sends, as a container\'s is filed, and lets the lock go', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    ($this->as)('POST', "/runs/{$run->uuid}/report", [
        'commit' => $this->sha,
        'report' => ['summary' => 'One thing to look at.', 'findings' => [$this->finding]],
        'usage' => ['usage' => ['claude-opus-5-5' => ['input' => 1000, 'output' => 200]], 'cost' => 0.42],
        'seconds' => 90,
        'output' => "Reading the export.\n",
    ])->assertOk()->assertJson(['filed' => true]);

    $run->refresh();

    expect($run->status)->toBe(ReviewRun::STATUS_FINISHED)
        ->and($run->findings[0]['title'])->toBe('Export shows other companies\' invoices')
        ->and($run->runner_machine_id)->toBe($this->machine->id)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull()
        ->and(app(LocalRunner::class)->isRunning($this->repository, (string) $run->build_number))->toBeFalse();

    // Done: a second report has nothing to file.
    ($this->as)('POST', "/runs/{$run->uuid}/report", ['commit' => $this->sha, 'report' => ['summary' => 'Again.', 'findings' => []]])->assertStatus(409);
});

it('files nothing that is no report, or is of another commit', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    ($this->as)('POST', "/runs/{$run->uuid}/report", ['commit' => str_repeat('b', 40), 'report' => ['summary' => 'Fine.', 'findings' => []]])->assertStatus(409);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_FAILED)
        ->and($run->findings)->toBeNull();
});

it('takes a review only from the machine that holds it', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    [, $other] = RunnerMachine::register($this->repository->tenant, ($this->member)($this->repository), 'Another laptop');

    ($this->as)('POST', "/runs/{$run->uuid}/heartbeat", token: $other)->assertStatus(409);
    ($this->as)('POST', "/runs/{$run->uuid}/report", ['commit' => $this->sha, 'report' => ['summary' => 'Fine.', 'findings' => []]], $other)->assertStatus(409);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_RUNNING);
});

it('tells a machine that keeps in touch when someone stopped its review', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    ($this->as)('POST', "/runs/{$run->uuid}/heartbeat", ['output' => "Still reading.\n"])->assertOk()->assertJson(['stop' => false]);

    app(ReviewStops::class)->stop($run->refresh(), 'Alex Author');

    ($this->as)('POST', "/runs/{$run->uuid}/heartbeat")->assertOk()->assertJson(['stop' => true]);
    ($this->as)('POST', "/runs/{$run->uuid}/fail", ['reason' => 'Stopped.'])->assertOk();

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_STOPPED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    // Stopped by a person: no other runner picks it up.
    Queue::assertNothingPushed();
});

it('hands a review a machine gave up to the fallback runner', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    ($this->as)('POST', "/runs/{$run->uuid}/fail", ['reason' => 'The repository could not be cloned.'])->assertOk();

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_FAILED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    Queue::assertPushed(RunDiffReview::class, fn (RunDiffReview $job): bool => $job->branch === 'feature/export' && $job->commit === $this->sha);
});

it('hands on a review no machine took in time, and one whose machine went quiet', function () {
    $run = ($this->queue)();

    // Within the wait: left for a machine.
    expect(app(LocalReviews::class)->sweep())->toBe(0);

    $this->travel(16)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(1)
        ->and($run->refresh()->status)->toBe(ReviewRun::STATUS_SKIPPED);

    Queue::assertPushed(RunDiffReview::class, 1);

    // A second one is taken, and its machine is not heard of again.
    ReviewRun::query()->where('runner', 'diff')->delete();
    ($this->seen)();
    app(LocalRunner::class)->start($this->repository, 'feature/export', $this->sha);
    $taken = ReviewRun::query()->where('status', ReviewRun::STATUS_QUEUED)->sole();
    ($this->as)('POST', '/claim')->assertOk();

    expect(app(LocalReviews::class)->sweep())->toBe(0);

    $this->travel(4)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(1)
        ->and($taken->refresh()->status)->toBe(ReviewRun::STATUS_FAILED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    Queue::assertPushed(RunDiffReview::class, 2);
});

it('lets nobody in without a machine\'s token, and nobody at all while the runner is off', function () {
    $this->json('POST', '/api/runner/claim')->assertUnauthorized();
    ($this->as)('POST', '/claim', token: 'rcr_'.str_repeat('x', 48))->assertUnauthorized();

    app(PlatformSettings::class)->save([PlatformSettings::LOCAL_ENABLED => false]);

    ($this->as)('POST', '/claim')->assertNotFound();
});

it('hands a machine the review\'s scripts at the version a review names', function () {
    $response = ($this->as)('GET', '/skill')->assertOk()->assertHeader('X-Skill-Version', SkillArchive::version());

    $archive = new PharData($response->baseResponse->getFile()->getPathname());

    expect(isset($archive['run-review.sh']))->toBeTrue()
        ->and(isset($archive['references']))->toBeTrue();
});

it('never falls back to itself', function () {
    app(PlatformSettings::class)->save([PlatformSettings::LOCAL_FALLBACK => 'local']);
    config(['review.diff.enabled' => false, 'review.docker.enabled' => false]);

    expect(app(LocalRunner::class)->fallback())->toBeNull();

    config(['review.diff.enabled' => true]);

    expect(app(LocalRunner::class)->fallback()?->shortLabel())->toBe('Diff');
});

it('falls back as an administrator set it: to another runner, later, or not at all', function () {
    $settings = app(PlatformSettings::class);

    $settings->save([PlatformSettings::LOCAL_FALLBACK => 'docker', PlatformSettings::LOCAL_WAIT_MINUTES => 30]);

    expect(app(LocalRunner::class)->fallback()?->shortLabel())->toBe('Docker')
        ->and(app(LocalRunner::class)->wait())->toBe(1800);

    // No other runner: a review waits for a machine, also when none is there now.
    $settings->save([PlatformSettings::LOCAL_FALLBACK => PlatformSettings::NO_FALLBACK]);
    $this->machine->forceFill(['last_seen_at' => null])->save();

    app(LocalRunner::class)->start($this->repository, 'feature/export', $this->sha);
    $this->travel(3)->hours();

    expect(app(LocalRunner::class)->fallback())->toBeNull()
        ->and(app(LocalRunner::class)->wait())->toBeNull()
        ->and(app(LocalReviews::class)->sweep())->toBe(0)
        ->and(ReviewRun::query()->sole()->only(['status', 'runner']))->toBe(['status' => ReviewRun::STATUS_QUEUED, 'runner' => 'local']);

    Queue::assertNothingPushed();
});

it('gives a review that could not be put on record to the fallback, as nothing would wait for a machine', function () {
    ($this->seen)();
    Http::swap(new HttpFactory);
    Http::fake(['api.bitbucket.org/*' => Http::response([], 500)]);

    app(LocalRunner::class)->start($this->repository, 'feature/export', $this->sha);

    Queue::assertPushed(RunDiffReview::class);
    expect(ReviewRun::query()->where('runner', 'local')->exists())->toBeFalse();
});

it('leaves a review someone stopped stopped, when its machine is not heard of again', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    app(ReviewStops::class)->stop($run->refresh(), 'Alex Author');
    $this->travel(4)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(0)
        ->and($run->refresh()->status)->toBe(ReviewRun::STATUS_STOPPED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    Queue::assertNothingPushed();
});

it('hands on the review of a machine that was removed while it reviewed', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    $this->machine->delete();

    ($this->as)('POST', "/runs/{$run->uuid}/heartbeat")->assertUnauthorized();
    $this->travel(4)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(1)
        ->and($run->refresh()->only(['status', 'runner_machine_id']))->toBe(['status' => ReviewRun::STATUS_FAILED, 'runner_machine_id' => null]);

    Queue::assertPushed(RunDiffReview::class);
});

it('takes no more reviews for a machine whose owner left the team', function () {
    ($this->queue)();

    $this->repository->tenant->users()->detach($this->user);

    ($this->as)('POST', '/claim')->assertUnauthorized();
    expect(ReviewRun::query()->sole()->status)->toBe(ReviewRun::STATUS_QUEUED);
});

it('still hands on what waited or ran when the runner is turned off', function () {
    $waiting = ($this->queue)();

    app(PlatformSettings::class)->save([PlatformSettings::LOCAL_ENABLED => false]);
    $this->travel(5)->seconds();

    // No machine is answered any more, so the wait is not sat out.
    $this->artisan('review:hand-on-local')->assertSuccessful();

    expect($waiting->refresh()->status)->toBe(ReviewRun::STATUS_SKIPPED);
    Queue::assertPushed(RunDiffReview::class, 1);
});

it('refuses a machine\'s word once the sweep gave its review up', function () {
    $run = ($this->queue)();
    $job = ($this->as)('POST', '/claim')->assertOk()->json();

    $this->travel(4)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(1);

    ($this->as)('POST', "/runs/{$job['id']}/heartbeat")->assertStatus(409);
    ($this->as)('POST', "/runs/{$job['id']}/report", ['commit' => $this->sha, 'report' => ['findings' => []]])->assertStatus(409);

    // Handed on once, and not again for the report that came too late.
    Queue::assertPushed(RunDiffReview::class, 1);
    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_FAILED);
});

it('makes the scripts\' archive once, and clears what an earlier making left', function () {
    $directory = storage_path('app/review/skill');
    File::ensureDirectoryExists($directory);
    File::delete(File::glob("{$directory}/*"));
    File::put("{$directory}/making-deadbeef.tar", 'left behind');
    File::put("{$directory}/skill-0000000000000000.tar.gz", 'an older version');

    $path = SkillArchive::path();

    expect(File::glob("{$directory}/*"))->toBe([$path])
        ->and(SkillArchive::path())->toBe($path);
});

it('keeps a review that is being filed out of reach of the sweep', function () {
    $run = ($this->queue)();
    ($this->as)('POST', '/claim')->assertOk();

    // What filing does first, for longer than a machine may stay quiet.
    app(LocalRunner::class)->hold($this->repository, (int) $run->build_number, LocalReviews::FILING_SECONDS);
    $this->travel(10)->minutes();

    expect(app(LocalReviews::class)->sweep())->toBe(0)
        ->and($run->refresh()->status)->toBe(ReviewRun::STATUS_RUNNING);
});

it('runs what this server runs for a local repository where its fallback runs, and offers no trial on a machine', function () {
    app(PlatformSettings::class)->save([PlatformSettings::LOCAL_FALLBACK => 'docker']);

    expect(app(Runners::class)->containerFor('local')->name())->toBe('docker')
        ->and(array_keys(ReviewRunResource::trialFields()[1]->getOptions()))->not->toContain('local');
});

it('shows a new machine its token for the connect command and for the container', function () {
    $this->repository->tenant->users()->updateExistingPivot($this->user, ['role' => 'admin']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    config(['app.url' => 'https://review.example.test/']);

    livewire(LocalRunners::class)
        ->callAction(TestAction::make('add')->table(), ['name' => 'The container', 'user_id' => $this->user->getKey()])
        ->assertHasNoFormErrors();

    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();
    $body = (string) $notifications->notifications->last()?->getBody();

    preg_match('~review-runner connect https://review\.example\.test (rcr_\w+)</code>~', $body, $connect);
    preg_match('~REVIEW_CENTRAL_URL=https://review\.example\.test<br>REVIEW_CENTRAL_TOKEN=(rcr_\w+)</code>~', $body, $container);
    $machine = RunnerMachine::query()->where('name', 'The container')->sole();

    // The whole token, the same in both, and the new machine's own.
    expect($connect[1] ?? null)->not->toBeNull()
        ->and($container[1] ?? null)->toBe($connect[1])
        ->and(RunnerMachine::byToken($connect[1])?->is($machine))->toBeTrue()
        ->and($body)->not->toContain('REVIEW_CENTRAL_URL that the container reaches');
});

it('tells a new machine in a container that a localhost server is the container itself', function () {
    $this->repository->tenant->users()->updateExistingPivot($this->user, ['role' => 'admin']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    config(['app.url' => 'http://localhost:8000']);

    livewire(LocalRunners::class)
        ->callAction(TestAction::make('add')->table(), ['name' => 'The container', 'user_id' => $this->user->getKey()])
        ->assertHasNoFormErrors();

    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    expect((string) $notifications->notifications->last()?->getBody())->toContain('REVIEW_CENTRAL_URL that the container reaches');
});

it('reads localhost and loopback addresses as the machine itself', function (string $url, bool $loopback) {
    expect(LocalRunners::loopback($url))->toBe($loopback);
})->with([
    ['http://localhost:8000', true],
    ['http://review.localhost', true],
    ['http://127.0.0.1:8000', true],
    ['http://[::1]:8000', true],
    ['https://review.example.test', false],
    ['http://192.168.1.10:8000', false],
    ['http://host.docker.internal:8000', false],
]);
