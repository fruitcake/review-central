<?php

declare(strict_types=1);

namespace App\Runners\Security;

use App\Enums\ReviewProvider;
use App\Exceptions\CheckoutFailed;
use App\Jobs\RunSecurityUpdate;
use App\Models\Repository;
use App\Models\RepositoryVulnerability;
use App\Runners\Container\Checkout;
use App\Runners\Container\RunLog;
use App\Runners\Container\RunLogWriter;
use App\Runners\Container\Sandbox;
use App\Runners\Container\Sandboxes;
use App\Runners\Runners;
use App\Services\DependencyAudit;
use App\Services\ReviewCredentials;
use App\SourceControl\OpensPullRequests;
use App\SourceControl\SourceControl;
use App\Support\SecretFilter;
use Composer\Semver\VersionParser;
use Illuminate\Support\Facades\File;
use Throwable;
use UnexpectedValueException;

/**
 * The pull request with a repository's security updates: every Composer package
 * an advisory names moved to a version without one, and nothing else changed.
 *
 * There is one at a time, on a branch of this application's own. It is built
 * from the main branch each time, so a new advisory or a main branch that moved
 * on rewrites the same pull request rather than opening a second one, and it
 * never conflicts for long. Once the main branch has no advisory left it is
 * closed, where it was not merged.
 *
 * Composer runs in a sandbox, on a copy of the checkout without its git
 * directory, and installs and runs nothing of the project. The worker takes the
 * lock file it wrote, commits that in a clone no sandbox touched, and pushes.
 * The host's token never enters the sandbox.
 *
 * Where Composer finds no way out within composer.json, and the repository asks
 * for it, Claude is asked once for the same advisories: it raises the constraints
 * that hold them back and changes the project's code where the new versions need
 * it, within a budget, in a sandbox that runs nothing of the project. Its change
 * comes back as a patch the worker checks, applies to its own clone and opens as
 * a draft pull request.
 */
class SecurityUpdate
{
    /** A job is making the pull request. */
    public const QUEUED = 'queued';

    /** The pull request is open, with the updates for the lock file as it is on the main branch. */
    public const OPEN = 'open';

    /** Composer finds no set of versions without an advisory that fits composer.json. */
    public const IMPOSSIBLE = 'impossible';

    /** Someone closed the pull request without merging it: left so until something changes. */
    public const CLOSED = 'closed';

    /** It could not be made or opened, for a reason that is not the project's: tried again by the next audit. */
    public const FAILED = 'failed';

    /** A package's name as Composer takes one: vendor/name, in lower case. */
    protected const PACKAGE_NAME = '#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#';

    /** A version constraint as an advisory writes one: versions, comparisons, and their combinations. */
    protected const CONSTRAINT = '/^[0-9A-Za-z.,<>=|!~^*@+_ -]{1,2000}$/';

    /** What Composer says when no set of versions fits the project's requirements. */
    protected const UNRESOLVABLE = 'Your requirements could not be resolved';

    /** Seconds a queued attempt is waited for before another is queued. */
    protected const QUEUED_FOR = 7200;

    /** The most of what Composer said that is kept as the reason. */
    protected const NOTE_LENGTH = 1500;

    /** The most of Claude's summary that goes into the pull request, or onto the repository's page where it made none. */
    protected const SUMMARY_LENGTH = 10_000;

    /**
     * What Claude's patch may not touch: what the host runs with the
     * repository's secrets once the branch is pushed, and the CLI's settings.
     */
    protected const UNTOUCHABLE = '#^(\.github/|\.gitlab-ci\.yml$|\.gitlab/|bitbucket-pipelines\.yml$|\.circleci/|\.buildkite/|azure-pipelines\.yml$|Jenkinsfile$|\.claude/|\.review)#';

    public function __construct(
        protected DependencyAudit $audit,
        protected Checkout $checkout,
        protected Sandbox $sandbox,
        protected Sandboxes $sandboxes,
        protected Runners $runners,
        protected ReviewCredentials $credentials,
        protected RunLog $runLog,
    ) {}

    /** Where the update that runs now writes what it does, for the repository's page to follow. */
    protected ?RunLogWriter $log = null;

    /**
     * Decides, after an audit, what becomes of the pull request: opened or built
     * again when the lock file or the advisories changed, closed when nothing is
     * affected any more, and left as it is otherwise.
     *
     * @param  array{lock: string|null, found: list<array<string, mixed>>, ...}  $audit  what the main branch has: the pull request is made from there, whatever production runs
     * @param  bool  $force  tries again what was impossible, closed or failed for this same lock file
     * @param  bool  $ask  a person asks for the pull request, also where the setting opens none
     */
    public function after(Repository $repository, array $audit, bool $force = false, bool $ask = false): void
    {
        $host = $this->host($repository);

        $oneOff = DependencyAudit::mode($repository) === DependencyAudit::CHECK;

        // A person asking anew has Claude asked again too, and so does one trying
        // again where no update of Claude's is open: a routine check leaves an
        // open draft of its as it is.
        if (($ask || ($force && $repository->security_update_status !== self::OPEN)) && $repository->security_update_agent_for !== null) {
            $repository->forceFill(['security_update_agent_for' => null])->save();
        }

        // Only where one can be opened: a request a connection that only reads
        // cannot fulfil would be kept, and failed again by every audit.
        if ($ask && $oneOff && $host !== null) {
            $repository->forceFill(['security_update_asked' => true])->save();
        }

        // No longer asked for: what was open is closed, as when nothing is affected.
        if (! self::wanted($repository)) {
            $this->retire($repository, $host);

            return;
        }

        if ($audit['lock'] === null || $audit['found'] === []) {
            $this->retire($repository, $host);

            return;
        }

        $key = $this->audit->key($audit['lock'], $audit['found']);

        if ($host === null) {
            $this->settle($repository, self::FAILED, 'This connection opens no pull request: it only reads, or its host has none.', $key, $repository->security_update_pull_request);

            return;
        }

        if (! $this->runners->containerFor($repository->runnerName())->available()) {
            $this->settle($repository, self::FAILED, 'No runner that reads the code is set up. The update runs in a Cloudflare sandbox or in Docker.', $key, $repository->security_update_pull_request);

            return;
        }

        // Asked for once, where the setting opens none: that is over once the
        // pull request was merged or closed, and a later advisory opens no other.
        // Nor does a check a person asks for now: only asking for it again does.
        if (! $ask && $oneOff && $repository->security_update_asked
            && in_array($repository->security_update_status, [self::OPEN, self::CLOSED], true)
            && $this->openOne($host, (string) config('review.security_updates.branch')) === null) {
            $this->settle($repository, null, null, null);

            return;
        }

        if (! $force && $repository->security_update_key === $key && $this->stands($repository, $host) && ! $this->claudeOwed($repository, $audit['found'])) {
            return;
        }

        // One that is asked for anew is not the pull request an earlier request
        // opened: the job takes that one's closing for the end of its request.
        $this->settle($repository, self::QUEUED, null, $key, $ask && $oneOff ? null : $repository->security_update_pull_request);

        RunSecurityUpdate::dispatch((int) $repository->getKey())
            ->onConnection(config('review.container.connection') ?: null)
            // Behind the audits, on the queue they share: one at a time.
            ->onQueue(config('review.security_updates.queue'));
    }

    /**
     * Makes the lock file with the updates and puts it in the pull request.
     */
    public function run(Repository $repository): void
    {
        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-security-update";
        $branch = (string) config('review.security_updates.branch');

        // Turned off while the job waited: nothing is pushed, and the next audit
        // sees to a pull request that is still open.
        if (! self::wanted($repository)) {
            $this->settle($repository, $repository->security_update_pull_request === null ? null : self::OPEN, null, $repository->security_update_key, $repository->security_update_pull_request);

            return;
        }

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);

            // Claude's key is kept out of the log, as everything it prints is.
            // A log that cannot be kept is no reason to leave the advisories as they are.
            $this->log = rescue(fn (): ?RunLogWriter => $this->runLog->securityUpdateWriter((int) $repository->getKey(), $this->claudeEnvironment($repository) ?? []));
            $this->log?->note("Security update of {$repository->fullName()}.");

            $host = $this->host($repository);
            $main = $host?->getRepository()['mainbranch']['name'] ?? null;

            if ($host === null || ! is_string($main) || $main === '') {
                $this->settle($repository, self::FAILED, 'The repository\'s main branch could not be read from its host.', $repository->security_update_key, $repository->security_update_pull_request);

                return;
            }

            // Asked for once, and the pull request that came of it was merged or
            // closed while this waited: the request is over, and no other is opened.
            if ($repository->security_update_asked && DependencyAudit::mode($repository) !== DependencyAudit::FIX
                && $repository->security_update_pull_request !== null && $this->openOne($host, $branch) === null) {
                $this->settle($repository, null, null, null);

                return;
            }

            $commit = $this->checkout->clone($repository, $main, null, "{$directory}/clone");
            $this->log?->note("Cloned {$main} at {$commit}.");

            // The lock file as the clone has it: the main branch may have moved on
            // since the audit that asked for this.
            $before = $this->plain("{$directory}/clone/composer.lock");
            $found = $before === null ? [] : $this->audit->advisories($before);

            if ($before === null || $found === []) {
                $this->retire($repository, $host);

                return;
            }

            $this->log?->note(count($found).' advisory(ies) on the main branch: '.implode(', ', array_unique(array_map($this->name(...), $found))).'.');
            $this->log?->note('── Composer ──');
            $key = $this->audit->key($before, $found);
            $said = '';
            $unresolvable = false;
            $after = $this->update($repository, "{$directory}/clone", "{$directory}/work", $found, $said, $unresolvable);

            // Composer said the project's requirements leave no way out: that is the
            // project's, and stays so until its lock file or the advisories change.
            // Anything else that went wrong, such as a registry that did not answer
            // or a Composer too old, is tried again and closes nothing.
            if ($after === null && ! $unresolvable) {
                $this->settle($repository, self::FAILED, $this->reason($said), $key, $repository->security_update_pull_request);

                return;
            }

            if ($after === null) {
                $this->impossible($repository, $host, $branch, $main, $directory, $found, $key, $this->reason($said), $said);

                return;
            }

            $remaining = $this->audit->advisories($after);
            $resolved = array_values(array_filter($found, fn (array $advisory): bool => ! in_array($this->name($advisory), array_map($this->name(...), $remaining), true)));

            if ($resolved === []) {
                $this->impossible($repository, $host, $branch, $main, $directory, $found, $key, 'Composer changed no package an advisory names.', $said);

                return;
            }

            $changes = $this->changes($before, $after);
            $title = $this->title($resolved);

            File::put("{$directory}/clone/composer.lock", $after);

            try {
                $this->checkout->pushFile($repository, "{$directory}/clone", $branch, 'composer.lock', $title);
            } catch (CheckoutFailed $exception) {
                $this->settle($repository, self::FAILED, "The branch {$branch} could not be pushed. The connection's token needs write access to the repository's contents. ".$exception->getMessage(), $key, $repository->security_update_pull_request);

                return;
            }

            $description = $this->description($changes, $resolved, $remaining, $main);
            $open = $host->findOpenPullRequestFromBranch($branch);

            if ($open !== null) {
                $id = (int) $open['id'];
                $answer = $host->updatePullRequestDescription((string) $id, $title, $description);

                // The branch has the new lock file by now, under the old words.
                if (! $answer->successful()) {
                    $this->settle($repository, self::FAILED, "The branch was pushed, but the host refused the new title and description of the pull request ({$answer->describe()}).", $key, $id);

                    return;
                }
            } elseif ($repository->security_update_asked && DependencyAudit::mode($repository) !== DependencyAudit::FIX && $repository->security_update_pull_request !== null) {
                // Asked for once, and this was building its pull request again: it
                // was closed while Composer worked, and no other is opened unasked.
                $this->settle($repository, null, null, null);

                return;
            } else {
                $id = $host->openPullRequest($branch, $main, $title, $description, false)['id'];
            }

            // Composer's own update replaces what Claude made: Claude is asked again where it is needed again.
            $repository->forceFill(['security_update_agent_for' => null])->save();
            $this->settle($repository, self::OPEN, $remaining === [] ? null : count($remaining).' advisory(ies) stay after this update: no version without them fits composer.json.', $key, $id);
        } catch (Throwable $exception) {
            report($exception);

            $this->settle($repository, self::FAILED, class_basename($exception).': '.mb_substr($exception->getMessage(), 0, 500), $repository->security_update_key, $repository->security_update_pull_request);
        } finally {
            File::deleteDirectory($directory);
            $this->log?->flush();
            $this->log = null;
        }
    }

    /**
     * Whether the pull request is made and kept up for the repository: its
     * setting has them opened, or a person asked for this one.
     */
    public static function wanted(Repository $repository): bool
    {
        $mode = DependencyAudit::mode($repository);

        return $mode === DependencyAudit::FIX || ($mode === DependencyAudit::CHECK && $repository->security_update_asked);
    }

    /**
     * Whether a person can ask for the pull request now: the main branch is
     * affected, none is open or being made, and the connection may open one.
     */
    public static function askable(Repository $repository): bool
    {
        return DependencyAudit::mode($repository) !== null
            && rescue(fn (): bool => self::publisher($repository) !== null, false, false)
            && ! in_array($repository->security_update_status, [self::OPEN, self::QUEUED], true)
            && $repository->vulnerabilities()->where('target', RepositoryVulnerability::MAIN)->exists();
    }

    /**
     * Closes the attempt of a job that died, so it does not stay queued.
     */
    public function abandon(Repository $repository): void
    {
        if ($repository->security_update_status === self::QUEUED) {
            $this->settle($repository, self::FAILED, 'The update did not finish.', $repository->security_update_key, $repository->security_update_pull_request);
        }
    }

    /**
     * How the pull request stands, for a person: a label, a tone, the pull
     * request where there is one, and what there is to say. Null where there is
     * nothing to tell.
     *
     * @return array<string, mixed>|null status, label, tone, url, pull_request and note
     */
    public static function describe(Repository $repository): ?array
    {
        $status = $repository->security_update_status;

        if ($status === null) {
            return null;
        }

        $id = $repository->security_update_pull_request;

        return [
            'status' => $status,
            'label' => self::label($repository),
            'tone' => match ($status) {
                self::OPEN => 'primary',
                self::QUEUED, self::CLOSED => 'neutral',
                default => 'danger',
            },
            'url' => $id === null ? null : rescue(fn (): string => $repository->sourceControl()->pullRequestUrl($id), null, false),
            'pull_request' => $id,
            'note' => match ($status) {
                self::CLOSED => __('A new one is opened when the lock file on the main branch or the advisories change.'),
                default => $repository->security_update_note,
            },
        ];
    }

    /**
     * How the pull request stands, in a few words; null where there is nothing to tell.
     */
    public static function label(Repository $repository): ?string
    {
        if ($repository->security_update_status === null) {
            return null;
        }

        return match ($repository->security_update_status) {
            self::QUEUED => __('The pull request with the updates is being made'),
            self::OPEN => __('A pull request with the updates is open'),
            self::IMPOSSIBLE => __('No update fits what the project requires'),
            self::CLOSED => __('The pull request was closed without a merge'),
            default => __('The pull request could not be made'),
        };
    }

    /**
     * The same in a word or two, for a column of a list.
     */
    public static function shortLabel(Repository $repository): ?string
    {
        if ($repository->security_update_status === null) {
            return null;
        }

        return match ($repository->security_update_status) {
            self::QUEUED => __('PR queued'),
            self::OPEN => __('PR open'),
            self::IMPOSSIBLE => __('no update fits'),
            self::CLOSED => __('PR closed'),
            default => __('PR failed'),
        };
    }

    /**
     * Whether what was done for this same lock file and these same advisories is
     * left as it is.
     */
    protected function stands(Repository $repository, SourceControl&OpensPullRequests $host): bool
    {
        switch ($repository->security_update_status) {
            case self::IMPOSSIBLE:
            case self::CLOSED:
                return true;

            case self::QUEUED:
                return $repository->security_update_at !== null && $repository->security_update_at->diffInSeconds(now()) < self::QUEUED_FOR;

            case self::OPEN:
                // Still open: nothing to do. Gone without the main branch having
                // changed: someone closed it, and it is not opened again for the same.
                if ($this->openOne($host, (string) config('review.security_updates.branch')) === null) {
                    $this->settle($repository, self::CLOSED, null, $repository->security_update_key, $repository->security_update_pull_request);
                }

                return true;

            default:
                return false;
        }
    }

    /**
     * Nothing is affected any more, or the connection no longer has the
     * updates opened: the pull request is closed where it is still open, and there is
     * nothing left to tell.
     */
    protected function retire(Repository $repository, (SourceControl&OpensPullRequests)|null $host): void
    {
        if ($repository->security_update_status === null && ! $repository->security_update_asked) {
            return;
        }

        // By its branch, not by a number that a failed attempt may have lost. A
        // host that refuses throws, and what there is to tell stays for the next audit.
        if ($host !== null) {
            $this->close($host, (string) config('review.security_updates.branch'), 'The main branch needs no security update from Review Central any more, so this pull request is closed.');
        }

        $this->settle($repository, null, null, null);
    }

    /**
     * Runs Composer in a sandbox on a copy of the clone, for the packages an
     * advisory names and no other, and returns the lock file it wrote; null when
     * it wrote none.
     *
     * Composer is told the versions each advisory names, as conflicts for the
     * time of the update: it then keeps and picks none of them, whether it knows
     * the advisory itself or not.
     *
     * @param  list<array<string, mixed>>  $found
     * @param  bool  $unresolvable  set when Composer's last try said no set of versions fits, which nothing else that goes wrong is taken for
     */
    protected function update(Repository $repository, string $clone, string $work, array $found, string &$said, bool &$unresolvable = false): ?string
    {
        $conflicts = $this->conflicts($found);

        $this->checkout->export($clone, $work);

        // The worker's own scripts and files, whatever the project has in their place.
        foreach (["{$work}/.review", "{$work}/.review/skill", "{$work}/security-update.conflicts.json", "{$work}/security-update.result"] as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }

        File::ensureDirectoryExists("{$work}/.review/skill");
        File::put("{$work}/security-update.conflicts.json", (string) json_encode((object) $conflicts));

        $result = $this->sandboxes->for(null, $repository, $this->sandbox)->run(
            "review-{$repository->getKey()}-security-update",
            'sh .review/skill/security-update.sh',
            $work,
            ['CI' => 'true', 'SECURITY_UPDATE_PACKAGES' => implode(' ', array_keys($conflicts))],
            trusted: false,
            timeout: (int) config('review.security_updates.timeout'),
            output: $this->log === null ? null : $this->log->write(...),
        );

        $said = $this->plain("{$work}/security-update.log", 500_000) ?? trim($result->output().$result->errorOutput());
        // The script's own word for how its last try ended, not a reading of all it printed.
        $ended = trim((string) $this->plain("{$work}/security-update.result", 100));
        $unresolvable = $ended === 'unresolvable';
        $lock = $result->successful() && $ended === 'resolved' ? $this->plain("{$work}/security-update.lock") : null;

        return $lock !== null && $this->audit->lockedPackages($lock) !== [] ? $lock : null;
    }

    /**
     * The versions the advisories name, by package, as a constraint Composer
     * reads. Only names and constraints Composer itself would take: they come
     * from a lock file and from advisories, and end up in a composer.json and on
     * a command line in the sandbox.
     *
     * @param  list<array<string, mixed>>  $found
     * @return array<string, string>
     */
    protected function conflicts(array $found): array
    {
        $conflicts = [];

        foreach ($found as $advisory) {
            $package = $advisory['package'] ?? null;
            $versions = $advisory['affected_versions'] ?? null;

            if (is_string($package) && preg_match(self::PACKAGE_NAME, $package) === 1
                && is_string($versions) && preg_match(self::CONSTRAINT, $versions) === 1) {
                $conflicts[$package][] = $versions;
            }
        }

        return array_map(fn (array $versions): string => implode(' || ', array_unique($versions)), $conflicts);
    }

    /**
     * A file the sandbox may have written, read as data: never through a link,
     * and not past a size no lock file has.
     */
    protected function plain(string $path, int $limit = 20_000_000): ?string
    {
        return is_file($path) && ! is_link($path) && filesize($path) <= $limit ? (string) File::get($path) : null;
    }

    /**
     * Why Composer could not, in its own words: its problems where it lists them,
     * else the end of what it said.
     */
    protected function reason(string $said): string
    {
        $said = trim($said);
        // The last time it says so: an earlier try may have failed where a later one did not.
        $from = strrpos($said, self::UNRESOLVABLE);
        $said = $from === false ? mb_substr($said, -self::NOTE_LENGTH) : mb_substr(substr($said, $from), 0, self::NOTE_LENGTH);

        return $said === '' ? 'Composer left no lock file and said nothing.' : $said;
    }

    /**
     * Composer found no update that fits: Claude makes one where the repository
     * asks for it, else the pull request is closed and Composer's reason kept,
     * with what came of asking Claude.
     *
     * @param  list<array<string, mixed>>  $found
     */
    protected function impossible(Repository $repository, SourceControl&OpensPullRequests $host, string $branch, string $main, string $directory, array $found, string $key, string $reason, string $said): void
    {
        $claude = $this->claude($repository, $host, $branch, $main, $directory, $found, $key, $said);

        if ($claude === true) {
            return;
        }

        $this->close($host, $branch, 'No update is possible any more for the lock file as it is on the main branch now, so this pull request is closed. Review Central lists why on the repository\'s page.');
        $this->settle($repository, self::IMPOSSIBLE, $claude === null ? $reason : $reason."\n\n".$claude, $key);
    }

    /**
     * Has Claude make the update Composer could not, once for the same
     * advisories, and opens it as a draft pull request.
     *
     * @param  list<array<string, mixed>>  $found
     * @return true|string|null true where Claude's pull request is open; what came of asking it where that did not work out; null where it is not asked
     */
    protected function claude(Repository $repository, SourceControl&OpensPullRequests $host, string $branch, string $main, string $directory, array $found, string $key, string $said): bool|string|null
    {
        if (! $repository->asksClaudeForSecurityUpdates()) {
            return null;
        }

        $for = $this->claudeFor($found);

        // Asked about these before: its pull request stays while it is open, and
        // what it could not do is not asked again until the advisories change.
        if ($repository->security_update_agent_for === $for) {
            $open = $this->openOne($host, $branch);

            if ($open === null) {
                return 'Claude was asked about these advisories before, and no update of its is open.';
            }

            $this->settle($repository, self::OPEN, 'Made by Claude: a draft to check before merging.', $key, $open);

            return true;
        }

        $environment = $this->claudeEnvironment($repository);

        if ($environment === null) {
            return 'Claude was not asked: this team has no Anthropic connection. Add one under AI providers.';
        }

        $secrets = SecretFilter::forTenant($repository->tenant_id);

        // Asked once, also where it fails: a budget is spent on it either way.
        $repository->forceFill(['security_update_agent_for' => $for])->save();

        $clone = "{$directory}/clone";
        $work = "{$directory}/claude";
        $before = (string) $this->plain("{$clone}/composer.lock");

        $this->checkout->export($clone, $work);

        // The worker's own scripts and files, whatever the project has in their place.
        foreach (['.review', '.review/skill', 'security-update.advisories.json', 'security-update.said', 'security-update.result', 'security-update.patch', 'security-update.agent.json', 'security-update.log'] as $path) {
            if (is_link("{$work}/{$path}") || is_file("{$work}/{$path}")) {
                unlink("{$work}/{$path}");
            }
        }

        File::ensureDirectoryExists("{$work}/.review/skill");
        File::put("{$work}/security-update.advisories.json", (string) json_encode(array_map(fn (array $advisory): array => array_intersect_key($advisory, array_flip(['package', 'version', 'affected_versions', 'title', 'cve', 'link'])), $found), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        File::put("{$work}/security-update.said", $said);

        $this->log?->note('── Claude ──');
        $this->log?->note('Composer found no update that fits composer.json; Claude is asked to make one, with at most $'.config('review.security_updates.agent_budget').'.');

        $result = $this->sandboxes->for(null, $repository, $this->sandbox)->run(
            "review-{$repository->getKey()}-security-update-claude",
            'sh .review/skill/security-update-agent.sh',
            $work,
            $environment + array_filter([
                'CI' => 'true',
                'SECURITY_UPDATE_BUDGET' => (string) config('review.security_updates.agent_budget'),
                'SECURITY_UPDATE_MODEL' => (string) config('review.security_updates.agent_model'),
            ], fn (string $value): bool => preg_match('/^[A-Za-z0-9._:\/@\[\]-]+$/', $value) === 1),
            trusted: false,
            timeout: (int) config('review.security_updates.agent_timeout'),
            output: $this->log === null ? null : $this->log->write(...),
        );

        $ended = trim((string) $this->plain("{$work}/security-update.result", 100));
        $answer = json_decode((string) $this->plain("{$work}/security-update.agent.json", 1_000_000), true);
        $output = is_array($answer) && is_array($answer['output'] ?? null) ? $answer['output'] : [];
        $cost = is_array($answer) && is_numeric($answer['cost'] ?? null) ? (float) $answer['cost'] : null;
        $spent = $cost === null ? '' : sprintf(' ($%.2f)', $cost);
        $summary = is_string($output['summary'] ?? null) ? trim($output['summary']) : '';
        $toCheck = array_values(array_filter((array) ($output['to_check'] ?? []), fn (mixed $item): bool => is_string($item) && trim($item) !== ''));

        if ($ended === 'gave_up') {
            return "Claude made no update{$spent}: ".mb_substr($secrets->filter($summary === '' ? 'it ended without saying why.' : $summary), 0, self::SUMMARY_LENGTH);
        }

        $patch = $ended === 'resolved' && $result->successful() ? $this->plain("{$work}/security-update.patch", 5_000_000) : null;

        if ($patch === null || trim($patch) === '') {
            $log = trim((string) ($this->plain("{$work}/security-update.log", 500_000) ?? $result->output().$result->errorOutput()));

            return "Claude's update did not finish{$spent}: ".($log === '' ? 'it left nothing to say why.' : mb_substr($secrets->filter($log), -self::NOTE_LENGTH));
        }

        $problem = $this->patchProblem($patch, $environment);

        if ($problem !== null) {
            return "Claude's update was not used{$spent}: {$problem}";
        }

        File::put("{$directory}/claude.patch", $patch);

        try {
            $this->checkout->applyPatch($repository, $clone, "{$directory}/claude.patch");
        } catch (CheckoutFailed $exception) {
            return "Claude's update did not apply{$spent}: ".mb_substr($secrets->filter($exception->getMessage()), 0, 500);
        }

        // What git staged, whatever the patch said of itself.
        $problem = $this->stagedProblem($this->checkout->stagedChanges($repository, $clone));

        if ($problem !== null) {
            return "Claude's update was not used{$spent}: ".$secrets->filter($problem);
        }

        $after = $this->plain("{$clone}/composer.lock");
        $locked = $after === null ? null : json_decode($after, true);

        if (! is_array($locked) || ! is_array($locked['packages'] ?? null) || ! $this->readsAsLock($locked)) {
            return "Claude's update leaves no composer.lock that reads as one{$spent}.";
        }

        $remaining = $this->audit->advisories($after);
        $resolved = array_values(array_filter($found, fn (array $advisory): bool => ! in_array($this->name($advisory), array_map($this->name(...), $remaining), true)));

        if ($resolved === []) {
            return "Claude's update leaves every advisory{$spent}.";
        }

        $title = $this->title($resolved);
        $open = $this->openOne($host, $branch);

        // Asked for once, and the pull request of that request was merged or
        // closed while Claude worked: the request is over, and nothing is pushed.
        if ($open === null && $repository->security_update_asked && DependencyAudit::mode($repository) !== DependencyAudit::FIX && $repository->security_update_pull_request !== null) {
            $this->settle($repository, null, null, null);

            return true;
        }

        // The pull request that is open may be Composer's, ready to merge: it is
        // closed rather than given code that only a draft may carry.
        if ($open !== null) {
            $host->addPullRequestComment((string) $open, 'This update is made again for the lock file and advisories on the main branch now, by Claude, and it changes more than composer.lock: it is opened as a draft pull request in place of this one.');
            $host->closePullRequest($open);
            $open = null;
        }

        try {
            $this->checkout->pushStaged($repository, $clone, $branch, $title);
        } catch (CheckoutFailed $exception) {
            return "Claude's update could not be pushed to {$branch}{$spent}. The connection's token needs write access to the repository's contents. ".$exception->getMessage();
        }

        $description = $secrets->filter($this->description($this->changes($before, $after), $resolved, $remaining, $main, ['summary' => $summary, 'to_check' => $toCheck, 'cost' => $cost]));
        $open = (int) $host->openPullRequest($branch, $main, $title, $description, true)['id'];

        $this->settle($repository, self::OPEN, "Made by Claude{$spent}: a draft to check before merging.".($remaining === [] ? '' : ' '.count($remaining).' advisory(ies) stay after it.'), $key, $open);

        return true;
    }

    /**
     * What Claude Code is started with: the team's Anthropic credentials and
     * settings alone, not the other providers' keys. Null without them.
     *
     * @return array<string, string>|null
     */
    protected function claudeEnvironment(Repository $repository): ?array
    {
        $environment = array_filter(
            $this->credentials->environment($repository->tenant, ReviewProvider::ClaudeCode->value),
            fn (string $name): bool => preg_match('/^(ANTHROPIC_[A-Z0-9_]+|CLAUDE_CODE_[A-Z0-9_]+)$/', $name) === 1,
            ARRAY_FILTER_USE_KEY,
        );

        return array_key_exists('ANTHROPIC_API_KEY', $environment) || array_key_exists('CLAUDE_CODE_OAUTH_TOKEN', $environment) ? $environment : null;
    }

    /**
     * Whether Claude is still to be asked about what the main branch has: the
     * repository asks for it, Composer could not, and these advisories were not
     * put to Claude yet, as when the setting was turned on after.
     *
     * @param  list<array<string, mixed>>  $found
     */
    protected function claudeOwed(Repository $repository, array $found): bool
    {
        return $repository->asksClaudeForSecurityUpdates() && $found !== []
            && $repository->security_update_status === self::IMPOSSIBLE
            && $repository->security_update_agent_for !== $this->claudeFor($found)
            // Not without a connection to ask with: every audit would run Composer again for nothing.
            && $this->claudeEnvironment($repository) !== null;
    }

    /**
     * The advisories Claude is asked about, as one key.
     *
     * @param  list<array<string, mixed>>  $found
     */
    protected function claudeFor(array $found): string
    {
        // With the versions each names: a corrected range is another question.
        $names = array_values(array_unique(array_map(fn (array $advisory): string => $this->name($advisory).':'.($advisory['affected_versions'] ?? ''), $found)));
        sort($names);

        return hash('sha256', implode("\n", $names));
    }

    /**
     * Why Claude's patch is not used, or null: one that touches what the host
     * runs with the repository's secrets once the branch is pushed, a link, a
     * path git has to quote, or that holds a credential Claude was started with.
     *
     * @param  array<string, string>  $environment
     */
    protected function patchProblem(string $patch, array $environment): ?string
    {
        foreach ($environment as $value) {
            if (strlen($value) >= 16 && str_contains($patch, $value)) {
                return 'it holds a credential it was started with.';
            }
        }

        if (preg_match('/^((new file mode|new mode|old mode|deleted file mode) 120000|index [0-9a-f]+\.\.[0-9a-f]+ 120000)$/m', $patch) === 1) {
            return 'it adds or changes a symbolic link.';
        }

        $paths = [];

        foreach (preg_split('/\R/', $patch) ?: [] as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                if (preg_match('#^diff --git a/(\S+) b/(\S+)$#', $line, $match) !== 1) {
                    return 'it changes a path that git has to quote.';
                }

                array_push($paths, $match[1], $match[2]);
            } elseif (preg_match('/^(rename|copy) (from|to) (.+)$/', $line, $match) === 1) {
                $paths[] = $match[3];
            }
        }

        if (! in_array('composer.lock', $paths, true)) {
            return 'it does not change composer.lock.';
        }

        foreach (array_unique($paths) as $path) {
            if (preg_match(self::UNTOUCHABLE, $path) === 1 || str_contains($path, '..')) {
                return "it changes {$path}, which only a person changes.";
            }
        }

        return null;
    }

    /**
     * Why what git staged from Claude's patch is not used, or null: as for the
     * patch itself, read from the clone's own index.
     *
     * @param  list<array{old: string, new: string, path: string}>  $changes
     */
    protected function stagedProblem(array $changes): ?string
    {
        if (! in_array('composer.lock', array_column($changes, 'path'), true)) {
            return 'it does not change composer.lock.';
        }

        foreach ($changes as ['old' => $old, 'new' => $new, 'path' => $path]) {
            if (preg_match(self::UNTOUCHABLE, $path) === 1) {
                return "it changes {$path}, which only a person changes.";
            }

            // A link, or another repository's commit.
            if (in_array('120000', [$old, $new], true) || in_array('160000', [$old, $new], true)) {
                return "it changes {$path}, which is a link or a submodule.";
            }
        }

        return null;
    }

    /**
     * Whether every package a lock file lists has its name and a version Composer
     * reads, in both of its lists: one without would read as no package at all.
     *
     * @param  array<mixed>  $locked
     */
    protected function readsAsLock(array $locked): bool
    {
        foreach (['packages', 'packages-dev'] as $list) {
            if (! array_key_exists($list, $locked)) {
                continue;
            }

            if (! is_array($locked[$list])) {
                return false;
            }

            foreach ($locked[$list] as $package) {
                if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version'] ?? null)) {
                    return false;
                }

                // A version Composer itself would read: one it cannot reads as no advisory at all.
                try {
                    (new VersionParser)->normalize($package['version']);
                } catch (UnexpectedValueException) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Claude's own words for the pull request: Markdown, without a mention that
     * notifies someone, HTML, or an image loaded from elsewhere.
     */
    protected function claudeText(string $text): string
    {
        $text = (string) preg_replace('/(?<![\w`])@(?=\w)/u', "@\u{200B}", mb_substr(trim($text), 0, self::SUMMARY_LENGTH));

        return str_replace(['<', '>', '!['], ['&lt;', '&gt;', '!\['], $text);
    }

    /**
     * Closes the branch's pull request where it is open, and says why on it.
     */
    protected function close(SourceControl&OpensPullRequests $host, string $branch, string $why): void
    {
        $id = $this->openOne($host, $branch);

        if ($id !== null) {
            $host->addPullRequestComment((string) $id, $why);
            $host->closePullRequest($id);
        }
    }

    /**
     * The open pull request of the branch, by its number.
     */
    protected function openOne(SourceControl&OpensPullRequests $host, string $branch): ?int
    {
        $open = $host->findOpenPullRequestFromBranch($branch);

        return $open === null ? null : (int) $open['id'];
    }

    /**
     * The repository's host, where this application may open a pull request on it.
     */
    protected function host(Repository $repository): (SourceControl&OpensPullRequests)|null
    {
        return self::publisher($repository);
    }

    /**
     * The same, for what is asked before there is anything to run: a connection
     * that only reads, or a host without pull requests, opens none.
     */
    protected static function publisher(Repository $repository): (SourceControl&OpensPullRequests)|null
    {
        $client = $repository->sourceControl();

        return $client instanceof OpensPullRequests && $client->publishes() ? $client : null;
    }

    protected function settle(Repository $repository, ?string $status, ?string $note, ?string $key, ?int $pullRequest = null): void
    {
        $this->log?->note('── ended: '.($status ?? 'nothing to do').' ──'.($pullRequest === null ? '' : " Pull request #{$pullRequest}.").($note === null ? '' : "\n{$note}"));

        $repository->forceFill([
            'security_update_status' => $status,
            'security_update_note' => $note,
            'security_update_key' => $key,
            'security_update_pull_request' => $pullRequest,
            // With nothing left to tell, what a person asked for is over too.
            'security_update_asked' => $status !== null && $repository->security_update_asked,
            'security_update_at' => $status === null ? null : now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $advisory
     */
    protected function name(array $advisory): string
    {
        return "{$advisory['package']}:{$advisory['advisory_id']}";
    }

    /**
     * What differs between two lock files, by package.
     *
     * @return array{updated: list<array{0: string, 1: string, 2: string}>, added: list<string>, removed: list<string>}
     */
    protected function changes(string $before, string $after): array
    {
        $from = $this->audit->lockedPackages($before);
        $to = $this->audit->lockedPackages($after);
        $updated = [];

        foreach ($to as $package => ['version' => $version, 'reference' => $reference]) {
            if (! isset($from[$package])) {
                continue;
            }

            if ($from[$package]['version'] !== $version) {
                $updated[] = [$package, $from[$package]['version'], $version];
            } elseif ($from[$package]['reference'] !== $reference) {
                // The same version at another commit, as a package that follows a branch: said too.
                $updated[] = [$package, $version.' ('.substr((string) $from[$package]['reference'], 0, 7).')', $version.' ('.substr((string) $reference, 0, 7).')'];
            }
        }

        return ['updated' => $updated, 'added' => array_keys(array_diff_key($to, $from)), 'removed' => array_keys(array_diff_key($from, $to))];
    }

    /**
     * @param  list<array<string, mixed>>  $resolved
     */
    protected function title(array $resolved): string
    {
        $packages = array_values(array_unique(array_column($resolved, 'package')));

        return count($packages) === 1 ? "Security update of {$packages[0]}" : 'Security updates of '.count($packages).' Composer packages';
    }

    /**
     * @param  array{updated: list<array{0: string, 1: string, 2: string}>, added: list<string>, removed: list<string>}  $changes
     * @param  list<array<string, mixed>>  $resolved
     * @param  list<array<string, mixed>>  $remaining
     * @param  array{summary: string, to_check: list<string>, cost: float|null}|null  $claude  what Claude said of the update it made, where it made it
     */
    protected function description(array $changes, array $resolved, array $remaining, string $main, ?array $claude = null): string
    {
        $lines = $claude === null ? [
            'Moves the Composer packages that have a security advisory to a version without one. Only `composer.lock` changes, and every package the table does not name stays exactly as it was locked.',
            '',
        ] : [
            'Moves the Composer packages that have a security advisory to a version without one. Composer could not within `composer.json`, so Claude raised the constraints that held them back and changed the code where the new versions needed it. **A draft: check it before merging.**',
            '',
            '### What Claude did',
            '',
            $claude['summary'] === '' ? 'Claude said nothing of it.' : $this->claudeText($claude['summary']),
            '',
            ...($claude['to_check'] === [] ? [] : ['### To check', '', ...array_map(fn (string $item): string => '- '.$this->claudeText($this->plainText($item)), $claude['to_check']), '']),
            '### Packages',
            '',
        ];

        $lines = [
            ...$lines,
            '| Package | From | To |',
            '|---|---|---|',
            ...array_map(fn (array $change): string => "| `{$this->plainText($change[0])}` | {$this->plainText($change[1])} | {$this->plainText($change[2])} |", $changes['updated']),
            '',
            '**Advisories this resolves**',
            '',
            ...array_map($this->advisoryLine(...), $resolved),
        ];

        if ($remaining !== []) {
            array_push($lines, '', '**Still affected after this**, since no version without the advisory fits `composer.json`:', '', ...array_map($this->advisoryLine(...), $remaining));
        }

        foreach (['added' => 'Added, as a newer version requires them', 'removed' => 'Removed, as nothing requires them any more'] as $kind => $label) {
            if ($changes[$kind] !== []) {
                array_push($lines, '', "{$label}: ".implode(', ', array_map(fn (string $package): string => "`{$this->plainText($package)}`", $changes[$kind])).'.');
            }
        }

        array_push($lines, '', '---', $claude === null
            ? "Made by Review Central with `composer update --minimal-changes` for the packages above, without installing or running anything of the project. It is built again from `{$this->plainText($main)}` when the lock file there or the advisories change. Closed without a merge, it stays closed until then."
            : 'Made by Review Central with Claude Code'.($claude['cost'] === null ? '' : sprintf(' for $%.2f', $claude['cost'])).', which read the packages\' code and ran nothing of the project. Claude is asked once for the same advisories: closed without a merge, this is not made again until they change.');

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $advisory
     */
    protected function advisoryLine(array $advisory): string
    {
        $title = $this->plainText((string) $advisory['title']);
        $details = implode(', ', array_filter([$advisory['cve'] ?? null, $advisory['severity'] ?? null]));

        return "- `{$this->plainText((string) $advisory['package'])}` {$this->plainText((string) $advisory['version'])}: "
            .(is_string($advisory['link'] ?? null) && preg_match('#^https://[^\s()<>]+$#', $advisory['link']) === 1 ? "[{$title}]({$advisory['link']})" : $title)
            .($details === '' ? '' : " ({$this->plainText($details)})");
    }

    /**
     * Text from a lock file or an advisory, without what Markdown would read as
     * a table cell, a link or code.
     */
    protected function plainText(string $text): string
    {
        return trim(str_replace(['|', '[', ']', '`', '<', '>', "\r", "\n"], ['/', '(', ')', "'", '(', ')', ' ', ' '], $text));
    }
}
