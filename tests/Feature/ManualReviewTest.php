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
use App\Services\ReviewLock;
use Illuminate\Http\Client\Request;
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

it('opens a review by hand for an admin, hands over what the review reads, and holds the pull request', function () {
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

    expect($run->only(['status', 'runner', 'commit', 'pull_request_id']))->toBe(['status' => ReviewRun::STATUS_RUNNING, 'runner' => ManualReviews::RUNNER, 'commit' => $this->sha, 'pull_request_id' => 570])
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBe((string) $run->build_number);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/commit/{$this->sha}/statuses/build") && $request['description'] === ManualReviews::REVIEWING);
});

it('opens a review by hand only for the admins, unless the tenant lets more people', function () {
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

it('files the report sent back as the pull request\'s review, and lets the pull request go', function () {
    $run = ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['result' => 'FAILED', 'summary' => 'One thing to look at.', 'findings' => [$this->finding]], 'cost' => 0.42, 'seconds' => 300])
        ->assertOk()
        ->assertStructuredContentPath('filed', true);

    $run->refresh();

    expect($run->status)->toBe(ReviewRun::STATUS_FINISHED)
        ->and($run->findings[0]['title'])->toBe('Export shows other companies\' invoices')
        ->and((float) $run->cost)->toBe(0.42)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();

    // Sent: it cannot be sent a second time.
    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['summary' => 'Again.', 'findings' => []]])->assertHasErrors();
});

it('takes the report only from who opened it, and only for the commit it was opened for', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();
    $otherAdmin = User::factory()->create();
    $this->repository->tenant->users()->attach($otherAdmin, ['role' => 'admin']);
    $report = ['summary' => 'Fine.', 'findings' => []];

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => $report], $otherAdmin)->assertHasErrors();
    ($this->submit)($run->uuid, ['commit' => str_repeat('b', 40), 'report' => $report])->assertHasErrors(['a report on']);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_RUNNING);
});

it('frees the pull request when the review by hand is given up', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    ($this->submit)($run->uuid, ['abandon' => 'The checkout would not build.'])->assertOk()->assertStructuredContentPath('abandoned', true);

    expect($run->refresh()->status)->toBe(ReviewRun::STATUS_FAILED)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();
});

it('lets a review by hand go once it was held for too long', function () {
    ($this->start)()->assertOk();
    $run = ReviewRun::query()->sole();

    $this->travel(ManualReviews::HOLD_SECONDS + 60)->seconds();

    ($this->submit)($run->uuid, ['commit' => $this->sha, 'report' => ['summary' => 'Late.', 'findings' => []]])->assertHasErrors(['held for longer than']);
});

it('opens nothing when the head was reviewed already and nobody commented since', function () {
    ($this->start)()->assertOk();
    ($this->submit)(ReviewRun::query()->sole()->uuid, ['commit' => $this->sha, 'report' => ['summary' => 'Fine.', 'findings' => []]])->assertOk();

    ($this->start)()->assertHasErrors(['nothing to review now']);

    expect(ReviewRun::query()->where('status', ReviewRun::STATUS_RUNNING)->count())->toBe(0)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();
});
