<?php

use App\Connections\Fields\Secret;
use App\Enums\ConnectionKind;
use App\Enums\ManualReviewAccess;
use App\Enums\ReviewCommandAccess;
use App\Filament\App\Pages\ReviewDefaults;
use App\Filament\App\Resources\AiProviders\Pages\ManageAiProviders;
use App\Filament\Components\ReviewSettingsForm;
use App\Jobs\DescribePullRequest;
use App\Llm\AnthropicDriver;
use App\Models\Connection;
use App\Models\ExchangeRate;
use App\Models\ModelPrice;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PullRequestBudget;
use App\Services\ReviewRunComment;
use App\Services\ReviewSettings;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $connection = Connection::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->repository = Repository::factory()->create(['tenant_id' => $this->tenant->id, 'connection_id' => $connection->id, 'slug' => 'shop']);

    $this->user = User::factory()->create();
    $this->user->tenants()->attach($this->tenant, ['role' => 'admin']);
    $this->actingAs($this->user);

    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->tenant);
    Filament::bootCurrentPanel();

    // What a reviewer's reviews cost this month, in dollars.
    $this->spend = function (string $agent, float $cost, ?Tenant $tenant = null, mixed $at = null): ReviewRun {
        static $build = 0;

        $run = ReviewRun::query()->create([
            'tenant_id' => $this->tenant->id, 'repository_id' => $this->repository->id, 'workspace' => 'acme', 'slug' => 'shop',
            'branch' => 'feature/export', 'pull_request_id' => 7, 'commit' => str_pad((string) ++$build, 40, 'a'), 'build_number' => $build,
            'status' => ReviewRun::STATUS_FINISHED, 'result' => 'PASSED', 'started_at' => $at ?? now(), 'agent' => $agent, 'cost' => $cost,
        ]);

        // Past the panel, which gives everything made in it to the tenant that is open.
        if ($tenant !== null) {
            DB::table('review_runs')->where('id', $run->id)->update(['tenant_id' => $tenant->id]);
        }

        return $run;
    };

    $this->reviewer = fn (): ?string => ReviewSettings::variables($this->repository->fresh(), ['claude-code', 'codex-cli'], '7')['REVIEW_PROVIDER'] ?? null;

    // Claude until its budget is spent, Codex after.
    $this->claudeThenCodex = fn (float $budget = 500) => ReviewSettings::saveDefaults($this->tenant, ['providers' => [
        ['provider' => 'claude-code', 'share' => 100, 'budget' => $budget],
        ['provider' => 'codex-cli', 'share' => 0, 'budget' => null],
    ]]);
});

it('has the review settings on a page of their own, not behind a button on the repositories', function () {
    $this->get('/app/acme/review-settings')->assertOk()->assertSee('For every repository of Acme');
    $this->get('/app/acme/repositories')->assertOk()->assertSee('Review settings')->assertDontSee('Default review settings');
});

it('saves the reviewers with their share and monthly budget', function () {
    livewire(ReviewDefaults::class)
        ->fillForm([
            'providers' => [
                ['provider' => 'claude-code', 'share' => 100, 'budget' => '500'],
                ['provider' => 'codex-cli', 'share' => 0, 'budget' => null],
            ],
            'ocr_model' => 'gpt-test',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $defaults = ReviewSettings::defaults($this->tenant);

    expect($defaults->ocr_model)->toBe('gpt-test')
        ->and(array_values($defaults->providers))->toEqual([
            ['provider' => 'claude-code', 'share' => 100, 'budget' => 500],
            ['provider' => 'codex-cli', 'share' => 0, 'budget' => null],
        ]);

    // And shows them again.
    livewire(ReviewDefaults::class)->assertSchemaStateSet(['ocr_model' => 'gpt-test']);
});

it('uses the first reviewer until its month has cost its budget, and the next after', function () {
    ($this->claudeThenCodex)();

    ($this->spend)('claude-code', 499.99);
    // Not this month, not this reviewer, not this tenant.
    ($this->spend)('claude-code', 300, at: now()->subMonth()->startOfMonth());
    ($this->spend)('codex-cli', 300);
    ($this->spend)('claude-code', 300, Tenant::factory()->create());

    expect(($this->reviewer)())->toBe('claude-code');

    ($this->spend)('claude-code', 0.01);

    expect(($this->reviewer)())->toBe('codex-cli');
});

it('compares the budget in the tenant\'s currency', function () {
    ExchangeRate::query()->create(['currency' => 'EUR', 'rate' => 0.8, 'fetched_at' => now()]);
    $this->tenant->update(['currency' => 'EUR']);
    ($this->claudeThenCodex)();

    // $600 is €480: still within €500.
    ($this->spend)('claude-code', 600);

    expect(($this->reviewer)())->toBe('claude-code');

    ($this->spend)('claude-code', 30);

    expect(($this->reviewer)())->toBe('codex-cli');
});

it('still reviews when every reviewer is over its budget', function () {
    ReviewSettings::saveDefaults($this->tenant, ['providers' => [
        ['provider' => 'claude-code', 'share' => 100, 'budget' => 10],
        ['provider' => 'codex-cli', 'share' => 0, 'budget' => 10],
    ]]);

    ($this->spend)('claude-code', 50);
    ($this->spend)('codex-cli', 50);

    expect(($this->reviewer)())->toBe('claude-code');
});

it('leaves a reviewer without a budget alone, whatever it cost', function () {
    ReviewSettings::saveDefaults($this->tenant, ['providers' => [['provider' => 'claude-code', 'share' => 100], ['provider' => 'codex-cli', 'share' => 0]]]);

    ($this->spend)('claude-code', 5000);

    expect(($this->reviewer)())->toBe('claude-code');
});

it('sets each reviewer\'s model and effort under Review defaults, and says what runs as the form stands', function () {
    Connection::factory()->anthropic()->create(['tenant_id' => $this->tenant->id]);
    ReviewSettings::saveDefaults($this->tenant, ['ocr_model' => 'gpt-test']);

    // Nothing listed: the keys decide, and the page says on which.
    livewire(ReviewDefaults::class)
        ->assertSee('Every pull request is reviewed by Claude Code')
        ->fillForm([
            'providers' => [['provider' => 'claude-code', 'share' => 100, 'budget' => '50'], ['provider' => 'codex-cli', 'share' => 0, 'budget' => null]],
            'claude_model' => 'smartest', 'claude_effort' => 'high', 'codex_model' => 'gpt-kept',
        ])
        ->assertSee('Each pull request is reviewed by one of these')
        ->assertSee('model smartest (Laravel AI\'s, now '.ReviewSettings::tierModels('anthropic')['smartest'].'), effort High')
        ->assertSee('only when none with a share can run')
        ->assertSee('no key for it')
        ->call('save')
        ->assertHasNoFormErrors();

    $defaults = ReviewSettings::defaults($this->tenant)->refresh();

    expect($defaults->claude_model)->toBe('smartest')
        ->and($defaults->claude_effort?->value)->toBe('high')
        ->and($defaults->codex_model)->toBe('gpt-kept')
        ->and($defaults->ocr_model)->toBe('gpt-test');
});

it('keeps the AI providers to their keys, and leaves the review defaults alone when one is added or changed', function () {
    ReviewSettings::saveDefaults($this->tenant, ['claude_model' => 'claude-opus-5-5', 'claude_effort' => 'high', 'claude_max_budget' => 'none']);
    $anthropic = Connection::factory()->anthropic()->create(['tenant_id' => $this->tenant->id]);

    livewire(ManageAiProviders::class)
        ->callAction('create', ['driver' => 'anthropic', 'name' => 'Anthropic two', 'credentials' => ['api_key' => 'sk-ant-two']])
        ->assertHasNoActionErrors()
        ->callTableAction('edit', $anthropic, ['name' => 'Anthropic renamed'])
        ->assertHasNoTableActionErrors();

    $defaults = ReviewSettings::defaults($this->tenant)->refresh();

    expect($defaults->claude_model)->toBe('claude-opus-5-5')
        ->and($defaults->claude_effort?->value)->toBe('high')
        ->and($defaults->claude_max_budget)->toBe('none')
        ->and($anthropic->refresh()->name)->toBe('Anthropic renamed');

    $this->get('/app/acme/ai-providers')->assertOk()->assertSee('AI providers');
});

it('turns reviews on a push off for the whole team, keeping each repository\'s own switch', function () {
    livewire(ReviewDefaults::class)
        ->assertSchemaStateSet(['reviews_on_push' => true])
        ->fillForm(['reviews_on_push' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->reviews_on_push)->toBeFalse()
        ->and($this->repository->refresh()->reviews_enabled)->toBeTrue()
        ->and($this->repository->reviewsByThemselves())->toBeFalse();
});

it('shows a page opened before the switch existed the team\'s reviews on a push, and saves what is chosen there', function () {
    $page = livewire(ReviewDefaults::class);
    // As a tab opened before the deploy: its state has no such field.
    $page->set('data', collect($page->get('data'))->except('reviews_on_push')->all())
        // A live field first: the switch shows as the team has it, and can be changed.
        ->set('data.review_command', ReviewCommandAccess::Nobody->value)
        ->assertSchemaStateSet(['reviews_on_push' => true])
        ->set('data.reviews_on_push', false)
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSchemaStateSet(['reviews_on_push' => false]);

    expect($this->tenant->refresh()->reviews_on_push)->toBeFalse();
});

it('counts a team without the setting yet as reviewing on a push', function () {
    // As the code runs for a moment before its migration: the column is not there.
    $this->tenant->setRawAttributes(collect($this->tenant->getAttributes())->except('reviews_on_push')->all());
    $this->repository->refresh()->setRelation('tenant', $this->tenant);

    expect($this->repository->reviewsByThemselves())->toBeTrue();
});
it('shows each provider\'s key as its service does, to tell which key it is, and never the key itself', function () {
    $anthropic = Connection::factory()->anthropic()->create(['tenant_id' => $this->tenant->id, 'credentials' => ['api_key' => 'sk-ant-api03-1C3'.str_repeat('x', 40).'cwAA']]);
    Connection::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => ConnectionKind::Llm, 'driver' => 'openai', 'name' => 'OpenAI', 'credentials' => ['api_key' => 'sk-proj-'.str_repeat('y', 40).'WfMA']]);

    livewire(ManageAiProviders::class)
        ->assertSee('sk-ant-api03-1C3...cwAA')
        ->assertSee('sk-...WfMA')
        ->assertDontSee(str_repeat('x', 40))
        ->mountTableAction('edit', $anthropic)
        // The field stays empty: the placeholder alone says which key is kept.
        ->assertFormFieldExists('credentials.api_key', 'mountedActionSchema0', fn (TextInput $field): bool => $field->getPlaceholder() === 'Unchanged: sk-ant-api03-1C3...cwAA' && blank($field->getState()));
});

it('shows of a key that has no known prefix only its last four characters, and nothing of a short one', function (string $key, string $masked) {
    expect(Secret::masked($key))->toBe($masked);
})->with([
    'a Gemini key' => ['AIza'.str_repeat('z', 30).'Q9k2', '...Q9k2'],
    'a GitHub token' => ['ghp_'.str_repeat('z', 30).'Ab12', 'ghp_...Ab12'],
    'a short value' => ['sk-short', '••••'],
    // A gateway's key behind Anthropic's prefix, long enough, but with nothing between what would be shown.
    'a short key behind a long prefix' => ['sk-ant-gateway-abcdefg', '••••'],
    'a short key behind a short prefix' => ['sk-'.str_repeat('z', 10).'Ab12', '••••'],
    // Sixteen bytes in the middle, but four characters.
    'a password of few characters but many bytes' => ['dev-'.str_repeat('🔑', 4).'1234', '••••'],
    'a password of enough characters with more than ASCII' => ['dev-'.str_repeat('é', 12).'1234', 'dev-...1234'],
]);

it('sets who may start a review by commenting /review, and asks for the accounts when only some may', function () {
    livewire(ReviewDefaults::class)
        ->assertSchemaStateSet(['review_command' => 'anyone'])
        ->fillForm(['review_command' => 'listed', 'review_command_accounts' => []])
        ->call('save')
        ->assertHasFormErrors(['review_command_accounts' => 'required']);

    livewire(ReviewDefaults::class)
        ->fillForm(['review_command' => 'listed', 'review_command_accounts' => [' dana-demo ', '557058:aaaa-bbbb']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->review_command)->toBe(ReviewCommandAccess::Listed)
        ->and($this->tenant->review_command_accounts)->toBe(['dana-demo', '557058:aaaa-bbbb'])
        ->and($this->tenant->allowsReviewCommandFrom(null, 'Dana-Demo'))->toBeTrue()
        ->and($this->tenant->allowsReviewCommandFrom('557058:aaaa-bbbb', 'someone'))->toBeTrue()
        ->and($this->tenant->allowsReviewCommandFrom('557058:cccc', 'someone'))->toBeFalse()
        ->and($this->tenant->allowsReviewCommandFrom(null, null))->toBeFalse();

    livewire(ReviewDefaults::class)->fillForm(['review_command' => 'nobody'])->call('save')->assertHasNoFormErrors();

    expect($this->tenant->refresh()->allowsReviewCommandFrom('557058:aaaa-bbbb', 'dana-demo'))->toBeFalse();
});

it('sets who may review a pull request by hand, only the admins until changed', function () {
    livewire(ReviewDefaults::class)
        ->assertSchemaStateSet(['manual_review' => 'admins'])
        ->fillForm(['manual_review' => 'contributors'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->manual_review)->toBe(ManualReviewAccess::Contributors);
});

it('offers the models it knows to pick from, newest first, and keeps one typed that no list holds', function () {
    foreach (['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5-20261001', 'gpt-6.1-sol', 'anthropic/claude-opus-5-5'] as $model) {
        ModelPrice::query()->create(['model' => $model, 'input' => '0.000005', 'output' => '0.000025', 'source' => 'litellm', 'fetched_at' => now()]);
    }

    $claude = ReviewSettingsForm::claudeModels();
    // Whatever the SDK names now: its names move on with its releases.
    $anthropic = ReviewSettings::tierModels('anthropic');
    $openAi = ReviewSettings::tierModels('openai');

    // The aliases first, then the SDK's smartest, default and cheapest, then the
    // other IDs; no dated snapshot, no provider's prefix, no other provider's.
    expect(array_keys($claude))->toBe(array_values(array_unique(['opus', 'sonnet', 'haiku', 'smartest', 'default', 'cheapest', ...array_values($anthropic), 'claude-opus-5-5', 'claude-opus-5'])))
        ->and($claude['smartest'])->toBe("smartest (Laravel AI): now {$anthropic['smartest']}")
        ->and($claude[$anthropic['smartest']])->toBe("{$anthropic['smartest']} (smartest)")
        ->and(array_keys(ReviewSettingsForm::openAiModels()))->toBe(array_values(array_unique(['smartest', 'default', 'cheapest', ...array_values($openAi), 'gpt-6.1-sol'])));

    livewire(ReviewDefaults::class)
        ->fillForm(['ocr_model' => 'my-gateway/claude-x'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(ReviewSettings::defaults($this->tenant)->ocr_model)->toBe('my-gateway/claude-x');

    livewire(ReviewDefaults::class)
        ->fillForm(['ocr_model' => 'not a model; rm -rf'])
        ->call('save')
        ->assertHasFormErrors(['ocr_model']);
});

it('reads a tier as the model the SDK names for it when the review runs', function () {
    $repository = Repository::factory()->create(['tenant_id' => $this->tenant->id]);
    ReviewSettings::defaults($this->tenant)->forceFill(['claude_model' => 'smartest', 'claude_advisor' => 'cheapest', 'codex_model' => 'default', 'ocr_model' => 'smartest'])->save();

    expect(ReviewSettings::variables($repository))->toMatchArray([
        'CLAUDE_REVIEW_MODEL' => ReviewSettings::tierModels('anthropic')['smartest'],
        'CLAUDE_REVIEW_ADVISOR' => ReviewSettings::tierModels('anthropic')['cheapest'],
        'CODEX_REVIEW_MODEL' => ReviewSettings::tierModels('openai')['default'],
        // Not a model setting a tier is read for: as it is.
        'OCR_REVIEW_MODEL' => 'smartest',
    ])
        ->and(ReviewSettings::model('anthropic', 'claude-opus-5'))->toBe('claude-opus-5');
});

it('offers a provider connection its smartest, default and cheapest model, read when it is used', function () {
    $connection = Connection::factory()->create([
        'tenant_id' => $this->tenant->id, 'kind' => ConnectionKind::Llm, 'driver' => 'gemini', 'name' => 'Gemini',
        'credentials' => ['api_key' => 'gemini-key'], 'settings' => ['model' => 'cheapest'], 'webhook_key' => null, 'webhook_secret' => null,
    ]);
    $driver = $connection->driver();
    $cheapest = ReviewSettings::tierModels('gemini')['cheapest'];

    expect($cheapest)->not->toBe('')
        ->and($driver->environment($connection))->toContain($cheapest)
        ->and(array_keys($driver->settingFields()[0]->getOptions()))->toContain('smartest', 'default', 'cheapest', $cheapest);
});

it('offers OpenCodeReview real model names only, which it passes on as they are', function () {
    livewire(ReviewDefaults::class)
        ->assertFormFieldExists('ocr_model', function (Select $field): bool {
            $options = array_keys($field->getOptions());

            return array_intersect($options, ['opus', 'sonnet', 'haiku', 'smartest', 'default', 'cheapest']) === []
                && in_array(ReviewSettings::tierModels('anthropic')['smartest'], $options, true);
        });
});

it('says what a reviewer left to itself ran on last, and takes the installation\'s model, or the SDK\'s, where the API is asked directly', function () {
    Connection::factory()->anthropic()->create(['tenant_id' => $this->tenant->id]);

    livewire(ReviewDefaults::class)->assertSee("model not set, Claude Code picks, effort High (the platform's default)");

    $repository = Repository::factory()->create(['tenant_id' => $this->tenant->id]);
    ReviewRun::query()->forceCreate([
        'tenant_id' => $this->tenant->id, 'repository_id' => $repository->id, 'workspace' => 'acme', 'slug' => 'shop', 'branch' => 'x',
        'commit' => str_repeat('a', 40), 'status' => ReviewRun::STATUS_FINISHED, 'started_at' => now(), 'agent' => 'claude-code', 'model' => 'claude-opus-5-5', 'effort' => 'xhigh',
    ]);

    livewire(ReviewDefaults::class)->assertSee("model not set, Claude Code picks (the last review with it used claude-opus-5-5), effort High (the platform's default)");

    $tiers = ReviewSettings::tierModels('anthropic');

    // What nobody chose is the model the installation names, which stays put as
    // the SDK moves its smartest on; the SDK's smartest only where it names none.
    expect(AnthropicDriver::defaultModel())->toBe('claude-opus-5-5')
        ->and(ReviewSettings::variables($repository)['REVIEW_DEFAULT_MODEL_ANTHROPIC'])->toBe('claude-opus-5-5')
        ->and(AnthropicDriver::smallModel())->toBe($tiers['cheapest']);

    config(['review.diff.anthropic_model' => null]);

    expect(AnthropicDriver::defaultModel())->toBe($tiers['smartest'])
        ->and(ReviewSettings::variables($repository)['REVIEW_DEFAULT_MODEL_ANTHROPIC'])->toBe($tiers['smartest']);
});

it('lets a team turn the notes on whose turn off, and pick the model they are written with', function () {
    Connection::factory()->anthropic()->create(['tenant_id' => $this->tenant->id]);
    $repository = Repository::factory()->create(['tenant_id' => $this->tenant->id]);
    $record = OpenPullRequest::query()->forceCreate(['repository_id' => $repository->id, 'pull_request_id' => 7, 'title' => 'Export']);
    config(['review.turn.notes' => true]);

    expect(DescribePullRequest::wanted($record))->toBeTrue();

    livewire(ReviewDefaults::class)
        ->fillForm(['turn_notes' => 'false', 'turn_model' => 'smartest', 'run_comments' => 'false'])
        ->call('save')
        ->assertHasNoFormErrors();

    $defaults = ReviewSettings::defaults($this->tenant)->refresh();

    expect($defaults->turn_notes)->toBe('false')
        ->and($defaults->turn_model)->toBe('smartest')
        ->and($defaults->run_comments)->toBe('false')
        ->and(ReviewRunComment::wanted($repository))->toBeFalse()
        ->and(DescribePullRequest::wanted($record->refresh()))->toBeFalse();
});

it('shows the effort and model the classification picks per pull request as not to be set, and keeps what was set', function () {
    ReviewSettings::saveDefaults($this->tenant, ['claude_model' => 'smartest', 'claude_effort' => 'high', 'ocr_model' => 'gpt-test']);

    livewire(ReviewDefaults::class)
        ->assertFormFieldEnabled('claude_effort')
        ->fillForm(['strategy' => 'apply'])
        ->assertFormFieldDisabled('claude_effort')
        ->assertFormFieldDisabled('claude_model')
        ->assertFormFieldDisabled('codex_effort')
        // OpenCodeReview takes the model as it is named, which no classification picks.
        ->assertFormFieldEnabled('ocr_model')
        ->call('save')
        ->assertHasNoFormErrors();

    $defaults = ReviewSettings::defaults($this->tenant)->refresh();

    expect($defaults->strategy)->toBe('apply')
        ->and($defaults->claude_model)->toBe('smartest')
        ->and($defaults->claude_effort?->value)->toBe('high');

    // With each reviewer's own model, only the effort is picked.
    livewire(ReviewDefaults::class)
        ->fillForm(['strategy_model' => ReviewSettings::OWN_MODEL])
        ->assertFormFieldDisabled('claude_effort')
        ->assertFormFieldEnabled('claude_model');
});

it('holds the merge from the severity set per category, the repository\'s over the team\'s over the platform\'s', function () {
    livewire(ReviewDefaults::class)
        ->fillForm(['fail_on' => ['default' => 'high']])
        ->call('save')
        ->assertHasNoFormErrors();

    // Only what was set is kept; the rest inherits.
    expect(ReviewSettings::defaults($this->tenant)->refresh()->fail_on)->toBe(['default' => 'high'])
        // The platform still sets security, tests and maintainability apart.
        ->and(ReviewSettings::failOn($this->repository->fresh()))->toBe('high,security:any,maintainability:never');

    ReviewSettings::saveFor($this->repository, ['fail_on' => ['default' => null, 'security' => 'never', 'tests' => 'any', 'correctness' => 'nonsense']]);

    expect($this->repository->fresh()->reviewSetting->fail_on)->toBe(['security' => 'never', 'tests' => 'any'])
        ->and(ReviewSettings::failOn($this->repository->fresh()))->toBe('high,security:never,maintainability:never,tests:any');

    // Nothing of its own left: no row, and the team's threshold again.
    ReviewSettings::saveFor($this->repository, ['fail_on' => ['security' => null, 'tests' => null]]);

    expect($this->repository->fresh()->reviewSetting)->toBeNull()
        ->and(ReviewSettings::failOn($this->repository->fresh()))->toBe('high,security:any,maintainability:never');
});

it('saves a budget per pull request for the team, which a repository can set its own over', function () {
    livewire(ReviewDefaults::class)
        ->fillForm(['pull_request_budget' => '2.5'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(PullRequestBudget::class)->budget($this->repository->fresh()))->toBe(2.5);

    ReviewSettings::saveFor($this->repository, ['pull_request_budget' => 10]);

    expect(app(PullRequestBudget::class)->budget($this->repository->fresh()))->toBe(10.0);
});

it('saves whether Claude is asked for a security update Composer cannot make, for the repositories that set none', function () {
    livewire(ReviewDefaults::class)
        ->assertFormSet(['security_update_agent' => false])
        ->fillForm(['security_update_agent' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenant->refresh()->security_update_agent)->toBeTrue()
        ->and($this->repository->refresh()->asksClaudeForSecurityUpdates())->toBeTrue();
});
