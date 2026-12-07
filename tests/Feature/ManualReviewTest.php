<?php

use App\Enums\ManualReviewAccess;
use App\Mcp\Servers\AgentServer;
use App\Mcp\Tools\StartManualReviewTool;
use App\Mcp\Tools\SubmitManualReviewRunTool;
use App\Models\OpenPullRequest;
use App\Models\PersonalConnection;
use App\Models\Repository;
use App\Models\ReviewInstruction;
use App\Models\ReviewRun;
use App\Models\User;
use App\Runners\Local\ManualReviews;
use App\Services\PullRequestTracking;
use App\Services\ReviewLock;
use App\Services\ReviewRequest;
use App\Services\ReviewStops;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['review.container.work_directory' => storage_path('framework/testing/review-work')]);
    Queue::fake();

    $this->sha = str_repeat('a', 40);
    $this->repository = Repository::factory()->create(['slug' => 'shop']);
    $this->admin = User::factory()->create(['name' => 'Robin Reviewer']);
    $this->repository->tenant->users()->attach($this->admin, ['role' => 'admin']);
    $this->member = User::factory()->create();
    $this->repository->tenant->users()->attach($this->member, ['role' => 'member']);

    ReviewInstruction::query()->create(['key' => 'method', 'title' => 'Method', 'position' => 10, 'body' => 'Review carefully.']);
    $this->fakeTicket("# SHOP-12\n\nThe export has to be per company.");
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 570])->forceFill(['branch' => 'feature/export'])->save();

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
        'api.bitbucket.org/*' => Http::response([]),
    ]);

    $this->start = fn (?User $user = null) => AgentServer::actingAs($user ?? $this->admin)
        ->tool(StartManualReviewTool::class, ['repository' => 'acme/shop', 'pull_request_id' => 570]);

    $this->submit = fn (string $run, array $arguments, ?User $user = null) => AgentServer::actingAs($user ?? $this->admin)
        ->tool(SubmitManualReviewRunTool::class, ['repository' => 'acme/shop', 'run' => $run] + $arguments);

    $this->finding = ['id' => 'F1', 'severity' => 'MEDIUM', 'status' => 'new', 'confidence' => 9, 'path' => 'app/Export.php', 'line' => 12, 'title' => 'Export shows other companies\' invoices', 'details' => 'Every invoice is exported.'];
});

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/review-work')));

it('starts a review by hand for an admin, hands over what the review reads, says so on the pull request, and holds nothing', function () {
    ($this->start)()
        ->assertOk()
        ->assertStructuredContentPaths([
            'repository' => 'acme/shop',
            'pull_request_id' => 570,
            'branch' => 'feature/export',
            'commit' => $this->sha,
            'destination_branch' => 'main',
            'report_schema.title' => 'ai-review.json',
        ])
        ->assertSee(['review-context.json', 'review-ticket.md', '.review-instructions/method.md', 'submit-manual-review-run', 'OpenCodeReview is not part of this review']);

    $run = ReviewRun::query()->sole();

    expect($run->only(['status', 'runner', 'commit', 'pull_request_id']))->toBe(['status' => ReviewRun::STATUS_QUEUED, 'runner' => ManualReviews::RUNNER, 'commit' => $this->sha, 'pull_request_id' => 570])
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/commit/{$this->sha}/statuses/build")
        && $request['state'] === 'INPROGRESS' && $request['description'] === 'Review by hand started by Robin Reviewer');
});

it('starts a review by hand only for the admins, unless the tenant lets more people', function () {
    ($this->start)($this->member)->assertHasErrors(['only an admin may review a pull request by hand']);

    expect(ReviewRun::query()->count())->toBe(0);

    $this->repository->tenant->update(['manual_review' => ManualReviewAccess::Members]);

    ($this->start)($this->member)->assertOk();
});

it('lets who works on the repository review by hand, where the tenant says so', function () {
    $this->repository->tenant->update(['manual_review' => ManualReviewAccess::Contributors]);

    ($this->start)($this->member)->assertHasErrors(['or someone who works on acme/shop']);

    PersonalConnection::query()->create(['user_id' => $this->member->id, 'host' => 'bitbucket', 'account_id' => '{robin}', 'access_token' => 'token']);
    OpenPullRequest::query()->where('pull_request_id', 570)->sole()->forceFill(['author_id' => '{robin}'])->save();

    ($this->start)($this->member->fresh())->assertOk();
});

it('does not count an account a profile merely lists as working on the repository', function () {
    $this->repository->tenant->update(['manual_review' => ManualReviewAccess::Contributors]);
    $this->member->forceFill(['source_accounts' => ['{robin}']])->save();
    OpenPullRequest::query()->where('pull_request_id', 570)->sole()->forceFill(['author_id' => '{robin}'])->save();

    ($this->start)($this->member->fresh())->assertHasErrors(['under an account they connected']);
});

it('files the report sent back as the pull request\'s review, once', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'FAILED', 'summary' => 'One thing to look at.', 'findings' => [$this->finding]], 'seconds' => 300])
        ->assertOk()
        ->assertStructuredContentPath('filed', true);

    $run->refresh();

    expect($run->status)->toBe(ReviewRun::STATUS_FINISHED)
        ->and($run->findings[0]['title'])->toBe('Export shows other companies\' invoices')
        // Spent on the reviewer's own account: nothing of the team's budget.
        ->and($run->cost)->toBeNull()
        ->and($run->duration_seconds)->toBe(300)
        ->and($run->modules)->toMatchArray(['ocr' => false, 'scan' => false, 'floor_guard' => false])
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Again.', 'findings' => []]])->assertHasErrors(['is finished']);
});

it('says on the pull request when a review by hand was not sent back, and still files it when it comes', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    $this->travel(50)->minutes();
    expect(app(ManualReviews::class)->expire())->toBe(0);

    $this->travel(11)->minutes();
    $this->artisan('review:hand-on-local')->assertSuccessful();

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_TIMEOUT);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/commit/{$this->sha}/statuses/build")
        && $request['state'] === 'STOPPED' && $request['description'] === 'The review by hand was not sent back');

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Late, but fine.', 'findings' => []]])->assertOk();

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_FINISHED);
});

it('files no report on a commit other than the one it was started for, or once the pull request moved on', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();
    $report = ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []];

    ($this->submit)($run->uuid, ['commit' => str_repeat('b', 40), 'report' => $report])->assertHasErrors(['a report on']);

    $run->forceFill(['commit' => str_repeat('c', 40)])->save();

    ($this->submit)($run->uuid, ['commit' => str_repeat('c', 40), 'report' => $report])->assertHasErrors(['moved on to']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_QUEUED);
});

it('files no report of a review by hand someone stopped', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    app(ReviewStops::class)->stop($run, 'Alex Author');

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]])->assertHasErrors(['is stopped']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_STOPPED);
});

it('files no report while another review of the pull request runs, and leaves nothing waiting in its name', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();
    ReviewLock::acquire($this->repository, 'feature/export', '1');
    Cache::put("review-container-run:{$this->repository->id}:1", true, 600);

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]])->assertHasErrors(['another review of this pull request is running']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_SKIPPED)
        ->and(ReviewRun::query()->where('status', ReviewRun::STATUS_PENDING)->count())->toBe(0)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBe('1');
});

it('starts nothing when the head was reviewed already and nobody commented since', function () {
    ($this->start)()->assertOk();
    ($this->submit)(ReviewRun::query()->sole()->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]])->assertOk();

    ($this->start)()->assertHasErrors(['nothing to review on #570 now']);

    expect(ReviewRun::query()->count())->toBe(1);
});

it('refuses a report the filing would read as a clean review, and takes a corrected one', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'FAILED', 'summary' => 'One thing to look at.']])->assertHasErrors(['report.findings is there']);
    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'FAILED', 'summary' => 'One.', 'findings' => [['title' => 'No id']]]])->assertHasErrors(['report.findings[0].id is there']);
    // A note for a person that is no list would be dropped, and the review approve.
    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => [], 'manual_review' => 'Check the export by hand.']])->assertHasErrors(['report.manual_review is a array']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_QUEUED);

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'FAILED', 'summary' => 'One.', 'findings' => [$this->finding]]])->assertOk();
});

it('starts nothing when the pull request asked for is not the one the host has open from its branch', function () {
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 571])->forceFill(['branch' => 'feature/export'])->save();

    AgentServer::actingAs($this->admin)
        ->tool(StartManualReviewTool::class, ['repository' => 'acme/shop', 'pull_request_id' => 571])
        ->assertHasErrors(['is #570, not #571']);

    expect(ReviewRun::query()->count())->toBe(0);
});

it('hands over the instructions that ship where the server has none', function () {
    ReviewInstruction::query()->delete();

    $files = app(ManualReviews::class)->start($this->admin, $this->repository, 570, null)['files'];

    expect($files)->toHaveKey('.review-instructions/method.md')
        ->and(json_decode($files['review-context.json'], true)['instructions']['source'])->toBe('bundled');
});

it('takes no report from someone the tenant no longer lets review by hand', function () {
    $this->repository->tenant->update(['manual_review' => ManualReviewAccess::Members]);
    ($this->start)($this->member)->assertOk();
    $run = ReviewRun::query()->sole();

    $this->repository->tenant->update(['manual_review' => ManualReviewAccess::Admins]);

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]], $this->member)->assertHasErrors(['only an admin may']);
});

it('refuses a duration no review takes', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []], 'seconds' => 10_000_000_000])->assertHasErrors();

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_QUEUED);
});

it('takes the report only from who started the review', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();
    $otherAdmin = User::factory()->create();
    $this->repository->tenant->users()->attach($otherAdmin, ['role' => 'admin']);

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]], $otherAdmin)->assertHasErrors(['started by someone else']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_QUEUED);
});

it('files no report once what decides the review changed since it was handed out', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ReviewInstruction::query()->where('key', 'method')->update(['body' => 'Review the export against the ticket.']);

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'PASSED', 'summary' => 'Fine.', 'findings' => []]])->assertHasErrors(['changed since this review started']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_SKIPPED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();
});

it('does not count a review by hand that waits for its report as a review of the commit', function () {
    ($this->start)()->assertOk();

    $requests = new class(app(PullRequestTracking::class)) extends ReviewRequest
    {
        public function reviews(Repository $repository, string $commit): bool
        {
            return $this->isReviewing($repository, 570, $commit);
        }
    };

    expect($requests->reviews($this->repository, $this->sha))->toBeFalse();

    ReviewRun::query()->update(['status' => ReviewRun::STATUS_RUNNING]);

    expect($requests->reviews($this->repository, $this->sha))->toBeTrue();
});
