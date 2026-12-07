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
use App\SourceControl\BitbucketClient;
use App\SourceControl\GitHubClient;
use Illuminate\Http\Client\RequestException;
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
    ($this->advisory)($this->shop, 'PKSA-2', 'production', 'critical');
    ($this->advisory)($this->api, 'PKSA-3');

    UserServer::actingAs($this->member)->tool(SecurityAuditTool::class)
        ->assertOk()
        ->assertStructuredContentCount(1, 'repositories')
        ->assertStructuredContentCount(2, 'repositories.0.advisories')
        ->assertStructuredContentPaths([
            'repositories.0.repository' => 'acme/shop',
            'repositories.0.mode' => 'fix',
            'repositories.0.advisories.0.advisory' => 'PKSA-2',
            'repositories.0.advisories.0.main' => true,
            'repositories.0.advisories.0.production' => true,
            'repositories.0.advisories.1.advisory' => 'PKSA-1',
            'repositories.0.advisories.1.production' => false,
        ])
        ->assertStructuredContentPath('repositories.0.update', null);

    // One that is named is read, also when it is not one they work on. Production was not read there.
    AgentServer::actingAs($this->member)->tool(SecurityAuditTool::class, ['repository' => 'acme/api'])
        ->assertStructuredContentCount(1, 'repositories')
        ->assertStructuredContentPath('repositories.0.advisories.0.advisory', 'PKSA-3')
        ->assertStructuredContentPath('repositories.0.advisories.0.production', null);
});

it('says how the builds of the open pull request with the updates stand, without the review\'s own', function () {
    Http::fake(['api.bitbucket.org/2.0/repositories/acme/shop/commit/'.str_repeat('b', 40).'/statuses*' => Http::response(['values' => [
        ['key' => BitbucketClient::BUILD_STATUS_KEY, 'name' => 'AI Review', 'state' => 'FAILED', 'url' => 'https://review.test/run'],
        ['key' => 'pipeline', 'name' => 'Pipeline #12', 'state' => 'FAILED', 'url' => 'https://bitbucket.org/acme/shop/pipelines/results/12'],
        ['key' => 'lint', 'name' => 'Lint', 'state' => 'SUCCESSFUL', 'url' => ''],
    ]])]);
    ($this->updateOpen)($this->shop);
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
            'repositories.0.update.builds.not_successful.0.name' => 'Pipeline #12',
            'repositories.0.update.builds.not_successful.0.url' => 'https://bitbucket.org/acme/shop/pipelines/results/12',
            'repositories.0.update.review.id' => $run->uuid,
            'repositories.0.update.review.result' => 'PASSED',
        ]);

    $ask();
    // Asked again within minutes, the host is not.
    $ask();
    Http::assertSentCount(1);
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
            ['name' => GitHubClient::STATUS_CONTEXT, 'status' => 'completed', 'conclusion' => 'failure'],
            ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'html_url' => 'https://github.com/acme/shop/runs/1'],
            ['name' => 'lint', 'status' => 'completed', 'conclusion' => 'skipped'],
            ['name' => 'deploy', 'status' => 'queued', 'conclusion' => null],
            ['name' => 'old', 'status' => 'completed', 'conclusion' => 'cancelled'],
        ]]),
        "api.github.com/repos/acme/shop/commits/{$commit}/status*" => Http::response(['state' => 'failure', 'statuses' => [
            ['context' => GitHubClient::STATUS_CONTEXT, 'state' => 'success'],
            ['context' => 'ci/external', 'state' => 'error', 'target_url' => 'https://ci.test/1'],
            ['context' => 'coverage', 'state' => 'success', 'target_url' => null],
        ]]),
    ]);

    expect((new GitHubClient('acme', 'shop', 'token'))->builds($commit))->toBe([
        ['name' => 'tests', 'state' => BuildState::Failed, 'url' => 'https://github.com/acme/shop/runs/1'],
        ['name' => 'lint', 'state' => BuildState::Successful, 'url' => null],
        ['name' => 'deploy', 'state' => BuildState::InProgress, 'url' => null],
        ['name' => 'old', 'state' => BuildState::Stopped, 'url' => null],
        ['name' => 'ci/external', 'state' => BuildState::Failed, 'url' => 'https://ci.test/1'],
        ['name' => 'coverage', 'state' => BuildState::Successful, 'url' => null],
    ]);
});

it('does not take a GitHub that refuses the checks for a commit without builds', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Resource not accessible by personal access token'], 403)]);

    expect(fn () => (new GitHubClient('acme', 'shop', 'token'))->builds(str_repeat('d', 40)))->toThrow(RequestException::class);
});
