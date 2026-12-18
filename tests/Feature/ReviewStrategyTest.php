<?php

use App\Enums\ReviewComplexity;
use App\Enums\ReviewEffort;
use App\Filament\App\Pages\ReviewDefaults;
use App\Filament\App\Resources\ReviewRuns\Pages\ViewReviewRun;
use App\Llm\Agents\Classifier;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\ReviewClassification;
use App\Models\ReviewInstruction;
use App\Models\ReviewInstructionVersion;
use App\Models\ReviewRun;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Container\Precheck;
use App\Runners\Container\RunLog;
use App\Services\PullRequestClassifier;
use App\Services\ReviewSettings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

it('runs a simple or normal pull request at one effort and model, and a complex one at its own', function (array $set, ReviewComplexity $complexity, string $wantEffort, ?string $wantTier) {
    $pick = ReviewSettings::pick(ReviewSettings::readStrategy(fn (string $field): ?string => $set[$field] ?? null), $complexity);

    expect($pick['effort']->value)->toBe($wantEffort)->and($pick['tier'])->toBe($wantTier);
})->with([
    'nothing set, simple' => [[], ReviewComplexity::Simple, 'high', 'smartest'],
    'nothing set, normal' => [[], ReviewComplexity::Normal, 'high', 'smartest'],
    'nothing set, complex' => [[], ReviewComplexity::Complex, 'xhigh', 'smartest'],
    'complex no higher' => [['strategy_complex_effort' => 'high'], ReviewComplexity::Complex, 'high', 'smartest'],
    'cheaper ordinary' => [['strategy_effort' => 'medium', 'strategy_model' => 'default'], ReviewComplexity::Simple, 'medium', 'default'],
    'own model' => [['strategy_complex_model' => ReviewSettings::OWN_MODEL], ReviewComplexity::Complex, 'xhigh', null],
]);

it('turns a start effort and model into what a normal and a complex pull request ran at', function () {
    $repository = Repository::factory()->create();
    $migration = require database_path('migrations/2026_12_18_150000_split_review_strategy_into_ordinary_and_complex.php');
    $migration->down();
    ReviewSettings::saveDefaults($repository->tenant, ['strategy' => 'apply']);
    DB::table('review_settings')->update(['strategy_effort' => 'low', 'strategy_model' => 'cheapest']);
    ReviewSettings::saveFor($repository, ['strategy' => 'apply']);
    DB::table('review_settings')->where('repository_id', $repository->id)->update(['strategy_effort' => 'high', 'strategy_model' => ReviewSettings::OWN_MODEL]);

    $migration->up();

    $team = ReviewSettings::defaults($repository->tenant)->refresh();
    $own = $repository->reviewSetting()->first();

    expect([$team->strategy_effort, $team->strategy_model, $team->strategy_complex_effort, $team->strategy_complex_model])->toBe(['medium', 'default', 'high', 'smartest'])
        ->and([$own?->strategy_effort, $own?->strategy_model, $own?->strategy_complex_effort, $own?->strategy_complex_model])->toBe(['xhigh', 'own', 'xhigh', 'own']);
});

it('reads the files a diff changes, their size, and the diff of its migrations', function () {
    $files = PullRequestClassifier::files(implode("\n", [
        'diff --git a/app/Export.php b/app/Export.php',
        '--- a/app/Export.php',
        '+++ b/app/Export.php',
        '@@ -1,2 +1,3 @@',
        '-old',
        '+new',
        '+more',
        'diff --git a/database/migrations/2026_01_01_add.php b/database/migrations/2026_01_01_add.php',
        '+++ b/database/migrations/2026_01_01_add.php',
        '+Schema::dropColumn(\'email\');',
    ]));

    expect($files['files'])->toBe(['app/Export.php' => ['added' => 2, 'removed' => 1], 'database/migrations/2026_01_01_add.php' => ['added' => 1, 'removed' => 0]])
        ->and($files['added'])->toBe(3)
        ->and($files['migrations'])->toContain("dropColumn('email')")->not->toContain('app/Export.php');
});

describe('in the precheck', function () {
    beforeEach(function () {
        $this->sha = str_repeat('a', 40);
        $this->repository = Repository::factory()->create(['slug' => 'shop', 'review_stack' => ['laravel']]);
        $this->work = storage_path('framework/testing/strategy');
        File::deleteDirectory($this->work);
        File::ensureDirectoryExists($this->work);
        ReviewInstruction::query()->create(['key' => 'method', 'title' => 'Method', 'position' => 10, 'body' => 'Review carefully.']);
        Connection::factory()->anthropic()->create(['tenant_id' => $this->repository->tenant_id]);

        $pullRequest = [
            'id' => 570, 'title' => 'Add the export', 'description' => 'Adds the export.', 'state' => 'OPEN', 'draft' => false,
            'source' => ['branch' => ['name' => 'feature/export'], 'commit' => ['hash' => str_repeat('a', 12)]],
            'destination' => ['branch' => ['name' => 'main']],
        ];

        Http::fake([
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests?*' => Http::response(['values' => [$pullRequest]]),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570/comments*' => Http::response(['values' => []]),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570/diff' => Http::response("diff --git a/app/Auth.php b/app/Auth.php\n+++ b/app/Auth.php\n+check\n"),
            'api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570' => Http::response($pullRequest),
        ]);

        $this->precheck = fn (): array => app(Precheck::class)->run($this->repository, 'feature/export', $this->sha, 41, $this->work, null, app(RunLog::class)->writer($this->repository->id, 41));
        $this->variables = fn (): array => (array) File::json("{$this->work}/review-context.json")['settings']['server_variables'];
        $this->log = fn (): string => File::get(app(RunLog::class)->path($this->repository->id, 41));
    });

    afterEach(fn () => File::deleteDirectory($this->work));

    it('runs a pull request classified as complex two steps above the minimum, and classifies a commit once', function () {
        Classifier::fake([['complexity' => 'complex', 'kind' => 'feature', 'database' => false, 'breaking' => false, 'security' => true, 'irreversible' => false, 'reason' => 'It changes the login check.']]);
        ReviewSettings::saveDefaults($this->repository->tenant, ['strategy' => 'apply', 'claude_effort' => 'low', 'claude_model' => 'claude-haiku-5-5']);

        ($this->precheck)();

        expect(($this->variables)())->toMatchArray(['CLAUDE_REVIEW_EFFORT' => 'xhigh', 'CLAUDE_REVIEW_MODEL' => ReviewSettings::tierModels('anthropic')['smartest']])
            ->and(($this->log)())->toContain('Classified as Complex · feature · security: It changes the login check. Runs at effort xhigh and the smartest model.');

        $classification = ReviewClassification::query()->sole();
        expect($classification->commit)->toBe($this->sha)
            ->and($classification->files_count)->toBe(1)
            ->and($classification->flags)->toBe(['security']);

        ($this->precheck)();

        expect(ReviewClassification::query()->count())->toBe(1);
        Classifier::assertPrompted(fn (): bool => true);
    });

    it('only says what it would pick when recording, and runs at what is set', function () {
        Classifier::fake([['complexity' => 'simple', 'kind' => 'content', 'database' => false, 'breaking' => false, 'security' => false, 'irreversible' => false, 'reason' => 'Copy only.']]);
        ReviewSettings::saveDefaults($this->repository->tenant, ['strategy' => 'record', 'strategy_effort' => 'medium', 'strategy_model' => 'default', 'claude_effort' => 'high', 'claude_model' => 'claude-opus-5-5']);

        ($this->precheck)();

        expect(($this->variables)())->toMatchArray(['CLAUDE_REVIEW_EFFORT' => 'high', 'CLAUDE_REVIEW_MODEL' => 'claude-opus-5-5'])
            ->and(($this->log)())->toContain('Would run at effort medium and the default model; recorded only');
    });

    it('reviews at what is set when the classification fails', function () {
        Http::fake(['api.bitbucket.org/2.0/repositories/acme/shop/pullrequests/570/diff' => Http::response('', 500)]);
        ReviewSettings::saveDefaults($this->repository->tenant, ['strategy' => 'apply', 'claude_effort' => 'high']);

        expect(($this->precheck)()['REVIEW_NEEDED'])->toBe('true')
            ->and(($this->variables)())->toMatchArray(['CLAUDE_REVIEW_EFFORT' => 'high'])
            ->and(($this->log)())->toContain('Not classified (')
            ->and(ReviewClassification::query()->count())->toBe(0);
    });

    it('lets a repository turn it on for itself, from its own minimum', function () {
        Classifier::fake([['complexity' => 'normal', 'kind' => 'fix', 'database' => false, 'breaking' => false, 'security' => false, 'irreversible' => false, 'reason' => 'A contained fix.']]);
        ReviewSettings::saveFor($this->repository, ['strategy' => 'apply', 'strategy_effort' => 'xhigh', 'strategy_model' => 'smartest']);

        ($this->precheck)();

        expect(($this->variables)())->toMatchArray(['CLAUDE_REVIEW_EFFORT' => 'xhigh', 'CLAUDE_REVIEW_MODEL' => ReviewSettings::tierModels('anthropic')['smartest']]);
    });
});

it('says on Review defaults what each complexity runs at', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $user->tenants()->attach($tenant, ['role' => 'admin']);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($tenant);
    Filament::bootCurrentPanel();

    livewire(ReviewDefaults::class)
        ->fillForm(['strategy' => 'apply', 'strategy_effort' => 'medium', 'strategy_model' => 'default', 'strategy_complex_effort' => 'high'])
        ->assertSee('simple and normal: Medium, default; complex: High, smartest')
        ->assertSee('That replaces the effort below, and Claude Code&#039;s and Codex&#039;s model.', false)
        ->fillForm(['strategy_model' => ReviewSettings::OWN_MODEL])
        ->assertSee('simple and normal: Medium, own model; complex: High, smartest')
        ->assertSee('model where a level picks one.')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(ReviewSettings::defaults($tenant)->strategy)->toBe('apply');
});

it('shows with its run what the commit was classified as, what its instructions held and the ticket it read', function () {
    $repository = Repository::factory()->create(['slug' => 'shop']);
    $user = User::factory()->create();
    $user->tenants()->attach($repository->tenant, ['role' => 'admin']);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($repository->tenant);
    Filament::bootCurrentPanel();

    $run = ReviewRun::query()->create([
        'tenant_id' => $repository->tenant_id, 'repository_id' => $repository->id, 'workspace' => 'acme', 'slug' => 'shop',
        'branch' => 'feature/export', 'commit' => str_repeat('a', 40), 'pull_request_id' => 570, 'status' => ReviewRun::STATUS_FINISHED, 'started_at' => now(),
        'instructions_version' => 'abc123',
        'context' => ['ticket' => ['reference' => 'DEV-12', 'source' => 'Asana', 'url' => null, 'markdown' => "# Export orders\n\nAs CSV, **by month**.", 'error' => null]],
    ]);
    ReviewInstructionVersion::query()->create(['version' => 'abc123', 'files' => [
        ['key' => 'review', 'title' => 'Review', 'stack' => null, 'file' => 'REVIEW.md', 'body' => ''],
        ['key' => 'laravel', 'title' => 'Laravel', 'stack' => 'laravel', 'file' => 'laravel.md', 'body' => ''],
    ]]);
    ReviewClassification::query()->create([
        'tenant_id' => $repository->tenant_id, 'repository_id' => $repository->id, 'pull_request_id' => 570, 'commit' => str_repeat('a', 40),
        'complexity' => 'complex', 'kind' => 'feature', 'flags' => ['security'], 'reason' => 'It changes the login check.', 'files_count' => 3, 'lines_added' => 40, 'lines_removed' => 2,
    ]);

    livewire(ViewReviewRun::class, ['record' => $run->uuid])
        ->assertSee('Complex · feature · security')
        ->assertSee('It changes the login check.')
        // What the instructions held, not their hash.
        ->assertSee('Review, Laravel · used since')
        ->assertSee('Ticket DEV-12')
        ->assertSee('<strong>by month</strong>', false);
});

it('gives Pi the picked effort too, which has no effort setting of its own', function () {
    $repository = Repository::factory()->create();

    expect(ReviewSettings::variables($repository, null, '570', null, ['effort' => ReviewEffort::Xhigh, 'tier' => 'smartest']))->toMatchArray(['PI_REVIEW_EFFORT' => 'xhigh', 'CLAUDE_REVIEW_EFFORT' => 'xhigh', 'OCR_REVIEW_EFFORT' => 'xhigh'])
        ->and(ReviewSettings::variables($repository, null, '570'))->not->toHaveKey('PI_REVIEW_EFFORT');
});

it('picks only the effort when the model is each reviewer\'s own, and leaves the models as set', function () {
    $repository = Repository::factory()->create();
    ReviewSettings::saveDefaults($repository->tenant, ['claude_model' => 'claude-sonnet-test', 'strategy' => 'apply', 'strategy_complex_effort' => 'high', 'strategy_complex_model' => ReviewSettings::OWN_MODEL]);

    $pick = ReviewSettings::pick(ReviewSettings::strategy($repository), ReviewComplexity::Complex);

    expect($pick)->toBe(['effort' => ReviewEffort::High, 'tier' => null])
        ->and(ReviewSettings::variables($repository, null, '570', null, $pick))->toMatchArray(['CLAUDE_REVIEW_EFFORT' => 'high', 'CLAUDE_REVIEW_MODEL' => 'claude-sonnet-test']);
});
