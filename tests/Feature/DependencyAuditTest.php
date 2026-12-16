<?php

use App\Filament\App\Resources\Repositories\Pages\ManageRepositories;
use App\Filament\App\Resources\Repositories\Pages\ViewRepository;
use App\Jobs\AuditDependencies;
use App\Jobs\RunSecurityUpdate;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Runners\Container\Checkout;
use App\Runners\Container\RunLog;
use App\Runners\Container\Sandbox;
use App\Runners\Container\Sandboxes;
use App\Runners\Runners;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use App\Services\PlatformSettings;
use App\Services\ReviewCredentials;
use App\SourceControl\BitbucketDriver;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['review.docker.enabled' => true, 'review.container.work_directory' => storage_path('framework/testing/review-work')]);

    $this->repository = Repository::factory()->create(['slug' => 'shop']);

    /** Sets what the repository's connection has done about advisories, with its other settings. */
    $this->mode = function (?string $mode, array $settings = []): void {
        Connection::query()->whereKey($this->repository->connection_id)->sole()->update(['settings' => array_filter(['workspace' => 'acme', 'security_updates' => $mode] + $settings)]);
        $this->repository->unsetRelation('integration');
    };

    ($this->mode)(DependencyAudit::FIX);

    /** A lock file with these packages at these versions. */
    $this->lock = fn (array $packages, array $dev = []): string => json_encode([
        'content-hash' => 'abc',
        'packages' => collect($packages)->map(fn (string $version, string $name): array => ['name' => $name, 'version' => $version])->values()->all(),
        'packages-dev' => collect($dev)->map(fn (string $version, string $name): array => ['name' => $name, 'version' => $version])->values()->all(),
    ]);

    $this->vulnerable = ($this->lock)(['acme/http' => '2.4.4', 'acme/log' => '1.1.0']);
    $this->updated = ($this->lock)(['acme/http' => '2.4.5', 'acme/log' => '1.1.0', 'acme/polyfill' => 'v1.0.0']);

    $this->advisory = [
        'advisoryId' => 'PKSA-1111-2222-3333', 'packageName' => 'acme/http', 'title' => 'Header injection in acme/http', 'cve' => 'CVE-2026-0001',
        'link' => 'https://example.com/advisories/1', 'affectedVersions' => '>=2,<2.4.5', 'severity' => 'high', 'reportedAt' => '2026-11-01 10:00:00',
    ];

    /**
     * Fakes Bitbucket and Packagist: the lock file on the main branch, the
     * advisories, and the pull requests of the update's branch.
     *
     * @param  array<int, array<string, mixed>>  $open
     * @param  array<string, mixed>  $first  what answers before these, such as the deployments
     */
    $this->hosts = function (string|false $lock, array $open = [], array $first = []): void {
        Http::fake($first + [
            'api.bitbucket.org/2.0/repositories/acme/shop' => Http::response(['mainbranch' => ['name' => 'main']]),
            'api.bitbucket.org/2.0/repositories/acme/shop/src/main/composer.lock' => $lock === false ? Http::response([], 404) : Http::response($lock),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => $open]),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests' => Http::response(['id' => 31, 'links' => ['html' => ['href' => 'https://bitbucket.org/acme/shop/pull-requests/31']]]),
            'api.bitbucket.org/*' => Http::response([]),
            'packagist.org/api/security-advisories/' => Http::response(['advisories' => ['acme/http' => [$this->advisory]]]),
        ]);
    };

    /**
     * Fakes git, the copy of the clone and Docker. The clone has the vulnerable
     * lock file, and Composer leaves what it is given here in the sandbox.
     */
    $this->composer = function (?string $lock, int $exit = 0, string $said = "Updating dependencies\n", bool $pushRefused = false, ?string $result = null, ?array $claude = null): ArrayObject {
        $steps = new ArrayObject;

        Process::fake(function ($process) use ($steps, $lock, $exit, $said, $pushRefused, $result, $claude) {
            $command = (array) $process->command;
            $steps[] = $command;

            // Claude's patch, applied: the clone gets the lock file it brings.
            if ($command[0] === 'git' && in_array('apply', $command, true)) {
                $steps['applied'] = File::get(end($command));
                File::put($process->path.'/composer.lock', $claude['lock'] ?? $this->vulnerable);

                return Process::result();
            }

            // What git staged from it: the paths it names, or what the test says git staged.
            if ($command[0] === 'git' && in_array('--cached', $command, true)) {
                preg_match_all('#^diff --git a/\S+ b/(\S+)$#m', (string) ($steps['applied'] ?? ''), $paths);
                $staged = $claude['staged'] ?? array_map(fn (string $path): array => ['100644', '100644', $path], $paths[1]);

                return Process::result(implode('', array_map(fn (array $change): string => ":{$change[0]} {$change[1]} 1111111 2222222 M\0{$change[2]}\0", $staged)));
            }

            if ($command[0] === 'git') {
                if ($command[1] === 'clone') {
                    File::ensureDirectoryExists(end($command));
                    File::put(end($command).'/composer.lock', $this->vulnerable);
                }

                if (in_array('push', $command, true)) {
                    // What was committed is what the clone holds when it is pushed.
                    $steps['pushed'] = File::get($process->path.'/composer.lock');

                    return Process::result(errorOutput: $pushRefused ? 'remote: Permission denied' : '', exitCode: $pushRefused ? 1 : 0);
                }

                return Process::result(in_array('rev-parse', $command, true) ? str_repeat('a', 40)."\n" : '');
            }

            if ($command[0] === 'cp') {
                File::copyDirectory(dirname($command[2]), $command[3]);

                return Process::result();
            }

            // Claude in the sandbox, where Composer could not: it leaves what it is given here.
            if ($command[1] === 'run' && str_contains(implode(' ', $command), 'security-update-agent.sh')) {
                $work = explode(':', $command[array_search('--volume', $command, true) + 1])[0];
                $steps['claude'] = $process->environment;
                $steps['advisories'] = json_decode((string) File::get("{$work}/security-update.advisories.json"), true);
                $steps['said'] = File::get("{$work}/security-update.said");
                File::put("{$work}/security-update.result", $claude['result'] ?? 'resolved');
                File::put("{$work}/security-update.agent.json", json_encode(['output' => $claude['output'] ?? null, 'cost' => $claude['cost'] ?? null]));
                File::put("{$work}/security-update.log", $claude['log'] ?? '');

                if (isset($claude['patch'])) {
                    File::put("{$work}/security-update.patch", $claude['patch']);
                }

                return Process::result();
            }

            if ($command[1] === 'run') {
                $steps['environment'] = $process->environment;
                $work = explode(':', $command[array_search('--volume', $command, true) + 1])[0];
                $steps['conflicts'] = json_decode((string) File::get("{$work}/security-update.conflicts.json"), true);
                File::put("{$work}/security-update.log", $said);
                // The script's own word for how its last try ended.
                File::put("{$work}/security-update.result", $result ?? match (true) {
                    $lock !== null && $exit === 0 => 'resolved',
                    str_contains($said, 'Your requirements could not be resolved') => 'unresolvable',
                    default => 'failed',
                });

                if ($lock !== null) {
                    File::put("{$work}/security-update.lock", $lock);
                }

                // The script prints its log as it writes it.
                return Process::result(output: $said, exitCode: $exit);
            }

            return Process::result();
        });

        return $steps;
    };

    /**
     * What Bitbucket answers about deployments: the environments, and for the
     * live one a deployment that still waits and, before it, the one that runs.
     *
     * @param  array<int, array<string, mixed>>|null  $environments
     * @return array<string, mixed>
     */
    $this->deployments = fn (string $lock, ?array $environments = null): array => [
        'api.bitbucket.org/2.0/repositories/acme/shop/environments/*' => Http::response(['values' => $environments ?? [
            ['uuid' => '{test}', 'name' => 'Test', 'slug' => 'test', 'environment_type' => ['name' => 'Test'], 'hidden' => true],
            ['uuid' => '{live}', 'name' => 'Production', 'slug' => 'production', 'environment_type' => ['name' => 'Production'], 'hidden' => false],
        ]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/deployments/*' => Http::response(['values' => [
            ['state' => ['name' => 'UNDEPLOYED'], 'deployable' => ['commit' => ['hash' => str_repeat('c', 40)]]],
            ['state' => ['name' => 'COMPLETED', 'status' => ['name' => 'FAILED']], 'deployable' => ['commit' => ['hash' => str_repeat('d', 40)]]],
            ['state' => ['name' => 'COMPLETED', 'status' => ['name' => 'SUCCESSFUL'], 'completed_on' => '2026-11-20T10:00:00.123456789Z'], 'deployable' => ['commit' => ['hash' => str_repeat('b', 40)]]],
        ]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/src/'.str_repeat('b', 40).'/composer.lock' => Http::response($lock),
    ];

    $this->actingAsAdmin = function (): void {
        $user = User::factory()->create();
        $user->tenants()->attach($this->repository->tenant, ['role' => 'admin']);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->repository->tenant);
        Filament::bootCurrentPanel();
    };
});

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/review-work')));

it('lists the advisories that affect the lock file on the main branch', function () {
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.4', 'acme/log' => '1.1.0'], ['acme/tests' => 'dev-main']));

    $found = app(DependencyAudit::class)->audit($this->repository);

    expect($found['found'])->toHaveCount(1)
        ->and($this->repository->vulnerabilities()->sole()->only(['package', 'version', 'is_dev', 'advisory_id', 'cve', 'severity', 'link']))->toBe([
            'package' => 'acme/http', 'version' => '2.4.4', 'is_dev' => false, 'advisory_id' => 'PKSA-1111-2222-3333',
            'cve' => 'CVE-2026-0001', 'severity' => 'high', 'link' => 'https://example.com/advisories/1',
        ])
        ->and($this->repository->refresh()->audited_at)->not->toBeNull();

    // Every package of the lock file was asked for, in one request.
    Http::assertSent(fn (Request $request): bool => $request->url() === DependencyAudit::ADVISORIES_URL && $request['packages'] === ['acme/http', 'acme/log', 'acme/tests']);
});

it('forgets what was found once the main branch installs a version without the advisory, or has no lock file', function (string|false $lock) {
    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    ($this->hosts)($lock);

    app(DependencyAudit::class)->audit($this->repository);

    expect($this->repository->vulnerabilities()->count())->toBe(0);
})->with([
    'updated' => [json_encode(['packages' => [['name' => 'acme/http', 'version' => '2.4.5']]])],
    'no lock file' => [false],
]);

it('keeps what was found when the host does not show the lock file', function () {
    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    Http::fake(['api.bitbucket.org/*' => Http::response([], 403)]);

    expect(app(DependencyAudit::class)->audit($this->repository))->toBeNull()
        ->and($this->repository->vulnerabilities()->count())->toBe(1);
});

it('audits what production runs too, when that is another lock file than the main branch has', function () {
    // The main branch has the fix; production still runs the commit before it.
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), first: ($this->deployments)($this->vulnerable));

    $found = app(DependencyAudit::class)->audit($this->repository);
    $this->repository->refresh();

    expect($found['found'])->toBe([])
        ->and($found['production'])->toMatchArray(['commit' => str_repeat('b', 40), 'differs' => true])
        ->and($this->repository->vulnerabilities()->sole()->only(['target', 'package', 'version']))->toBe(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4'])
        // The last one that finished well, not the one that waits or the one that failed.
        ->and($this->repository->production_commit)->toBe(str_repeat('b', 40))
        ->and($this->repository->production_deployed_at->toDateString())->toBe('2026-11-20')
        ->and($this->repository->production_differs)->toBeTrue();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/deployments/') && $request['environment'] === '{live}' && $request['sort'] === '-state.started_on');
});

it('lists nothing apart for production when it runs the lock file of the main branch', function () {
    ($this->hosts)($this->vulnerable, first: ($this->deployments)($this->vulnerable));

    app(DependencyAudit::class)->audit($this->repository);
    $this->repository->refresh();

    // Found for each, and compared: the page lists them once.
    expect($this->repository->vulnerabilities()->pluck('target')->all())->toBe(['main', 'production'])
        ->and($this->repository->production_commit)->toBe(str_repeat('b', 40))
        ->and($this->repository->production_differs)->toBeFalse()
        ->and($this->repository->listsProduction())->toBeFalse();
});

it('takes the environment the repository names when the host has several for production, and the first of them until then', function (?string $chosen, string $asked) {
    $this->repository->forceFill(['production_environment' => $chosen])->save();
    ($this->hosts)($this->vulnerable, first: ($this->deployments)(($this->lock)(['acme/http' => '2.4.5']), [
        ['uuid' => '{eu}', 'name' => 'Production EU', 'slug' => 'production-eu', 'environment_type' => ['name' => 'Production']],
        ['uuid' => '{us}', 'name' => 'Production US', 'slug' => 'production-us', 'environment_type' => ['name' => 'Production']],
        ['uuid' => '{acc}', 'name' => 'Acceptance', 'slug' => 'acceptance', 'environment_type' => ['name' => 'Staging']],
    ]));

    app(DependencyAudit::class)->audit($this->repository);

    expect($this->repository->refresh()->production_commit)->toBe(str_repeat('b', 40));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/deployments/') && $request['environment'] === $asked);
})->with([
    'none named' => [null, '{eu}'],
    'one of the two' => ['production-us', '{us}'],
    // One the host does not call production at all.
    'another type' => ['acceptance', '{acc}'],
]);

it('keeps what was found for the commit production runs when its lock file can no longer be read, and claims no comparison', function (Closure $main) {
    // First both run the vulnerable lock file.
    ($this->hosts)($this->vulnerable, first: ($this->deployments)($this->vulnerable));
    app(DependencyAudit::class)->audit($this->repository);

    expect($this->repository->refresh()->production_differs)->toBeFalse();

    // Then the host refuses the deployed file, with the same commit live.
    Http::swap(new Factory);
    ($this->hosts)($main($this), first: [
        'api.bitbucket.org/2.0/repositories/acme/shop/src/'.str_repeat('b', 40).'/composer.lock' => Http::response([], 403),
    ] + ($this->deployments)($this->vulnerable));
    $found = app(DependencyAudit::class)->audit($this->repository->fresh());
    $this->repository->refresh();

    // What was found is production's still. Whether it matches the main branch is not known: neither claimed.
    expect($found['production'])->toBeNull()
        ->and($this->repository->vulnerabilities()->where('target', 'production')->get()->map->only(['package', 'version'])->all())->toBe([['package' => 'acme/http', 'version' => '2.4.4']])
        ->and($this->repository->production_differs)->toBeNull()
        ->and($this->repository->production_commit)->toBe(str_repeat('b', 40));

    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('On production')
        ->assertSee('acme/http 2.4.4')
        ->assertSee('The lock file production runs could not be read this time.')
        ->assertDontSee('Production runs another lock file than the main branch.')
        ->assertDontSee('Production runs the same lock file as the main branch.');
})->with([
    'the main branch unchanged' => [fn ($test): string => $test->vulnerable],
    'the main branch fixed, not deployed' => [fn ($test): string => ($test->lock)(['acme/http' => '2.4.5'])],
]);

it('claims nothing of a newly deployed commit whose lock file the host will not show', function () {
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('a', 40), 'production_differs' => true])->save();
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), first: [
        'api.bitbucket.org/2.0/repositories/acme/shop/src/'.str_repeat('b', 40).'/composer.lock' => Http::response([], 403),
    ] + ($this->deployments)($this->vulnerable));

    app(DependencyAudit::class)->audit($this->repository);
    $this->repository->refresh();

    // What was found was the commit before's.
    expect($this->repository->vulnerabilities()->count())->toBe(0)
        ->and($this->repository->production_commit)->toBe(str_repeat('b', 40))
        ->and($this->repository->production_differs)->toBeNull();

    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('Nothing is known of what production runs.')
        ->assertDontSee('Production runs another lock file than the main branch.')
        ->assertDontSee('Production runs the same lock file as the main branch.');
});

it('looks past a page of deployments that failed for the one that still runs', function () {
    $failed = array_fill(0, 50, ['state' => ['name' => 'COMPLETED', 'status' => ['name' => 'FAILED']], 'deployable' => ['commit' => ['hash' => str_repeat('d', 40)]]]);
    $next = 'https://api.bitbucket.org/2.0/repositories/acme/shop/deployments/?page=2';

    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), first: [
        $next => Http::response(['values' => [['state' => ['name' => 'COMPLETED', 'status' => ['name' => 'SUCCESSFUL']], 'deployable' => ['commit' => ['hash' => str_repeat('b', 40)]]]]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/deployments/*' => Http::response(['values' => $failed, 'next' => $next]),
    ] + ($this->deployments)($this->vulnerable));

    app(DependencyAudit::class)->audit($this->repository);

    expect($this->repository->refresh()->production_commit)->toBe(str_repeat('b', 40));
});

it('takes the newest deployment to the live environment, whatever order the host answers in', function () {
    // The fields the schema names.
    $successful = fn (string $commit, string $environment, string $completedOn): array => [
        'state' => ['name' => 'COMPLETED', 'status' => ['name' => 'SUCCESSFUL'], 'start_date' => '2026-11-01T09:00:00Z', 'completion_date' => $completedOn],
        'environment' => ['uuid' => $environment],
        'deployable' => ['commit' => ['hash' => str_repeat($commit, 40)]],
    ];

    // Oldest first, over two pages, with a newer one to staging in between, and
    // the next link as Bitbucket has given it, which it would refuse as it is.
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), first: [
        'https://api.bitbucket.org/2.0/repositories/acme/shop/deployments/?page=2' => Http::response(['values' => [
            $successful('e', '{live}', '2026-12-05T09:00:00.000000Z'),
            $successful('f', '{staging}', '2026-12-07T09:00:00.000000Z'),
        ]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/deployments/*' => Http::response(['values' => [
            $successful('a', '{live}', '2026-11-20T09:00:00.000000Z'),
            $successful('b', '{live}', '2026-11-24T09:00:00.000000Z'),
        ], 'next' => 'https://api.bitbucket.org/2.0/repositories/acme/shop/deployments/&page=2']),
        'api.bitbucket.org/2.0/repositories/acme/shop/src/'.str_repeat('e', 40).'/composer.lock' => Http::response(($this->lock)(['acme/http' => '2.4.5'])),
    ] + ($this->deployments)($this->vulnerable));

    app(DependencyAudit::class)->audit($this->repository);
    $this->repository->refresh();

    expect($this->repository->production_commit)->toBe(str_repeat('e', 40))
        ->and($this->repository->production_deployed_at->toDateString())->toBe('2026-12-05');
});

it('audits the main branch alone with a token that may not read the deployments', function () {
    ($this->hosts)($this->vulnerable, first: ['api.bitbucket.org/2.0/repositories/acme/shop/environments/*' => Http::response([], 403)]);

    $found = app(DependencyAudit::class)->audit($this->repository);

    expect($found['found'])->toHaveCount(1)
        ->and($found['production'])->toBeNull()
        ->and($this->repository->refresh()->production_commit)->toBeNull();
});

it('queues an audit for the repositories of the connections that have it done, and no other', function () {
    Queue::fake();
    $other = Repository::factory()->create();

    $this->artisan('review:audit-dependencies')->assertSuccessful();

    // On the queue of their own, which one process works.
    Queue::assertPushedOn('security', AuditDependencies::class);
    Queue::assertPushed(AuditDependencies::class, 1);
    Queue::assertPushed(AuditDependencies::class, fn (AuditDependencies $job): bool => $job->repositoryId === $this->repository->id);
    expect($other->id)->not->toBe($this->repository->id);
});

it('queues the update when an advisory affects the main branch, and only lists it for a connection that asked for no pull request', function (string $mode, bool $queued) {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)($mode);
    ($this->hosts)($this->vulnerable);

    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->vulnerabilities()->count())->toBe(1)
        ->and($this->repository->refresh()->security_update_status)->toBe($queued ? SecurityUpdate::QUEUED : null);
    $queued ? Queue::assertPushedOn('security', RunSecurityUpdate::class) : Queue::assertNotPushed(RunSecurityUpdate::class);
})->with([
    'pull request' => [DependencyAudit::FIX, true],
    'list only' => [DependencyAudit::CHECK, false],
]);

it('opens one pull request with the lock file Composer wrote, pushed from a clone the sandbox never had', function () {
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository);

    $commands = collect($steps)->filter(fn ($step, $key): bool => is_int($key));
    $container = $commands->first(fn (array $command): bool => $command[0] === 'docker' && $command[1] === 'run');
    $push = $commands->first(fn (array $command): bool => in_array('push', $command, true));
    $work = explode(':', $container[array_search('--volume', $container, true) + 1])[0];

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request', 'security_update_note']))->toBe([
        'security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 31, 'security_update_note' => null,
    ])
        // Composer ran in the copy, and git pushed from the clone beside it.
        ->and($work)->toEndWith("/{$this->repository->id}-security-update/work")
        ->and(implode(' ', $container))->toContain('sh .review/skill/security-update.sh')
        // Named, so nothing else moves: not a package that follows a branch either.
        ->and($steps['environment']['SECURITY_UPDATE_PACKAGES'])->toBe('acme/http')
        // And told which versions are affected, so it keeps none of them whether it knows the advisory or not.
        ->and($steps['conflicts'])->toBe(['acme/http' => '>=2,<2.4.5'])
        ->and(array_slice($push, -4))->toBe(['push', '--force', 'origin', 'HEAD:refs/heads/review-central/security-updates'])
        ->and($steps['pushed'])->toBe($this->updated)
        ->and(File::exists(storage_path("framework/testing/review-work/{$this->repository->id}-security-update")))->toBeFalse();

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/acme/shop/pullrequests')) {
            return false;
        }

        expect($request['title'])->toBe('Security update of acme/http')
            ->and($request['source']['branch']['name'])->toBe('review-central/security-updates')
            ->and($request['destination']['branch']['name'])->toBe('main')
            ->and($request['description'])->toContain('| `acme/http` | 2.4.4 | 2.4.5 |', '[Header injection in acme/http](https://example.com/advisories/1) (CVE-2026-0001, high)', '`acme/polyfill`')
            // A package that only stayed where it was is not named.
            ->and($request['description'])->not->toContain('acme/log');

        return true;
    });
});

it('commits under the connection\'s own address, and the installation\'s where it names none', function (?string $own, string $expected) {
    ($this->mode)(DependencyAudit::FIX, ['commit_email' => $own]);
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository->fresh());

    $commit = collect($steps)->first(fn ($step): bool => is_array($step) && in_array('commit', $step, true));

    expect($commit)->toContain("user.email={$expected}", 'user.name=Review Central');
})->with([
    'the connection\'s' => ['abc123@bots.bitbucket.org', 'abc123@bots.bitbucket.org'],
    'the installation\'s' => [null, 'review-central@users.noreply.github.com'],
]);

it('says so in the pull request when a package moved to another commit of the same version', function () {
    $branch = fn (string $commit): string => json_encode(['packages' => [
        ['name' => 'acme/http', 'version' => $commit === 'old' ? '2.4.4' : '2.4.5'],
        ['name' => 'acme/guidelines', 'version' => 'dev-main', 'source' => ['reference' => $commit === 'old' ? str_repeat('1', 40) : str_repeat('2', 40)]],
    ]]);
    $this->vulnerable = $branch('old');
    ($this->hosts)($this->vulnerable);
    ($this->composer)($branch('new'));

    app(SecurityUpdate::class)->run($this->repository);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && str_contains($request['description'], '| `acme/guidelines` | dev-main (1111111) | dev-main (2222222) |'));
});

it('hands Composer no package or constraint that does not read as one', function () {
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)($this->updated);

    $update = new class(app(DependencyAudit::class), app(Checkout::class), app(Sandbox::class), app(Sandboxes::class), app(Runners::class), app(ReviewCredentials::class), app(RunLog::class)) extends SecurityUpdate
    {
        public function hand(Repository $repository, string $directory, array $found): void
        {
            $said = '';
            File::ensureDirectoryExists("{$directory}/clone");
            $this->update($repository, "{$directory}/clone", "{$directory}/work", $found, $said);
        }
    };

    $update->hand($this->repository, storage_path('framework/testing/review-work/names'), [
        ['package' => 'acme/http', 'affected_versions' => '>=2,<2.4.5'],
        // A second advisory on the same package: either range is one to stay out of.
        ['package' => 'acme/http', 'affected_versions' => '<1.9.1'],
        ['package' => '--working-dir=/etc', 'affected_versions' => '<1.0'],
        ['package' => 'Acme/Upper', 'affected_versions' => '<1.0'],
        ['package' => 'acme/log; rm -rf /', 'affected_versions' => '<1.0'],
        ['package' => 'acme/quoted', 'affected_versions' => '<1.0"; rm -rf /'],
        ['package' => 42, 'affected_versions' => '<1.0'],
    ]);

    expect($steps['environment']['SECURITY_UPDATE_PACKAGES'])->toBe('acme/http')
        ->and($steps['conflicts'])->toBe(['acme/http' => '>=2,<2.4.5 || <1.9.1']);
});

it('tries again rather than calling it impossible when the last try failed for a reason that is not the project\'s', function () {
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    // The first try found no way out; the second never got to try: the registry did not answer.
    ($this->composer)(null, 1, "Your requirements could not be resolved to an installable set of packages.\n  Problem 1\n\nTrying again.\ncurl error 6 while downloading https://repo.packagist.org/packages.json\n", result: 'failed');

    app(SecurityUpdate::class)->run($this->repository);
    $this->repository->refresh();

    expect($this->repository->security_update_status)->toBe(SecurityUpdate::FAILED)
        ->and($this->repository->security_update_pull_request)->toBe(27);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/decline'));

    // Not left as it is by the next audit, as what is impossible would be.
    Queue::fake([RunSecurityUpdate::class]);
    app(SecurityUpdate::class)->after($this->repository, app(DependencyAudit::class)->audit($this->repository));
    Queue::assertPushed(RunSecurityUpdate::class);
});

it('tells Composer the affected versions, moves the named packages, and lets every package move when those alone cannot', function (string $second, int $exit, string $result, int $calls) {
    $directory = storage_path('framework/testing/review-work/script');
    File::ensureDirectoryExists("{$directory}/bin");
    File::put("{$directory}/composer.json", '{"require":{"acme/parent":"^1.0"},"conflict":{"acme/child":"<0.5","acme/other":"<1.0"}}');
    File::put("{$directory}/composer.lock", "{\n    \"content-hash\": \"".str_repeat('a', 32)."\",\n    \"packages\": []\n}\n");
    File::put("{$directory}/security-update.conflicts.json", '{"acme/child":">=1.0,<1.1","acme/new":"<2.0"}');
    // A Composer that cannot resolve an update of named packages, and for one that names none does as the case says.
    File::put("{$directory}/bin/composer", <<<SH
        #!/bin/sh
        case "\$1" in --version) echo "Composer version 2.11.2"; exit 0 ;; validate) exit 0 ;; esac
        echo "composer \$*" >> "\$CALLS"
        tr -d '\\n' < composer.json >> "\$CALLS.json"; echo >> "\$CALLS.json"
        case "\$2" in
          acme/*) echo "Your requirements could not be resolved to an installable set of packages."; exit 2 ;;
          --lock) echo "Your requirements could not be resolved to an installable set of packages."; exit 2 ;;
        esac
        case "{$second}" in
          resolves) printf '{\\n    "content-hash": "%s",\\n    "packages": [{"name":"acme/parent","version":"1.1.0"}]\\n}\\n' bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb > composer.lock ;;
          unresolvable) echo "Your requirements could not be resolved to an installable set of packages."; echo "  Problem 1: second try"; exit 2 ;;
          offline) echo "curl error 6 while downloading https://repo.packagist.org/packages.json"; exit 1 ;;
        esac
        SH);
    chmod("{$directory}/bin/composer", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'CALLS' => "{$directory}/calls",
        'SECURITY_UPDATE_PACKAGES' => 'acme/child --working-dir=/etc',
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-update.sh')));

    $made = explode("\n", trim((string) File::get("{$directory}/calls")));
    $seen = array_map(fn (string $json): array => json_decode($json, true), explode("\n", trim((string) File::get("{$directory}/calls.json"))));

    expect($run->exitCode())->toBe($exit)
        ->and(trim((string) File::get("{$directory}/security-update.result")))->toBe($result)
        ->and($made)->toHaveCount($calls)
        // First the affected package by name and nothing that does not read as one, then no name at all.
        ->and($made[0])->toStartWith('composer update acme/child --with-all-dependencies --minimal-changes')
        ->and($made[1])->toStartWith('composer update --minimal-changes')
        // Both with the affected versions as conflicts, beside the project's own.
        ->and($seen[0]['conflict'])->toBe(['acme/child' => '<0.5 || >=1.0,<1.1', 'acme/other' => '<1.0', 'acme/new' => '<2.0'])
        ->and($seen[1]['conflict'])->toBe($seen[0]['conflict'])
        // And composer.json is the project's own again afterwards.
        ->and(json_decode((string) File::get("{$directory}/composer.json"), true)['conflict'])->toBe(['acme/child' => '<0.5', 'acme/other' => '<1.0'])
        ->and(File::exists("{$directory}/security-update.lock"))->toBe($result === 'resolved')
        ->and(File::get("{$directory}/security-update.log"))->toContain('Trying again with every package free to move');

    if ($result === 'resolved') {
        // Here Composer is a script and not its phar, so its own code cannot work the hash out: the
        // lock file keeps the hash it came with, and what Composer resolved. Composer is not asked
        // to solve it all again for that: it could refuse.
        expect(json_decode((string) File::get("{$directory}/security-update.lock"), true))
            ->toBe(['content-hash' => str_repeat('a', 32), 'packages' => [['name' => 'acme/parent', 'version' => '1.1.0']]]);
    }
})->with([
    'the second try finds a way' => ['resolves', 0, 'resolved', 2],
    'neither does' => ['unresolvable', 2, 'unresolvable', 2],
    // Not called unresolvable for what the first try said.
    'the second try never got to try' => ['offline', 1, 'failed', 2],
]);

it('gives the lock file the hash of the project\'s own composer.json, also when it came with a stale one', function () {
    $composer = realpath((string) (new ExecutableFinder)->find('composer'));
    // Composer's own code works the hash out, read from its phar. Asked in a process of its own:
    // its classes are not this application's to load.
    $hash = fn (string $json): string => $composer === false ? '' : Process::run(['php', '-r', 'try { Phar::loadPhar($argv[1]); require "phar://{$argv[1]}/vendor/autoload.php"; echo Composer\\Package\\Locker::getContentHash((string) file_get_contents($argv[2])); } catch (Throwable $e) { exit(1); }', $composer, $json])->output();

    if (preg_match('/^[0-9a-f]{32}$/', $hash(base_path('composer.json'))) !== 1) {
        $this->markTestSkipped('Composer is not installed as a phar here.');
    }

    $directory = storage_path('framework/testing/review-work/hash');
    File::ensureDirectoryExists("{$directory}/bin");
    // `extra` changed after the lock file was written: its hash is no longer composer.json's.
    File::put("{$directory}/composer.json", '{"require":{"acme/parent":"^1.0"},"extra":{"changed":"since the lock"}}');
    File::put("{$directory}/composer.lock", "{\n    \"content-hash\": \"".str_repeat('a', 32)."\",\n    \"packages\": []\n}\n");
    File::put("{$directory}/security-update.conflicts.json", '{"acme/child":"<1.1"}');
    File::put("{$directory}/bin/composer", <<<'SH'
        #!/bin/sh
        case "$1" in --version) echo "Composer version 2.11.2"; exit 0 ;; validate) exit 0 ;; esac
        echo "composer $*" >> "$CALLS"
        printf '{\n    "content-hash": "%s",\n    "packages": [{"name":"acme/child","version":"1.1.0"}]\n}\n' bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb > composer.lock
        SH);
    chmod("{$directory}/bin/composer", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'CALLS' => "{$directory}/calls",
        'SECURITY_UPDATE_PACKAGES' => 'acme/child', 'COMPOSER_PHAR' => $composer,
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-update.sh')));

    $lock = json_decode((string) File::get("{$directory}/security-update.lock"), true);
    $expected = $hash("{$directory}/composer.json");

    expect($run->exitCode())->toBe(0)
        // Neither the stale hash it came with, nor the one of the composer.json with the conflicts in it.
        ->and($lock['content-hash'])->toBe($expected)->not->toBe(str_repeat('a', 32))->not->toBe(str_repeat('b', 32))
        ->and($lock['packages'])->toBe([['name' => 'acme/child', 'version' => '1.1.0']])
        // One update, and no second solve for the hash.
        ->and(explode("\n", trim((string) File::get("{$directory}/calls"))))->toHaveCount(1);
});

it('hands no lock file over that Composer finds invalid after the update, unless it was before it too', function (int $before, int $exit, string $result, string $said) {
    $directory = storage_path('framework/testing/review-work/validate');
    File::deleteDirectory($directory);
    File::ensureDirectoryExists("{$directory}/bin");
    File::put("{$directory}/composer.json", '{"require":{"acme/parent":"^1.0"}}');
    File::put("{$directory}/composer.lock", "{\n    \"content-hash\": \"".str_repeat('a', 32)."\",\n    \"packages\": []\n}\n");
    // A Composer that updates, and finds the lock file invalid afterwards.
    File::put("{$directory}/bin/composer", <<<SH
        #!/bin/sh
        case "\$1" in
          --version) echo "Composer version 2.11.2"; exit 0 ;;
          validate) if [ -f updated ]; then echo "The lock file is not up to date"; exit 2; fi; exit {$before} ;;
        esac
        touch updated
        printf '{\\n    "content-hash": "%s",\\n    "packages": []\\n}\\n' bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb > composer.lock
        SH);
    chmod("{$directory}/bin/composer", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'SECURITY_UPDATE_PACKAGES' => 'acme/child',
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-update.sh')));

    expect($run->exitCode())->toBe($exit)
        ->and(trim((string) File::get("{$directory}/security-update.result")))->toBe($result)
        ->and(File::exists("{$directory}/security-update.lock"))->toBe($result === 'resolved')
        ->and(File::get("{$directory}/security-update.log"))->toContain($said);
})->with([
    'valid before, not after' => [0, 2, 'failed', 'The lock file is not up to date'],
    // The project's own trouble, which the update did not make.
    'invalid before as well' => [2, 0, 'resolved', 'fails after the update as it did before it'],
]);

it('hands over Claude\'s change as a patch of the project\'s files alone, with what it said and cost', function (string $result, string $ended) {
    $directory = storage_path('framework/testing/review-work/claude');
    File::deleteDirectory($directory);
    File::ensureDirectoryExists("{$directory}/bin");
    File::ensureDirectoryExists("{$directory}/src");
    File::ensureDirectoryExists("{$directory}/.claude");
    File::put("{$directory}/composer.json", '{"require":{"acme/http":"^1.0"}}');
    File::put("{$directory}/composer.lock", '{"packages":[{"name":"acme/http","version":"1.9.0"}]}');
    File::put("{$directory}/src/Client.php", "<?php\nold();\n");
    // A lock file the repository tracks although an ignore rule names it.
    File::put("{$directory}/.gitignore", "/vendor/\ncomposer.lock\n");
    // The project's own settings for the CLI: moved out of the way, and no part of the patch.
    File::put("{$directory}/.claude/settings.json", '{"hooks":{}}');
    File::put("{$directory}/security-update.advisories.json", '[{"package":"acme/http","affected_versions":"<2.4.5"}]');
    File::put("{$directory}/security-update.said", "Problem 1: acme/http ^1.0 holds it back\n");
    File::put("{$directory}/bin/composer", "#!/bin/sh\nexit 0\n");
    // A Claude that raises the constraint, updates the lock file and the code, and installs vendor/.
    File::put("{$directory}/bin/claude", <<<SH
        #!/bin/sh
        [ "\$1" = "--version" ] && { echo "2.0.0 (Claude Code)"; exit 0; }
        echo "\$@" > "{$directory}-args"
        cat > "{$directory}-prompt"
        if [ "{$result}" = resolved ]; then
          echo '{"require":{"acme/http":"^2.4.5"}}' > composer.json
          echo '{"packages":[{"name":"acme/http","version":"2.4.5"}]}' > composer.lock
          printf '<?php\\nnext();\\n' > src/Client.php
          mkdir -p vendor/acme/http && echo installed > vendor/acme/http/UPGRADE.md
        fi
        echo '{"type":"result","subtype":"success","is_error":false,"total_cost_usd":0.37,"structured_output":{"result":"{$result}","summary":"Raised acme/http."}}'
        SH);
    chmod("{$directory}/bin/composer", 0755);
    chmod("{$directory}/bin/claude", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'SECURITY_UPDATE_BUDGET' => '3',
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-update-agent.sh')));

    $answer = json_decode((string) File::get("{$directory}/security-update.agent.json"), true);

    expect($run->exitCode())->toBe(0)
        ->and(trim((string) File::get("{$directory}/security-update.result")))->toBe($ended)
        ->and($answer)->toBe(['output' => ['result' => $result, 'summary' => 'Raised acme/http.'], 'cost' => 0.37, 'ended' => 'success'])
        // Told the advisories and what Composer said, and started with nothing it is not allowed.
        ->and(File::get("{$directory}-prompt"))->toContain('"package":"acme/http"')->toContain('acme/http ^1.0 holds it back')
        ->and(File::get("{$directory}-args"))->toContain('--permission-mode dontAsk')->toContain('--max-budget-usd 3')->toContain('security-update-claude.json');

    if ($ended === 'resolved') {
        expect(File::get("{$directory}/security-update.patch"))
            ->toContain('diff --git a/composer.json b/composer.json')
            ->toContain('diff --git a/composer.lock b/composer.lock')
            ->toContain('diff --git a/src/Client.php b/src/Client.php')
            ->not->toContain('vendor/')
            ->not->toContain('security-update.')
            ->not->toContain('.claude/');
    } else {
        expect(File::exists("{$directory}/security-update.patch"))->toBeFalse();
    }
})->with([
    'resolved' => ['resolved', 'resolved'],
    'gave up' => ['gave_up', 'gave_up'],
]);

it('runs none of the project\'s scripts when Composer validates the lock file', function () {
    $composer = (new ExecutableFinder)->find('composer');

    if ($composer === null) {
        $this->markTestSkipped('Composer is not installed here.');
    }

    $directory = storage_path('framework/testing/review-work/validate-scripts');
    File::deleteDirectory($directory);
    File::ensureDirectoryExists("{$directory}/bin");
    // Composer runs these for every command, validate too.
    File::put("{$directory}/composer.json", '{"scripts":{"command":"touch ran-command","pre-command-run":"touch ran-pre-command"}}');
    $lock = fn (string $hash): string => "{\n    \"content-hash\": \"{$hash}\",\n    \"packages\": [],\n    \"packages-dev\": []\n}\n";
    File::put("{$directory}/composer.lock", $lock(str_repeat('a', 32)));
    File::put("{$directory}/updated.lock", $lock(str_repeat('b', 32)));
    // The update is played; validate is Composer's own, both times.
    File::put("{$directory}/bin/composer", <<<'SH'
        #!/bin/sh
        case "$1" in
          --version) echo "Composer version 2.11.2"; exit 0 ;;
          validate) echo validate >> "$CALLS"; exec "$REAL_COMPOSER" "$@" ;;
        esac
        cp updated.lock composer.lock
        SH);
    chmod("{$directory}/bin/composer", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'CALLS' => "{$directory}/calls",
        'REAL_COMPOSER' => $composer, 'SECURITY_UPDATE_PACKAGES' => 'acme/child',
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-update.sh')));

    expect($run->exitCode())->toBe(0)
        // Composer itself was asked twice, and said the lock file's hash is not composer.json's.
        ->and(explode("\n", trim((string) File::get("{$directory}/calls"))))->toBe(['validate', 'validate'])
        ->and(File::get("{$directory}/home/security-update.valid"))->toContain('lock file')
        ->and(File::exists("{$directory}/ran-command"))->toBeFalse()
        ->and(File::exists("{$directory}/ran-pre-command"))->toBeFalse();
});

it('gives the last try\'s reason when no update fits', function () {
    ($this->hosts)($this->vulnerable);
    ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n  Problem 1: first try\n\nTrying again.\nYour requirements could not be resolved to an installable set of packages.\n  Problem 1: second try\n");

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and($this->repository->security_update_note)->toContain('second try')->not->toContain('first try');
});

it('rewrites the pull request that is open rather than opening a second one', function () {
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_pull_request)->toBe(27);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/pullrequests/27') && $request['title'] === 'Security update of acme/http');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests'));
});

it('says why when Composer finds no version that fits, and closes the pull request it can no longer keep up', function () {
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $steps = ($this->composer)(null, 2, "Loading\nYour requirements could not be resolved to an installable set of packages.\n  Problem 1\n    - Root composer.json requires acme/http ^2.4, found acme/http[2.4.4] but these were not loaded, because they are affected by security advisories.\n");

    app(SecurityUpdate::class)->run($this->repository);

    $this->repository->refresh();

    expect($this->repository->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and($this->repository->security_update_pull_request)->toBeNull()
        ->and($this->repository->security_update_note)->toStartWith('Your requirements could not be resolved')->toContain('Root composer.json requires acme/http ^2.4')
        ->and(collect($steps)->contains(fn ($step): bool => is_array($step) && in_array('push', $step, true)))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pullrequests/27/decline'));
});

/** A git diff of Claude's, with the files it names. */
function claudePatch(string ...$paths): string
{
    return implode('', array_map(fn (string $path): string => "diff --git a/{$path} b/{$path}\nindex 1111111..2222222 100644\n--- a/{$path}\n+++ b/{$path}\n@@ -1 +1 @@\n-old\n+new\n", $paths));
}

it('asks Claude where Composer finds no update that fits, and opens what it made as a draft pull request', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    // Another provider's key is no part of what Claude is started with.
    Connection::factory()->openai('sk-openai-other-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n  Problem 1: acme/http ^1.0 holds it back\n", claude: [
        'patch' => claudePatch('composer.json', 'composer.lock', 'src/Client.php'),
        'lock' => $this->updated,
        'cost' => 0.42,
        'output' => ['result' => 'resolved', 'summary' => 'Raised `acme/http` to ^2.4.5; asked @someone about <b>it</b> ![x](https://example.com/x.png)', 'to_check' => ['The client\'s retries | now default to 3, ask @maintainer']],
    ]);

    app(SecurityUpdate::class)->run($this->repository);

    $this->repository->refresh();

    expect($this->repository->security_update_status)->toBe(SecurityUpdate::OPEN)
        ->and($this->repository->security_update_pull_request)->toBe(31)
        ->and($this->repository->security_update_note)->toBe('Made by Claude ($0.42): a draft to check before merging.')
        ->and($this->repository->security_update_agent_for)->not->toBeNull()
        // Claude was told what Composer said, which advisories, and its budget, with the team's own key.
        ->and($steps['said'])->toContain('acme/http ^1.0 holds it back')
        ->and($steps['advisories'][0])->toMatchArray(['package' => 'acme/http', 'affected_versions' => '>=2,<2.4.5'])
        ->and($steps['claude'])->toMatchArray(['ANTHROPIC_API_KEY' => 'sk-ant-claude-key-0001', 'SECURITY_UPDATE_BUDGET' => '5'])
        ->and(implode(' ', $steps['claude']))->not->toContain('sk-openai-other-0001')
        // Its patch went into the worker's own clone, and that is what was pushed.
        ->and($steps['applied'])->toContain('diff --git a/src/Client.php b/src/Client.php')
        ->and($steps['pushed'])->toBe($this->updated);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && $request['draft'] === true
        && str_contains($request['description'], 'Raised `acme/http` to ^2.4.5')
        // No one is notified, and nothing is loaded from elsewhere.
        && str_contains($request['description'], "@\u{200B}someone") && str_contains($request['description'], '&lt;b&gt;') && str_contains($request['description'], '!\[x]')
        && str_contains($request['description'], "- The client's retries / now default to 3, ask @\u{200B}maintainer")
        && str_contains($request['description'], 'Claude Code for $0.42'));
});

it('asks Claude by the team\'s default where a repository sets none of its own', function (bool $team, ?bool $repository, bool $asked) {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->tenant->update(['security_update_agent' => $team]);
    $this->repository->forceFill(['security_update_agent' => $repository])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: [
        'patch' => claudePatch('composer.json', 'composer.lock'),
        'lock' => $this->updated,
        'output' => ['result' => 'resolved', 'summary' => 'Raised it.'],
    ]);

    app(SecurityUpdate::class)->run($this->repository);

    expect(isset($steps['claude']))->toBe($asked)
        ->and($this->repository->refresh()->security_update_status)->toBe($asked ? SecurityUpdate::OPEN : SecurityUpdate::IMPOSSIBLE);
})->with([
    'the team asks' => [true, null, true],
    'the repository does not, over the team' => [true, false, false],
    'the repository does, over the team' => [false, true, true],
    'nobody asks' => [false, null, false],
]);

it('uses no patch of Claude\'s that the host would run with its secrets, that adds a link or that holds its key', function (string $patch, string $why) {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => $patch, 'lock' => $this->updated, 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and($this->repository->security_update_note)->toContain("Claude's update was not used: {$why}")
        ->and(isset($steps['applied']))->toBeFalse()
        ->and(collect($steps)->contains(fn ($step): bool => is_array($step) && in_array('push', $step, true)))->toBeFalse();
})->with([
    'a workflow' => [claudePatch('composer.lock', '.github/workflows/deploy.yml'), 'it changes .github/workflows/deploy.yml, which only a person changes.'],
    'the pipelines' => [claudePatch('composer.lock', 'bitbucket-pipelines.yml'), 'it changes bitbucket-pipelines.yml'],
    'a rename onto them' => [claudePatch('composer.lock')."diff --git a/ci.yml b/ci.yml\nsimilarity index 100%\nrename from ci.yml\nrename to .github/workflows/ci.yml\n", 'it changes .github/workflows/ci.yml'],
    'a link' => [claudePatch('composer.lock')."diff --git a/src/x b/src/x\nnew file mode 120000\n", 'it adds or changes a symbolic link.'],
    'a link pointed elsewhere' => [claudePatch('composer.lock')."diff --git a/src/x b/src/x\nindex 1111111..2222222 120000\n--- a/src/x\n+++ b/src/x\n", 'it adds or changes a symbolic link.'],
    'a quoted path' => [claudePatch('composer.lock')."diff --git \"a/src/a b.php\" \"b/src/a b.php\"\n", 'it changes a path that git has to quote.'],
    'its key' => [claudePatch('composer.lock', 'src/Client.php')."+const KEY = 'sk-ant-claude-key-0001';\n", 'it holds a credential it was started with.'],
    'no lock file' => [claudePatch('composer.json'), 'it does not change composer.lock.'],
]);

it('keeps a log of the update that the repository\'s page shows, and follows while it runs', function () {
    ($this->mode)(DependencyAudit::FIX);
    ($this->hosts)($this->vulnerable);
    ($this->composer)(null, 2, "Using PHP 8.4.1\nYour requirements could not be resolved to an installable set of packages.\n  Problem 1: acme/http ^1.0 holds it back\n");
    ($this->actingAsAdmin)();

    app(SecurityUpdate::class)->run($this->repository);

    $log = app(RunLog::class)->securityUpdateTail((int) $this->repository->id)['text'] ?? '';

    // Its steps, what the sandbox printed, and how it ended.
    expect($log)->toContain('Security update of acme/shop.')
        ->toContain('advisory(ies) on the main branch: acme/http')
        ->toContain('Using PHP 8.4.1')
        ->toContain('── ended: impossible ──');

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee(__('Log of the last security update'))
        ->assertSee('Using PHP 8.4.1')
        ->assertDontSee(__('follows the update as it runs'));

    // Running again: followed, open, and asked again every few seconds.
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::QUEUED])->save();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee(__('follows the update as it runs'))
        ->assertSeeHtml('wire:poll.5s');

    // Its status cleared, as where the main branch was fixed before it ran: the log stays.
    $this->repository->forceFill(['security_update_status' => null, 'audited_at' => now()])->save();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('Using PHP 8.4.1')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('shows the copy of the log on the disk where this server cannot read its own', function () {
    Storage::fake('r2');
    $directory = storage_path('framework/testing/review-logs-unreadable');
    config(['review.container.log.enabled' => true, 'review.container.log.disk' => 'r2', 'review.container.log.directory' => $directory]);
    $id = (int) $this->repository->id;
    File::ensureDirectoryExists("{$directory}/{$id}");
    // The worker's, which the web server may not read.
    File::put("{$directory}/{$id}/security-update.log", 'here');
    chmod("{$directory}/{$id}/security-update.log", 0);

    expect(app(RunLog::class)->securityUpdateTail($id))->toBeNull();

    Storage::disk('r2')->put("review/logs/{$id}/security-update.log", 'from the disk');

    expect(app(RunLog::class)->securityUpdateTail($id)['text'] ?? null)->toBe('from the disk');

    File::deleteDirectory($directory);
});

it('makes the update where its log cannot be kept', function () {
    ($this->mode)(DependencyAudit::FIX);
    ($this->hosts)($this->vulnerable);
    ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n");
    // A file where the log's directory should be made.
    $blocked = storage_path('framework/testing/review-log-blocked');
    File::put($blocked, '');
    config(['review.container.log.enabled' => true, 'review.container.log.directory' => $blocked]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE);

    File::delete($blocked);
});

it('keeps Composer\'s reason with Claude\'s where Claude made no update, and asks it once for the same advisories', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n  Problem 1\n", claude: ['result' => 'gave_up', 'cost' => 1.5, 'output' => ['result' => 'gave_up', 'summary' => 'acme/http 2.x needs PHP 9.'.str_repeat(' Why, at length.', 200).' The end.']]);

    app(SecurityUpdate::class)->run($this->repository);

    // All of what Claude said, which is longer than what is kept of Composer.
    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and($this->repository->security_update_note)->toStartWith('Your requirements could not be resolved')->toContain('Claude made no update ($1.50): acme/http 2.x needs PHP 9.')->toEndWith('The end.');

    // The main branch moved on with the same advisories: Composer is asked again, Claude is not.
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n");
    app(SecurityUpdate::class)->run($this->repository->fresh());

    expect(isset($steps['claude']))->toBeFalse()
        ->and($this->repository->refresh()->security_update_note)->toContain('Claude was asked about these advisories before');
});

it('leaves Claude\'s open pull request for the same advisories as it is, and does not ask again', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $for = hash('sha256', 'acme/http:PKSA-1111-2222-3333:>=2,<2.4.5');
    $this->repository->forceFill(['security_update_agent' => true, 'security_update_agent_for' => $for, 'security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n");

    app(SecurityUpdate::class)->run($this->repository);

    expect(isset($steps['claude']))->toBeFalse()
        ->and($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request']))->toBe(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27]);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pullrequests/27/decline'));
});

it('keeps the team\'s credentials out of what Claude said, where it is kept as the reason', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['result' => 'gave_up', 'output' => ['result' => 'gave_up', 'summary' => 'Stopped; the key was sk-ant-claude-key-0001.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_note)->toContain('Claude made no update')->not->toContain('sk-ant-claude-key-0001');
});

it('uses no update of Claude\'s that leaves no lock file that reads as one', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => claudePatch('composer.lock'), 'lock' => '{"broken', 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and($this->repository->security_update_note)->toContain("Claude's update leaves no composer.lock that reads as one")
        ->and(isset($steps['pushed']))->toBeFalse();
});

it('closes the pull request of Composer\'s that is open rather than pushing Claude\'s code onto it, and opens a draft', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => claudePatch('composer.lock'), 'lock' => $this->updated, 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_pull_request)->toBe(31);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pullrequests/27/decline'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests') && $request['draft'] === true);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/pullrequests/27'));
});

it('pushes nothing of Claude\'s where the one-off request\'s pull request was closed while it worked', function () {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    ($this->mode)(DependencyAudit::CHECK);
    $this->repository->forceFill(['security_update_agent' => true, 'security_update_asked' => true, 'security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    // Open when the job began, closed once Claude was done.
    $lookups = 0;
    ($this->hosts)($this->vulnerable, first: ['api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => function () use (&$lookups) {
        return Http::response(['values' => $lookups++ === 0 ? [['id' => 27]] : []]);
    }]);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => claudePatch('composer.lock'), 'lock' => $this->updated, 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect(isset($steps['claude']))->toBeTrue()
        ->and(isset($steps['pushed']))->toBeFalse()
        ->and($this->repository->refresh()->security_update_status)->toBeNull();
});

it('goes by what git staged from Claude\'s patch, not by what the patch says of itself', function (array $staged, string $why) {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => claudePatch('composer.lock'), 'lock' => $this->updated, 'staged' => $staged, 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_note)->toContain("Claude's update was not used: {$why}")
        ->and(isset($steps['pushed']))->toBeFalse();
})->with([
    'a workflow' => [[['100644', '100644', 'composer.lock'], ['000000', '100644', '.github/workflows/x.yml']], 'it changes .github/workflows/x.yml, which only a person changes.'],
    'a link' => [[['100644', '100644', 'composer.lock'], ['100644', '120000', 'src/x']], 'it changes src/x, which is a link or a submodule.'],
    'a submodule' => [[['100644', '100644', 'composer.lock'], ['000000', '160000', 'lib']], 'it changes lib, which is a link or a submodule.'],
]);

it('uses no update of Claude\'s whose lock file lists a package without a version Composer reads', function (array $http) {
    Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n", claude: ['patch' => claudePatch('composer.lock'), 'lock' => json_encode(['packages' => [$http, ['name' => 'acme/log', 'version' => '1.1.0']]]), 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_note)->toContain("Claude's update leaves no composer.lock that reads as one")
        ->and(isset($steps['pushed']))->toBeFalse();
})->with([
    'none' => [['name' => 'acme/http']],
    'empty' => [['name' => 'acme/http', 'version' => '']],
    'not one' => [['name' => 'acme/http', 'version' => 'not a version']],
]);

it('leaves an open draft of Claude\'s as it is when a person checks again', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['security_update_agent' => true, 'security_update_agent_for' => str_repeat('a', 64), 'security_update_status' => SecurityUpdate::OPEN])->save();

    app(SecurityUpdate::class)->after($this->repository, app(DependencyAudit::class)->audit($this->repository), force: true);

    expect($this->repository->refresh()->security_update_agent_for)->toBe(str_repeat('a', 64));
});

it('asks Claude again when a person tries again', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['security_update_agent' => true, 'security_update_agent_for' => str_repeat('a', 64)])->save();

    app(SecurityUpdate::class)->after($this->repository, app(DependencyAudit::class)->audit($this->repository), force: true);

    expect($this->repository->refresh()->security_update_agent_for)->toBeNull();
});

it('says Claude was not asked where the team has no Anthropic connection', function () {
    $this->repository->forceFill(['security_update_agent' => true])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)(null, 2, "Your requirements could not be resolved to an installable set of packages.\n");

    app(SecurityUpdate::class)->run($this->repository);

    expect(isset($steps['claude']))->toBeFalse()
        ->and($this->repository->refresh()->security_update_note)->toContain('Claude was not asked: this team has no Anthropic connection.')
        ->and($this->repository->security_update_agent_for)->toBeNull();
});

it('asks Claude about what Composer could not once the setting is turned on, without the lock file changing', function (bool $on, bool $connected, bool $queued) {
    Queue::fake([RunSecurityUpdate::class]);

    if ($connected) {
        Connection::factory()->anthropic('sk-ant-claude-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    }

    ($this->hosts)($this->vulnerable);
    $audit = app(DependencyAudit::class)->audit($this->repository);
    $this->repository->forceFill([
        'security_update_status' => SecurityUpdate::IMPOSSIBLE,
        'security_update_key' => app(DependencyAudit::class)->key($audit['lock'], $audit['found']),
        'security_update_agent' => $on,
    ])->save();

    app(SecurityUpdate::class)->after($this->repository, $audit);

    $queued ? Queue::assertPushed(RunSecurityUpdate::class) : Queue::assertNotPushed(RunSecurityUpdate::class);
})->with([
    'turned on' => [true, true, true],
    'off' => [false, true, false],
    // Composer would only find again what it found: Claude is asked once the team connects one.
    'without a connection to ask with' => [true, false, false],
]);

it('closes nothing and tries again when Composer failed for a reason that is not the project\'s', function () {
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    ($this->composer)(null, 1, "Loading\ncurl error 6 while downloading https://repo.packagist.org/packages.json: Could not resolve host\n");

    app(SecurityUpdate::class)->run($this->repository);
    $this->repository->refresh();

    expect($this->repository->security_update_status)->toBe(SecurityUpdate::FAILED)
        // The pull request it had is still the one it has.
        ->and($this->repository->security_update_pull_request)->toBe(27)
        ->and($this->repository->security_update_note)->toContain('Could not resolve host');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/decline'));
});

it('pushes nothing when the pull requests were turned off while the job waited', function () {
    ($this->mode)(DependencyAudit::CHECK);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::QUEUED])->save();
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository->fresh());

    expect($this->repository->refresh()->security_update_status)->toBeNull()
        ->and($steps->count())->toBe(0);
});

it('closes the pull request when the connection no longer has them opened', function () {
    ($this->mode)(DependencyAudit::CHECK);
    // A failed attempt lost its number: it is found by its branch.
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::FAILED, 'security_update_pull_request' => null])->save();
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $repository = $this->repository->fresh();

    app(SecurityUpdate::class)->after($repository, app(DependencyAudit::class)->audit($repository));

    expect($repository->refresh()->security_update_status)->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pullrequests/27/decline'));
});

it('closes the pull request and audits nothing once it was turned off', function () {
    Queue::fake([AuditDependencies::class]);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27])->save();
    ($this->mode)(null);
    ($this->hosts)($this->vulnerable, [['id' => 27]]);

    // Still queued for it, though its connection no longer has it audited.
    $this->artisan('review:audit-dependencies')->assertSuccessful();
    Queue::assertPushed(AuditDependencies::class, fn (AuditDependencies $job): bool => $job->repositoryId === $this->repository->id);

    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->refresh()->only(['security_update_status', 'audited_at']))->toBe(['security_update_status' => null, 'audited_at' => null]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pullrequests/27/decline'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'packagist.org'));

    // And not again the night after.
    Queue::fake([AuditDependencies::class]);
    $this->artisan('review:audit-dependencies')->assertSuccessful();
    Queue::assertNotPushed(AuditDependencies::class);
});

it('keeps what there is to tell when the host refuses to close the pull request', function () {
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27])->save();
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), [['id' => 27]], ['api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/27/decline' => Http::response([], 502)]);
    $audit = app(DependencyAudit::class)->audit($this->repository);

    expect(fn () => app(SecurityUpdate::class)->after($this->repository, $audit))->toThrow(RequestException::class)
        ->and($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request']))
        ->toBe(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27]);
});

it('keeps what was known of production when the host fails on its deployments', function () {
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['production_commit' => str_repeat('b', 40), 'production_differs' => true])->save();
    ($this->hosts)($this->vulnerable, first: ['api.bitbucket.org/2.0/repositories/acme/shop/environments/*' => Http::response([], 500)]);

    expect(fn () => app(DependencyAudit::class)->audit($this->repository))->toThrow(RequestException::class)
        ->and($this->repository->vulnerabilities()->where('target', 'production')->count())->toBe(1)
        ->and($this->repository->refresh()->production_differs)->toBeTrue();
});

it('opens nothing when Composer changed no affected package', function () {
    ($this->hosts)($this->vulnerable);
    $steps = ($this->composer)($this->vulnerable);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::IMPOSSIBLE)
        ->and(collect($steps)->contains(fn ($step): bool => is_array($step) && in_array('push', $step, true)))->toBeFalse();
});

it('says the token may not push when the host refuses the branch', function () {
    ($this->hosts)($this->vulnerable);
    ($this->composer)($this->updated, pushRefused: true);

    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::FAILED)
        ->and($this->repository->security_update_note)->toContain('needs write access', 'Permission denied');

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests'));
});

it('leaves an attempt for the same lock file and advisories as it is', function (string $status, array $open, ?string $after) {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable, $open);
    $audit = app(DependencyAudit::class)->audit($this->repository);
    $this->repository->forceFill([
        'security_update_status' => $status, 'security_update_pull_request' => 27, 'security_update_at' => now(),
        'security_update_key' => app(DependencyAudit::class)->key($this->vulnerable, $audit['found']),
    ])->save();

    app(SecurityUpdate::class)->after($this->repository, $audit);

    expect($this->repository->refresh()->security_update_status)->toBe($after ?? $status);
    Queue::assertNotPushed(RunSecurityUpdate::class);
})->with([
    'open, and still open on the host' => [SecurityUpdate::OPEN, [['id' => 27]], null],
    // Someone closed it without a merge: not opened again for the same.
    'open, and gone from the host' => [SecurityUpdate::OPEN, [], SecurityUpdate::CLOSED],
    'impossible' => [SecurityUpdate::IMPOSSIBLE, [], null],
    'closed' => [SecurityUpdate::CLOSED, [], null],
    'queued a moment ago' => [SecurityUpdate::QUEUED, [], null],
]);

it('builds the pull request again for a new advisory, a lock file that moved on, or when asked to', function (Closure $change) {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable, [['id' => 27]]);
    $audit = app(DependencyAudit::class)->audit($this->repository);
    $this->repository->forceFill([
        'security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27, 'security_update_at' => now(),
        'security_update_key' => app(DependencyAudit::class)->key($this->vulnerable, $audit['found']),
    ])->save();

    [$audit, $force] = $change($audit);
    app(SecurityUpdate::class)->after($this->repository, $audit, $force);

    // The pull request it has stays the one it is building for.
    expect($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request']))
        ->toBe(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27]);
    Queue::assertPushed(RunSecurityUpdate::class, 1);
})->with([
    'a new advisory' => [fn (array $audit): array => [['found' => [...$audit['found'], ['package' => 'acme/log', 'version' => '1.1.0', 'advisory_id' => 'PKSA-9']]] + $audit, false]],
    'another lock file' => [fn (array $audit): array => [['lock' => $audit['lock'].' '] + $audit, false]],
    // The same advisory, corrected to name the version the pull request moves to as well.
    'a corrected range' => [fn (array $audit): array => [['found' => [['affected_versions' => '>=2,<2.4.6'] + $audit['found'][0]]] + $audit, false]],
    'asked to' => [fn (array $audit): array => [$audit, true]],
]);

it('closes the pull request once the main branch has no advisory left', function () {
    $clean = ($this->lock)(['acme/http' => '2.4.5']);
    ($this->hosts)($clean, [['id' => 27]]);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27, 'security_update_key' => 'old'])->save();

    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request']))
        ->toBe(['security_update_status' => null, 'security_update_pull_request' => null]);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pullrequests/27/decline'));
});

it('leaves a merged pull request of the branch alone, and no longer calls it open', function () {
    $clean = ($this->lock)(['acme/http' => '2.4.5']);
    ($this->hosts)($clean, [['id' => 27, 'state' => 'MERGED']]);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27, 'security_update_key' => 'old'])->save();

    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_pull_request']))
        ->toBe(['security_update_status' => null, 'security_update_pull_request' => null]);

    Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), '/pullrequests?q=state="OPEN" AND source.branch.name='));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/pullrequests/27/'));
});

it('opens no pull request through a connection that only reads', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)(DependencyAudit::FIX, ['posting' => 'read']);
    ($this->hosts)($this->vulnerable);
    $repository = $this->repository->fresh();

    app(SecurityUpdate::class)->after($repository, app(DependencyAudit::class)->audit($repository));

    expect($repository->refresh()->security_update_status)->toBe(SecurityUpdate::FAILED)
        ->and($repository->security_update_note)->toContain('only reads');
    Queue::assertNotPushed(RunSecurityUpdate::class);
});

it('marks an update whose job died as not made', function () {
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_at' => now()])->save();

    (new RunSecurityUpdate($this->repository->id))->failed(new RuntimeException('killed'));

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::FAILED);
});

it('shows on the repository\'s page what is affected and how the pull request stands', function () {
    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'cve' => 'CVE-2026-0001', 'title' => 'Header injection in acme/http', 'severity' => 'high', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'security_update_status' => SecurityUpdate::IMPOSSIBLE, 'security_update_note' => 'Root composer.json requires acme/http ^2.4'])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertOk()
        ->assertSee('Header injection in acme/http')
        ->assertSee('acme/http 2.4.4')
        ->assertSee('No update fits what the project requires')
        ->assertSee('Root composer.json requires acme/http ^2.4')
        ->assertActionVisible('auditDependencies');

    $this->repository->forceFill(['security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 31, 'security_update_note' => null])->save();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('A pull request with the updates is open')
        ->assertSeeHtml('https://bitbucket.org/acme/shop/pull-requests/31');
});

it('shows what production runs apart on the page, and what only waits for a deploy', function () {
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection in acme/http', 'severity' => 'high', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('b', 40), 'production_deployed_at' => now()->subDays(3), 'production_differs' => true])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('On production')
        ->assertSee('Production runs another lock file than the main branch.')
        ->assertSee('bbbbbbb')
        ->assertSee('acme/http 2.4.4')
        ->assertSee('resolved on the main branch, not deployed yet')
        ->assertSee('No package on the main branch has a security advisory.');

    $this->repository->vulnerabilities()->delete();
    $this->repository->forceFill(['production_differs' => false])->save();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertDontSee('On production')
        ->assertSee('Production runs the same lock file as the main branch.');
});

it('lists the worst first on the page, counts each severity and narrows to the one that is picked', function () {
    foreach (['Quiet one' => 'low', 'Unrated one' => null, 'Worst one' => 'critical', 'Bad one' => 'high'] as $title => $severity) {
        $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => $title, 'title' => $title, 'severity' => $severity, 'affected_versions' => '<2.4.5']);
    }

    $this->repository->forceFill(['audited_at' => now()])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        // One that names no severity is not called low.
        ->assertSeeInOrder(['All 4', 'Critical 1', 'High 1', 'Low 1', 'Unknown 1', 'Worst one', 'Bad one', 'Quiet one', 'Unrated one'])
        ->set('severity', 'high')
        ->assertSee('Bad one')
        ->assertDontSee('Worst one')
        ->assertDontSee('Unrated one')
        // The counts stay those of all of them.
        ->assertSee('Critical 1')
        ->set('severity', 'medium')
        ->assertSee('None of this severity.')
        // Anything else is no severity, and shows them all.
        ->set('severity', 'nonsense')
        ->assertSee('Worst one')
        ->assertSee('Quiet one');
});

it('says nothing about packages on the page of a repository that was never audited', function () {
    ($this->actingAsAdmin)();
    ($this->mode)(null);

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertDontSee('Composer packages with a security advisory')
        ->assertActionHidden('auditDependencies');
});

it('audits now from the repository\'s page, and tries again what was impossible before', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable);
    $found = app(DependencyAudit::class)->advisories($this->vulnerable);
    $this->repository->forceFill(['security_update_status' => SecurityUpdate::IMPOSSIBLE, 'security_update_key' => app(DependencyAudit::class)->key($this->vulnerable, $found)])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->callAction('auditDependencies')
        ->assertNotified('1 advisory affects this repository');

    Queue::assertPushed(RunSecurityUpdate::class);
});

it('says in the list how many advisories production has, and that it was not read rather than none', function (?bool $differs, int $found, ?string $said) {
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('b', 40), 'production_differs' => $differs])->save();

    for ($number = 0; $number < $found; $number++) {
        $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => "PKSA-{$number}", 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    }

    ($this->actingAsAdmin)();
    $list = livewire(ManageRepositories::class)->assertOk();

    foreach (['2 on production', '0 on production', 'production not read'] as $text) {
        $text === $said ? $list->assertSee($text) : $list->assertDontSee($text);
    }
})->with([
    'another lock file' => [true, 2, '2 on production'],
    'another lock file, nothing found' => [true, 0, '0 on production'],
    // Kept from the last time this commit could be read.
    'not read, with what was found before' => [null, 2, '2 on production'],
    'not read, and nothing known' => [null, 0, 'production not read'],
    'the same lock file as the main branch' => [false, 2, null],
]);

it('shows no count in the list for a repository whose own connection has the audit off', function () {
    // Audited before its connection turned it off; another connection of the team still has it on.
    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('b', 40), 'production_differs' => true, 'security_update_status' => SecurityUpdate::IMPOSSIBLE])->save();
    ($this->mode)(null);
    $on = Connection::factory()->create(['tenant_id' => $this->repository->tenant_id, 'settings' => ['workspace' => 'acme', 'security_updates' => 'check']]);
    $audited = Repository::factory()->create(['connection_id' => $on->id, 'slug' => 'blog', 'audited_at' => now()]);
    ($this->actingAsAdmin)();

    livewire(ManageRepositories::class)
        ->assertTableColumnStateSet('vulnerabilities_count', null, $this->repository)
        ->assertTableColumnStateSet('vulnerabilities_count', 0, $audited)
        ->assertDontSee('1 on production')
        ->assertDontSee('No update fits what the project requires');
});

it('filters the list on advisories on the main branch, on production, or on either', function () {
    $advisory = fn (Repository $repository, string $target) => $repository->vulnerabilities()->create(['target' => $target, 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $connection = ['connection_id' => $this->repository->connection_id, 'audited_at' => now()];

    $main = $this->repository;
    $main->forceFill(['audited_at' => now()])->save();
    $advisory($main, 'main');

    $live = Repository::factory()->create($connection + ['slug' => 'live', 'production_commit' => str_repeat('b', 40), 'production_differs' => true]);
    $advisory($live, 'production');

    // Production runs the main branch's lock file: affected on both, though the list counts it once.
    $same = Repository::factory()->create($connection + ['slug' => 'same', 'production_commit' => str_repeat('b', 40), 'production_differs' => false]);
    $advisory($same, 'main');
    $advisory($same, 'production');

    $clean = Repository::factory()->create($connection + ['slug' => 'clean']);

    // Found before its connection turned the audit off.
    $off = Repository::factory()->create(['connection_id' => Connection::factory()->create(['tenant_id' => $main->tenant_id, 'settings' => ['workspace' => 'acme']])->id, 'slug' => 'off', 'audited_at' => now()]);
    $advisory($off, 'main');

    // Found before it turned the audit off for itself, on a connection that still has it on.
    $own = Repository::factory()->create($connection + ['slug' => 'own', 'security_updates' => DependencyAudit::OFF, 'production_commit' => str_repeat('b', 40), 'production_differs' => true]);
    $advisory($own, 'main');
    $advisory($own, 'production');

    ($this->actingAsAdmin)();

    livewire(ManageRepositories::class)
        ->filterTable('advisories', 'main')
        ->assertCanSeeTableRecords([$main, $same])
        ->assertCanNotSeeTableRecords([$live, $clean, $off, $own])
        ->filterTable('advisories', 'production')
        ->assertCanSeeTableRecords([$live, $same])
        ->assertCanNotSeeTableRecords([$main, $clean, $off, $own])
        ->filterTable('advisories', 'any')
        ->assertCanSeeTableRecords([$main, $live, $same])
        ->assertCanNotSeeTableRecords([$clean, $off, $own]);
});

it('says the pull request in a word in the list, and warns when only production is still affected', function () {
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Old', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('b', 40), 'production_differs' => true, 'security_update_status' => SecurityUpdate::OPEN])->save();
    ($this->actingAsAdmin)();

    livewire(ManageRepositories::class)
        ->assertSee('1 on production · PR open')
        ->assertTableColumnExists('vulnerabilities_count', fn ($column): bool => $column->getColor(0) === 'warning', $this->repository);
});

it('does not call an advisory resolved on the main branch because the main branch\'s copy is filtered away', function () {
    // The same advisory on both; production keeps the severity it was found with.
    $this->repository->vulnerabilities()->create(['target' => 'main', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection', 'severity' => 'high', 'affected_versions' => '<2.4.5']);
    $this->repository->vulnerabilities()->create(['target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection', 'severity' => 'medium', 'affected_versions' => '<2.4.5']);
    $this->repository->forceFill(['audited_at' => now(), 'production_commit' => str_repeat('b', 40), 'production_differs' => null])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->set('severity', 'medium')
        ->assertSee('Header injection')
        ->assertDontSee('resolved on the main branch, not deployed yet');
});

it('takes what a team had set to its source control connections', function () {
    $migration = require database_path('migrations/2026_11_30_140000_move_security_updates_to_connections.php');
    $migration->down();

    ($this->mode)(null);
    $own = Connection::factory()->create(['tenant_id' => $this->repository->tenant_id, 'settings' => ['workspace' => 'acme', 'security_updates' => 'check']]);
    $llm = Connection::factory()->anthropic()->create(['tenant_id' => $this->repository->tenant_id]);
    $elsewhere = Connection::factory()->create();
    DB::table('review_settings')->insert(['tenant_id' => $this->repository->tenant_id, 'security_updates' => 'fix']);

    $migration->up();

    expect($this->repository->integration->fresh()->settings)->toBe(['workspace' => 'acme', 'security_updates' => 'fix'])
        // One that chose for itself keeps its choice, and no other kind or team gets one.
        ->and($own->fresh()->setting('security_updates'))->toBe('check')
        ->and($llm->fresh()->setting('security_updates'))->toBeNull()
        ->and($elsewhere->fresh()->setting('security_updates'))->toBeNull()
        ->and(Schema::hasColumn('review_settings', 'security_updates'))->toBeFalse();
});

it('reads what the followed repositories published again when a person asks for a check now', function () {
    Queue::fake([RunSecurityUpdate::class]);
    app(PlatformSettings::class)->save([PlatformSettings::ADVISORY_REPOSITORIES => 'acme/http']);
    // What was kept from the night's audit has nothing; since then the repository published one.
    Cache::put('review.advisories.acme/http', [], 3600);
    ($this->hosts)(($this->lock)(['acme/http' => '2.4.5']), first: [
        'api.github.com/repos/acme/http/security-advisories*' => Http::response([[
            'ghsa_id' => 'GHSA-aaaa-bbbb-cccc', 'summary' => 'Published an hour ago', 'severity' => 'high', 'withdrawn_at' => null,
            'vulnerabilities' => [['package' => ['ecosystem' => 'composer', 'name' => 'acme/http'], 'vulnerable_version_range' => '< 2.4.6']],
        ]]),
    ]);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->callAction('auditDependencies')
        ->assertNotified('1 advisory affects this repository');

    expect($this->repository->vulnerabilities()->sole()->advisory_id)->toBe('GHSA-aaaa-bbbb-cccc');
});

it('audits now from the list of repositories too', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->hosts)($this->vulnerable);
    ($this->actingAsAdmin)();

    livewire(ManageRepositories::class)
        ->callAction(TestAction::make('auditDependencies')->table($this->repository))
        ->assertNotified('1 advisory affects this repository');

    expect($this->repository->vulnerabilities()->count())->toBe(1);
    Queue::assertPushed(RunSecurityUpdate::class);
});

it('is a setting of the source control connection, and off until then', function () {
    ($this->mode)(null);
    $other = Repository::factory()->create(['tenant_id' => $this->repository->tenant_id]);

    expect(DependencyAudit::mode($this->repository))->toBeNull();

    ($this->mode)(DependencyAudit::CHECK);

    // Its own repositories, and not those of another connection of the same team.
    expect(DependencyAudit::mode($this->repository->fresh()))->toBe(DependencyAudit::CHECK)
        ->and(DependencyAudit::mode($other))->toBeNull()
        ->and(collect((new BitbucketDriver)->settingFields())->map->getName())->toContain('security_updates');
});

it('follows the connection unless the repository says otherwise for itself, and never audits past a connection that has it off', function (?string $connection, ?string $own, ?string $expected) {
    ($this->mode)($connection);
    $this->repository->forceFill(['security_updates' => $own])->save();

    expect(DependencyAudit::mode($this->repository->fresh()))->toBe($expected);
})->with([
    'as the connection' => [DependencyAudit::CHECK, null, DependencyAudit::CHECK],
    'the pull request for this one' => [DependencyAudit::CHECK, DependencyAudit::FIX, DependencyAudit::FIX],
    'no pull request for this one' => [DependencyAudit::FIX, DependencyAudit::CHECK, DependencyAudit::CHECK],
    'off for this one' => [DependencyAudit::FIX, DependencyAudit::OFF, null],
    'a connection that has it off' => [null, DependencyAudit::FIX, null],
]);

it('lets an admin set on the repository what is done about its advisories', function () {
    ($this->mode)(DependencyAudit::CHECK);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->callAction('edit', ['security_updates' => DependencyAudit::FIX])
        ->assertHasNoActionErrors();

    expect($this->repository->refresh()->security_updates)->toBe(DependencyAudit::FIX);
});

it('lets an admin have the repository ask Claude or not, or follow the team', function () {
    ($this->mode)(DependencyAudit::CHECK);
    $this->repository->tenant->update(['security_update_agent' => true]);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->mountAction('edit')
        ->assertFormFieldExists('security_update_agent', 'mountedActionSchema0', fn (Select $field): bool => $field->getPlaceholder() === 'As the team: yes');

    foreach ([false, true, null] as $choice) {
        livewire(ViewRepository::class, ['record' => $this->repository->id])
            ->callAction('edit', ['security_update_agent' => $choice])
            ->assertHasNoActionErrors();

        expect($this->repository->refresh()->security_update_agent)->toBe($choice);
    }

    // What it holds is what the form shows again.
    $this->repository->forceFill(['security_update_agent' => false])->save();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->mountAction('edit')
        ->assertActionDataSet(['security_update_agent' => false]);
});

it('lets an admin turn the updates on and say no to Claude in the same edit', function () {
    $this->repository->forceFill(['security_updates' => DependencyAudit::OFF])->save();
    $this->repository->tenant->update(['security_update_agent' => true]);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->mountAction('edit')
        ->assertFormFieldHidden('security_update_agent', 'mountedActionSchema0')
        ->fillForm(['security_updates' => DependencyAudit::FIX], 'mountedActionSchema0')
        ->assertFormFieldVisible('security_update_agent', 'mountedActionSchema0')
        ->fillForm(['security_update_agent' => false], 'mountedActionSchema0')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->repository->refresh())
        ->security_updates->toBe(DependencyAudit::FIX)
        ->security_update_agent->toBeFalse();
});

it('makes the pull request an admin asks for on the page, where the setting opens none, after auditing again', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)(DependencyAudit::CHECK);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['audited_at' => now()])->save();
    ($this->actingAsAdmin)();

    // Nothing to ask for until the main branch is known to be affected.
    livewire(ViewRepository::class, ['record' => $this->repository->id])->assertActionHidden('securityUpdate');

    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection in acme/http', 'severity' => 'high', 'affected_versions' => '<2.4.5']);

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertSee('Create pull request')
        ->callAction('securityUpdate')
        ->assertNotified('1 advisory affects this repository');

    Queue::assertPushed(RunSecurityUpdate::class);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/src/main/composer.lock'));

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_asked' => true]);

    // The job makes it, though the setting opens none.
    ($this->composer)($this->updated);
    app(SecurityUpdate::class)->run($this->repository);

    expect($this->repository->refresh()->security_update_status)->toBe(SecurityUpdate::OPEN);

    // Open: the page links to it rather than asking again.
    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->assertActionHidden('securityUpdate')
        ->assertSee('Open pull request #31');
});

it('keeps the pull request that was asked for while it is open, and opens no other once it was merged', function (array $open, ?string $status) {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)(DependencyAudit::CHECK);
    ($this->hosts)($this->vulnerable, $open);
    $found = app(DependencyAudit::class)->advisories($this->vulnerable);
    $this->repository->forceFill([
        'security_update_asked' => true, 'security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27,
        'security_update_key' => $open === [] ? 'old' : app(DependencyAudit::class)->key($this->vulnerable, $found),
    ])->save();

    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => $status, 'security_update_asked' => $status !== null]);

    Queue::assertNotPushed(RunSecurityUpdate::class);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/decline'));
})->with([
    'still open' => [[['id' => 27]], SecurityUpdate::OPEN],
    'merged, with advisories left' => [[], null],
]);

it('opens no other pull request for a request whose pull request was closed, when a person has the advisories checked again', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)(DependencyAudit::CHECK);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['security_update_asked' => true, 'security_update_status' => SecurityUpdate::OPEN, 'security_update_pull_request' => 27, 'security_update_key' => 'old'])->save();
    $repository = $this->repository->fresh();
    $audit = app(DependencyAudit::class)->audit($repository);

    // Check for advisories now tries again what came to nothing, and this did not.
    app(SecurityUpdate::class)->after($repository, $audit, force: true);

    expect($repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => null, 'security_update_asked' => false]);
    Queue::assertNotPushed(RunSecurityUpdate::class);

    // Asked for again, it is made: as a new request, not tied to the pull request that closed.
    app(SecurityUpdate::class)->after($repository, $audit, force: true, ask: true);

    expect($repository->refresh()->only(['security_update_status', 'security_update_asked', 'security_update_pull_request']))
        ->toBe(['security_update_status' => SecurityUpdate::QUEUED, 'security_update_asked' => true, 'security_update_pull_request' => null]);
    Queue::assertPushed(RunSecurityUpdate::class, 1);
});

it('pushes nothing for a request whose pull request was closed while the job that builds it again waited', function () {
    ($this->mode)(DependencyAudit::CHECK);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['security_update_asked' => true, 'security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    $steps = ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository->fresh());

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => null, 'security_update_asked' => false])
        ->and($steps->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pullrequests'));
});

it('offers no pull request, and keeps no request for one, on a connection that only reads', function () {
    Queue::fake([RunSecurityUpdate::class]);
    ($this->mode)(DependencyAudit::CHECK, ['posting' => 'read']);
    ($this->hosts)($this->vulnerable);
    $this->repository->forceFill(['audited_at' => now()])->save();
    $this->repository->vulnerabilities()->create(['package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection in acme/http', 'severity' => 'high', 'affected_versions' => '<2.4.5']);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->id])->assertActionHidden('securityUpdate');

    $repository = $this->repository->fresh();
    app(SecurityUpdate::class)->after($repository, app(DependencyAudit::class)->audit($repository), force: true, ask: true);

    expect($repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => null, 'security_update_asked' => false]);
    Queue::assertNotPushed(RunSecurityUpdate::class);
});

it('says what the repository follows by the connection chosen in the form, not the one it had', function () {
    ($this->mode)(DependencyAudit::CHECK);
    $opens = Connection::factory()->create(['tenant_id' => $this->repository->tenant_id, 'name' => 'Bitbucket, with updates', 'settings' => ['workspace' => 'acme', 'security_updates' => DependencyAudit::FIX]]);
    $off = Connection::factory()->create(['tenant_id' => $this->repository->tenant_id, 'name' => 'Bitbucket, unaudited', 'settings' => ['workspace' => 'acme']]);
    ($this->actingAsAdmin)();

    /** What the field offers for following the connection, or null where it is not shown. */
    $follows = fn (?string $placeholder) => fn (Select $field): bool => $placeholder === null ? ! $field->isVisible() : $field->isVisible() && $field->getPlaceholder() === $placeholder;

    livewire(ViewRepository::class, ['record' => $this->repository->id])
        ->mountAction('edit')
        ->assertFormFieldExists('security_updates', 'mountedActionSchema0', $follows('As the connection: check, and list what is affected'))
        ->set('mountedActions.0.data.connection_id', $opens->id)
        ->assertFormFieldExists('security_updates', 'mountedActionSchema0', $follows('As the connection: check, and open a pull request with the updates'))
        // One that audits nothing leaves nothing to say otherwise.
        ->set('mountedActions.0.data.connection_id', $off->id)
        ->assertFormFieldExists('security_updates', 'mountedActionSchema0', $follows(null));
});

it('opens no other pull request for a request whose pull request was closed while Composer built it again', function () {
    ($this->mode)(DependencyAudit::CHECK);
    // Open when the job looks, gone by the time it has the new lock file.
    ($this->hosts)($this->vulnerable, [], ['api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::sequence()->push(['values' => [['id' => 27]]])->whenEmpty(Http::response(['values' => []]))]);
    $this->repository->forceFill(['security_update_asked' => true, 'security_update_status' => SecurityUpdate::QUEUED, 'security_update_pull_request' => 27])->save();
    ($this->composer)($this->updated);

    app(SecurityUpdate::class)->run($this->repository->fresh());

    expect($this->repository->refresh()->only(['security_update_status', 'security_update_asked']))
        ->toBe(['security_update_status' => null, 'security_update_asked' => false]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pullrequests'));
});
