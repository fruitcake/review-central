<?php

use App\Filament\App\Pages\ReviewDefaults;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

const SLACK_API = 'https://slack.com/api/chat.postMessage';

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'timezone' => 'Europe/Amsterdam', 'slack_enabled' => true, 'slack_bot_token' => 'xoxb-1-2-secret', 'slack_channel' => '#security']);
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
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    expect(($this->posted)())->toHaveCount(1)
        ->and(($this->posted)()[0])->toContain('Affected now', 'acme/http: Header injection', 'acme/shop', 'Open advisories: 1 in 1 repositories (1 high)');
    expect($this->tenant->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");
});

it('does not post before nine, nor twice on a day', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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

it('does not call a production advisory resolved while production\'s lock file could not be read', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->repository->update(['production_commit' => str_repeat('a', 40), 'production_differs' => true]);
    $live = $this->repository->vulnerabilities()->create([
        'target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection', 'severity' => 'high', 'affected_versions' => '<2.4.5',
    ]);
    $this->travelTo('2026-11-30 08:05:00');
    $this->artisan('review:send-security-digests');
    $live->delete();
    $this->repository->update(['production_commit' => str_repeat('b', 40), 'production_differs' => null]);
    ($this->advisory)('PKSA-2', 'Open redirect');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[1])
        ->not->toContain('Resolved since the last overview')
        ->toContain("|acme/shop> · on the main branch; production's lock file could not be read");
    expect($this->tenant->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");

    $this->repository->update(['production_differs' => false]);
    $this->travelTo('2026-12-02 08:05:00');
    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[2])->toContain("*Resolved since the last overview*\n• acme/http: Header injection");
});

it('remembers that production had an advisory while it stays on the main branch and production cannot be read', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->repository->update(['production_commit' => str_repeat('a', 40), 'production_differs' => false]);
    $main = ($this->advisory)('PKSA-1', 'Header injection');
    $live = $this->repository->vulnerabilities()->create([
        'target' => 'production', 'package' => 'acme/http', 'version' => '2.4.4', 'advisory_id' => 'PKSA-1', 'title' => 'Header injection', 'severity' => 'high', 'affected_versions' => '<2.4.5',
    ]);
    $this->travelTo('2026-11-29 08:05:00');
    $this->artisan('review:send-security-digests');
    $live->delete();
    $this->repository->update(['production_commit' => str_repeat('b', 40), 'production_differs' => null]);
    $this->travelTo('2026-11-30 08:05:00');
    $this->artisan('review:send-security-digests');
    $main->delete();
    ($this->advisory)('PKSA-2', 'Open redirect');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(collect(($this->posted)())->last())->not->toContain('Resolved since the last overview');
    expect($this->tenant->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");
});

it('keeps the header within Slack\'s 150 characters for a long team name', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->tenant->update(['name' => str_repeat('Acme ', 51)]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    Http::assertSent(fn (Request $request): bool => mb_strlen($request['blocks'][0]['text']['text']) <= 150);
});

it('posts nothing for a team that turned Slack off', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->tenant->update(['slack_enabled' => false]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    Http::assertNothingSent();
});

it('leaves out the repositories whose connection has the audit off', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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
    Http::fake([SLACK_API => Http::sequence()->push(['ok' => false, 'error' => 'not_in_channel'])->push(['ok' => true])]);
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
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    ($this->advisory)('PKSA-1', 'XSS via <!channel> & <https://evil.example|link>');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[0])
        ->toContain('XSS via &lt;!channel&gt; &amp; &lt;https://evil.example|link&gt;')
        ->not->toContain('<!channel>');
});

it('writes the overview in the team\'s language', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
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

    it('saves Slack on, with its token, channel and language', function () {
        $this->tenant->update(['slack_enabled' => false, 'slack_bot_token' => null, 'slack_channel' => null]);

        livewire(ReviewDefaults::class)
            ->fillForm(['slack_enabled' => true, 'slack_bot_token' => 'xoxb-9-8-other', 'slack_channel' => 'C0123456789', 'slack_language' => 'nl'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->tenant->fresh())
            ->slack_enabled->toBeTrue()
            ->slack_bot_token->toBe('xoxb-9-8-other')
            ->slack_channel->toBe('C0123456789')
            ->slack_language->toBe('nl');
    });

    it('asks for a token and a channel when Slack is turned on', function () {
        $this->tenant->update(['slack_enabled' => false, 'slack_bot_token' => null, 'slack_channel' => null]);

        livewire(ReviewDefaults::class)
            ->fillForm(['slack_enabled' => true, 'slack_bot_token' => '', 'slack_channel' => ''])
            ->call('save')
            ->assertHasFormErrors(['slack_bot_token' => 'required', 'slack_channel' => 'required']);

        expect($this->tenant->fresh()->slack_enabled)->toBeFalse();
    });

    it('rejects a token that is not a bot token', function () {
        livewire(ReviewDefaults::class)
            ->fillForm(['slack_bot_token' => 'xoxp-1-2-user'])
            ->call('save')
            ->assertHasFormErrors(['slack_bot_token' => 'regex']);

        expect($this->tenant->fresh()->slack_bot_token)->toBe('xoxb-1-2-secret');
    });

    it('posts the overview on request in the chosen channel, also with nothing to tell', function () {
        Http::preventStrayRequests();
        Http::fake([SLACK_API => Http::response(['ok' => true])]);
        $this->tenant->update(['security_digest_known' => []]);

        livewire(ReviewDefaults::class)->call('sendSecurityDigest')->assertNotified('The overview was posted');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer xoxb-1-2-secret')
            && $request['channel'] === 'security'
            && str_contains(json_encode($request['blocks']), 'No open advisories in the 1 audited repositories.'));
    });

    it('says what to do when the app is not in the channel', function () {
        Http::preventStrayRequests();
        Http::fake([SLACK_API => Http::response(['ok' => false, 'error' => 'not_in_channel'])]);

        livewire(ReviewDefaults::class)->call('sendSecurityDigest')
            ->assertNotified(Notification::make()->title('Slack did not take the overview')
                ->body('The app is not in the channel. In Slack, open the channel and type /invite @ followed by the app\'s name.')->danger()->persistent());

        expect($this->tenant->fresh()->security_digest_at)->toBeNull();
    });
});
