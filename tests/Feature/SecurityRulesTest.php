<?php

use App\Filament\App\Pages\ReviewDefaults;
use App\Filament\App\Resources\Repositories\Pages\ViewRepository;
use App\Jobs\AuditDependencies;
use App\Jobs\CheckSecurityRules;
use App\Models\Repository;
use App\Models\User;
use App\Services\SecurityOverview;
use App\Services\SecurityRules;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['review.container.work_directory' => storage_path('framework/testing/review-work')]);

    $this->repository = Repository::factory()->create(['slug' => 'shop']);
    $this->tenant = $this->repository->tenant;
    $this->rules = ['cooldown_days' => 2, 'malware' => true, 'advisories' => true];

    /** Fakes Bitbucket: composer.json on the main branch, and the pull requests of the rules' branch. */
    $this->host = function (string|false|null $composer, array $open = []): void {
        $this->composer = $composer;

        Http::fake([
            'api.bitbucket.org/2.0/repositories/acme/shop' => Http::response(['mainbranch' => ['name' => 'main']]),
            // What the test set last: a later call changes what the host shows.
            'api.bitbucket.org/2.0/repositories/acme/shop/src/main/composer.json' => fn () => match (true) {
                $this->composer === null => Http::response([], 403),
                $this->composer === false => Http::response([], 404),
                default => Http::response($this->composer),
            },
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => $open]),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests' => Http::response(['id' => 44, 'links' => ['html' => ['href' => 'https://bitbucket.org/acme/shop/pull-requests/44']]]),
            'api.bitbucket.org/*' => Http::response([]),
        ]);
    };

    /** Fakes git: the clone has this composer.json, and what is pushed is kept. */
    $this->git = function (string $composer): ArrayObject {
        $steps = new ArrayObject;

        Process::fake(function ($process) use ($steps, $composer) {
            $command = (array) $process->command;

            if ($command[0] === 'git' && $command[1] === 'clone') {
                File::ensureDirectoryExists(end($command));
                File::put(end($command).'/composer.json', $composer);
            }

            if ($command[0] === 'git' && in_array('push', $command, true)) {
                $steps['branch'] = end($command);
                $steps['pushed'] = File::get($process->path.'/composer.json');
            }

            return Process::result(in_array('rev-parse', $command, true) ? str_repeat('a', 40)."\n" : '');
        });

        return $steps;
    };

    $this->actingAsAdmin = function (string $role = 'admin'): void {
        $user = User::factory()->create();
        $user->tenants()->attach($this->tenant, ['role' => $role]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        Filament::bootCurrentPanel();
    };
});

it('finds what composer.json does not set of the rules', function (array $config, array $expected) {
    expect(SecurityRules::violations(['cooldown_days' => 2, 'malware' => true, 'advisories' => true], ['config' => $config]))->toBe($expected);
})->with([
    'nothing set' => [[], [['rule' => 'cooldown', 'state' => 'missing']]],
    'long enough' => [['policy' => ['cooldown' => ['period' => '2 days']]], []],
    'in weeks' => [['policy' => ['cooldown' => ['period' => '1 week']]], []],
    'in seconds' => [['policy' => ['cooldown' => ['period' => 172800]]], []],
    'too short' => [['policy' => ['cooldown' => ['period' => '36 hours']]], [['rule' => 'cooldown', 'state' => 'short', 'period' => '36 hours']]],
    'not a period' => [['policy' => ['cooldown' => ['period' => 'two days']]], [['rule' => 'cooldown', 'state' => 'unreadable', 'period' => 'two days']]],
    'cooldown not blocking' => [['policy' => ['cooldown' => ['period' => '3 days', 'block' => false]]], [['rule' => 'cooldown', 'state' => 'off', 'period' => '3 days']]],
    'cooldown off' => [['policy' => ['cooldown' => false]], [['rule' => 'cooldown', 'state' => 'off']]],
    'malware off' => [['policy' => ['cooldown' => ['period' => '2 days'], 'malware' => false]], [['rule' => 'malware', 'state' => 'off']]],
    'advisories not blocking' => [['policy' => ['cooldown' => ['period' => '2 days'], 'advisories' => ['block' => false]]], [['rule' => 'advisories', 'state' => 'off']]],
    'advisories off the old way' => [['policy' => ['cooldown' => ['period' => '2 days']], 'audit' => ['block-insecure' => false]], [['rule' => 'advisories', 'state' => 'off']]],
    'every policy off' => [['policy' => false], [['rule' => 'cooldown', 'state' => 'off'], ['rule' => 'malware', 'state' => 'off'], ['rule' => 'advisories', 'state' => 'off']]],
]);

it('asks nothing of a rule the team did not choose', function () {
    expect(SecurityRules::violations(['cooldown_days' => null, 'malware' => false, 'advisories' => true], ['config' => ['policy' => ['malware' => false]]]))->toBe([]);
});

it('sets the rules in composer.json and changes nothing else, at the indentation the file had', function () {
    $before = "{\n  \"name\": \"acme/shop\",\n  \"require\": {},\n  \"config\": {\n    \"sort-packages\": true,\n    \"audit\": {\"block-insecure\": false},\n    \"policy\": {\"cooldown\": {\"period\": \"6 hours\", \"block\": false}, \"malware\": false, \"abandoned\": {\"block\": true}}\n  },\n  \"homepage\": \"https://example.com/shop\"\n}\n";

    $after = SecurityRules::fix($this->rules, $before);
    $decoded = json_decode((string) $after, true);

    expect($after)->toStartWith("{\n  \"name\": \"acme/shop\",\n  \"require\": {},\n")
        ->toContain('"homepage": "https://example.com/shop"')
        ->toEndWith("}\n")
        ->and($decoded['config']['sort-packages'])->toBeTrue()
        ->and($decoded['config']['policy'])->toBe(['cooldown' => ['period' => '2 days'], 'abandoned' => ['block' => true], 'advisories' => ['block' => true]])
        ->and(SecurityRules::violations($this->rules, $decoded))->toBe([]);
});

it('turns the policies on again where composer.json turned them all off', function () {
    $after = json_decode((string) SecurityRules::fix(['cooldown_days' => 1, 'malware' => true, 'advisories' => false], '{"config": {"policy": false}}'), true);

    expect($after['config']['policy'])->toBe(['cooldown' => ['period' => '1 day']]);
});

it('keeps what composer.json on the main branch does not set, and forgets it once it does', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    ($this->host)('{"config": {"policy": {"cooldown": {"period": "1 day"}}}}');

    expect(app(SecurityRules::class)->check($this->repository))->toBe([['rule' => 'cooldown', 'state' => 'short', 'period' => '1 day']])
        ->and($this->repository->refresh()->security_rule_violations)->toBe([['rule' => 'cooldown', 'state' => 'short', 'period' => '1 day']]);

    $this->composer = '{"config": {"policy": {"cooldown": {"period": "3 days"}}}}';
    app(SecurityRules::class)->check($this->repository);

    expect($this->repository->refresh()->security_rule_violations)->toBeNull()
        ->and($this->repository->security_rules_checked_at)->not->toBeNull();
});

it('asks nothing of a repository without composer.json, and keeps what was found when the host does not show it', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'malware', 'state' => 'off']]])->save();

    ($this->host)(null);
    expect(app(SecurityRules::class)->check($this->repository))->toBeNull()
        ->and($this->repository->refresh()->security_rule_violations)->toBe([['rule' => 'malware', 'state' => 'off']]);

    $this->composer = false;
    expect(app(SecurityRules::class)->check($this->repository))->toBe([])
        ->and($this->repository->refresh()->security_rule_violations)->toBeNull();
});

it('checks the repositories of a team with rules every night, also where advisories are not audited', function () {
    Queue::fake();
    $this->tenant->update(['security_rules' => $this->rules]);
    Repository::factory()->create();

    $this->artisan('review:audit-dependencies')->assertSuccessful();

    Queue::assertPushed(AuditDependencies::class, 1);
    Queue::assertPushed(AuditDependencies::class, fn (AuditDependencies $job): bool => $job->repositoryId === $this->repository->id);

    ($this->host)('{}');
    app()->call([new AuditDependencies($this->repository->id), 'handle']);

    expect($this->repository->refresh()->security_rule_violations)->toBe([['rule' => 'cooldown', 'state' => 'missing']])
        ->and($this->repository->audited_at)->toBeNull();
});

it('saves the team\'s rules and checks every repository again when they change', function () {
    Queue::fake();
    ($this->actingAsAdmin)();

    livewire(ReviewDefaults::class)
        ->fillForm(['security_rules' => ['cooldown_days' => 3, 'malware' => true, 'advisories' => false]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->security_rules)->toBe(['cooldown_days' => 3, 'malware' => true, 'advisories' => false]);
    Queue::assertPushed(CheckSecurityRules::class, fn (CheckSecurityRules $job): bool => $job->repositoryId === $this->repository->id);

    // Saved again as it is: nothing to check.
    Queue::fake();
    livewire(ReviewDefaults::class)->call('save');
    Queue::assertNotPushed(CheckSecurityRules::class);

    livewire(ReviewDefaults::class)
        ->fillForm(['security_rules' => ['cooldown_days' => null, 'malware' => false, 'advisories' => false]])
        ->call('save');

    expect($this->tenant->refresh()->security_rules)->toBeNull();
});

it('opens a pull request that sets the rules in composer.json', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']]])->save();
    ($this->host)('{}');
    $steps = ($this->git)("{\n    \"name\": \"acme/shop\"\n}\n");
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertSee(__('Composer\'s cooldown is not set: a new version can be installed the day it is out, where the team asks for :count days.', ['count' => 2]))
        ->callAction('securityRules')
        ->assertNotified(__('Pull request #:number is open', ['number' => 44]));

    expect(json_decode($steps['pushed'], true))->toBe(['name' => 'acme/shop', 'config' => ['policy' => ['cooldown' => ['period' => '2 days']]]])
        ->and($steps['branch'])->toBe('HEAD:refs/heads/review-central/security-rules')
        ->and($this->repository->refresh()->security_rules_pull_request)->toBe(44)
        ->and(File::exists(storage_path("framework/testing/review-work/{$this->repository->id}-security-rules")))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && $request['source']['branch']['name'] === 'review-central/security-rules'
        && str_contains($request['description'], '**Cooldown** of 2 days'));
});

it('opens no pull request where composer.json on the main branch already sets the rules', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']]])->save();
    ($this->host)('{}');
    $steps = ($this->git)('{"config": {"policy": {"cooldown": {"period": "2 days"}}}}');
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->callAction('securityRules')
        ->assertNotified(__('No pull request was opened'));

    expect($steps)->not->toHaveKey('pushed')
        ->and($this->repository->refresh()->security_rule_violations)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('offers the pull request to an admin only', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']]])->save();
    ($this->actingAsAdmin)('member');

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertActionHidden('securityRules')
        ->assertActionHidden('checkSecurityRules');
});

it('lists what a repository does not set of the rules in the security overview', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'malware', 'state' => 'off']]])->save();
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'admin']);

    $listed = app(SecurityOverview::class)->list($user, SecurityOverview::ALL);

    expect($listed)->toHaveCount(1)
        ->and($listed[0]['security_rules'])->toBe(['Composer\'s blocking of versions flagged as malware is turned off.']);
});
