<?php

use App\Enums\BuildState;
use App\Filament\TenantRole;
use App\Mcp\Servers\AgentServer;
use App\Mcp\Servers\UserServer;
use App\Mcp\Tools\SecurityAuditTool;
use App\Models\Connection;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use App\Services\PullRequestFeedback;
use App\Services\RelevantRepositories;
use App\Services\RepositoryAccess;
use App\Services\SecurityOverview;
use App\SourceControl\BitbucketClient;
use App\SourceControl\GitHubClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();

    $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    $connection = Connection::factory()->create(['tenant_id' => $this->tenant->id, 'settings' => ['workspace' => 'acme', 'security_updates' => DependencyAudit::FIX]]);
    $this->shop = Repository::factory()->create(['connection_id' => $connection->id, 'slug' => 'shop', 'audited_at' => now()]);
    $this->api = Repository::factory()->create(['connection_id' => $connection->id, 'slug' => 'api', 'audited_at' => now()]);
    // Another team's, which only an administrator of the installation reaches.
    $this->elsewhere = Repository::factory()->create(['workspace' => 'other', 'slug' => 'site']);
    $this->elsewhere->integration->update(['settings' => ['workspace' => 'other', 'security_updates' => DependencyAudit::CHECK]]);

    $this->member = User::factory()->create(['name' => 'Sam Sample', 'source_accounts' => ['sam']]);
    $this->member->tenants()->attach($this->tenant);
    $this->admin = User::factory()->create();
    $this->admin->tenants()->attach($this->tenant, ['role' => TenantRole::ADMIN]);

    // The member opened a pull request of the shop, which makes it one they work on.
    OpenPullRequest::query()->forceCreate(['repository_id' => $this->shop->id, 'pull_request_id' => 570, 'title' => 'Export', 'author' => 'Sam Sample', 'author_nickname' => 'sam', 'branch' => 'feature/export']);

    $this->advisory = fn (Repository $repository, string $id, string $target = 'main', string $severity = 'high') => $repository->vulnerabilities()->create([
        'target' => $target, 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => $id, 'title' => "Advisory {$id}", 'severity' => $severity, 'affected_versions' => '<2.4.5',
    ]);

    /** A pull request as Bitbucket gives one. */
    $this->onHost = fn (string $state, string $head): array => ['id' => 571, 'state' => $state, 'source' => ['branch' => ['name' => 'security-updates'], 'commit' => ['hash' => $head], 'repository' => ['full_name' => 'acme/shop']], 'destination' => ['branch' => ['name' => 'main'], 'commit' => ['hash' => str_repeat('e', 12)]]];

    /** The pull request with the updates, open on a head the webhook told of. */
    $this->updateOpen = function (Repository $repository, int $id = 571): void {
        $repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => $id, 'security_update_at' => now()])->save();
        OpenPullRequest::query()->forceCreate(['repository_id' => $repository->id, 'pull_request_id' => $id, 'title' => 'Security updates', 'branch' => config('review.security_updates.branch'), 'commit' => str_repeat('b', 40)]);
    };
});

it('lists the repositories the user works on with their advisories, worst first, and where each is found', function () {
    $this->shop->forceFill(['production_commit' => str_repeat('c', 40), 'production_differs' => true])->save();
    ($this->advisory)($this->shop, 'PKSA-1', 'main', 'medium');
    ($this->advisory)($this->shop, 'PKSA-2', 'main', 'critical');
    // Production still runs an older version, and requires there what the main branch only develops with.
    ($this->advisory)($this->shop, 'PKSA-2', 'production', 'critical')->update(['version' => '2.3.0']);
    $this->shop->vulnerabilities()->where(['advisory_id' => 'PKSA-2', 'target' => 'main'])->update(['is_dev' => true]);
    ($this->advisory)($this->api, 'PKSA-3');

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class)
        ->assertOk()
        ->assertStructuredContentCount(1, 'repositories')
        ->assertStructuredContentCount(2, 'repositories.0.advisories')
        ->assertStructuredContentPaths([
            'repositories.0.repository' => 'acme/shop',
            'repositories.0.mode' => 'fix',
            'repositories.0.advisories.0.advisory' => 'PKSA-2',
            'repositories.0.advisories.0.main' => ['affected' => true, 'version' => '2.4.4', 'dev' => true],
            'repositories.0.advisories.0.production' => ['affected' => true, 'version' => '2.3.0', 'dev' => false],
            'repositories.0.advisories.1.advisory' => 'PKSA-1',
            'repositories.0.advisories.1.production' => ['affected' => false],
        ])
        ->assertStructuredContentPath('repositories.0.update', null);

    // One that is named is read, also when it is not one they work on. Production was not read there.
    AgentServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'acme/api'])
        ->assertStructuredContentCount(1, 'repositories')
        ->assertStructuredContentPath('repositories.0.advisories.0.advisory', 'PKSA-3')
        ->assertStructuredContentPath('repositories.0.advisories.0.production', null);
});

it('says how the builds of the open pull request with the updates stand, without the review\'s own', function () {
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('b', 40).'/statuses*' => Http::response(['values' => [
            ['key' => BitbucketClient::BUILD_STATUS_KEY, 'name' => 'AI Review', 'state' => 'FAILED', 'url' => 'https://review.test/run'],
            ['key' => 'pipeline', 'name' => 'Pipeline #12', 'state' => 'FAILED', 'url' => 'https://bitbucket.org/acme/shop/pipelines/results/12'],
            ['key' => 'lint', 'name' => 'Lint', 'state' => 'SUCCESSFUL', 'url' => ''],
        ]]),
        // Bitbucket names the head by the first characters of its hash.
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('b', 12).'?*' => Http::response(['hash' => str_repeat('b', 40)]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/571' => Http::response(($this->onHost)('OPEN', str_repeat('b', 12))),
    ]);
    ($this->updateOpen)($this->shop);
    // The webhook of the last push is not in yet: the head is the host's.
    OpenPullRequest::query()->where('pull_request_id', 571)->update(['commit' => str_repeat('a', 12)]);
    $run = ReviewRun::query()->create([
        'tenant_id' => $this->tenant->id, 'repository_id' => $this->shop->id, 'workspace' => 'acme', 'slug' => 'shop', 'branch' => config('review.security_updates.branch'),
        'commit' => str_repeat('b', 40), 'pull_request_id' => 571, 'status' => ReviewRun::STATUS_FINISHED, 'result' => 'PASSED', 'started_at' => now(),
    ]);

    $ask = fn () => UserServer::actingAs($this->member)->tool(SecurityAuditTool::class)
        ->assertOk()
        ->assertStructuredContentCount(1, 'repositories.0.update.builds.not_successful')
        ->assertStructuredContentPaths([
            'repositories.0.update.status' => 'open',
            'repositories.0.update.pull_request' => 571,
            'repositories.0.update.url' => 'https://bitbucket.org/acme/shop/pull-requests/571',
            'repositories.0.update.builds.state' => 'failed',
            'repositories.0.update.builds.count' => 2,
            'repositories.0.update.builds.complete' => true,
            'repositories.0.update.builds.not_successful.0.name' => 'Pipeline #12',
            'repositories.0.update.builds.not_successful.0.url' => 'https://bitbucket.org/acme/shop/pipelines/results/12',
            'repositories.0.update.review.id' => $run->uuid,
            'repositories.0.update.review.result' => 'PASSED',
            'repositories.0.update.review.commit' => str_repeat('b', 40),
            'repositories.0.update.review.current' => true,
        ]);

    $ask();

    // A review by hand that was started and never sent in leaves the one that reported standing.
    ReviewRun::query()->create([
        'tenant_id' => $this->tenant->id, 'repository_id' => $this->shop->id, 'workspace' => 'acme', 'slug' => 'shop', 'branch' => config('review.security_updates.branch'),
        'commit' => str_repeat('b', 40), 'pull_request_id' => 571, 'status' => ReviewRun::STATUS_TIMEOUT, 'started_at' => now()->addMinute(),
    ]);

    // Asked again within minutes, the host is not.
    $ask();
    Http::assertSentCount(3);
});

it('says a pull request with the updates was merged or declined before the next audit does, and gives no builds of it', function () {
    Http::fake(['api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/571' => Http::response(($this->onHost)('MERGED', str_repeat('b', 12)))]);
    ($this->updateOpen)($this->shop);

    // The host says so where no webhook did.
    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'acme/shop'])
        ->assertStructuredContentPath('repositories.0.update.closed_as', 'merged')
        ->assertStructuredContentPath('repositories.0.update.builds', null);

    // And the webhook, without the host being asked.
    ($this->updateOpen)($this->api, 9);
    OpenPullRequest::close($this->api->id, 9, merged: false);

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'acme/api'])
        ->assertStructuredContentPath('repositories.0.update.closed_as', 'declined')
        ->assertStructuredContentPath('repositories.0.update.builds', null);
    Http::assertSentCount(1);
});

it('asks the hosts of a list only for so long, and not again at once after one failed', function () {
    ($this->updateOpen)($this->shop);
    ($this->updateOpen)($this->api, 9);

    // The first took longer than a list waits: the second is told without its builds.
    $overview = new class(app(RepositoryAccess::class), app(RelevantRepositories::class), app(PullRequestFeedback::class)) extends SecurityOverview
    {
        public int $asked = 0;

        protected function ask(Repository $repository, int $id): ?array
        {
            $this->asked++;
            $this->deadline = microtime(true) - 1;

            throw new RuntimeException('The host does not answer.');
        }
    };

    expect($overview->list($this->admin, SecurityOverview::ALL))->toHaveCount(2)
        ->and($overview->asked)->toBe(1);

    // Asked again: the one that failed is left alone for a while, the other is asked now.
    $overview->list($this->admin, SecurityOverview::ALL);
    expect($overview->asked)->toBe(2);
});

it('leaves the builds out when the host does not say, and tells why no pull request could be made', function () {
    Http::fake(['api.bitbucket.org/*' => Http::response([], 500)]);
    ($this->updateOpen)($this->shop);
    $this->api->forceFill(['security_update_status' => SecurityUpdate::IMPOSSIBLE, 'security_update_note' => 'acme/http 2.4.5 requires php ^8.5'])->save();

    UserServer::actingAs($this->admin)->tool(SecurityAuditTool::class, ['scope' => 'all'])
        ->assertOk()
        ->assertStructuredContentCount(2, 'repositories')
        ->assertStructuredContentPaths([
            'repositories.0.repository' => 'acme/api',
            'repositories.0.update.status' => 'impossible',
            'repositories.0.update.note' => 'acme/http 2.4.5 requires php ^8.5',
            'repositories.1.update.status' => 'open',
        ])
        ->assertStructuredContentPath('repositories.0.update.builds', null)
        ->assertStructuredContentPath('repositories.1.update.builds', null);
});

it('lists all repositories only of the tenants the user is an admin of, and those that are audited', function () {
    // Not audited, and no pull request to tell about.
    Repository::factory()->create(['tenant_id' => $this->tenant->id, 'connection_id' => Connection::factory()->create(['tenant_id' => $this->tenant->id])->id, 'slug' => 'docs']);

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['scope' => 'all'])
        ->assertHasErrors(['Only an admin of a tenant may list all its repositories']);

    UserServer::actingAs($this->admin)->tool(SecurityAuditTool::class, ['scope' => 'all'])
        ->assertOk()
        ->assertStructuredContentCount(2, 'repositories')
        ->assertStructuredContentPaths(['repositories.0.repository' => 'acme/api', 'repositories.1.repository' => 'acme/shop']);

    // A member of a second tenant, an admin of the first: all is the first's.
    $this->admin->tenants()->attach($this->elsewhere->tenant);

    UserServer::actingAs($this->admin)->tool(SecurityAuditTool::class, ['scope' => 'all'])
        ->assertStructuredContentCount(2, 'repositories');
    UserServer::actingAs($this->admin)->tool(SecurityAuditTool::class, ['scope' => 'all', 'tenant' => $this->elsewhere->tenant->slug])
        ->assertHasErrors(['Only an admin of']);

    // An administrator of the installation is one of every tenant.
    UserServer::actingAs(User::factory()->create(['is_admin' => true]))->tool(SecurityAuditTool::class, ['scope' => 'all'])
        ->assertStructuredContentCount(3, 'repositories')
        ->assertStructuredContentPath('repositories.2.repository', 'other/site');
});

it('reads the builds of a commit on GitHub from its check runs and its statuses, the review\'s own left out', function () {
    $commit = str_repeat('d', 40);
    Http::fake([
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*" => Http::response(['check_runs' => [
            // A job of GitHub Actions that happens to be called as the review is: with a token the review is a status.
            ['name' => GitHubClient::STATUS_CONTEXT, 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions']],
            ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'html_url' => 'https://github.com/acme/shop/runs/1'],
            ['name' => 'lint', 'status' => 'completed', 'conclusion' => 'skipped'],
            ['name' => 'deploy', 'status' => 'queued', 'conclusion' => null],
            ['name' => 'old', 'status' => 'completed', 'conclusion' => 'cancelled'],
        ]]),
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['state' => 'failure', 'statuses' => [
            // The review's own, which leads here; another service's of that name is a build.
            ['context' => GitHubClient::STATUS_CONTEXT, 'state' => 'failure', 'target_url' => url('/app/acme/review-runs/1')],
            ['context' => GitHubClient::STATUS_CONTEXT, 'state' => 'failure', 'target_url' => 'https://ci.test/ai'],
            ['context' => 'ci/external', 'state' => 'error', 'target_url' => 'https://ci.test/1'],
            ['context' => 'coverage', 'state' => 'success', 'target_url' => null],
        ]]),
    ]);

    expect((new GitHubClient('acme', 'shop', 'token'))->builds($commit))->toBe(['builds' => [
        ['name' => GitHubClient::STATUS_CONTEXT, 'state' => BuildState::Failed, 'url' => null],
        ['name' => 'tests', 'state' => BuildState::Failed, 'url' => 'https://github.com/acme/shop/runs/1'],
        ['name' => 'lint', 'state' => BuildState::Successful, 'url' => null],
        ['name' => 'deploy', 'state' => BuildState::InProgress, 'url' => null],
        ['name' => 'old', 'state' => BuildState::Stopped, 'url' => null],
        ['name' => GitHubClient::STATUS_CONTEXT, 'state' => BuildState::Failed, 'url' => 'https://ci.test/ai'],
        ['name' => 'ci/external', 'state' => BuildState::Failed, 'url' => 'https://ci.test/1'],
        ['name' => 'coverage', 'state' => BuildState::Successful, 'url' => null],
    ], 'complete' => true]);
});

it('leaves out the app\'s own check run on GitHub, and not one of that name another app made', function () {
    config(['services.github_app.slug' => 'review-central']);
    $commit = str_repeat('d', 40);
    Http::fake([
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*" => Http::response(['check_runs' => [
            ['name' => GitHubClient::STATUS_CONTEXT, 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'review-central']],
            ['name' => GitHubClient::STATUS_CONTEXT, 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions']],
        ]]),
        // Set with a token, before the repository moved to the app on this same commit.
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['statuses' => [['context' => GitHubClient::STATUS_CONTEXT, 'state' => 'failure', 'target_url' => url('/app/acme/review-runs/1')]]]),
    ]);

    expect((new GitHubClient('acme', 'shop', 'ghs_installation', '555'))->builds($commit))->toBe(['builds' => [
        ['name' => GitHubClient::STATUS_CONTEXT, 'state' => BuildState::Failed, 'url' => null],
    ], 'complete' => true]);
});

it('keeps the statuses GitHub shows a token it refuses the checks, and says the builds are not complete', function () {
    $commit = str_repeat('d', 40);
    Http::fake([
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*" => Http::response(['message' => 'Resource not accessible by personal access token'], 403),
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['statuses' => [['context' => 'coverage', 'state' => 'success']]]),
        'api.github.com/repos/acme/shop/pulls/7' => Http::response(['number' => 7, 'state' => 'open', 'head' => ['ref' => 'security-updates', 'sha' => $commit, 'repo' => ['full_name' => 'acme/shop']], 'base' => ['ref' => 'main', 'sha' => str_repeat('e', 40), 'repo' => ['full_name' => 'acme/shop']]]),
    ]);

    expect((new GitHubClient('acme', 'shop', 'token'))->builds($commit))->toBe(['builds' => [
        ['name' => 'coverage', 'state' => BuildState::Successful, 'url' => null],
    ], 'complete' => false]);

    // Nothing that was read failed, and that is not success.
    $github = Repository::factory()->for(Connection::factory()->gitHubSource()->state(['tenant_id' => $this->tenant->id, 'settings' => ['workspace' => 'acme', 'security_updates' => DependencyAudit::FIX]]), 'integration')->create(['tenant_id' => $this->tenant->id, 'slug' => 'shop']);
    ($this->updateOpen)($github, 7);

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'git@github.com:acme/shop.git'])
        ->assertStructuredContentPaths(['repositories.0.update.builds.state' => 'incomplete', 'repositories.0.update.builds.complete' => false]);
});

it('reads every page of a commit\'s checks on GitHub, where the one that failed may be', function () {
    $commit = str_repeat('d', 40);
    $passed = array_fill(0, 100, ['name' => 'matrix', 'status' => 'completed', 'conclusion' => 'success']);
    Http::fake([
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*page=2" => Http::response(['check_runs' => [['name' => 'last', 'status' => 'completed', 'conclusion' => 'failure']]]),
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*" => Http::response(['check_runs' => $passed]),
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['statuses' => []]),
    ]);

    $read = (new GitHubClient('acme', 'shop', 'token'))->builds($commit);

    expect($read['complete'])->toBeTrue()
        ->and($read['builds'])->toHaveCount(101)
        ->and(end($read['builds']))->toBe(['name' => 'last', 'state' => BuildState::Failed, 'url' => null]);
});

it('keeps what GitHub gave of a commit\'s checks when a later page fails, and says the builds are not complete', function () {
    $commit = str_repeat('d', 40);
    $first = array_fill(0, 99, ['name' => 'matrix', 'status' => 'completed', 'conclusion' => 'success']);
    $first[] = ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure'];
    Http::fake([
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*page=2" => Http::response([], 502),
        "api.github.com/repos/acme/shop/commits/{$commit}/check-runs*" => Http::response(['check_runs' => $first]),
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['statuses' => []]),
    ]);

    $read = (new GitHubClient('acme', 'shop', 'token'))->builds($commit);

    expect($read['complete'])->toBeFalse()
        ->and($read['builds'])->toHaveCount(100)
        ->and(end($read['builds'])['state'])->toBe(BuildState::Failed);
});

it('asks the host again for a repository that is named, and in a list once the head moved on', function () {
    $statuses = fn (string $state) => Http::response(['values' => [['key' => 'pipeline', 'name' => 'Pipeline', 'state' => $state, 'url' => 'https://bitbucket.org/acme/shop/pipelines/results/1']]]);
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('b', 40).'/statuses*' => $statuses('SUCCESSFUL'),
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('c', 40).'/statuses*' => $statuses('FAILED'),
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('b', 12).'?*' => Http::response(['hash' => str_repeat('b', 40)]),
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('c', 12).'?*' => Http::response(['hash' => str_repeat('c', 40)]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/571' => fn () => Http::response(($this->onHost)('OPEN', $this->head)),
    ]);
    $this->head = str_repeat('b', 12);
    ($this->updateOpen)($this->shop);
    ReviewRun::query()->create([
        'tenant_id' => $this->tenant->id, 'repository_id' => $this->shop->id, 'workspace' => 'acme', 'slug' => 'shop', 'branch' => config('review.security_updates.branch'),
        'commit' => str_repeat('b', 40), 'pull_request_id' => 571, 'status' => ReviewRun::STATUS_FINISHED, 'result' => 'PASSED', 'started_at' => now(),
    ]);

    $state = fn (array $arguments = []) => UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, $arguments);

    $state()->assertStructuredContentPath('repositories.0.update.builds.state', 'successful');

    // Built again, and its builds fail. The webhook is not in: a list tells what it kept.
    $this->head = str_repeat('c', 12);
    $state()->assertStructuredContentPath('repositories.0.update.builds.state', 'successful');

    // Named, it is asked: the review that passed is of the head before this one.
    $state(['repository' => 'acme/shop'])->assertStructuredContentPaths([
        'repositories.0.update.builds.state' => 'failed',
        'repositories.0.update.review.result' => 'PASSED',
        'repositories.0.update.review.current' => false,
    ]);

    // And a list asks too once the webhook told of a head that what it kept is not of.
    Cache::flush();
    $this->head = str_repeat('b', 12);
    $state()->assertStructuredContentPath('repositories.0.update.builds.state', 'successful');
    $this->head = str_repeat('c', 12);
    OpenPullRequest::query()->where('pull_request_id', 571)->update(['commit' => str_repeat('c', 12)]);
    $state()->assertStructuredContentPath('repositories.0.update.builds.state', 'failed');
});

it('finds a declined pull request opened again on its host, for a repository that is named', function () {
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop/commit/*/statuses*' => Http::response(['values' => []]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/571' => Http::response(($this->onHost)('OPEN', str_repeat('b', 40))),
    ]);
    ($this->updateOpen)($this->shop);
    OpenPullRequest::close($this->shop->id, 571, merged: false);

    // A list tells what the webhook said.
    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class)
        ->assertStructuredContentPath('repositories.0.update.closed_as', 'declined');
    Http::assertNothingSent();

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'acme/shop'])
        ->assertStructuredContentPath('repositories.0.update.closed_as', null)
        ->assertStructuredContentPath('repositories.0.update.builds.state', 'none');
});

it('takes what an advisory says from the main branch\'s row, which is of the last audit', function () {
    // Kept for production from an earlier audit, before the advisory was raised.
    ($this->advisory)($this->shop, 'PKSA-1', 'production', 'medium');
    ($this->advisory)($this->shop, 'PKSA-1', 'main', 'critical');

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class)
        ->assertStructuredContentCount(1, 'repositories.0.advisories')
        ->assertStructuredContentPath('repositories.0.advisories.0.severity', 'critical');
});
