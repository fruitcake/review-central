<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Connection;
use App\Models\Repository;
use App\Models\RepositoryVulnerability;
use App\SourceControl\ReadOnlyClient;
use App\SourceControl\ReadsDeployments;
use Closure;
use Composer\Semver\Semver;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks the composer.lock on a repository's main branch against Packagist's
 * security advisories, as `composer audit --locked` would, so an advisory
 * published today shows up for a repository nobody pushed to. Where the host
 * says which commit production runs and that has another lock file, that one is
 * checked too.
 *
 * The lock file is read from the host each time and not kept: the audit is a
 * request to the host and one to Packagist, and nothing of the repository is
 * stored here but what the advisories say about it.
 */
class DependencyAudit
{
    public const ADVISORIES_URL = 'https://packagist.org/api/security-advisories/';

    /** A connection's setting: the lock files are audited, and listed where they are affected. */
    public const CHECK = 'check';

    /** As CHECK, and a pull request with the updates is opened. */
    public const FIX = 'fix';

    /** A repository's own setting: not audited, though its connection has that done. */
    public const OFF = 'off';

    /** Packages per request to Packagist. */
    protected const BATCH_SIZE = 100;

    /**
     * The advisories already fetched, by package, so a run over every repository
     * asks for a shared package once.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    protected array $advisories = [];

    /**
     * The advisories of the GitHub repositories that are followed, by package,
     * read once for a run.
     *
     * @var array<string, list<array<string, mixed>>>|null
     */
    protected ?array $followed = null;

    /** The source control connection's setting that turns it on. */
    public const SETTING = 'security_updates';

    /**
     * What is done for the repository: CHECK, FIX, or null for neither. The
     * connection's setting, since it is its token that reads the lock files and
     * pushes the updates, unless the repository says otherwise for itself. A
     * connection that has it off decides for all of its repositories.
     */
    public static function mode(Repository $repository): ?string
    {
        $mode = self::connectionMode($repository);

        return match (true) {
            $mode === null, $repository->security_updates === self::OFF => null,
            in_array($repository->security_updates, [self::CHECK, self::FIX], true) => $repository->security_updates,
            default => $mode,
        };
    }

    /**
     * What the repository's connection is set to, whatever the repository says for itself.
     */
    public static function connectionMode(Repository $repository): ?string
    {
        $mode = $repository->integration?->setting(self::SETTING);

        return in_array($mode, [self::CHECK, self::FIX], true) ? $mode : null;
    }

    /**
     * What a repository form's choices come to before they are saved: the mode of
     * the connection chosen in it, unless the repository says otherwise.
     */
    public static function formMode(?Connection $connection, mixed $setting): ?string
    {
        $mode = self::followedMode($connection);

        return match (true) {
            $mode === null, $setting === self::OFF => null,
            in_array($setting, [self::CHECK, self::FIX], true) => $setting,
            default => $mode,
        };
    }

    /**
     * What a connection has done for all of its repositories.
     */
    protected static function followedMode(?Connection $connection): ?string
    {
        $mode = $connection?->setting(self::SETTING);

        return in_array($mode, [self::CHECK, self::FIX], true) ? $mode : null;
    }

    /**
     * The field a repository says it with for itself, where its connection has
     * the lock files audited: the connection the form has chosen, which is the
     * one it follows once saved, not the one it had when the form opened.
     *
     * @param  Closure(Get): ?Connection  $connection  the connection chosen in the form
     */
    public static function repositoryField(Closure $connection): Select
    {
        $follows = fn (Get $get): ?string => self::followedMode($connection($get));

        return Select::make(self::SETTING)
            ->label(__('Security advisories on Composer packages'))
            ->options([self::OFF => __('Off'), self::CHECK => __('Check, and list what is affected'), self::FIX => __('Check, and open a pull request with the updates')])
            ->placeholder(fn (Get $get): string => $follows($get) === self::FIX
                ? __('As the connection: check, and open a pull request with the updates')
                : __('As the connection: check, and list what is affected'))
            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' && $follows($get) !== null)
            // What depends on it shows as soon as it is chosen, to be saved with it.
            ->live()
            ->helperText(__('What this repository has done, where that is not what its connection has done for all of its repositories. Without the pull request, an admin can still ask for one on the repository\'s page.'));
    }

    /**
     * The field a connection says it with, for the hosts that have pull requests.
     */
    public static function field(): Select
    {
        return Select::make(self::SETTING)
            ->label(__('Security advisories on Composer packages'))
            ->options([self::CHECK => __('Check, and list what is affected'), self::FIX => __('Check, and open a pull request with the updates')])
            ->placeholder(__('Off'))
            ->helperText(__('Every night the composer.lock on the main branch of each repository of this connection is checked against Packagist\'s advisories, and the repository\'s page lists what is affected. With the pull request, Composer moves only the affected packages to a version without an advisory, in a sandbox, and one pull request per repository holds the result: rewritten when a new advisory comes in, closed when nothing is affected any more. That needs a runner that reads the code, and a token that may write the repository\'s contents.'));
    }

    /**
     * Replaces the repository's vulnerabilities with what the advisories say about
     * the lock file on its main branch, and about the one production runs where
     * that is another: what is live is what an advisory can hurt, and a fix on
     * the main branch helps nobody until it is deployed.
     *
     * @return array{lock: string|null, found: list<array<string, mixed>>, production: array{commit: string, differs: bool, found: list<array<string, mixed>>}|null}|null null when the host would not show the file: what was found before stays
     *
     * @throws RequestException|ConnectionException when the host or Packagist does not answer; what was found before stays
     */
    public function audit(Repository $repository): ?array
    {
        $lock = $repository->sourceControl()->fileOnMainBranch('composer.lock');

        if ($lock === null) {
            return null;
        }

        // A repository without a lock file has nothing to audit, and that is an answer too.
        $found = $lock === false ? [] : $this->advisories($lock);

        // A token that may not read the deployments audits the main branch alone.
        // A host that fails for another reason throws: what was known of
        // production stays, and the audit is tried again.
        try {
            $deployed = $this->deployed($repository);
        } catch (RequestException $exception) {
            if (! in_array($exception->response->status(), [401, 403, 404], true)) {
                throw $exception;
            }

            $deployed = null;
        }

        $deployedLock = $deployed === null ? null : self::deployments($repository)?->fileAtCommit($deployed['commit'], 'composer.lock');
        // A commit is deployed and the host would not show its lock file: nothing
        // is known of production now, which is not the same as nothing being
        // wrong there, nor as it having another lock file.
        $unread = $deployed !== null && $deployedLock === null;
        $differs = is_string($deployedLock) && $deployedLock !== $lock;
        // Production's own findings, also where it runs the main branch's lock
        // file: what is known of it then never hangs on the main branch's rows.
        $live = match (true) {
            ! is_string($deployedLock) => [],
            $differs => $this->advisories($deployedLock),
            default => $found,
        };

        DB::transaction(function () use ($repository, $found, $live, $deployed, $differs, $unread): void {
            $repository->vulnerabilities()->where('target', RepositoryVulnerability::MAIN)->delete();

            foreach ($found as $attributes) {
                $repository->vulnerabilities()->create($attributes + ['target' => RepositoryVulnerability::MAIN]);
            }

            // What was found for a commit stays that commit's until its lock file
            // is read again. Of another commit that cannot be read, nothing is known.
            if (! $unread || $deployed['commit'] !== $repository->production_commit) {
                $repository->vulnerabilities()->where('target', RepositoryVulnerability::PRODUCTION)->delete();
            }

            foreach ($live as $attributes) {
                $repository->vulnerabilities()->create($attributes + ['target' => RepositoryVulnerability::PRODUCTION]);
            }

            $repository->forceFill([
                'audited_at' => now(),
                'production_commit' => $deployed['commit'] ?? null,
                'production_deployed_at' => $deployed['deployed_at'] ?? null,
                // Only a comparison that was made is kept as one.
                'production_differs' => $deployed === null || $unread ? null : $differs,
            ])->save();
        });

        return [
            'lock' => $lock === false ? null : $lock,
            'found' => $found,
            'production' => $deployed === null || $unread ? null : ['commit' => $deployed['commit'], 'differs' => $differs, 'found' => $live],
        ];
    }

    /**
     * The repository's host, where it says what was deployed. Also through a
     * connection that only reads: this is reading.
     */
    public static function deployments(Repository $repository): ?ReadsDeployments
    {
        $client = $repository->sourceControl();
        $client = $client instanceof ReadOnlyClient ? $client->inner() : $client;

        return $client instanceof ReadsDeployments ? $client : null;
    }

    /**
     * The environments to choose the live one from, by slug, kept for a few
     * minutes: a form asks for them on every render.
     *
     * @return array<string, string>
     */
    public static function environmentOptions(Repository $repository): array
    {
        return Cache::remember("review.environments.{$repository->getKey()}", 300, fn (): array => rescue(
            fn (): array => collect(self::deployments($repository)?->environments() ?? [])->pluck('name', 'slug')->all(), [], false,
        ));
    }

    /**
     * The environment that is live: the one the repository names, else the first
     * the host calls production, in the order the host lists them. With several
     * of those the first may not be the live one, and someone can choose.
     *
     * @param  list<array{id: string, slug: string, name: string, production: bool}>  $environments
     * @return array{id: string, slug: string, name: string, production: bool}|null
     */
    public static function liveEnvironment(Repository $repository, array $environments): ?array
    {
        if (filled($repository->production_environment)) {
            return collect($environments)->firstWhere('slug', $repository->production_environment);
        }

        return collect($environments)->firstWhere('production', true);
    }

    /**
     * The commit production runs, as the host's deployments say; null where the
     * host keeps none, or nothing was deployed to the live environment yet.
     *
     * @return array{commit: string, deployed_at: Carbon|null}|null
     *
     * @throws RequestException|ConnectionException
     */
    public function deployed(Repository $repository): ?array
    {
        $host = self::deployments($repository);
        $environment = $host === null ? null : self::liveEnvironment($repository, $host->environments());
        $deployment = $host === null || $environment === null ? null : $host->lastDeployment($environment['id']);

        return $deployment === null ? null : [
            'commit' => $deployment['commit'],
            'deployed_at' => rescue(fn (): ?Carbon => $deployment['deployed_at'] === null ? null : Carbon::parse($deployment['deployed_at']), null, false),
        ];
    }

    /**
     * The advisories that affect a lock file's packages at the versions it installs.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RequestException|ConnectionException
     */
    public function advisories(string $lock): array
    {
        $packages = $this->lockedPackages($lock);
        $this->fetch(array_keys($packages));
        $this->followed ??= app(RepositoryAdvisories::class)->all();

        $found = [];

        foreach ($packages as $name => ['version' => $version, 'is_dev' => $isDev]) {
            foreach ($this->known($name) as $advisory) {
                if (! isset($advisory['advisoryId']) || ! $this->affects($version, (string) ($advisory['affectedVersions'] ?? ''))) {
                    continue;
                }

                $found[] = [
                    'package' => $name,
                    'version' => $version,
                    'is_dev' => $isDev,
                    'advisory_id' => (string) $advisory['advisoryId'],
                    'cve' => is_string($advisory['cve'] ?? null) ? $advisory['cve'] : null,
                    'title' => (string) ($advisory['title'] ?? $advisory['advisoryId']),
                    'severity' => is_string($advisory['severity'] ?? null) ? strtolower($advisory['severity']) : null,
                    'link' => is_string($advisory['link'] ?? null) && str_starts_with($advisory['link'], 'https://') ? $advisory['link'] : null,
                    'affected_versions' => (string) $advisory['affectedVersions'],
                    'reported_at' => rescue(fn (): ?Carbon => isset($advisory['reportedAt']) ? Carbon::parse((string) $advisory['reportedAt']) : null, null, false),
                ];
            }
        }

        return $found;
    }

    /**
     * Every advisory on a package: Packagist's, and those of the repositories
     * that are followed which Packagist does not have yet. One it has by now,
     * under the same number or the same CVE, counts once, as Packagist's.
     *
     * @return list<array<string, mixed>>
     */
    protected function known(string $package): array
    {
        $packagist = $this->advisories[$package] ?? [];
        $has = [];

        foreach ($packagist as $advisory) {
            foreach (['advisoryId', 'remoteId', 'cve'] as $key) {
                if (is_string($advisory[$key] ?? null) && $advisory[$key] !== '') {
                    $has[strtoupper($advisory[$key])] = true;
                }
            }

            foreach ((array) ($advisory['sources'] ?? []) as $source) {
                if (is_string($source['remoteId'] ?? null)) {
                    $has[strtoupper($source['remoteId'])] = true;
                }
            }
        }

        $own = array_filter($this->followed[$package] ?? [], fn (array $advisory): bool => ! isset($has[strtoupper((string) $advisory['advisoryId'])])
            && ! (is_string($advisory['cve'] ?? null) && isset($has[strtoupper($advisory['cve'])])));

        return [...$packagist, ...array_values($own)];
    }

    /**
     * What an attempt at the updates was made for: this lock file and these
     * advisories, with the versions each one names. Another lock, another
     * advisory or one whose range was corrected is a reason to try again, since
     * the version an open pull request moves to may be affected by now; the same
     * ones are not.
     *
     * @param  list<array<string, mixed>>  $found
     */
    public function key(string $lock, array $found): string
    {
        $advisories = collect($found)->map(fn (array $advisory): string => "{$advisory['package']}@{$advisory['version']}:{$advisory['advisory_id']}:".($advisory['affected_versions'] ?? ''))->sort()->values()->all();

        return hash('sha256', hash('sha256', $lock).'|'.implode('|', $advisories));
    }

    /**
     * The packages in a lock file with their version, the commit that version is
     * locked at where the lock file names one, and whether they are only required
     * for development.
     *
     * @return array<string, array{version: string, is_dev: bool, reference: string|null}>
     */
    public function lockedPackages(string $lock): array
    {
        $data = json_decode($lock, true);
        $packages = [];

        foreach (['packages' => false, 'packages-dev' => true] as $key => $isDev) {
            foreach (is_array($data) && is_array($data[$key] ?? null) ? $data[$key] : [] as $package) {
                if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;

                    $packages[$package['name']] = ['version' => $package['version'], 'is_dev' => $isDev, 'reference' => is_string($reference) && $reference !== '' ? $reference : null];
                }
            }
        }

        return $packages;
    }

    /**
     * Whether the version falls in an advisory's affected range. A version that
     * does not parse, such as a branch, is not matched, as composer audit does.
     */
    public function affects(string $version, string $affectedVersions): bool
    {
        try {
            return $affectedVersions !== '' && Semver::satisfies($version, $affectedVersions);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $packages
     *
     * @throws RequestException|ConnectionException
     */
    protected function fetch(array $packages): void
    {
        $missing = array_values(array_diff($packages, array_keys($this->advisories)));

        foreach (array_chunk($missing, self::BATCH_SIZE) as $batch) {
            $advisories = Http::asForm()->timeout(20)->connectTimeout(5)
                ->post(self::ADVISORIES_URL, ['packages' => $batch])
                ->throw()
                ->json('advisories');

            foreach ($batch as $package) {
                $this->advisories[$package] = is_array($advisories) && is_array($advisories[$package] ?? null) ? array_values($advisories[$package]) : [];
            }
        }
    }
}
