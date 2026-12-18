<?php

declare(strict_types=1);

use App\Enums\FindingVerdictKind;
use App\Enums\FindingVerdictReason;
use App\Enums\ReviewComplexity;
use App\Mcp\Servers\AdminServer;
use App\Mcp\Tools\Admin\JudgedFindingsTool;
use App\Mcp\Tools\Admin\ReviewRatingsTool;
use App\Mcp\Tools\Admin\ReviewRoundsTool;
use App\Mcp\Tools\Admin\ReviewStatsTool;
use App\Models\FindingVerdict;
use App\Models\Repository;
use App\Models\ReviewClassification;
use App\Models\ReviewRating;
use App\Models\ReviewRun;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create();

    $this->shop = Repository::factory()->create(['workspace' => 'acme', 'slug' => 'shop']);
    $this->api = Repository::factory()->create(['workspace' => 'other', 'slug' => 'api']);

    $run = fn (Repository $repository, int $pullRequest, array $attributes) => ReviewRun::query()->create([
        'tenant_id' => $repository->tenant_id, 'repository_id' => $repository->id, 'workspace' => $repository->workspace, 'slug' => $repository->slug,
        'branch' => 'feature', 'commit' => str_repeat('a', 40), 'pull_request_id' => $pullRequest, 'status' => ReviewRun::STATUS_FINISHED,
        'agent' => 'claude-code', 'provider' => 'anthropic', 'model' => 'claude-sonnet', 'effort' => 'high',
        ...$attributes,
    ]);

    // Pull request 1: the first review raises F1 and F2.
    $this->first = $run($this->shop, 1, [
        'cost' => 1.00, 'sandbox_cost' => 0.20, 'started_at' => now()->subDays(5), 'finished_at' => now()->subDays(5), 'duration_seconds' => 600,
        'findings' => [
            ['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Unescaped CSV cell', 'path' => 'app/Export.php', 'line' => 12],
            ['id' => 'F2', 'severity' => 'LOW', 'status' => 'new', 'category' => 'maintainability', 'title' => 'Rename the variable'],
        ],
    ]);
    // An attempt that failed, which cost all the same.
    $run($this->shop, 1, ['status' => ReviewRun::STATUS_FAILED, 'cost' => 0.30, 'started_at' => now()->subDays(4)]);
    // The second: F1 fixed, F2 called a false positive, F3 follows up on F1.
    $this->second = $run($this->shop, 1, [
        'cost' => 0.50, 'started_at' => now()->subDays(3), 'finished_at' => now()->subDays(3), 'duration_seconds' => 300,
        'findings' => [
            ['id' => 'F1', 'severity' => 'HIGH', 'status' => 'fixed', 'title' => 'Unescaped CSV cell'],
            ['id' => 'F2', 'severity' => 'LOW', 'status' => 'false_positive', 'category' => 'maintainability', 'title' => 'Rename the variable'],
            ['id' => 'F3', 'severity' => 'MEDIUM', 'status' => 'new', 'category' => 'tests', 'title' => 'No test for a quote in a cell', 'follows_up' => 'F1'],
        ],
    ]);
    // Another team's, with another reviewer: still open.
    $run($this->api, 7, [
        'agent' => 'codex-cli', 'provider' => 'openai', 'model' => 'gpt-test', 'effort' => 'medium', 'cost' => 0.40, 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2),
        'findings' => [['id' => 'F1', 'severity' => 'MEDIUM', 'status' => 'new', 'category' => 'security', 'title' => 'Token in the log']],
    ]);
    // A trial, left out unless asked for.
    $run($this->shop, 1, ['custom' => true, 'cost' => 9.00, 'started_at' => now()->subDay(), 'findings' => [['id' => 'F9', 'severity' => 'LOW', 'status' => 'new', 'title' => 'Trial']]]);

    FindingVerdict::query()->create(['review_run_id' => $this->second->id, 'user_id' => $this->member->id, 'finding_id' => 'F2', 'verdict' => FindingVerdictKind::Wrong, 'reason' => FindingVerdictReason::Nitpick, 'note' => 'Style, not a bug']);
    FindingVerdict::query()->create(['review_run_id' => $this->second->id, 'user_id' => $this->member->id, 'finding_id' => 'F3', 'verdict' => FindingVerdictKind::Valid]);
    ReviewRating::query()->create(['review_run_id' => $this->first->id, 'score' => 2, 'comment' => 'Too noisy', 'findings' => ['F1' => true, 'F2' => false]]);
});

it('lets only a platform admin in', function () {
    Passport::actingAs($this->member, ['mcp:use']);
    $this->postJson('/mcp/admin', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertForbidden();

    Passport::actingAs($this->admin, ['mcp:use']);
    $this->postJson('/mcp/admin', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->assertJsonFragment(['name' => 'review-stats'])
        ->assertJsonFragment(['name' => 'judged-findings']);
});

it('sums up cost and the findings each variant raised, with how they ended and what people said', function () {
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'variant'])
        ->assertOk()
        ->assertStructuredContentPaths([
            'groups.0.group' => 'claude-code · claude-sonnet · high',
            'groups.0.reviews.attempts' => 3,
            'groups.0.reviews.reported' => 2,
            'groups.0.reviews.failed' => 1,
            'groups.0.cost.total' => 2,
            'groups.0.cost.failed_cost' => 0.3,
            'groups.0.cost.per_fixed' => 2,
            'groups.0.median_minutes' => 7.5,
            'groups.0.findings.raised' => 3,
            'groups.0.findings.outcomes' => ['false_positive' => 1, 'fixed' => 1, 'open' => 1],
            'groups.0.findings.opinions' => ['valid' => 1, 'not_a_problem' => 0, 'wrong' => 1, 'fair' => 1, 'unfair' => 1],
            'groups.0.findings.precision' => 0.5,
            'groups.0.findings.fix_rate' => 0.333,
            'groups.0.findings.dismissal_rate' => 0.333,
            'groups.0.findings.reasons' => ['nitpick' => 1],
            'groups.1.group' => 'codex-cli · gpt-test · medium',
            'groups.1.findings.outcomes' => ['open' => 1],
            'total.cost.total' => 2.4,
            'total.findings.raised' => 4,
        ]);

    // A trial counts only when asked for.
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'variant', 'include_custom' => true])
        ->assertStructuredContentPath('total.cost.total', 11.4);
});

it('groups by a property of the finding, without cost, and narrows by tenant and time', function () {
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'category'])
        ->assertOk()
        ->assertStructuredContentPath('groups', fn (array $groups): bool => collect($groups)->pluck('findings.raised', 'group')->sortKeys()->all() === ['correctness' => 1, 'maintainability' => 1, 'security' => 1, 'tests' => 1]
            && ! array_key_exists('cost', $groups[0]));

    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'tenant', 'tenant' => $this->api->tenant->slug])
        ->assertStructuredContentCount(1, 'groups')
        ->assertStructuredContentPath('groups.0.group', $this->api->tenant->slug);

    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'repository', 'since' => '36 hours ago', 'until' => 'now'])
        ->assertStructuredContentCount(0, 'groups');

    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['tenant' => 'nobody'])->assertHasErrors(['There is no tenant nobody.']);
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['since' => '2026-02-30'])->assertHasErrors();
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'colour'])->assertHasErrors();
});

it('lists the findings people dismissed, with why', function () {
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['verdict' => 'dismissed'])
        ->assertOk()
        ->assertStructuredContentPath('matching', 1)
        ->assertStructuredContentPaths([
            'findings.0.id' => 'F2',
            'findings.0.repository' => 'acme/shop#'.$this->shop->id,
            'findings.0.outcome' => 'false_positive',
            'findings.0.verdicts.0' => ['verdict' => 'wrong', 'reason' => 'nitpick', 'note' => 'Style, not a bug'],
            'findings.0.rated_unfair' => 1,
            'findings.0.raised_by.review' => $this->first->uuid,
            'findings.0.raised_by.model' => 'claude-sonnet',
        ]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['reason' => 'misread'])->assertStructuredContentPath('matching', 0);
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['outcome' => 'open'])->assertStructuredContentPath('matching', 2);
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['severity' => 'high'])->assertStructuredContentPath('findings.0.id', 'F1');
});

it('finds the pull requests that took many reviews, with the chain of follow-ups', function () {
    AdminServer::actingAs($this->admin)->tool(ReviewRoundsTool::class, ['min_reviews' => 2])
        ->assertOk()
        ->assertStructuredContentPath('matching', 1)
        ->assertStructuredContentPaths([
            'pull_requests.0.repository' => 'acme/shop#'.$this->shop->id,
            'pull_requests.0.reviews' => 2,
            'pull_requests.0.attempts' => 3,
            'pull_requests.0.cost' => 2,
            'pull_requests.0.raised_per_review' => [2, 1],
            'pull_requests.0.longest_follow_up_chain' => 2,
            'pull_requests.0.dismissed' => 1,
        ]);
});

it('lists the ratings, lowest first', function () {
    AdminServer::actingAs($this->admin)->tool(ReviewRatingsTool::class, ['max_score' => 3])
        ->assertOk()
        ->assertStructuredContentPaths([
            'matching' => 1,
            'average' => 2,
            'ratings.0.score' => 2,
            'ratings.0.comment' => 'Too noisy',
            'ratings.0.findings_unfair' => ['F2'],
            'ratings.0.model' => 'claude-sonnet',
        ]);
});

it('keeps a trial\'s findings apart from the pull request\'s, and counts each person\'s latest verdict', function () {
    // The trial numbers its findings from F1 again, and someone called its F1 wrong.
    $trial = ReviewRun::query()->where('custom', true)->sole();
    $trial->update(['findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'new', 'title' => 'Trial']]]);
    FindingVerdict::query()->create(['review_run_id' => $trial->id, 'user_id' => $this->member->id, 'finding_id' => 'F1', 'verdict' => FindingVerdictKind::Wrong, 'reason' => FindingVerdictReason::Misread]);
    // F3 was called not a problem on the review that raised it, then valid on the next.
    $third = ReviewRun::query()->create([
        'tenant_id' => $this->shop->tenant_id, 'repository_id' => $this->shop->id, 'workspace' => 'acme', 'slug' => 'shop', 'branch' => 'feature',
        'commit' => str_repeat('c', 40), 'pull_request_id' => 1, 'status' => ReviewRun::STATUS_FINISHED, 'cost' => 0, 'started_at' => now()->subDays(2),
        'findings' => [['id' => 'F3', 'severity' => 'MEDIUM', 'status' => 'open', 'category' => 'tests', 'title' => 'No test for a quote in a cell']],
    ]);
    FindingVerdict::query()->where('finding_id', 'F3')->update(['verdict' => FindingVerdictKind::NotAProblem, 'reason' => FindingVerdictReason::Nitpick]);
    FindingVerdict::query()->create(['review_run_id' => $third->id, 'user_id' => $this->member->id, 'finding_id' => 'F3', 'verdict' => FindingVerdictKind::Valid]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['severity' => 'high'])
        ->assertStructuredContentMissingPath('findings.0.verdicts');
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['verdict' => 'dismissed'])
        ->assertStructuredContentPath('matching', 1)
        ->assertStructuredContentPath('findings.0.id', 'F2');

    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'variant', 'include_custom' => true])
        ->assertStructuredContentPaths([
            'total.findings.raised' => 5,
            'total.findings.opinions.valid' => 1,
            'total.findings.opinions.not_a_problem' => 0,
            'total.findings.opinions.wrong' => 2,
        ]);
});

it('reads a date alone as up to and including that day', function () {
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['since' => now()->subDays(6)->toDateString(), 'until' => now()->subDays(5)->toDateString()])
        ->assertStructuredContentPath('total.reviews.attempts', 1)
        ->assertStructuredContentPath('period.until', now()->subDays(4)->startOfDay()->utc()->toIso8601String());
});

it('finds a finding settled on the review that raised it, a review that numbers from scratch, and a security review of its own', function () {
    $run = fn (array $attributes) => ReviewRun::query()->create([
        'tenant_id' => $this->api->tenant_id, 'repository_id' => $this->api->id, 'workspace' => 'other', 'slug' => 'api',
        'branch' => 'feature', 'commit' => str_repeat('d', 40), 'status' => ReviewRun::STATUS_FINISHED,
        'agent' => 'codex-cli', 'provider' => 'openai', 'model' => 'gpt-test', 'effort' => 'medium', 'cost' => 0.10,
        ...$attributes,
    ]);
    // Raised and settled on the same review, before any other.
    $run(['pull_request_id' => 8, 'started_at' => now()->subDays(3), 'findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'false_positive', 'title' => 'Settled in place']]]);
    // Kept in Review Central: a second review numbers from F1 again, and carries nothing.
    $run(['pull_request_id' => 8, 'started_at' => now()->subDays(2), 'findings' => [['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Another F1']]]);
    // A security review of its own, without a pull request.
    $run(['pull_request_id' => null, 'custom' => true, 'kind' => 'security', 'status' => ReviewRun::STATUS_UNPUBLISHED, 'started_at' => now()->subDay(), 'findings' => [['id' => 'F1', 'severity' => 'CRITICAL', 'status' => 'new', 'category' => 'security', 'title' => 'SQL injection']]]);
    // Waiting to start: no attempt.
    $run(['pull_request_id' => 8, 'status' => ReviewRun::STATUS_QUEUED, 'started_at' => now()]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['repository' => 'other/api'])
        ->assertStructuredContentPath('matching', 3);
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['repository' => 'other/api', 'include_custom' => true])
        ->assertStructuredContentPath('matching', 4)
        ->assertStructuredContentPath('findings', fn (array $findings): bool => collect($findings)->pluck('outcome', 'title')->only(['Settled in place', 'Another F1', 'SQL injection'])->all() === ['SQL injection' => 'open', 'Another F1' => 'open', 'Settled in place' => 'false_positive']);
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'repository', 'repository' => 'other/api#'.$this->api->id])
        ->assertStructuredContentPath('total.reviews.attempts', 3);
});

it('counts each person\'s verdict by when they gave it, and a verdict and reason as one opinion', function () {
    // On the raising review later than on the follow-up: the later word is valid.
    FindingVerdict::query()->create(['review_run_id' => $this->first->id, 'user_id' => $this->member->id, 'finding_id' => 'F2', 'verdict' => FindingVerdictKind::Valid])
        ->forceFill(['updated_at' => now()->addMinute()])->save();
    FindingVerdict::query()->create(['review_run_id' => $this->second->id, 'user_id' => $this->admin->id, 'finding_id' => 'F2', 'verdict' => FindingVerdictKind::NotAProblem, 'reason' => FindingVerdictReason::Misread]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['verdict' => 'valid', 'reason' => 'nitpick'])->assertStructuredContentPath('matching', 0);
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['verdict' => 'not_a_problem', 'reason' => 'misread'])->assertStructuredContentPath('matching', 1);
    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['severity' => 'low'])
        ->assertStructuredContentPath('findings.0.verdicts', fn (array $verdicts): bool => collect($verdicts)->pluck('verdict')->sort()->values()->all() === ['not_a_problem', 'valid']);
});

it('marks unpriced cost, weighs the cache by tokens, finds a classification by commit, and keeps trials out of the rounds', function () {
    $this->first->update(['usage' => ['claude-sonnet' => ['input' => 100, 'cache_read' => 0]]]);
    $this->second->update(['cost' => null, 'usage' => ['claude-sonnet' => ['input' => 0, 'cache_read' => 9900]]]);
    // Classified on another pull request with the same commit.
    ReviewClassification::query()->create(['tenant_id' => $this->shop->tenant_id, 'repository_id' => $this->shop->id, 'pull_request_id' => 99, 'commit' => str_repeat('a', 40), 'complexity' => ReviewComplexity::Complex, 'flags' => [], 'files_count' => 1, 'lines_added' => 1, 'lines_removed' => 0]);

    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'variant'])
        ->assertStructuredContentPaths([
            'groups.0.cost.unpriced_attempts' => 1,
            'groups.0.cost.partial' => true,
            'groups.0.cost.median_review' => 1.2,
            'groups.0.tokens.cache_hit_rate' => 0.99,
        ]);
    AdminServer::actingAs($this->admin)->tool(ReviewStatsTool::class, ['group_by' => 'complexity'])
        ->assertStructuredContentPath('groups.0.group', 'complex');

    AdminServer::actingAs($this->admin)->tool(ReviewRoundsTool::class, ['min_reviews' => 2, 'include_custom' => true])
        ->assertStructuredContentPaths(['pull_requests.0.reviews' => 2, 'pull_requests.0.attempts' => 3]);
});

it('keeps reviews that number from scratch apart, also once settled in place, and a follow-up\'s carried finding with the one it carries', function () {
    Http::fake();
    $local = Repository::factory()->create(['workspace' => 'local', 'slug' => 'app']);
    $run = fn (array $attributes) => ReviewRun::query()->create([
        'tenant_id' => $local->tenant_id, 'repository_id' => $local->id, 'workspace' => 'local', 'slug' => 'app', 'pull_request_id' => 3,
        'branch' => 'feature', 'commit' => str_repeat('e', 40), 'status' => ReviewRun::STATUS_FINISHED, 'model' => 'claude-sonnet', 'cost' => 0.1,
        ...$attributes,
    ]);
    $run(['started_at' => now()->subDays(2), 'findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'new', 'title' => 'First']]]);
    // Each reads the change afresh; this one's F1 was settled on it.
    $run(['started_at' => now()->subDay(), 'findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'false_positive', 'title' => 'Second']]]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['repository' => 'local/app'])
        ->assertStructuredContentPath('matching', 2)
        ->assertStructuredContentPath('findings', fn (array $findings): bool => collect($findings)->pluck('outcome', 'title')->all() === ['Second' => 'false_positive', 'First' => 'open']);

    // A follow-up that fixed F1: still the first review's one finding.
    $run(['pull_request_id' => 4, 'started_at' => now()->subDays(2), 'findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'new', 'title' => 'Raised']]]);
    $run(['pull_request_id' => 4, 'started_at' => now()->subDay(), 'findings' => [['id' => 'F1', 'severity' => 'LOW', 'status' => 'fixed', 'title' => 'Raised']]]);

    AdminServer::actingAs($this->admin)->tool(JudgedFindingsTool::class, ['repository' => 'local/app', 'outcome' => 'fixed'])
        ->assertStructuredContentPath('matching', 1);
    // Read from what is stored: no Git host is asked.
    Http::assertNothingSent();
});
