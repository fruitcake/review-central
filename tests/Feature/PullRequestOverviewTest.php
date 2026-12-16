<?php

use App\Enums\ReviewsFrom;
use App\Filament\App\Resources\PullRequests\Pages\ListPullRequests;
use App\Filament\App\Resources\PullRequests\PullRequestResource;
use App\Filament\App\Resources\Repositories\Pages\ManageRepositories;
use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
use App\Jobs\AnswerReviewQuestion;
use App\Jobs\RunContainerReview;
use App\Models\Connection;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Services\Currency;
use App\Services\ReviewRequest;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['review.docker.enabled' => true]);
    Queue::fake();
    Http::fake();

    $this->repository = Repository::factory()->create(['slug' => 'shop', 'review_runner' => 'docker']);
    $this->repository->integration->update(['webhook_key' => 'hook-overview', 'webhook_secret' => 'secret']);
    $this->repository->tenant->update(['review_command_accounts' => ['trusted-dev']]);

    /** The host with this diff of pull request 7 and main as the main branch, answering everything else empty. */
    $this->host = function (string $diff, int $status = 200): void {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            '*/pullrequests/7/diff' => Http::response($diff, $status),
            '*/repositories/acme/shop' => Http::response(['mainbranch' => ['name' => 'main']]),
            '*' => Http::response(),
        ]);
    };
});

/**
 * A Bitbucket pull request update, by the given author.
 *
 * @param  array<string, mixed>  $attributes
 */
function deliverPullRequest(array $attributes = [], string $nickname = 'outsider', string $event = 'pullrequest:updated', array $extra = []): TestResponse
{
    $body = json_encode($extra + ['pullrequest' => $attributes + [
        'id' => 7,
        'title' => 'Export to CSV',
        'state' => 'OPEN',
        'draft' => false,
        'updated_on' => '2026-11-19T10:00:00+00:00',
        'author' => ['display_name' => ucfirst($nickname), 'account_id' => "id-{$nickname}", 'nickname' => $nickname],
        'source' => ['branch' => ['name' => 'feature/export'], 'commit' => ['hash' => str_repeat('b', 12)]],
    ], 'repository' => ['full_name' => 'acme/shop']]);

    return test()->call('POST', '/api/webhooks/hook-overview', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_EVENT_KEY' => $event,
        'HTTP_X_HUB_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
    ], $body);
}

it('lists a pull request of a repository that does not review by itself, and starts nothing', function () {
    $this->repository->update(['reviews_enabled' => false]);

    deliverPullRequest()->assertOk();

    Queue::assertNothingPushed();
    expect(OpenPullRequest::query()->sole())
        ->title->toBe('Export to CSV')
        ->author->toBe('Outsider')
        ->author_nickname->toBe('outsider')
        ->branch->toBe('feature/export')
        ->awaiting_approval->toBeFalse();

    // Merged or declined, it is gone from the list.
    deliverPullRequest(['state' => 'MERGED', 'updated_on' => '2026-11-19T10:05:00+00:00'])->assertOk();

    expect(OpenPullRequest::query()->count())->toBe(0);
});

it('keeps a merged or declined pull request under its tab, open again only for news newer than its closing', function () {
    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();
    $tab = fn (string $tab) => livewire(ListPullRequests::class)->set('activeTab', $tab);
    $all = fn (): OpenPullRequest => OpenPullRequest::query()->withoutGlobalScope(OpenPullRequest::OPEN)->where('pull_request_id', 7)->sole();

    deliverPullRequest(['draft' => true])->assertOk();
    deliverPullRequest(['id' => 8, 'title' => 'Ready one'])->assertOk();

    $tab('draft')->assertCanSeeTableRecords([$all()])->assertCanNotSeeTableRecords(OpenPullRequest::query()->where('pull_request_id', 8)->get());
    // The list opens on the active ones, without the drafts.
    livewire(ListPullRequests::class)->assertCanSeeTableRecords(OpenPullRequest::query()->where('pull_request_id', 8)->get())->assertCanNotSeeTableRecords([$all()]);

    deliverPullRequest(['state' => 'DECLINED', 'updated_on' => '2026-11-19T10:05:00+00:00'])->assertOk();

    expect($all()->only(['closed_as', 'awaiting_approval']))->toBe(['closed_as' => 'declined', 'awaiting_approval' => false])
        ->and(collect($all()->history)->last()['text'])->toBe('Declined');
    $tab('all')->assertCanNotSeeTableRecords([$all()]);
    $tab('declined')->assertCanSeeTableRecords([$all()])->assertSee('Declined')
        ->mountTableAction('details', $all())->assertSuccessful();

    expect(view('filament.app.pull-request', PullRequestResource::details($all()))->render())
        ->toContain(e('Nobody\'s turn any more.'))
        ->not->toContain('Whose turn');
    $tab('merged')->assertCanNotSeeTableRecords([$all()]);

    // A delivery from before it was declined, arriving late, leaves it closed.
    deliverPullRequest(['updated_on' => '2026-11-19T10:01:00+00:00'])->assertOk();

    expect($all()->closed_as)->toBe('declined');

    // Opened again since: listed as open.
    deliverPullRequest(['updated_on' => '2026-11-19T11:00:00+00:00'])->assertOk();

    expect($all()->only(['closed_as', 'closed_at']))->toBe(['closed_as' => null, 'closed_at' => null]);
    $tab('all')->assertCanSeeTableRecords([$all()]);

    // Merged is for good, whatever comes after.
    deliverPullRequest(['state' => 'MERGED', 'updated_on' => '2026-11-19T12:00:00+00:00'])->assertOk();
    deliverPullRequest(['updated_on' => '2026-11-19T13:00:00+00:00'])->assertOk();

    expect($all()->closed_as)->toBe('merged');
    // Nothing to review: its branch may be another pull request's by now.
    $tab('merged')->assertCanSeeTableRecords([$all()])->assertTableActionHidden('start', $all());

    // Gone once it has been closed long enough.
    $this->travel(OpenPullRequest::CLOSED_DAYS + 1)->days();
    $this->artisan('model:prune', ['--model' => [OpenPullRequest::class]])->assertSuccessful();

    expect(OpenPullRequest::query()->withoutGlobalScope(OpenPullRequest::OPEN)->pluck('pull_request_id')->all())->toBe([8]);
});

it('lists the pull requests with the security updates and rules without reviewing them while they change only composer files, and reviews them when a person asks', function (string $branch) {
    $source = ['branch' => ['name' => config($branch)], 'commit' => ['hash' => str_repeat('c', 12)]];
    $diff = "diff --git a/composer.json b/composer.json\n+  \"policy\": {}\ndiff --git a/composer.lock b/composer.lock\n-old\n+new\n";
    ($this->host)($diff);

    deliverPullRequest(['source' => $source, 'destination' => ['branch' => ['name' => 'main']]])->assertOk();

    Queue::assertNothingPushed();
    expect(OpenPullRequest::query()->sole())->branch->toBe(config($branch))->awaiting_approval->toBeFalse();

    app(ReviewRequest::class)->start($this->repository, config($branch), true);

    Queue::assertPushed(RunContainerReview::class);
})->with(['security updates' => 'review.security_updates.branch', 'security rules' => 'review.security_rules.branch']);

it('reviews the pull request with the security updates by itself once it changes more than composer files, its diff cannot be read, or it is not one this application opens', function (int $status, string $diff, string $destination) {
    $source = ['branch' => ['name' => config('review.security_updates.branch')], 'commit' => ['hash' => str_repeat('c', 12)]];
    ($this->host)($diff, $status);

    deliverPullRequest(['source' => $source, 'destination' => ['branch' => ['name' => $destination]]], 'trusted-dev')->assertOk();

    Queue::assertPushed(RunContainerReview::class);
})->with([
    'another file' => [200, "diff --git a/composer.lock b/composer.lock\n+new\ndiff --git a/app/Foo.php b/app/Foo.php\n+<?php\n", 'main'],
    'a composer.json elsewhere' => [200, "diff --git a/packages/x/composer.json b/packages/x/composer.json\n+{}\n", 'main'],
    'a file whose header git quotes' => [200, "diff --git a/composer.json b/composer.json\n+{}\ndiff --git \"a/app/caf\\303\\251.php\" \"b/app/caf\\303\\251.php\"\n+<?php\n", 'main'],
    'a lock file moved into the root' => [200, "diff --git a/tools/composer.lock b/composer.lock\nsimilarity index 100%\nrename from tools/composer.lock\nrename to composer.lock\n", 'main'],
    'no diff' => [403, '', 'main'],
    'to a branch other than the main branch' => [200, "diff --git a/composer.lock b/composer.lock\n+new\n", 'release/1.x'],
]);

it('reviews only the trusted accounts\' pull requests by themselves where only theirs are, and lets the others wait', function () {
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);

    deliverPullRequest()->assertOk();

    Queue::assertNothingPushed();
    expect(OpenPullRequest::query()->sole()->awaiting_approval)->toBeTrue();
    // Shown on the pull request as waiting, leading to the overview.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/statuses/build')
        && $request['state'] === 'INPROGRESS'
        && str_contains((string) $request['url'], '/pull-requests')
        && str_contains((string) $request['description'], 'Waiting'));

    // Matched by nickname whatever its case.
    deliverPullRequest(['id' => 8, 'source' => ['branch' => ['name' => 'feature/import'], 'commit' => ['hash' => str_repeat('c', 12)]]], 'Trusted-Dev')->assertOk();

    Queue::assertPushed(RunContainerReview::class, fn (RunContainerReview $job): bool => $job->branch === 'feature/import');
});

it('starts a waiting pull request\'s review from the overview', function () {
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);
    deliverPullRequest()->assertOk();

    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    $record = OpenPullRequest::query()->sole();

    livewire(ListPullRequests::class)
        ->assertCanSeeTableRecords([$record])
        ->assertSee('Waiting for approval')
        ->callTableAction('start', $record)
        ->assertNotified('The review is started');

    Queue::assertPushed(RunContainerReview::class, fn (RunContainerReview $job): bool => $job->branch === 'feature/export');
    expect($record->refresh()->awaiting_approval)->toBeFalse();
});

it('starts the review from a pull request\'s details as well', function () {
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);
    deliverPullRequest()->assertOk();

    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    $record = OpenPullRequest::query()->sole();

    livewire(ListPullRequests::class)
        ->callAction([TestAction::make('details')->table($record), TestAction::make('startFromDetails')])
        ->assertNotified('The review is started');

    Queue::assertPushed(RunContainerReview::class, fn (RunContainerReview $job): bool => $job->branch === 'feature/export');

    // Queued, as the runner records it once it finds the pull request: the details
    // open that review instead of starting another.
    $run = ReviewRun::query()->forceCreate([
        'tenant_id' => $this->repository->tenant_id, 'repository_id' => $this->repository->id, 'workspace' => $this->repository->workspace, 'slug' => $this->repository->slug,
        'branch' => 'feature/export', 'pull_request_id' => $record->pull_request_id, 'commit' => str_repeat('a', 40), 'status' => ReviewRun::STATUS_QUEUED, 'started_at' => now(),
    ]);

    livewire(ListPullRequests::class)
        ->assertActionHidden([TestAction::make('details')->table($record), TestAction::make('startFromDetails')])
        ->assertActionVisible([TestAction::make('details')->table($record), TestAction::make('openReviewFromDetails')])
        ->assertActionHasUrl([TestAction::make('details')->table($record), TestAction::make('openReviewFromDetails')], ReviewRunResource::getUrl('view', ['record' => $run]))
        ->assertTableActionHidden('start', $record)
        ->assertTableActionVisible('openReview', $record);
});

it('lists only the open tenant\'s pull requests', function () {
    $other = Repository::factory()->create(['slug' => 'elsewhere']);
    OpenPullRequest::query()->create(['repository_id' => $other->id, 'pull_request_id' => 1]);
    deliverPullRequest()->assertOk();

    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    livewire(ListPullRequests::class)
        ->assertCanSeeTableRecords(OpenPullRequest::query()->where('repository_id', $this->repository->id)->get())
        ->assertCanNotSeeTableRecords(OpenPullRequest::query()->where('repository_id', $other->id)->get());
});

it('counts a pull request\'s reviews and adds up what they cost', function () {
    deliverPullRequest()->assertOk();
    $run = fn (string $status, ?string $cost, int $pullRequest = 7): ReviewRun => ReviewRun::query()->create([
        'tenant_id' => $this->repository->tenant_id, 'repository_id' => $this->repository->id, 'workspace' => 'acme', 'slug' => 'shop',
        'branch' => 'feature/export', 'pull_request_id' => $pullRequest, 'commit' => str_repeat('b', 40),
        'runner' => 'docker', 'status' => $status, 'started_at' => now(), 'cost' => $cost,
    ]);
    $run(ReviewRun::STATUS_FINISHED, '0.40');
    $run(ReviewRun::STATUS_FAILED, '0.35');
    $run(ReviewRun::STATUS_SKIPPED, null);
    $run(ReviewRun::STATUS_FINISHED, '9.00', pullRequest: 8);

    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    $record = OpenPullRequest::query()->sole();

    livewire(ListPullRequests::class)
        ->assertTableColumnStateSet('reviews_count', 2, $record)
        ->assertTableColumnFormattedStateSet('reviews_cost', Currency::show(0.75), $record);
});

it('never lets a Bitbucket fork\'s pull request wait, which cannot be reviewed from its branch', function () {
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);

    deliverPullRequest([
        'source' => ['branch' => ['name' => 'main'], 'commit' => ['hash' => str_repeat('d', 12)], 'repository' => ['full_name' => 'someone/shop']],
        'destination' => ['branch' => ['name' => 'main'], 'repository' => ['full_name' => 'acme/shop']],
    ])->assertOk();

    Queue::assertNothingPushed();
    expect(OpenPullRequest::query()->sole())->from_fork->toBeTrue()->awaiting_approval->toBeFalse();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/statuses/build'));

    $user = User::factory()->create();
    $user->tenants()->attach($this->repository->tenant);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    // Its branch is the fork's main: reviewing "main" here would review this repository's.
    livewire(ListPullRequests::class)->assertTableActionHidden('start', OpenPullRequest::query()->sole());
});

it('starts a review by comment only for a trusted account where only theirs are reviewed', function () {
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);
    $comment = fn (int $id, string $nickname): TestResponse => deliverPullRequest([], 'outsider', 'pullrequest:comment_created', [
        'comment' => ['id' => $id, 'content' => ['raw' => '/review'], 'user' => ['display_name' => ucfirst($nickname), 'account_id' => "id-{$nickname}", 'nickname' => $nickname]],
    ]);

    // Anyone may comment /review on this team, but not here.
    $comment(1, 'outsider')->assertOk();

    Queue::assertNothingPushed();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/comments') && str_contains((string) json_encode($request->data()), 'only the accounts this team trusts'));

    $comment(2, 'trusted-dev')->assertOk();

    Queue::assertPushed(RunContainerReview::class, fn (RunContainerReview $job): bool => $job->branch === 'feature/export');
});

it('answers a question only from a trusted account where only theirs are reviewed', function () {
    Connection::factory()->anthropic()->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->update(['reviews_from' => ReviewsFrom::Trusted]);
    $this->repository->tenant->update(['review_forks' => true]);
    $ask = fn (int $id, string $nickname): TestResponse => deliverPullRequest([], 'outsider', 'pullrequest:comment_created', [
        'comment' => ['id' => $id, 'content' => ['raw' => '@review why is this a problem?'], 'user' => ['display_name' => ucfirst($nickname), 'account_id' => "id-{$nickname}", 'nickname' => $nickname]],
    ]);

    $ask(1, 'outsider')->assertOk();

    Queue::assertNotPushed(AnswerReviewQuestion::class);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/comments') && str_contains((string) json_encode($request->data()), 'only the accounts this team trusts ask the reviewer'));

    $ask(2, 'trusted-dev')->assertOk();

    Queue::assertPushed(AnswerReviewQuestion::class, 1);
});

it('adds a repository its webhook tells of for the first time when the connection is set to, reviewing nothing by itself', function () {
    $this->repository->update(['slug' => 'elsewhere']);

    // Not set: the delivery for a repository that is not here is let go.
    deliverPullRequest()->assertOk();

    expect(Repository::query()->where('slug', 'shop')->exists())->toBeFalse();

    $this->repository->integration->update(['settings' => ['workspace' => 'acme', 'add_repositories' => true]]);

    deliverPullRequest()->assertOk();

    $added = Repository::query()->where('slug', 'shop')->sole();

    Queue::assertNothingPushed();
    expect($added->only(['tenant_id', 'connection_id', 'workspace', 'reviews_enabled']))
        ->toBe(['tenant_id' => $this->repository->tenant_id, 'connection_id' => $this->repository->connection_id, 'workspace' => 'acme', 'reviews_enabled' => false])
        ->and(OpenPullRequest::query()->sole()->repository_id)->toBe($added->id);

    // A payload that writes the owner otherwise is the same repository.
    deliverPullRequest([], 'outsider', 'pullrequest:updated', ['repository' => ['full_name' => 'ACME/Shop']])->assertOk();

    expect(Repository::query()->where('slug', 'shop')->count())->toBe(1);

    // One removed here stays removed, also when it was removed from another connection to the host.
    $added->forceFill(['connection_id' => Connection::factory()->create(['tenant_id' => $this->repository->tenant_id])->id])->save();
    $added->delete();
    OpenPullRequest::query()->delete();

    deliverPullRequest()->assertOk();

    expect(Repository::query()->where('slug', 'shop')->exists())->toBeFalse()
        ->and(OpenPullRequest::query()->count())->toBe(0);
});

it('reviews a repository its webhook adds when the connection is set to', function () {
    $this->repository->update(['slug' => 'elsewhere']);
    $this->repository->integration->update(['settings' => ['workspace' => 'acme', 'add_repositories' => true, 'review_added_repositories' => true]]);

    deliverPullRequest([], 'trusted-dev')->assertOk();

    expect(Repository::query()->where('slug', 'shop')->sole()->reviews_enabled)->toBeTrue();
    Queue::assertPushed(RunContainerReview::class, fn (RunContainerReview $job): bool => $job->branch === 'feature/export');
});

it('fetches a repository\'s open pull requests from its host without reviewing them, and lists them under that repository', function () {
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 3]);
    // Listed here, but the host refuses to say what became of it: it stays.
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 4]);
    $pullRequest = fn (int $id, string $state): array => [
        'id' => $id, 'title' => "Change {$id}", 'state' => $state, 'updated_on' => '2026-11-19T10:00:00+00:00',
        'author' => ['display_name' => 'Sam', 'nickname' => 'sam'], 'source' => ['branch' => ['name' => "feature/{$id}"], 'commit' => ['hash' => str_repeat('b', 12)]],
    ];

    // In place of the catch-all fake every test here starts with.
    Http::swap(new HttpFactory);
    Http::fake([
        // The list leaves out who reviewed; each is read whole.
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => [['id' => 7], ['id' => 8]]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/7' => Http::response($pullRequest(7, 'OPEN') + ['participants' => [['role' => 'REVIEWER', 'approved' => true, 'state' => 'approved', 'user' => ['display_name' => 'Alex', 'nickname' => 'alex', 'account_id' => 'id-alex']]]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/8' => Http::response($pullRequest(8, 'OPEN')),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/4' => Http::response([], 404),
        // Listed here, but merged since.
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/3' => Http::response($pullRequest(3, 'MERGED')),
        '*' => Http::response([]),
    ]);

    $this->actingAs($user = User::factory()->create());
    $user->tenants()->attach($this->repository->tenant);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    livewire(ManageRepositories::class)
        ->callTableAction('fetchPullRequests', $this->repository)
        ->assertNotified(Notification::make()->title('2 open pull requests')->body('1 no longer open left the list. No review was started.')->success())
        ->assertTableColumnStateSet('open_pull_requests_count', 3, $this->repository);

    Queue::assertNothingPushed();
    expect(OpenPullRequest::query()->orderBy('pull_request_id')->pluck('title', 'pull_request_id')->all())->toBe([4 => null, 7 => 'Change 7', 8 => 'Change 8'])
        ->and(collect(OpenPullRequest::query()->where('pull_request_id', 7)->sole()->reviewers)->pluck('state')->all())->toBe(['approved'])
        // Each is asked whether it merges, too.
        ->and(OpenPullRequest::query()->where('pull_request_id', 7)->sole()->merge_conflicts)->toBeFalse();

    // The list narrows to one repository.
    $other = OpenPullRequest::query()->create(['repository_id' => Repository::factory()->create(['tenant_id' => $this->repository->tenant_id])->id, 'pull_request_id' => 1]);

    livewire(ListPullRequests::class)
        ->filterTable('repository_id', $this->repository->id)
        ->assertCanSeeTableRecords(OpenPullRequest::query()->where('repository_id', $this->repository->id)->get())
        ->assertCanNotSeeTableRecords([$other]);
});

it('takes a merge that comes after a declining, with the reopening between them late or missing', function () {
    $all = fn (): OpenPullRequest => OpenPullRequest::query()->withoutGlobalScope(OpenPullRequest::OPEN)->where('pull_request_id', 7)->sole();
    deliverPullRequest()->assertOk();

    deliverPullRequest(['state' => 'DECLINED', 'updated_on' => '2026-11-19T11:00:00+00:00'])->assertOk();
    deliverPullRequest(['state' => 'MERGED', 'updated_on' => '2026-11-19T13:00:00+00:00'])->assertOk();

    expect($all()->closed_as)->toBe('merged');

    // The reopening between them arrives now, and a repeat of the declining after it.
    deliverPullRequest(['updated_on' => '2026-11-19T12:00:00+00:00'])->assertOk();
    deliverPullRequest(['state' => 'DECLINED', 'updated_on' => '2026-11-19T11:00:00+00:00'])->assertOk();

    expect($all()->closed_as)->toBe('merged')
        ->and(collect($all()->history)->pluck('kind')->filter(fn (string $kind): bool => in_array($kind, ['merged', 'declined', 'reopened'], true))->values()->all())->toBe(['declined', 'merged']);
});

it('leaves an open pull request open for a declining from before its newest news', function () {
    deliverPullRequest(['updated_on' => '2026-11-19T12:00:00+00:00'])->assertOk();
    deliverPullRequest(['state' => 'DECLINED', 'updated_on' => '2026-11-19T11:00:00+00:00'])->assertOk();

    expect(OpenPullRequest::query()->sole()->closed_as)->toBeNull();
});
