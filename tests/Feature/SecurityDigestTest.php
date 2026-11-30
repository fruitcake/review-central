<?php

use App\Filament\App\Pages\ReviewDefaults;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

const SLACK_WEBHOOK = 'https://hooks.slack.com/services/T000/B000/secret';

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'timezone' => 'Europe/Amsterdam', 'slack_webhook_url' => SLACK_WEBHOOK]);
    $connection = Connection::factory()->create(['tenant_id' => $this->tenant->id, 'settings' => ['workspace' => 'acme', 'security_updates' => DependencyAudit::CHECK]]);
    $this->repository = Repository::factory()->create(['tenant_id' => $this->tenant->id, 'connection_id' => $connection->id, 'workspace' => 'acme', 'slug' => 'shop', 'audited_at' => '2026-12-01 04:10:00']);

    /** An advisory on the lock file of the repository's main branch. */
    $this->advisory = fn (string $id, string $title, string $severity = 'high', ?Repository $repository = null) => ($repository ?? $this->repository)->vulnerabilities()->create([
        'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => $id, 'title' => $title, 'severity' => $severity, 'affected_versions' => '<2.4.5',
    ]);

    /** The text of every message posted to Slack. */
    $this->posted = fn (): array => Http::recorded()
        ->map(fn (array $pair): string => collect($pair[0]->data()['blocks'])->pluck('text.text')->implode("\n"))
        ->all();
});

it('posts the new advisories at nine in the team\'s time zone', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    expect(($this->posted)())->toHaveCount(1)
        ->and(($this->posted)()[0])->toContain('Affected now', 'acme/http: Header injection', 'acme/shop', 'Open advisories: 1 in 1 repositories (1 high)');
    expect($this->tenant->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");
});

it('does not post before nine, nor twice on a day', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    ($this->advisory)('PKSA-1', 'Header injection');

    $this->travelTo('2026-12-01 07:55:00');
    $this->artisan('review:send-security-digests')->assertSuccessful();
    $this->travelTo('2026-12-01 08:05:00');
    $this->artisan('review:send-security-digests')->assertSuccessful();
    $this->travelTo('2026-12-01 12:05:00');
    $this->artisan('review:send-security-digests')->assertSuccessful();

    Http::assertSentCount(1);
});

it('tells what is new and what was resolved since the last overview', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    $old = ($this->advisory)('PKSA-1', 'Header injection');
    ($this->advisory)('PKSA-2', 'Path traversal', 'low');
    $this->travelTo('2026-11-30 08:05:00');
    $this->artisan('review:send-security-digests');
    $old->delete();
    ($this->advisory)('PKSA-3', 'Open redirect', 'critical');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    $message = ($this->posted)()[1];
    expect($message)
        ->toContain("*New since the last overview*\n• *critical* acme/http: Open redirect")
        ->toContain("*Resolved since the last overview*\n• acme/http: Header injection")
        ->not->toContain('*low* acme/http: Path traversal ·');
});

it('posts nothing on a morning with nothing new, resolved or wrong, and counts it as done', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-11-30 08:05:00');
    $this->artisan('review:send-security-digests');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    Http::assertSentCount(1);
    expect($this->tenant->fresh()->security_digest_at->toDateTimeString())->toBe('2026-12-01 08:05:00');
});

it('posts a pull request with the updates that failed and an audit that stopped, with nothing new', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    $this->tenant->update(['security_digest_known' => []]);
    $this->repository->update(['security_update_status' => SecurityUpdate::FAILED, 'security_update_note' => 'The host refused the push.']);
    $stale = Repository::factory()->create(['tenant_id' => $this->tenant->id, 'connection_id' => $this->repository->connection_id, 'workspace' => 'acme', 'slug' => 'blog', 'audited_at' => '2026-11-27 04:10:00']);
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    expect(($this->posted)()[0])
        ->toContain('*Needs someone*')
        ->toContain('The pull request could not be made: The host refused the push.')
        ->toContain('|acme/blog> · Not audited since 27 November')
        ->not->toContain('Affected now');
});

it('leaves out the repositories whose connection has the audit off', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    $off = Connection::factory()->create(['tenant_id' => $this->tenant->id, 'settings' => ['workspace' => 'acme']]);
    $other = Repository::factory()->create(['tenant_id' => $this->tenant->id, 'connection_id' => $off->id, 'workspace' => 'acme', 'slug' => 'legacy']);
    ($this->advisory)('PKSA-9', 'Old advisory', 'critical', $other);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    expect(($this->posted)()[0])->not->toContain('acme/legacy', 'Old advisory');
});

it('remembers nothing when Slack refuses the overview, so the next hour tries again', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::sequence()->push('invalid_token', 403)->push('ok')]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    expect($this->tenant->fresh())->security_digest_at->toBeNull()->security_digest_known->toBeNull();

    $this->travelTo('2026-12-01 09:05:00');
    $this->artisan('review:send-security-digests');

    Http::assertSentCount(2);
});

it('shows an advisory\'s title as text, not as Slack markup', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    ($this->advisory)('PKSA-1', 'XSS via <!channel> & <https://evil.example|link>');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[0])
        ->toContain('XSS via &lt;!channel&gt; &amp; &lt;https://evil.example|link&gt;')
        ->not->toContain('<!channel>');
});

it('writes the overview in the team\'s language', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
    $this->tenant->update(['slack_language' => 'nl']);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[0])->toContain('Beveiligingsoverzicht van Acme', 'Nu getroffen');
    expect(app()->getLocale())->toBe('en');
});

describe('the review defaults page', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->user->tenants()->attach($this->tenant, ['role' => 'admin']);
        $this->actingAs($this->user);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        Filament::bootCurrentPanel();
    });

    it('saves the Slack webhook and the language of the overview', function () {
        $this->tenant->update(['slack_webhook_url' => null]);

        livewire(ReviewDefaults::class)
            ->fillForm(['slack_webhook_url' => 'https://hooks.slack.com/services/T1/B1/other', 'slack_language' => 'nl'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->tenant->fresh())
            ->slack_webhook_url->toBe('https://hooks.slack.com/services/T1/B1/other')
            ->slack_language->toBe('nl');
    });

    it('rejects a webhook that is not Slack\'s', function () {
        livewire(ReviewDefaults::class)
            ->fillForm(['slack_webhook_url' => 'http://169.254.169.254/latest/meta-data'])
            ->call('save')
            ->assertHasFormErrors(['slack_webhook_url' => 'regex']);

        expect($this->tenant->fresh()->slack_webhook_url)->toBe(SLACK_WEBHOOK);
    });

    it('posts the overview on request, also with nothing to tell', function () {
        Http::preventStrayRequests();
        Http::fake([SLACK_WEBHOOK => Http::response('ok')]);
        $this->tenant->update(['security_digest_known' => []]);

        livewire(ReviewDefaults::class)->call('sendSecurityDigest')->assertNotified('The overview was posted');

        Http::assertSent(fn (Request $request): bool => $request->url() === SLACK_WEBHOOK
            && str_contains(json_encode($request->data()['blocks']), 'No open advisories in the 1 audited repositories.'));
    });
});
