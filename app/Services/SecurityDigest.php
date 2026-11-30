<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConnectionFailed;
use App\Filament\App\Resources\Repositories\Pages\ViewRepository;
use App\Filament\App\Resources\Repositories\RepositoryResource;
use App\Filament\LocalTime;
use App\Models\Repository;
use App\Models\RepositoryVulnerability;
use App\Models\Tenant;
use App\Runners\Security\SecurityUpdate;
use App\Support\SetupGuide;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The daily overview of a team's security advisories, posted to the Slack channel
 * the team chose, by its own Slack app, in the morning rather than a message for every advisory the night's audit finds:
 * what is new and what was resolved since the last overview, what stands open per
 * repository, and what needs someone, such as a pull request with the updates that
 * could not be made or a repository that has not been audited for days.
 *
 * Nothing is posted on a morning with nothing new, resolved or wrong.
 */
class SecurityDigest
{
    /** The hour of the day, in the team's own time zone, the overview goes out. */
    public const HOUR = 9;

    /** Days without an audit before a repository is said to have none. */
    public const STALE_DAYS = 2;

    /** Lines a list holds before the rest is only counted. */
    public const MOST_LINES = 20;

    /** Slack's method that posts a message, as the app's bot. */
    public const POST_MESSAGE = 'https://slack.com/api/chat.postMessage';

    /** The most characters Slack takes in a header. */
    protected const HEADER_LENGTH = 150;

    /**
     * Whether the team has Slack on, with a token and a channel to post in.
     */
    public static function enabled(Tenant $tenant): bool
    {
        return $tenant->slack_enabled && filled($tenant->slack_bot_token) && filled($tenant->slack_channel);
    }

    /**
     * Whether the team's overview is due: Slack is on, it is past the hour in its
     * time zone, and none went out today. An hour that was missed is made up for
     * by the next run.
     */
    public static function due(Tenant $tenant): bool
    {
        if (! self::enabled($tenant)) {
            return false;
        }

        $now = LocalTime::now($tenant);

        if ($now->hour < self::HOUR) {
            return false;
        }

        return $tenant->security_digest_at === null
            || LocalTime::of($tenant->security_digest_at, $tenant)->toDateString() !== $now->toDateString();
    }

    /**
     * Posts the overview when there is something in it, or always when asked to,
     * and remembers what it found for the next one.
     *
     * @return bool whether a message was posted
     *
     * @throws ConnectionFailed when Slack does not take it, with what to do about it: nothing is remembered, and the next run tries again
     * @throws RequestException|ConnectionException when Slack does not answer
     */
    public function send(Tenant $tenant, bool $always = false): bool
    {
        $digest = $this->compose($tenant);
        $posted = false;

        if ($always || $digest['worth_sending']) {
            $this->post($tenant, $digest['text'], $digest['blocks']);

            $posted = true;
        }

        $tenant->forceFill([
            'security_digest_at' => now(),
            'security_digest_known' => $digest['known'],
        ])->save();

        return $posted;
    }

    /**
     * Posts a message in the team's channel as its app's bot. Slack answers 200
     * also when it refuses, with ok false and why.
     *
     * @param  list<array<string, mixed>>  $blocks
     *
     * @throws ConnectionFailed|RequestException|ConnectionException
     */
    protected function post(Tenant $tenant, string $text, array $blocks): void
    {
        $response = Http::timeout(15)
            ->withToken((string) $tenant->slack_bot_token)
            ->post(self::POST_MESSAGE, [
                'channel' => ltrim(trim((string) $tenant->slack_channel), '#'),
                'text' => $text,
                'blocks' => $blocks,
                'unfurl_links' => false,
                'unfurl_media' => false,
            ])
            ->throw();

        if ($response->json('ok') !== true) {
            throw new ConnectionFailed(self::explain((string) $response->json('error', 'unknown_error')));
        }
    }

    /**
     * What Slack's refusal means, and what to do about it.
     */
    public static function explain(string $error): string
    {
        return match ($error) {
            'not_in_channel' => __('The app is not in the channel. In Slack, open the channel and type /invite @ followed by the app\'s name.'),
            'channel_not_found' => __('Slack knows no such channel. Use the channel\'s ID, found under the channel\'s name → About, or invite the app to it first when it is private.'),
            'is_archived' => __('The channel is archived. Choose another one.'),
            'invalid_auth', 'not_authed', 'token_revoked', 'account_inactive' => __('Slack does not take the bot token. Copy it again from the app\'s OAuth & Permissions page; it starts with xoxb-.'),
            'missing_scope' => __('The app may not post. Add the chat:write scope under OAuth & Permissions, reinstall the app, and paste the new token.'),
            default => __('Slack refused the message: :error.', ['error' => $error]),
        };
    }

    /**
     * Whether what production runs was read in the last audit: a deployed commit
     * whose lock file was compared with the main branch's.
     */
    public static function productionRead(Repository $repository): bool
    {
        return $repository->production_commit !== null && $repository->production_differs !== null;
    }

    /**
     * How to make the Slack app whose bot posts the overview.
     */
    public static function setupGuide(): SetupGuide
    {
        return new SetupGuide(
            title: __('A Slack app for the security overview'),
            url: 'https://api.slack.com/apps?new_app=1',
            linkLabel: __('Slack\'s app page'),
            steps: [
                __('Open Slack\'s app page, choose **Create New App** → **From scratch**, name it (for instance *Security overview*) and pick your workspace.'),
                __('Under **OAuth & Permissions** → **Scopes** → **Bot Token Scopes**, add `chat:write`.'),
                __('At the top of that page, choose **Install to Workspace** and allow it.'),
                __('Copy the **Bot User OAuth Token**, which starts with `xoxb-`, and paste it here.'),
                __('In Slack, open the channel the overview should go to and type `/invite @` followed by the app\'s name. A private channel needs this; for a public one it is the surest way too.'),
                __('Fill in the channel: its ID is under the channel\'s name → **About**, at the bottom, and starts with `C`. A public channel\'s name, such as `#security`, works too, but breaks when it is renamed.'),
                __('Turn the overview on, save, and use **Post the security overview now** to see it arrive.'),
            ],
            permissions: [
                '`chat:write`' => __('to post the overview in the channels the app was invited to. It reads nothing.'),
            ],
            notes: [
                __('The token is kept encrypted, and only used to post this overview.'),
            ],
        );
    }

    /**
     * The message, as Slack's blocks with a plain text for its notification, and
     * what it found.
     *
     * @return array{text: string, blocks: list<array<string, mixed>>, worth_sending: bool, known: array<string, array{repository: int, package: string, advisory: string, title: string, main: bool, production: bool}>}
     */
    public function compose(Tenant $tenant): array
    {
        $locale = app()->getLocale();
        app()->setLocale($tenant->slack_language ?? config('app.locale'));

        try {
            return $this->build($tenant);
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * @return array{text: string, blocks: list<array<string, mixed>>, worth_sending: bool, known: array<string, array{repository: int, package: string, advisory: string, title: string, main: bool, production: bool}>}
     */
    protected function build(Tenant $tenant): array
    {
        $repositories = $this->repositories($tenant);
        $current = $this->advisories($repositories);
        $known = $tenant->security_digest_known;
        $first = $known === null;

        $new = $first ? $current : $current->diffKeys($known);
        // Only of a repository still audited: one removed or turned off resolved
        // nothing. And one production had is resolved only once production was
        // read again: a lock file the host would not show proves no fix. Till then
        // it is kept, so it is neither resolved nor new.
        $gone = collect($known ?? [])->diffKeys($current)
            ->filter(fn (array $advisory): bool => $repositories->has($advisory['repository']));
        $unconfirmed = $gone->filter(fn (array $advisory): bool => $advisory['production'] && ! self::productionRead($repositories[$advisory['repository']]));
        $resolved = $gone->diffKeys($unconfirmed);
        $attention = $this->attention($repositories);

        $blocks = [[
            'type' => 'header',
            // Slack refuses a header of more than 150 characters, and a team's name can be longer.
            'text' => ['type' => 'plain_text', 'text' => Str::limit(__('Security overview of :team, :date', [
                'team' => $tenant->name,
                'date' => LocalTime::now($tenant)->translatedFormat('j F'),
            ]), self::HEADER_LENGTH - 3)],
        ]];

        $summary = $this->summary($current, $repositories);
        $blocks[] = $this->section($summary);

        if ($new->isNotEmpty()) {
            $blocks[] = $this->section('*'.($first ? __('Affected now') : __('New since the last overview')).'*', $new->map(
                fn (array $advisory): string => $this->advisoryLine($advisory, $repositories[$advisory['repository']]),
            )->values()->all());
        }

        if ($resolved->isNotEmpty()) {
            $blocks[] = $this->section('*'.__('Resolved since the last overview').'*', $resolved->map(
                fn (array $advisory): string => '• '.$this->escape("{$advisory['package']}: {$advisory['title']}").' · '.$this->repositoryLink($repositories[$advisory['repository']]),
            )->values()->all());
        }

        if ($attention !== []) {
            $blocks[] = $this->section('*'.__('Needs someone').'*', $attention);
        }

        $open = $this->openPerRepository($current, $repositories);

        if ($open !== []) {
            $blocks[] = $this->section('*'.__('Open per repository').'*', $open);
        }

        return [
            'text' => __('Security overview of :team', ['team' => $tenant->name]).': '.$summary,
            'blocks' => $blocks,
            'worth_sending' => $new->isNotEmpty() || $resolved->isNotEmpty() || $attention !== [],
            // What production was last seen to have stays its own while its lock
            // file cannot be read, also for an advisory still on the main branch.
            'known' => $current->map(fn (array $advisory, string $key): array => [
                'repository' => $advisory['repository'],
                'package' => $advisory['package'],
                'advisory' => $advisory['advisory'],
                'title' => $advisory['title'],
                'main' => $advisory['main'],
                'production' => $advisory['production'] || (($known[$key]['production'] ?? false) && ! self::productionRead($repositories[$advisory['repository']])),
            ])->all() + $unconfirmed->all(),
        ];
    }

    /**
     * The team's repositories whose lock files are audited, or that still have a
     * pull request with the updates to tell about, by ID.
     *
     * @return Collection<int, Repository>
     */
    protected function repositories(Tenant $tenant): Collection
    {
        return $tenant->repositories()
            ->with(['integration', 'vulnerabilities'])
            ->orderBy('workspace')->orderBy('slug')
            ->get()
            ->each(fn (Repository $repository) => $repository->setRelation('tenant', $tenant))
            ->filter(fn (Repository $repository): bool => DependencyAudit::mode($repository) !== null || $repository->security_update_status !== null)
            ->keyBy('id');
    }

    /**
     * Each advisory once per repository, with where it is found: on the main
     * branch, in production, or both. Keyed by repository, package and advisory,
     * which is what the next overview compares with.
     *
     * @param  Collection<int, Repository>  $repositories
     * @return Collection<string, array{repository: int, package: string, advisory: string, title: string, severity: string, link: string|null, main: bool, production: bool}>
     */
    protected function advisories(Collection $repositories): Collection
    {
        return $repositories->flatMap(fn (Repository $repository): Collection => $repository->vulnerabilities
            ->groupBy(fn (RepositoryVulnerability $vulnerability): string => "{$repository->id}|{$vulnerability->package}|{$vulnerability->advisory_id}")
            ->map(function (Collection $rows) use ($repository): array {
                /** @var RepositoryVulnerability $first */
                $first = $rows->first();
                $targets = $rows->pluck('target');

                return [
                    'repository' => $repository->id,
                    'package' => $first->package,
                    'advisory' => $first->advisory_id,
                    'title' => $first->title,
                    'severity' => in_array($first->severity, ViewRepository::SEVERITIES, true) ? $first->severity : 'unknown',
                    'link' => $first->link,
                    'main' => $targets->contains(RepositoryVulnerability::MAIN),
                    'production' => $targets->contains(RepositoryVulnerability::PRODUCTION),
                ];
            }))
            ->sortBy(fn (array $advisory): int => (int) array_search($advisory['severity'], ViewRepository::SEVERITIES, true));
    }

    /**
     * @param  Collection<string, array{repository: int, package: string, advisory: string, title: string, severity: string, link: string|null, main: bool, production: bool}>  $current
     * @param  Collection<int, Repository>  $repositories
     */
    protected function summary(Collection $current, Collection $repositories): string
    {
        if ($current->isEmpty()) {
            return __('No open advisories in the :count audited repositories.', ['count' => $repositories->count()]);
        }

        $severities = $current->countBy('severity')
            ->sortBy(fn (int $count, string $severity): int => (int) array_search($severity, ViewRepository::SEVERITIES, true))
            ->map(fn (int $count, string $severity): string => "{$count} {$this->severityLabel($severity)}")
            ->implode(', ');

        return __('Open advisories: :count in :repositories repositories (:severities), :live of them in production.', [
            'count' => $current->count(),
            'repositories' => $current->pluck('repository')->unique()->count(),
            'severities' => $severities,
            'live' => $current->where('production', true)->count(),
        ]);
    }

    /**
     * What someone has to look at: a pull request with the updates that could not
     * be made, and a repository whose audit has not run for days.
     *
     * @param  Collection<int, Repository>  $repositories
     * @return array<int, string>
     */
    protected function attention(Collection $repositories): array
    {
        $stale = now()->subDays(self::STALE_DAYS);

        return $repositories->flatMap(function (Repository $repository) use ($stale): array {
            $lines = [];

            if (in_array($repository->security_update_status, [SecurityUpdate::FAILED, SecurityUpdate::IMPOSSIBLE], true)) {
                $note = $repository->security_update_note === null ? '' : ': '.$this->escape(Str::limit(Str::squish($repository->security_update_note), 200));
                $lines[] = '• '.$this->repositoryLink($repository).' · '.$this->escape((string) SecurityUpdate::label($repository)).$note;
            }

            if (DependencyAudit::mode($repository) !== null && ($repository->audited_at === null || $repository->audited_at->lt($stale))) {
                $lines[] = '• '.$this->repositoryLink($repository).' · '.($repository->audited_at === null
                    ? __('Not audited yet')
                    : __('Not audited since :date', ['date' => $this->date($repository->audited_at, $repository->tenant)]));
            }

            return $lines;
        })->values()->all();
    }

    /**
     * Per affected repository: its advisories by severity, whether production has
     * them, and its pull request with the updates.
     *
     * @param  Collection<string, array{repository: int, package: string, advisory: string, title: string, severity: string, link: string|null, main: bool, production: bool}>  $current
     * @param  Collection<int, Repository>  $repositories
     * @return array<int, string>
     */
    protected function openPerRepository(Collection $current, Collection $repositories): array
    {
        return $current->groupBy('repository')->map(function (Collection $advisories, int $id) use ($repositories): string {
            $repository = $repositories[$id];

            $line = '• '.$this->repositoryLink($repository).' · '.$advisories->countBy('severity')
                ->sortBy(fn (int $count, string $severity): int => (int) array_search($severity, ViewRepository::SEVERITIES, true))
                ->map(fn (int $count, string $severity): string => "{$count} {$this->severityLabel($severity)}")
                ->implode(', ');

            $live = $advisories->where('production', true)->count();

            if ($live > 0) {
                $line .= ' · '.__(':count in production', ['count' => $live]);
            }

            if ($repository->security_update_status === SecurityUpdate::OPEN && $repository->security_update_pull_request !== null) {
                $url = rescue(fn (): string => $repository->sourceControl()->pullRequestUrl((int) $repository->security_update_pull_request), null, false);
                $text = __('pull request #:number with the updates', ['number' => $repository->security_update_pull_request]);
                $line .= ' · '.($url === null ? $text : "<{$url}|{$text}>");
            }

            return $line;
        })->values()->all();
    }

    /**
     * @param  array{repository: int, package: string, advisory: string, title: string, severity: string, link: string|null, main: bool, production: bool}  $advisory
     */
    protected function advisoryLine(array $advisory, Repository $repository): string
    {
        $title = $this->escape("{$advisory['package']}: {$advisory['title']}");
        $line = '• *'.$this->severityLabel($advisory['severity']).'* '.($advisory['link'] === null ? $title : "<{$advisory['link']}|{$title}>");
        $line .= ' · '.$this->repositoryLink($repository);

        // Where production is known, where it stands: what is live is what an
        // advisory can hurt. A deployed commit whose lock file could not be read
        // says nothing of it either way.
        if ($repository->production_commit !== null) {
            $line .= ' · '.match (true) {
                $advisory['production'] && ! $advisory['main'] => __('in production, fixed on the main branch but not deployed'),
                $advisory['production'] => __('in production'),
                self::productionRead($repository) => __('on the main branch, not in production yet'),
                default => __('on the main branch; production\'s lock file could not be read'),
            };
        }

        return $line;
    }

    /**
     * A section of lines, cut where Slack would refuse it.
     *
     * @param  array<int, string>|null  $lines
     * @return array<string, mixed>
     */
    protected function section(string $heading, ?array $lines = null): array
    {
        $text = $heading;

        if ($lines !== null) {
            $shown = array_slice($lines, 0, self::MOST_LINES);
            $text .= "\n".implode("\n", $shown);

            if (count($lines) > count($shown)) {
                $text .= "\n".__('And :count more.', ['count' => count($lines) - count($shown)]);
            }
        }

        // Slack takes up to 3000 characters in a section's text.
        return ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => Str::limit($text, 2900)]];
    }

    protected function repositoryLink(Repository $repository): string
    {
        $name = $this->escape($repository->fullName());
        $url = rescue(fn (): string => RepositoryResource::getUrl('view', ['record' => $repository], panel: 'app', tenant: $repository->tenant), null, false);

        return $url === null ? $name : "<{$url}|{$name}>";
    }

    protected function severityLabel(string $severity): string
    {
        return match ($severity) {
            'critical' => __('critical'),
            'high' => __('high'),
            'medium' => __('medium'),
            'low' => __('low'),
            default => __('unknown severity'),
        };
    }

    protected function date(CarbonInterface $time, ?Tenant $tenant): string
    {
        return LocalTime::of($time, $tenant)->translatedFormat('j F');
    }

    /**
     * Text as Slack's mrkdwn shows it, rather than as markup or a link.
     */
    protected function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
