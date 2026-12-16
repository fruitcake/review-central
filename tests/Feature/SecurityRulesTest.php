<?php

use App\Exceptions\ActionRefused;
use App\Filament\App\Pages\ReviewDefaults;
use App\Filament\App\Resources\Repositories\Pages\ViewRepository;
use App\Jobs\AuditDependencies;
use App\Jobs\CheckSecurityRules;
use App\Models\Repository;
use App\Models\User;
use App\Services\SecurityOverview;
use App\Services\SecurityRules;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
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
    $this->rules = ['cooldown_days' => 2, 'malware' => true, 'advisories' => true, 'platform_php' => false];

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
    $this->git = function (string $composer, ?string $lock = null): ArrayObject {
        $steps = new ArrayObject;

        Process::fake(function ($process) use ($steps, $composer, $lock) {
            $command = (array) $process->command;

            if ($command[0] === 'git' && $command[1] === 'clone') {
                File::ensureDirectoryExists(end($command));
                File::put(end($command).'/composer.json', $composer);

                if ($lock !== null) {
                    File::put(end($command).'/composer.lock', $lock);
                }
            }

            if ($command[0] === 'git' && in_array('add', $command, true)) {
                $steps['added'] = array_slice($command, array_search('add', $command, true) + 1);
            }

            if ($command[0] === 'git' && in_array('push', $command, true)) {
                $steps['branch'] = end($command);
                $steps['pushed'] = File::get($process->path.'/composer.json');
                $steps['lock'] = File::exists($process->path.'/composer.lock') ? File::get($process->path.'/composer.lock') : null;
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
    expect(SecurityRules::violations(['cooldown_days' => 2, 'malware' => true, 'advisories' => true, 'platform_php' => false], ['config' => $config]))->toBe($expected);
})->with([
    'nothing set' => [[], [['rule' => 'cooldown', 'state' => 'missing']]],
    'long enough' => [['policy' => ['cooldown' => ['period' => '2 days']]], []],
    'in weeks' => [['policy' => ['cooldown' => ['period' => '1 week']]], []],
    'in seconds' => [['policy' => ['cooldown' => ['period' => 172800]]], []],
    'in seconds, as a string' => [['policy' => ['cooldown' => ['period' => '172800']]], []],
    'none' => [['policy' => ['cooldown' => ['period' => '0']]], [['rule' => 'cooldown', 'state' => 'missing', 'period' => '0']]],
    'a unit Composer does not read' => [['policy' => ['cooldown' => ['period' => '2 DAYS']]], [['rule' => 'cooldown', 'state' => 'unreadable', 'period' => '2 DAYS']]],
    'spaces around it' => [['policy' => ['cooldown' => ['period' => ' 2 days']]], [['rule' => 'cooldown', 'state' => 'unreadable', 'period' => ' 2 days']]],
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
    expect(SecurityRules::violations(['cooldown_days' => null, 'malware' => false, 'advisories' => true, 'platform_php' => false], ['config' => ['policy' => ['malware' => false]]]))->toBe([]);
});

it('sets the rules in composer.json and changes nothing else, at the indentation the file had', function () {
    $before = "{\n  \"name\": \"acme/shop\",\n  \"require\": {},\n  \"config\": {\n    \"sort-packages\": true,\n    \"audit\": {\"block-insecure\": false, \"ignore\": [\"PKSA-1111-2222-3333\"]},\n    \"policy\": {\"cooldown\": {\"period\": \"6 hours\", \"block\": false}, \"malware\": false, \"abandoned\": {\"block\": true}}\n  },\n  \"homepage\": \"https://example.com/shop\"\n}\n";

    $after = SecurityRules::fix($this->rules, $before);
    $decoded = json_decode((string) $after, true);

    expect($after)->toStartWith("{\n  \"name\": \"acme/shop\",\n  \"require\": {},\n")
        ->toContain('"homepage": "https://example.com/shop"')
        ->toEndWith("}\n")
        ->and($decoded['config']['sort-packages'])->toBeTrue()
        ->and($decoded['config']['policy'])->toBe(['cooldown' => ['period' => '2 days'], 'abandoned' => ['block' => true]])
        // Advisory blocking comes back where it was turned off, so the exceptions listed there still count.
        ->and($decoded['config']['audit'])->toBe(['ignore' => ['PKSA-1111-2222-3333']])
        ->and(SecurityRules::violations($this->rules, $decoded))->toBe([]);
});

it('turns on only the policies the team asks for where composer.json turned them all off', function () {
    $after = json_decode((string) SecurityRules::fix(['cooldown_days' => 1, 'malware' => true, 'advisories' => false, 'platform_php' => false], '{"config": {"policy": false}}'), true);

    expect($after['config']['policy'])->toEqual(['advisories' => false, 'abandoned' => false, 'ignore-unreachable' => true, 'cooldown' => ['period' => '1 day']]);
});

it('keeps a cooldown that is long enough, and only turns its blocking on', function () {
    $after = json_decode((string) SecurityRules::fix($this->rules, '{"config": {"policy": {"cooldown": {"period": "14 days", "block": false}}}}'), true);

    expect($after['config']['policy'])->toBe(['cooldown' => ['period' => '14 days']]);
});

it('writes no composer.json that would change more than its policies', function () {
    expect(SecurityRules::fix($this->rules, '{"extra": {"id": 18446744073709551615}}'))->toBeNull()
        ->and(SecurityRules::fix($this->rules, '[]'))->toBeNull();
});

it('gives composer.lock the hash of the new composer.json where it had that of the old one', function () {
    $before = '{"require": {"php": "^8.4"}}';
    $after = (string) SecurityRules::fix($this->rules, $before);
    $lock = fn (string $hash): string => "{\n    \"_readme\": [],\n    \"content-hash\": \"{$hash}\",\n    \"packages\": []\n}\n";

    expect(SecurityRules::rehash($lock((string) SecurityRules::contentHash($before)), $before, $after))->toBe($lock((string) SecurityRules::contentHash($after)))
        ->and(SecurityRules::contentHash($after))->not->toBe(SecurityRules::contentHash($before))
        // Out of date already: left as it is.
        ->and(SecurityRules::rehash($lock(str_repeat('0', 32)), $before, $after))->toBeNull();
});

it('rewrites the lock file\'s own hash, not one a package keeps', function (bool $same, bool $packagesFirst) {
    $before = '{"require": {"php": "^8.4"}}';
    $after = (string) SecurityRules::fix($this->rules, $before);
    $old = (string) SecurityRules::contentHash($before);
    $package = $same ? $old : str_repeat('a', 32);
    $packages = "\"packages\": [{\"name\": \"acme/log\", \"extra\": {\"content-hash\": \"{$package}\", \"note\": \"a \\\"quoted\\\" } brace\"}}]";
    $root = "\"content-hash\" : \"{$old}\"";
    $lock = '{'.($packagesFirst ? "{$packages}, {$root}" : "{$root}, {$packages}").'}';

    $rehashed = json_decode((string) SecurityRules::rehash($lock, $before, $after), true);

    expect($rehashed['content-hash'])->toBe(SecurityRules::contentHash($after))
        ->and($rehashed['packages'][0]['extra'])->toBe(['content-hash' => $package, 'note' => 'a "quoted" } brace']);
})->with([
    'another hash, packages first' => [false, true],
    'the same hash, packages first' => [true, true],
    'the same hash, packages after' => [true, false],
]);

it('commits composer.json alone where the repository keeps no lock file', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    ($this->host)('{}');
    $steps = ($this->git)('{}');

    app(SecurityRules::class)->openPullRequest($this->repository);

    expect($steps['added'])->toBe(['--update', '--', 'composer.json']);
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

it('takes a composer.json that is not a JSON object for one that sets none of the rules', function () {
    $this->tenant->update(['security_rules' => ['cooldown_days' => null, 'malware' => true, 'advisories' => false, 'platform_php' => false]]);
    ($this->host)('[]');

    expect(app(SecurityRules::class)->check($this->repository))->toBe([['rule' => 'composer', 'state' => 'unreadable']]);
});

it('claims nothing of what was found for other rules than the team has now', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    ($this->host)('{"config": {"policy": {"cooldown": {"period": "3 days"}}}}');
    app(SecurityRules::class)->check($this->repository);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertSee(__('composer.json on the main branch meets every security rule of the team.'));

    $this->tenant->update(['security_rules' => ['cooldown_days' => 7] + $this->rules]);

    livewire(ViewRepository::class, ['record' => $this->repository->refresh()->getRouteKey()])
        ->assertSee(__('The team\'s rules changed since the last check: composer.json is checked against them again.'))
        ->assertDontSee(__('composer.json on the main branch meets every security rule of the team.'));
});

it('asks nothing of a repository without composer.json, and keeps what was found when the host does not show it', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'malware', 'state' => 'off']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();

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
        ->fillForm(['security_rules' => ['cooldown_days' => 3, 'malware' => true, 'advisories' => false, 'platform_php' => false]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->security_rules)->toBe(['cooldown_days' => 3, 'malware' => true, 'advisories' => false, 'platform_php' => false]);
    Queue::assertPushed(CheckSecurityRules::class, fn (CheckSecurityRules $job): bool => $job->repositoryId === $this->repository->id);

    // Saved again as it is: nothing to check.
    Queue::fake();
    livewire(ReviewDefaults::class)->call('save');
    Queue::assertNotPushed(CheckSecurityRules::class);

    livewire(ReviewDefaults::class)
        ->fillForm(['security_rules' => ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true]])
        ->call('save');

    // The PHP version alone is a rule too.
    expect($this->tenant->refresh()->security_rules)->toBe(['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true]);

    livewire(ReviewDefaults::class)
        ->fillForm(['security_rules' => ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => false]])
        ->call('save');

    expect($this->tenant->refresh()->security_rules)->toBeNull();
});

it('opens a pull request that sets the rules in composer.json', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    ($this->host)('{}');
    $before = "{\n    \"name\": \"acme/shop\"\n}\n";
    $steps = ($this->git)($before, json_encode(['content-hash' => SecurityRules::contentHash($before), 'packages' => []]));
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertSee(__('Composer\'s cooldown is not set: a new version can be installed the day it is out, where the team asks for :count days.', ['count' => 2]))
        ->callAction('securityRules')
        ->assertNotified(__('Pull request #:number is open', ['number' => 44]));

    expect(json_decode($steps['pushed'], true))->toBe(['name' => 'acme/shop', 'config' => ['policy' => ['cooldown' => ['period' => '2 days']]]])
        ->and($steps['branch'])->toBe('HEAD:refs/heads/review-central/security-rules')
        // composer.lock gets the hash Composer 2.11 works out, where git tracks it.
        ->and($steps['added'])->toBe(['--update', '--', 'composer.json', 'composer.lock'])
        ->and(json_decode((string) $steps['lock'], true)['content-hash'])->toBe(SecurityRules::contentHash($steps['pushed']))
        ->and($this->repository->refresh()->security_rules_pull_request)->toBe(44)
        ->and(File::exists(storage_path("framework/testing/review-work/{$this->repository->id}-security-rules")))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && $request['source']['branch']['name'] === 'review-central/security-rules'
        && str_contains($request['description'], '**Cooldown** of at least 2 days'));
});

it('asks for the PHP version Composer resolves for where the team does', function (array $config, array $expected) {
    $rules = ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true];

    expect(SecurityRules::violations($rules, ['config' => $config]))->toBe($expected);
})->with([
    'not set' => [[], [['rule' => 'platform', 'state' => 'missing']]],
    'another platform package only' => [['platform' => ['ext-redis' => '6.0']], [['rule' => 'platform', 'state' => 'missing']]],
    'set' => [['platform' => ['php' => '8.4.1']], []],
    'not a version' => [['platform' => ['php' => false]], [['rule' => 'platform', 'state' => 'unreadable']]],
    'a constraint, which Composer refuses' => [['platform' => ['php' => '^8.4']], [['rule' => 'platform', 'state' => 'unreadable']]],
    'null' => [['platform' => ['php' => null]], [['rule' => 'platform', 'state' => 'unreadable']]],
]);

it('picks the lowest PHP version that composer.json and every locked package accept', function (string $composer, ?array $packages, ?string $expected) {
    $lock = $packages === null ? null : (string) json_encode(['packages' => $packages, 'packages-dev' => [['name' => 'acme/dev', 'require' => ['php' => '>=8.1']]]]);

    expect(SecurityRules::platformVersion($composer, $lock))->toBe($expected);
})->with([
    'a locked package needs more than composer.json' => ['{"require": {"php": "^8.2"}}', [['name' => 'symfony/string', 'require' => ['php' => '>=8.4.1']], ['name' => 'acme/old']], '8.4.1'],
    'composer.json needs the most' => ['{"require": {"php": "^8.3"}}', [['name' => 'acme/a', 'require' => ['php' => '^7.4 || ^8.0']]], '8.3'],
    'no lock file' => ['{"require": {"php": "^8.2"}}', null, '8.2'],
    'nothing says' => ['{"require": {}}', null, null],
    'nothing fits them all' => ['{"require": {"php": "^7.4"}}', [['name' => 'acme/a', 'require' => ['php' => '>=8.1']]], null],
    'development needs more' => ['{"require": {"php": "^8.2"}, "require-dev": {"php": ">=8.3"}}', [], '8.3'],
    'a locked package conflicts with the lowest' => ['{"require": {"php": "^8.2"}}', [['name' => 'acme/a', 'require' => ['php' => '^8.2'], 'conflict' => ['php' => '<8.3']]], '8.3'],
    'composer.json conflicts with the lowest' => ['{"require": {"php": "^8.2"}, "conflict": {"php": "8.2.*"}}', [], '8.3'],
    'a conflict with its own version' => ['{"version": "8.4.0", "require": {"php": "^8.2"}, "conflict": {"php": "self.version"}}', [], '8.2'],
    'a conflict with its own version, without one' => ['{"require": {"php": "^8.2"}, "conflict": {"php": "self.version"}}', [], '8.2'],
]);

it('sets only the PHP version where that is all that is not met, and keeps the other platform packages', function () {
    $rules = ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true];
    $before = "{\n    \"config\": {\n        \"platform\": {\"ext-redis\": \"6.0\"},\n        \"policy\": false\n    }\n}\n";

    expect(json_decode((string) SecurityRules::fix($rules, $before, '8.4.1'), true))->toBe(['config' => ['platform' => ['ext-redis' => '6.0', 'php' => '8.4.1'], 'policy' => false]])
        // No version to set: nothing written.
        ->and(SecurityRules::fix($rules, $before))->toBeNull();
});

it('opens a pull request that sets the PHP version the lock file needs, with the lock file\'s new hash', function () {
    $this->tenant->update(['security_rules' => ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true]]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'platform', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    ($this->host)('{}');
    $before = "{\n    \"require\": {\"php\": \"^8.2\"}\n}\n";
    $lock = json_encode(['content-hash' => SecurityRules::contentHash($before), 'packages' => [['name' => 'symfony/string', 'require' => ['php' => '>=8.4.1']]], 'platform' => ['php' => '^8.2'], 'platform-dev' => (object) [], 'plugin-api-version' => '2.9.0'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    $steps = ($this->git)($before, $lock);
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertSee(__('composer.json does not name the PHP version Composer resolves for (config.platform.php): Composer goes by whichever PHP runs it.'))
        ->callAction('securityRules')
        ->assertNotified(__('Pull request #:number is open', ['number' => 44]));

    expect(json_decode($steps['pushed'], true))->toBe(['require' => ['php' => '^8.2'], 'config' => ['platform' => ['php' => '8.4.1']]])
        // Composer counts the platform in the lock file's hash, whatever its version, and `composer install`
        // takes it from the lock file, where Composer keeps it before the plugin API version.
        ->and(json_decode((string) $steps['lock'], true)['content-hash'])->toBe(SecurityRules::contentHash($steps['pushed']))
        ->and(array_keys(json_decode((string) $steps['lock'], true)))->toBe(['content-hash', 'packages', 'platform', 'platform-dev', 'platform-overrides', 'plugin-api-version'])
        ->and(json_decode((string) $steps['lock'], true)['platform-overrides'])->toBe(['php' => '8.4.1']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && str_contains($request['description'], '**PHP version** `8.4.1`')
        && ! str_contains($request['description'], 'Cooldown'));
});

it('leaves a lock file it would write otherwise than Composer as it is where the platform changes', function () {
    $before = '{"require": {"php": "^8.2"}}';
    $after = '{"require": {"php": "^8.2"}, "config": {"platform": {"php": "8.4.1"}}}';
    $data = ['content-hash' => SecurityRules::contentHash($before), 'packages' => []];

    expect(SecurityRules::relock(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", $before, $after))->not->toBeNull()
        // On one line, or slashes escaped: not as Composer writes it.
        ->and(SecurityRules::relock(json_encode($data)."\n", $before, $after))->toBeNull()
        // Out of date already.
        ->and(SecurityRules::relock(json_encode(['content-hash' => str_repeat('0', 32)] + $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", $before, $after))->toBeNull();
});

it('keeps the lock file\'s indentation, and overrides what composer.json sets, as Composer does', function () {
    $before = '{"require": {"php": "^8.2"}}';
    $after = '{"require": {"php": "^8.2"}, "config": {"platform": {"php": "8.4.1"}}}';
    // Two spaces, with an override from Composer's home config, which a project's own platform replaces.
    $lock = str_replace('    ', '  ', json_encode(['content-hash' => SecurityRules::contentHash($before), 'packages' => [], 'platform-overrides' => ['ext-redis' => '6.0'], 'plugin-api-version' => '2.9.0'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))."\n";

    $relocked = (string) SecurityRules::relock($lock, $before, $after);

    expect($relocked)->toStartWith("{\n  \"content-hash\": \"".SecurityRules::contentHash($after).'"')
        ->and(json_decode($relocked, true)['platform-overrides'])->toBe(['php' => '8.4.1']);
});

it('repairs a policy where the platform is no object, and leaves the platform be', function () {
    $rules = ['cooldown_days' => 2, 'malware' => false, 'advisories' => false, 'platform_php' => false];

    expect(json_decode((string) SecurityRules::fix($rules, '{"config": {"platform": "8.4", "audit": "x"}}'), true))
        ->toBe(['config' => ['platform' => '8.4', 'audit' => 'x', 'policy' => ['cooldown' => ['period' => '2 days']]]]);
});

it('opens no pull request where no PHP version fits composer.json and the lock file', function () {
    $this->tenant->update(['security_rules' => ['cooldown_days' => null, 'malware' => false, 'advisories' => false, 'platform_php' => true]]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'platform', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    ($this->host)('{}');
    $steps = ($this->git)('{"name": "acme/shop"}');
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->callAction('securityRules')
        ->assertNotified(Notification::make()->title(__('No pull request was opened'))->body(__('No PHP version could be worked out that composer.json and every package in composer.lock accept. Set config.platform.php by hand.'))->danger());

    expect($steps)->not->toHaveKey('pushed');
});

it('keeps what was found for the rules before the PHP version rule, until a team chooses it', function () {
    $this->tenant->update(['security_rules' => ['cooldown_days' => 2, 'malware' => false, 'advisories' => false]]);
    $before = SecurityRules::version($this->tenant->refresh());

    $this->tenant->update(['security_rules' => ['cooldown_days' => 2, 'malware' => false, 'advisories' => false, 'platform_php' => false]]);
    expect(SecurityRules::version($this->tenant->refresh()))->toBe($before);

    $this->tenant->update(['security_rules' => ['cooldown_days' => 2, 'malware' => false, 'advisories' => false, 'platform_php' => true]]);
    expect(SecurityRules::version($this->tenant->refresh()))->not->toBe($before);
});

it('opens no pull request where composer.json on the main branch already sets the rules', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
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

it('pushes nothing over the main branch', function () {
    config(['review.security_rules.branch' => 'main']);
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    ($this->host)('{}');
    $steps = ($this->git)('{}');

    expect(fn () => app(SecurityRules::class)->openPullRequest($this->repository))->toThrow(ActionRefused::class);
    expect($steps)->not->toHaveKey('pushed');
});

it('offers a new pull request beside the one opened before, as long as a rule is not met', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    ($this->host)('{}');
    app(SecurityRules::class)->check($this->repository);
    $this->repository->forceFill(['security_rules_pull_request' => 12])->save();
    ($this->actingAsAdmin)();

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertSee(__('Pull request #:number', ['number' => 12]))
        ->assertActionVisible('securityRules');
});

it('offers the pull request to an admin only', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'cooldown', 'state' => 'missing']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    ($this->actingAsAdmin)('member');

    livewire(ViewRepository::class, ['record' => $this->repository->getRouteKey()])
        ->assertActionHidden('securityRules')
        ->assertActionHidden('checkSecurityRules');
});

it('lists what a repository does not set of the rules in the security overview', function () {
    $this->tenant->update(['security_rules' => $this->rules]);
    $this->repository->forceFill(['security_rule_violations' => [['rule' => 'malware', 'state' => 'off']], 'security_rules_checked_at' => now(), 'security_rules_checked_for' => SecurityRules::version($this->tenant->refresh())])->save();
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'admin']);

    $listed = app(SecurityOverview::class)->list($user, SecurityOverview::ALL);

    expect($listed)->toHaveCount(1)
        ->and($listed[0]['security_rules'])->toBe(['Composer\'s blocking of versions flagged as malware is turned off.']);
});
