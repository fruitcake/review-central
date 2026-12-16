<?php

use App\Filament\App\Resources\SecurityAudits\Pages\ListSecurityAudits;
use App\Filament\App\Resources\SecurityAudits\Pages\ViewSecurityAudit;
use App\Filament\App\Resources\SecurityAudits\RelationManagers\RunsRelationManager;
use App\Jobs\RunSecurityAuditFix;
use App\Jobs\RunSecurityReview;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\SecurityAudit;
use App\Models\User;
use App\Runners\Security\SecurityAuditFix;
use App\Runners\Security\SecurityReview;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['review.docker.enabled' => true, 'review.container.work_directory' => storage_path('framework/testing/review-work')]);

    $this->repository = Repository::factory()->create(['slug' => 'shop', 'review_stack' => ['laravel']]);
    Connection::factory()->anthropic('sk-ant-audit-key-0001')->create(['tenant_id' => $this->repository->tenant_id]);
    $this->audit = SecurityAudit::factory()->create(['tenant_id' => $this->repository->tenant_id, 'title' => 'CVE-2026-0001 in acme/http', 'prompt' => 'Uploads read from any path. Look for store() without the file rule.']);

    // The main branch the host names, where it names one.
    $this->main = 'develop';

    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop' => fn () => $this->main === null ? Http::response([], 404) : Http::response(['mainbranch' => ['name' => $this->main]]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => []]),
        'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests' => Http::response(['id' => 31, 'links' => ['html' => ['href' => 'https://bitbucket.org/acme/shop/pull-requests/31']]]),
        'api.bitbucket.org/*' => Http::response([]),
    ]);

    /** Signs in as a member of the repository's team, in the role given. */
    $this->actingAsRole = function (string $role): User {
        $user = User::factory()->create();
        $user->tenants()->attach($this->repository->tenant, ['role' => $role]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->repository->tenant);
        Filament::bootCurrentPanel();

        return $user;
    };

    /** A run of the audit that finished with this finding. */
    $this->finished = fn (array $attributes = []): ReviewRun => ReviewRun::query()->create($attributes + [
        'tenant_id' => $this->repository->tenant_id, 'repository_id' => $this->repository->id, 'workspace' => 'acme', 'slug' => 'shop',
        'branch' => 'develop', 'commit' => str_repeat('a', 40), 'build_number' => 41, 'status' => ReviewRun::STATUS_UNPUBLISHED,
        'kind' => SecurityReview::KIND, 'custom' => true, 'security_audit_id' => $this->audit->id, 'result' => 'FAILED',
        'summary' => "Affected version: yes\nHotfix needed: yes, now",
        'findings' => [['id' => 'F1', 'severity' => 'HIGH', 'status' => 'new', 'title' => 'Anyone can store a server file through the avatar upload', 'path' => 'app/Http/Controllers/AvatarController.php', 'line' => 18]],
        'started_at' => now(),
    ]);

    /**
     * Fakes git, the copy of the clone and Docker for a fix: Claude leaves what
     * it is given here in the sandbox.
     *
     * @param  array{result?: string, patch?: string, output?: array<string, mixed>|null, cost?: float|null, staged?: list<array{0: string, 1: string, 2: string}>}  $claude
     */
    $this->claude = function (array $claude): ArrayObject {
        $steps = new ArrayObject;

        Process::fake(function ($process) use ($steps, $claude) {
            $command = (array) $process->command;
            $steps[] = $command;

            if ($command[0] === 'git' && in_array('apply', $command, true)) {
                $steps['applied'] = File::get(end($command));

                return Process::result();
            }

            if ($command[0] === 'git' && in_array('--cached', $command, true)) {
                preg_match_all('#^diff --git a/\S+ b/(\S+)$#m', (string) ($steps['applied'] ?? ''), $paths);
                $staged = $claude['staged'] ?? array_map(fn (string $path): array => ['100644', '100644', $path], $paths[1]);

                return Process::result(implode('', array_map(fn (array $change): string => ":{$change[0]} {$change[1]} 1111111 2222222 M\0{$change[2]}\0", $staged)));
            }

            if ($command[0] === 'git') {
                if ($command[1] === 'clone') {
                    $steps['cloned'] = $command;
                    File::ensureDirectoryExists(end($command));
                    File::put(end($command).'/README.md', 'The shop.');
                }

                if (in_array('push', $command, true)) {
                    $steps['pushed'] = end($command);
                }

                return Process::result(in_array('rev-parse', $command, true) ? str_repeat('b', 40)."\n" : '');
            }

            if ($command[0] === 'cp') {
                File::copyDirectory(dirname($command[2]), $command[3]);

                return Process::result();
            }

            if ($command[1] === 'run') {
                $work = explode(':', $command[array_search('--volume', $command, true) + 1])[0];
                $steps['script'] = implode(' ', $command);
                $steps['environment'] = $process->environment;
                $steps['issue'] = File::get("{$work}/security-audit.issue.md");
                $steps['report'] = json_decode((string) File::get("{$work}/security-audit.report.json"), true);
                File::put("{$work}/security-audit.result", $claude['result'] ?? 'resolved');
                File::put("{$work}/security-audit.agent.json", json_encode(['output' => $claude['output'] ?? null, 'cost' => $claude['cost'] ?? null]));
                File::put("{$work}/security-audit.log", 'Claude ended.');

                if (isset($claude['patch'])) {
                    File::put("{$work}/security-audit.patch", $claude['patch']);
                }
            }

            return Process::result();
        });

        return $steps;
    };
});

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/review-work')));

function auditPatch(string ...$paths): string
{
    return implode('', array_map(fn (string $path): string => "diff --git a/{$path} b/{$path}\nindex 1111111..2222222 100644\n--- a/{$path}\n+++ b/{$path}\n@@ -1 +1 @@\n-old\n+new\n", $paths));
}

it('lets an admin write an audit for the team', function () {
    $user = ($this->actingAsRole)('admin');

    livewire(ListSecurityAudits::class)
        ->callAction('create', ['title' => 'CVE-2026-0002', 'prompt' => 'What to look for.'])
        ->assertHasNoActionErrors();

    expect(SecurityAudit::query()->where('title', 'CVE-2026-0002')->sole()->only(['tenant_id', 'user_id', 'prompt']))
        ->toBe(['tenant_id' => $this->repository->tenant_id, 'user_id' => $user->id, 'prompt' => 'What to look for.']);
});

it('keeps the audits from a member of the team', function () {
    ($this->actingAsRole)('member');

    livewire(ListSecurityAudits::class)->assertForbidden();
});

it('finds no audit of another team', function () {
    // Made before signing in: Filament gives what is made in a team's panel to that team.
    $other = SecurityAudit::factory()->create();
    ($this->actingAsRole)('admin');

    livewire(ViewSecurityAudit::class, ['record' => $other->uuid])->assertNotFound();
});

it('runs the audit on the repositories picked, or on every one of the team, on each main branch', function (bool $all, int $runs) {
    Queue::fake();
    $second = Repository::factory()->create(['connection_id' => $this->repository->connection_id, 'slug' => 'blog']);
    // Another team's repository is never run, also with every repository asked for.
    Repository::factory()->create(['slug' => 'elsewhere']);
    ($this->actingAsRole)('admin');

    livewire(ViewSecurityAudit::class, ['record' => $this->audit->uuid])
        ->callAction('run', ['all' => $all, 'repositories' => $all ? [] : [$this->repository->id]])
        ->assertHasNoActionErrors()
        ->assertNotified();

    Queue::assertPushed(RunSecurityReview::class, $runs);
    Queue::assertPushed(RunSecurityReview::class, fn (RunSecurityReview $job): bool => $job->branch === null && $job->securityAuditId === $this->audit->id);

    expect(ReviewRun::query()->pluck('repository_id')->sort()->values()->all())->toBe(collect([$this->repository->id, $second->id])->take($runs)->all())
        ->and(ReviewRun::query()->first()->only(['kind', 'security_audit_id', 'status']))->toBe(['kind' => 'security', 'security_audit_id' => $this->audit->id, 'status' => ReviewRun::STATUS_QUEUED])
        ->and(ReviewRun::query()->first()->context['pull_request']['title'])->toBe('Security audit: CVE-2026-0001 in acme/http');
})->with([
    'the one picked' => [false, 1],
    'every one' => [true, 2],
]);

it('audits the main branch the host names for the audit\'s issue alone', function () {
    $steps = new ArrayObject;
    Process::fake(function ($process) use ($steps) {
        $command = (array) $process->command;

        if ($command[0] === 'git') {
            if ($command[1] === 'clone') {
                $steps['cloned'] = implode(' ', $command);
                File::ensureDirectoryExists(end($command));
            }

            return Process::result(in_array('rev-parse', $command, true) ? str_repeat('a', 40)."\n" : '');
        }

        if ($command[1] !== 'run') {
            return Process::result();
        }

        $directory = explode(':', $command[array_search('--volume', $command, true) + 1])[0];
        $steps['issue'] = File::get("{$directory}/.review-instructions/security-audit.md");
        File::put("{$directory}/ai-review.json", json_encode(['result' => 'PASSED', 'summary' => "Affected version: yes\nExploitable in this code: no", 'findings' => []]));

        return Process::result();
    });

    app(SecurityReview::class)->run($this->repository, null, 41, audit: $this->audit);

    $run = ReviewRun::query()->sole();

    expect($run->only(['branch', 'security_audit_id', 'status', 'result']))->toBe(['branch' => 'develop', 'security_audit_id' => $this->audit->id, 'status' => ReviewRun::STATUS_UNPUBLISHED, 'result' => 'PASSED'])
        ->and($run->context['pull_request']['title'])->toBe('Security audit: CVE-2026-0001 in acme/http')
        ->and($steps['cloned'])->toContain('develop')
        ->and($steps['issue'])->toBe("# CVE-2026-0001 in acme/http\n\nUploads read from any path. Look for store() without the file rule.\n");
});

it('ends an audit whose repository\'s host names no main branch as one that did not finish', function () {
    $this->main = null;
    Process::fake();

    app(SecurityReview::class)->run($this->repository, null, 41, audit: $this->audit);

    expect(ReviewRun::query()->sole()->status)->toBe(ReviewRun::STATUS_FAILED);
    Process::assertDidntRun(fn ($process): bool => in_array('clone', (array) $process->command, true) || in_array('run', (array) $process->command, true));
});

it('lets an admin ask for a fix of a run with findings, and offers none for a run without', function () {
    Queue::fake();
    ($this->actingAsRole)('admin');
    $found = ($this->finished)();
    $clean = ($this->finished)(['build_number' => 42, 'result' => 'PASSED', 'findings' => []]);

    livewire(RunsRelationManager::class, ['ownerRecord' => $this->audit, 'pageClass' => ViewSecurityAudit::class])
        ->assertActionHidden(TestAction::make('fix')->table($clean))
        ->callAction(TestAction::make('fix')->table($found))
        ->assertNotified();

    Queue::assertPushed(RunSecurityAuditFix::class, fn (RunSecurityAuditFix $job): bool => $job->reviewRunId === $found->id);

    expect($found->refresh()->audit_fix['status'])->toBe(SecurityAuditFix::QUEUED)
        ->and(SecurityAuditFix::askable($found))->toBeFalse();
});

it('has Claude fix what the audit found and opens it as a draft pull request, pushed from a clone the sandbox never had', function () {
    $run = ($this->finished)();
    $steps = ($this->claude)([
        'patch' => auditPatch('app/Http/Controllers/AvatarController.php'),
        'cost' => 0.8,
        'output' => ['result' => 'resolved', 'summary' => 'Added the `file` rule; asked @someone <b>first</b>.', 'to_check' => ['Upload an avatar.']],
    ]);

    app(SecurityAuditFix::class)->run($run);

    expect($run->refresh()->audit_fix)->toMatchArray(['status' => SecurityAuditFix::OPEN, 'pull_request' => 31, 'url' => 'https://bitbucket.org/acme/shop/pull-requests/31', 'cost' => 0.8])
        // Claude was given the issue and the report, with the team's own key and its budget.
        ->and($steps['script'])->toContain('sh .review/skill/security-audit-fix.sh')
        ->and($steps['issue'])->toContain('Uploads read from any path')
        ->and($steps['report']['findings'][0]['title'])->toBe('Anyone can store a server file through the avatar upload')
        ->and($steps['environment'])->toMatchArray(['ANTHROPIC_API_KEY' => 'sk-ant-audit-key-0001', 'SECURITY_AUDIT_FIX_BUDGET' => '5'])
        ->and(implode(' ', $steps['cloned']))->toContain('develop')
        ->and($steps['applied'])->toContain('app/Http/Controllers/AvatarController.php')
        ->and($steps['pushed'])->toBe("HEAD:refs/heads/review-central/security-audit-{$this->audit->id}");

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/acme/shop/pullrequests')
        && $request['draft'] === true
        && $request['destination']['branch']['name'] === 'develop'
        && $request['title'] === 'Security fix: CVE-2026-0001 in acme/http'
        && str_contains($request['description'], 'Anyone can store a server file through the avatar upload')
        // No one is notified, and no HTML comes through.
        && str_contains($request['description'], "@\u{200B}someone") && str_contains($request['description'], '&lt;b&gt;')
        && str_contains($request['description'], '- Upload an avatar.'));
});

it('pushes no fix of Claude\'s that the host would run with its secrets or that holds its key', function (string $patch, string $why) {
    $run = ($this->finished)();
    $steps = ($this->claude)(['patch' => $patch, 'output' => ['result' => 'resolved', 'summary' => 'Done.']]);

    app(SecurityAuditFix::class)->run($run);

    expect($run->refresh()->audit_fix)->toMatchArray(['status' => SecurityAuditFix::FAILED, 'note' => "Claude's fix was not used: {$why}"])
        ->and(isset($steps['applied']))->toBeFalse()
        ->and(isset($steps['pushed']))->toBeFalse();
})->with([
    'a workflow' => [auditPatch('app/Http/Controllers/AvatarController.php', '.github/workflows/deploy.yml'), 'it changes .github/workflows/deploy.yml, which only a person changes.'],
    'its key' => [auditPatch('app/Http/Controllers/AvatarController.php')."+const KEY = 'sk-ant-audit-key-0001';\n", 'it holds a credential it was started with.'],
]);

it('keeps why Claude made no fix, and pushes nothing', function () {
    $run = ($this->finished)();
    $steps = ($this->claude)(['result' => 'gave_up', 'cost' => 1.2, 'output' => ['result' => 'gave_up', 'summary' => 'The finding does not hold: the rule is in a form request.']]);

    app(SecurityAuditFix::class)->run($run);

    expect($run->refresh()->audit_fix)->toMatchArray(['status' => SecurityAuditFix::GAVE_UP, 'note' => 'The finding does not hold: the rule is in a form request.', 'cost' => 1.2])
        ->and(isset($steps['pushed']))->toBeFalse();
});

it('says a fix needs an Anthropic connection, and starts no sandbox without one', function () {
    Connection::query()->where('tenant_id', $this->repository->tenant_id)->where('kind', 'llm')->delete();
    $run = ($this->finished)();
    Process::fake();

    app(SecurityAuditFix::class)->run($run);

    expect($run->refresh()->audit_fix)->toMatchArray(['status' => SecurityAuditFix::FAILED, 'note' => 'This team has no Anthropic connection, which a fix needs. Add one under AI providers.']);
    Process::assertNothingRan();
});

it('hands over Claude\'s fix as a patch of the project\'s files alone, with what it said and cost', function (string $result, string $ended) {
    $directory = storage_path('framework/testing/review-work/audit-fix');
    File::deleteDirectory($directory);
    File::ensureDirectoryExists("{$directory}/bin");
    File::ensureDirectoryExists("{$directory}/app");
    File::ensureDirectoryExists("{$directory}/.claude");
    File::put("{$directory}/app/AvatarController.php", "<?php\n\$request->file('avatar')->store('avatars');\n");
    // The project's own settings for the CLI: moved out of the way, and no part of the patch.
    File::put("{$directory}/.claude/settings.json", '{"hooks":{}}');
    File::put("{$directory}/security-audit.issue.md", "# CVE-2026-0001\n\nUploads read from any path.\n");
    File::put("{$directory}/security-audit.report.json", '{"findings":[{"title":"Anyone can store a server file"}]}');
    // A Claude that adds the rule and leaves node_modules/ behind.
    File::put("{$directory}/bin/claude", <<<SH
        #!/bin/sh
        [ "\$1" = "--version" ] && { echo "2.0.0 (Claude Code)"; exit 0; }
        echo "\$@" > "{$directory}-args"
        cat > "{$directory}-prompt"
        if [ "{$result}" = resolved ]; then
          printf '<?php\\n\$request->validate(["avatar" => "file"]);\\n' > app/AvatarController.php
          mkdir -p node_modules/x && echo built > node_modules/x/index.js
        fi
        echo '{"type":"result","subtype":"success","is_error":false,"total_cost_usd":0.21,"structured_output":{"result":"{$result}","summary":"Added the file rule."}}'
        SH);
    chmod("{$directory}/bin/claude", 0755);

    $run = Process::path($directory)->env([
        'PATH' => "{$directory}/bin:".getenv('PATH'), 'HOME' => "{$directory}/home", 'SECURITY_AUDIT_FIX_BUDGET' => '3',
    ])->run('mkdir -p "$HOME" && sh '.escapeshellarg(resource_path('review/skill/security-audit-fix.sh')));

    expect($run->exitCode())->toBe(0)
        ->and(trim((string) File::get("{$directory}/security-audit.result")))->toBe($ended)
        ->and(json_decode((string) File::get("{$directory}/security-audit.agent.json"), true))->toBe(['output' => ['result' => $result, 'summary' => 'Added the file rule.'], 'cost' => 0.21, 'ended' => 'success'])
        // Told the issue and the report, and started with nothing it is not allowed.
        ->and(File::get("{$directory}-prompt"))->toContain('Uploads read from any path.')->toContain('Anyone can store a server file')
        ->and(File::get("{$directory}-args"))->toContain('--permission-mode dontAsk')->toContain('--max-budget-usd 3')->toContain('security-update-claude.json');

    if ($ended === 'resolved') {
        expect(File::get("{$directory}/security-audit.patch"))
            ->toContain('diff --git a/app/AvatarController.php b/app/AvatarController.php')
            ->not->toContain('node_modules/')
            ->not->toContain('security-audit.')
            ->not->toContain('.claude/');
    } else {
        expect(File::exists("{$directory}/security-audit.patch"))->toBeFalse();
    }
})->with([
    'resolved' => ['resolved', 'resolved'],
    'gave up' => ['gave_up', 'gave_up'],
]);
