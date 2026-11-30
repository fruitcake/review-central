<?php

use App\Chat\SlackDriver;
use App\Enums\ConnectionKind;
use App\Filament\App\Resources\Notifications\Pages\ManageNotifications;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use App\Services\SecurityDigest;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

const SLACK_API = SlackDriver::POST_MESSAGE;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'timezone' => 'Europe/Amsterdam']);
    $this->slack = Connection::factory()->slack()->create(['tenant_id' => $this->tenant->id]);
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
    expect($this->slack->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");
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
    expect($this->slack->fresh()->security_digest_at->toDateTimeString())->toBe('2026-12-01 08:05:00');
});

it('posts a pull request with the updates that failed and an audit that stopped, with nothing new', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->slack->update(['security_digest_known' => []]);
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
    expect($this->slack->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");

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
    expect($this->slack->fresh()->security_digest_known)->toHaveKey("{$this->repository->id}|acme/http|PKSA-1");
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

it('posts nothing in a channel that has the overview off', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->slack->update(['settings' => ['channel' => '#security', 'security_digest' => false]]);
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

    expect($this->slack->fresh())->security_digest_at->toBeNull()->security_digest_known->toBeNull();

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

it('writes the overview in the channel\'s language', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    $this->slack->update(['settings' => ['channel' => '#security', 'language' => 'nl']]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests');

    expect(($this->posted)()[0])->toContain('Beveiligingsoverzicht van Acme', 'Nu getroffen');
    expect(app()->getLocale())->toBe('en');
});

it('tells each channel what changed since its own last overview', function () {
    Http::preventStrayRequests();
    Http::fake([SLACK_API => Http::response(['ok' => true])]);
    ($this->advisory)('PKSA-1', 'Header injection');
    $this->travelTo('2026-11-30 08:05:00');
    $this->artisan('review:send-security-digests');
    Connection::factory()->slack()->create(['tenant_id' => $this->tenant->id, 'settings' => ['channel' => 'C0123456789']]);
    $this->travelTo('2026-12-01 08:05:00');

    $this->artisan('review:send-security-digests')->assertSuccessful();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C0123456789' && str_contains(json_encode($request['blocks']), 'Affected now'));
});

describe('the notifications page', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->user->tenants()->attach($this->tenant, ['role' => 'admin']);
        $this->actingAs($this->user);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        Filament::bootCurrentPanel();
    });

    it('adds a Slack channel with its token, channel and language, the overview on', function () {
        $this->slack->forceDelete();

        livewire(ManageNotifications::class)
            ->callAction('create', [
                'kind' => ConnectionKind::Notifications->value,
                'driver' => 'slack',
                'name' => 'Security channel',
                'credentials' => ['bot_token' => 'xoxb-9-8-other'],
                'settings' => ['channel' => 'C0123456789', 'language' => 'nl'],
            ])
            ->assertHasNoFormErrors();

        $connection = Connection::query()->where('kind', ConnectionKind::Notifications)->sole();

        expect($connection)
            ->tenant_id->toBe($this->tenant->id)
            ->kind->toBe(ConnectionKind::Notifications)
            ->and($connection->credential('bot_token'))->toBe('xoxb-9-8-other')
            ->and($connection->getRawOriginal('credentials'))->not->toContain('xoxb-9-8-other')
            ->and($connection->setting('channel'))->toBe('C0123456789')
            ->and(SecurityDigest::wanted($connection))->toBeTrue();
    });

    it('asks for a token and a channel, and rejects a token that is not a bot token', function () {
        $this->slack->forceDelete();

        livewire(ManageNotifications::class)
            ->callAction('create', ['kind' => ConnectionKind::Notifications->value, 'driver' => 'slack', 'name' => 'Slack', 'credentials' => ['bot_token' => ''], 'settings' => ['channel' => '']])
            ->assertHasFormErrors(['credentials.bot_token' => 'required', 'settings.channel' => 'required']);

        livewire(ManageNotifications::class)
            ->callAction('create', ['kind' => ConnectionKind::Notifications->value, 'driver' => 'slack', 'name' => 'Slack', 'credentials' => ['bot_token' => 'xoxp-1-2-user'], 'settings' => ['channel' => '#security']])
            ->assertHasFormErrors(['credentials.bot_token' => 'regex']);

        expect(Connection::query()->where('kind', ConnectionKind::Notifications)->exists())->toBeFalse();
    });

    it('tests the bot token with Slack', function () {
        Http::preventStrayRequests();
        Http::fake([SlackDriver::AUTH_TEST => Http::response(['ok' => false, 'error' => 'invalid_auth'])]);

        livewire(ManageNotifications::class)
            ->callAction(TestAction::make('test')->table($this->slack))
            ->assertNotified(Notification::make()->title('The connection failed')
                ->body('Slack does not take the bot token. Copy it again from the app\'s OAuth & Permissions page; it starts with xoxb-.')->danger());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer xoxb-1-2-secret') && $request->body() === '');
    });

    it('posts the overview on request in the chosen channel, also with nothing to tell', function () {
        Http::preventStrayRequests();
        Http::fake([SLACK_API => Http::response(['ok' => true])]);
        $this->slack->update(['security_digest_known' => []]);

        livewire(ManageNotifications::class)
            ->callAction(TestAction::make('sendSecurityDigest')->table($this->slack))
            ->assertNotified('The overview was posted');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer xoxb-1-2-secret')
            && $request['channel'] === 'security'
            && str_contains(json_encode($request['blocks']), 'No open advisories in the 1 audited repositories.'));
    });

    it('says what to do when the app is not in the channel', function () {
        Http::preventStrayRequests();
        Http::fake([SLACK_API => Http::response(['ok' => false, 'error' => 'not_in_channel'])]);

        livewire(ManageNotifications::class)
            ->callAction(TestAction::make('sendSecurityDigest')->table($this->slack))
            ->assertNotified(Notification::make()->title('The overview was not taken')
                ->body('The app is not in the channel. In Slack, open the channel and type /invite @ followed by the app\'s name.')->danger()->persistent());

        expect($this->slack->fresh()->security_digest_at)->toBeNull();
    });
});
