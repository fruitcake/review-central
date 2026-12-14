<?php

use App\Enums\FindingVerdictKind;
use App\Filament\App\Resources\ReviewRuns\Pages\ViewReviewRun;
use App\Jobs\AnswerReviewQuestion;
use App\Jobs\ApplySettledFindings;
use App\Models\Connection;
use App\Models\FindingVerdict;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewQuestion;
use App\Models\ReviewRun;
use App\Models\User;
use App\Services\FindingFeedback;
use App\Services\ReviewLock;
use App\Services\ReviewPublisher;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['review.docker.enabled' => true]);
    Queue::fake();
    // The pull request as the host has it: open, at the commit reviewed.
    $this->pullRequest = ['id' => 570, 'state' => 'OPEN', 'source' => ['branch' => ['name' => 'feature/export'], 'commit' => ['hash' => str_repeat('a', 40)]]];
    Http::fake([
        'api.bitbucket.org/2.0/repositories/*/pullrequests/570' => fn () => $this->pullRequest === null ? Http::response([], 503) : Http::response($this->pullRequest === [] ? null : $this->pullRequest),
        '*' => Http::response([]),
    ]);

    $this->repository = Repository::factory()->create(['slug' => 'shop']);
    Connection::factory()->anthropic('sk-ant-one')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->member = User::factory()->create(['name' => 'Sam Sample']);
    $this->member->tenants()->attach($this->repository->tenant);
    $this->colleague = User::factory()->create();
    $this->colleague->tenants()->attach($this->repository->tenant);

    $this->run = makeRun($this->repository, [
        ['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Unescaped CSV cell'],
        ['id' => 'F2', 'severity' => 'MEDIUM', 'status' => 'open', 'title' => 'Wrong delimiter'],
        ['id' => 'F3', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'No limit on the export'],
        ['id' => 'F4', 'severity' => 'HIGH', 'status' => 'fixed', 'title' => 'Export without a tenant'],
    ]);

    // What the review is published with, here: the publisher itself is tested on its own.
    $this->published = collect();
    $this->mock(ReviewPublisher::class)->shouldReceive('publish')->andReturnUsing(function (Repository $repository, ReviewRun $run, string $mode, bool $tasks, string $failOn): array {
        $this->published->push(['findings' => array_column($run->findings, 'status', 'id'), 'result' => $run->result, 'mode' => $mode, 'fail_on' => $failOn, 'notes' => func_get_arg(5)]);

        return ['published' => true];
    });
});

/**
 * @param  list<array<string, mixed>>  $findings
 */
function makeRun(Repository $repository, array $findings, array $more = []): ReviewRun
{
    return ReviewRun::query()->create([
        'tenant_id' => $repository->tenant_id, 'repository_id' => $repository->id, 'workspace' => 'acme', 'slug' => 'shop',
        'branch' => 'feature/export', 'commit' => str_repeat('a', 40), 'pull_request_id' => 570, 'status' => ReviewRun::STATUS_FINISHED,
        'result' => 'FAILED', 'fail_on' => 'medium', 'started_at' => now(), 'finished_at' => now(), 'findings' => $findings, ...$more,
    ]);
}

function verdict(ReviewRun $run, User $user, string $finding, FindingVerdictKind $verdict): void
{
    FindingVerdict::query()->create(['review_run_id' => $run->id, 'user_id' => $user->id, 'finding_id' => $finding, 'verdict' => $verdict]);
}

/**
 * @param  list<string>|null  $agreed  the findings the reviewer agreed to leave; none: ask it
 */
function applySettled(ReviewRun $run, ?array $agreed = null, ?string $asked = null): ApplySettledFindings
{
    $job = (new ApplySettledFindings($run->id, $agreed, $agreed === null ? null : ($asked ?? now()->addSecond()->toIso8601String())))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

it('has the reviewer check what the team dismissed, and settles only what it agrees to leave, as the next review would', function () {
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);
    // Wrong outweighs left on purpose.
    verdict($this->run, $this->colleague, 'F1', FindingVerdictKind::NotAProblem);
    verdict($this->run, $this->member, 'F2', FindingVerdictKind::NotAProblem);
    // One someone in the team judged valid stays.
    verdict($this->run, $this->member, 'F3', FindingVerdictKind::NotAProblem);
    verdict($this->run, $this->colleague, 'F3', FindingVerdictKind::Valid);
    // A settled finding is not settled again.
    verdict($this->run, $this->member, 'F4', FindingVerdictKind::Wrong);
    $this->travel(1)->second();

    applySettled($this->run);

    // Nothing settled yet: first the reviewer checks.
    expect($this->published)->toBeEmpty()
        ->and(ReviewQuestion::query()->sole()->only(['review_run_id', 'recheck', 'comment_id']))->toBe(['review_run_id' => $this->run->id, 'recheck' => ['F1', 'F2'], 'comment_id' => null]);
    Queue::assertPushed(AnswerReviewQuestion::class, 1);

    // A verdict on another finding asks nothing twice.
    applySettled($this->run);

    expect(ReviewQuestion::query()->count())->toBe(1);

    // It agreed to leave F1, not F2.
    applySettled($this->run, ['F1']);

    expect($this->published->sole())->toBe([
        'findings' => ['F1' => 'false_positive', 'F2' => 'open', 'F3' => 'new', 'F4' => 'fixed'],
        'result' => 'FAILED',
        'mode' => 'both',
        'fail_on' => 'medium',
        // The points for a person as the review recorded them, not as the description now says.
        'notes' => ['manual_review' => []],
    ]);

    // With F3 dismissed by everyone who judged it, that one is checked, and F2 again only after a new verdict on it.
    FindingVerdict::query()->where('finding_id', 'F3')->where('user_id', $this->colleague->id)->delete();
    $this->travel(1)->minute();
    FindingVerdict::query()->where('finding_id', 'F2')->first()->forceFill(['reason' => 'intended'])->touch();

    applySettled($this->run);

    expect(ReviewQuestion::query()->latest('id')->first()->recheck)->toBe(['F2', 'F3']);

    applySettled($this->run, ['F2', 'F3']);

    expect($this->published->last()['findings'])->toMatchArray(['F2' => 'acknowledged', 'F3' => 'acknowledged'])
        ->and($this->run->refresh()->result)->toBe('PASSED');
});

it('checks a finding again when one of its dismissals is taken back, as what is left is not what the reviewer was asked about', function () {
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);
    verdict($this->run, $this->colleague, 'F1', FindingVerdictKind::NotAProblem);
    $this->travel(1)->second();
    applySettled($this->run);
    $this->travel(1)->second();

    app(FindingFeedback::class)->give($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);
    applySettled($this->run);

    expect(ReviewQuestion::query()->pluck('recheck')->all())->toBe([['F1'], ['F1']]);
});

it('settles nothing the team changed its verdict on while the reviewer checked, and has that checked again', function () {
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::NotAProblem);
    $asked = now()->toIso8601String();
    $this->travel(5)->seconds();
    FindingVerdict::query()->where('finding_id', 'F1')->update(['verdict' => FindingVerdictKind::Wrong, 'updated_at' => now()]);

    applySettled($this->run, ['F1'], $asked);

    expect($this->published)->toBeEmpty()
        ->and($this->run->refresh()->findings[0]['status'])->toBe('new');
    Queue::assertPushed(ApplySettledFindings::class, fn (ApplySettledFindings $job): bool => $job->runId === $this->run->id && $job->agreed === null);
});

it('settles nothing on a review that is no longer the newest, a trial, of a removed repository or a closed pull request, or one nobody dismissed anything of', function (string $case) {
    verdict($this->run, $this->member, 'F1', $case === 'valid' ? FindingVerdictKind::Valid : FindingVerdictKind::Wrong);

    match ($case) {
        'newer' => makeRun($this->repository, [], ['commit' => str_repeat('b', 40), 'started_at' => now()->addMinute()]),
        'trial' => $this->run->forceFill(['custom' => true])->save(),
        'removed' => $this->repository->delete(),
        'merged' => $this->pullRequest['state'] = 'MERGED',
        // Pushed to: the next review checks the code as it is.
        'pushed' => $this->pullRequest['source']['commit']['hash'] = str_repeat('b', 40),
        default => null,
    };

    applySettled($this->run);
    applySettled($this->run, ['F1']);

    expect($this->published)->toBeEmpty()
        ->and($this->run->refresh()->findings[0]['status'])->toBe('new')
        ->and(ReviewQuestion::query()->exists())->toBeFalse();
})->with(['newer', 'trial', 'removed', 'merged', 'pushed', 'valid']);

it('shows the settled result on the commit\'s build status, which branch protection may require, unless another open pull request\'s review of it failed', function () {
    $this->run->forceFill(['build_number' => 9, 'findings' => [['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Unescaped CSV cell']]])->save();
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);

    // Another open pull request at the same commit, as the host shortened it, whose review failed: its status stays.
    makeRun($this->repository, [], ['pull_request_id' => 571, 'commit' => str_repeat('a', 12), 'result' => 'FAILED']);
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 571])->forceFill(['commit' => str_repeat('a', 40)])->save();
    // One pushed to since, and one with only a trial that failed, have no say.
    makeRun($this->repository, [], ['pull_request_id' => 572, 'result' => 'FAILED']);
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 572])->forceFill(['commit' => str_repeat('c', 40)])->save();
    makeRun($this->repository, [], ['pull_request_id' => 573, 'result' => 'FAILED', 'custom' => true]);
    OpenPullRequest::query()->create(['repository_id' => $this->repository->id, 'pull_request_id' => 573])->forceFill(['commit' => str_repeat('a', 40)])->save();

    applySettled($this->run, ['F1']);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/statuses/build'));

    // Closed since: nothing holds the merge any more, and the commit says so.
    OpenPullRequest::close($this->repository->id, 571, merged: false);
    $this->run->refresh()->forceFill(['result' => 'FAILED', 'findings' => [['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Unescaped CSV cell']]])->save();

    applySettled($this->run, ['F1']);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/commit/'.str_repeat('a', 40).'/statuses/build')
        && $request['state'] === 'SUCCESSFUL' && $request['description'] === 'No findings that block');
});

it('leaves the commit\'s build status alone while something still holds the merge', function () {
    $this->run->forceFill(['build_number' => 9])->save();
    verdict($this->run, $this->member, 'F2', FindingVerdictKind::NotAProblem);

    applySettled($this->run, ['F2']);

    expect($this->published)->toHaveCount(1);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/statuses/build'));
});

it('keeps what the reviewer agreed to for a later try while the host cannot say where the pull request stands', function () {
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);
    $pullRequest = $this->pullRequest;
    $this->pullRequest = null;

    applySettled($this->run)->assertReleased(60);
    applySettled($this->run, ['F1'])->assertReleased(60);

    // Nothing to read, as under GitHub's rate limit, is no answer either.
    $this->pullRequest = [];
    applySettled($this->run, ['F1'])->assertReleased(60);

    expect($this->published)->toBeEmpty()
        ->and(ReviewQuestion::query()->exists())->toBeFalse();

    $this->pullRequest = $pullRequest;
    applySettled($this->run, ['F1'])->assertNotReleased();

    expect($this->published->sole()['findings']['F1'])->toBe('false_positive');
});

it('waits for a review of the branch that is running, which would publish over it', function () {
    verdict($this->run, $this->member, 'F1', FindingVerdictKind::Wrong);
    ReviewLock::acquire($this->repository, 'feature/export', '4711');

    applySettled($this->run, ['F1'])->assertReleased(60);

    expect($this->published)->toBeEmpty()
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBe('4711');

    ReviewLock::release($this->repository, 'feature/export', '4711');
    applySettled($this->run, ['F1'])->assertNotReleased();

    expect($this->published)->toHaveCount(1)
        ->and(ReviewLock::heldBy($this->repository, 'feature/export'))->toBeNull();
});

it('has what is judged on the review\'s page checked a minute later, so verdicts in a row come to one check', function () {
    $this->actingAs($this->member);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->repository->tenant);
    Filament::bootCurrentPanel();

    // Any verdict: a Valid taken back may leave someone else's dismissal to check.
    livewire(ViewReviewRun::class, ['record' => $this->run->uuid])->call('judge', 'F3', 'valid');

    Queue::assertPushed(ApplySettledFindings::class, fn (ApplySettledFindings $job): bool => $job->runId === $this->run->id && $job->agreed === null && $job->delay !== null);
});
