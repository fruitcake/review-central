<?php

declare(strict_types=1);

namespace App\Runners\Security;

use App\Exceptions\CheckoutFailed;
use App\Jobs\RunSecurityAuditFix;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\SecurityAudit;
use App\Runners\Container\Checkout;
use App\Runners\Container\Sandbox;
use App\Runners\Container\Sandboxes;
use App\SourceControl\OpensPullRequests;
use App\SourceControl\SourceControl;
use App\Support\SecretFilter;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * The fix of what a custom security audit found in a repository, made by Claude
 * when a person asks for it, and opened as a draft pull request.
 *
 * Claude works in a sandbox, on a copy of the branch the audit read without its
 * git directory, with the issue and the audit's report: it adds the guards that
 * are missing and updates the dependency where a fixed version fits. Its change
 * comes back as a patch the worker checks by the rules of AgentPatch, applies to
 * a clone no sandbox touched, and pushes to a branch of this application's own,
 * one per audit. The host's token never enters the sandbox.
 */
class SecurityAuditFix
{
    /** A job is making the fix. */
    public const QUEUED = 'queued';

    /** The draft pull request with the fix is open. */
    public const OPEN = 'open';

    /** Claude found no fix within reason, and said why. */
    public const GAVE_UP = 'gave_up';

    /** It could not be made or opened. */
    public const FAILED = 'failed';

    /**
     * Why it was not made, where that is this application's to say rather than
     * Claude's or the host's: kept as a code, and said in the reader's language.
     */
    public const REMOVED = 'removed';

    public const NO_PULL_REQUESTS = 'no_pull_requests';

    public const NO_ANTHROPIC = 'no_anthropic';

    public const LEFT_DRAFT = 'left_draft';

    public const DID_NOT_FINISH = 'did_not_finish';

    public const PATCH_REFUSED = 'patch_refused';

    public const PUSH_REFUSED = 'push_refused';

    /** The most of what went wrong that is kept as the note. */
    protected const NOTE_LENGTH = 1500;

    /** The files the worker hands over and reads back: whatever the project has under these names goes first. */
    protected const WORKER_FILES = ['.review', '.review/skill', 'security-audit.issue.md', 'security-audit.report.json', 'security-audit.tracked', 'security-audit.result', 'security-audit.patch', 'security-audit.agent.json', 'security-audit.log', 'security-audit.transcript.jsonl'];

    public function __construct(
        protected Checkout $checkout,
        protected Sandbox $sandbox,
        protected Sandboxes $sandboxes,
        protected AgentPatch $patches,
    ) {}

    /**
     * Whether a fix can be asked for after this run: a custom audit that finished
     * with findings, and no fix of it being made.
     */
    public static function askable(ReviewRun $run): bool
    {
        return $run->security_audit_id !== null
            && $run->kind === SecurityReview::KIND
            && $run->status === ReviewRun::STATUS_UNPUBLISHED
            && $run->commit !== ''
            && ($run->findings ?? []) !== []
            && ($run->audit_fix['status'] ?? null) !== self::QUEUED;
    }

    /**
     * Queues the fix of a run's findings. Where the queue refuses it, the run
     * keeps what it had, its pull request too, so it can be asked again.
     *
     * @throws Throwable when the job could not be queued
     */
    public function request(ReviewRun $run): void
    {
        $before = $run->audit_fix;
        $run->forceFill(['audit_fix' => array_filter([
            'status' => self::QUEUED,
            'pull_request' => $before['pull_request'] ?? null,
            'url' => $before['url'] ?? null,
            'at' => now()->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null)])->save();

        try {
            RunSecurityAuditFix::dispatch((int) $run->getKey())
                ->onConnection(config('review.container.connection') ?: null)
                // Beside the security updates, on the queue they share: one at a time.
                ->onQueue(config('review.security_updates.queue'));
        } catch (Throwable $exception) {
            $run->forceFill(['audit_fix' => $before])->save();

            throw $exception;
        }
    }

    /**
     * Has Claude make the fix, and opens it as a draft pull request.
     */
    public function run(ReviewRun $run): void
    {
        $repository = $run->repository;
        $issue = self::issue($run);

        // An audit removed while the fix waited is not acted on, whatever the run kept of it.
        if ($repository->trashed() || $issue === null || $run->securityAudit === null) {
            $this->settle($run, self::FAILED, null, reason: self::REMOVED);

            return;
        }

        $host = $this->host($repository);

        if ($host === null) {
            $this->settle($run, self::FAILED, null, reason: self::NO_PULL_REQUESTS);

            return;
        }

        $environment = $this->patches->environment($repository);

        if ($environment === null) {
            $this->settle($run, self::FAILED, null, reason: self::NO_ANTHROPIC);

            return;
        }

        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-audit-fix-{$run->getKey()}";
        $secrets = SecretFilter::forTenant($repository->tenant_id);

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);

            $clone = "{$directory}/clone";
            $work = "{$directory}/claude";
            $branch = self::branch($run);

            // A pull request of the branch that left draft is a person's now: its
            // commits are not pushed over, and no budget is spent on a fix for it.
            $open = $host->findOpenPullRequestFromBranch($branch);

            if ($open !== null && ($open['draft'] ?? false) !== true) {
                $id = (int) $open['id'];
                $this->settle($run, self::FAILED, null, null, $id, $host->pullRequestUrl($id), self::LEFT_DRAFT);

                return;
            }

            $commit = $this->checkout->clone($repository, $run->branch, null, $clone);
            $tracked = $this->checkout->trackedFiles($repository, $clone);
            $this->checkout->export($clone, $work);

            foreach (self::WORKER_FILES as $path) {
                if (is_link("{$work}/{$path}") || is_file("{$work}/{$path}")) {
                    unlink("{$work}/{$path}");
                }
            }

            File::ensureDirectoryExists("{$work}/.review/skill");
            File::put("{$work}/security-audit.issue.md", SecurityAudit::issueText($issue));
            // The worker's own names are gone from the copy: listed, git could not stage them.
            File::put("{$work}/security-audit.tracked", implode("\0", array_filter($tracked, fn (string $path): bool => ! in_array(explode('/', $path)[0], self::WORKER_FILES, true))));
            File::put("{$work}/security-audit.report.json", (string) json_encode([
                'commit' => $run->commit,
                'summary' => $run->summary,
                'findings' => $run->findings,
                'manual_review' => $run->manual_review,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $result = $this->sandboxes->for(null, $repository, $this->sandbox)->run(
                "review-{$repository->getKey()}-audit-fix-{$run->getKey()}",
                'sh .review/skill/security-audit-fix.sh',
                $work,
                $environment + array_filter([
                    'CI' => 'true',
                    'SECURITY_AUDIT_FIX_BUDGET' => (string) config('review.security_audits.fix_budget'),
                    'SECURITY_AUDIT_FIX_MODEL' => (string) config('review.security_audits.fix_model'),
                ], fn (string $value): bool => preg_match('/^[A-Za-z0-9._:\/@\[\]-]+$/', $value) === 1),
                trusted: false,
                timeout: (int) config('review.security_audits.fix_timeout'),
            );

            $ended = trim((string) $this->plain("{$work}/security-audit.result", 100));
            $answer = json_decode((string) $this->plain("{$work}/security-audit.agent.json", 1_000_000), true);
            $output = is_array($answer) && is_array($answer['output'] ?? null) ? $answer['output'] : [];
            $cost = is_array($answer) && is_numeric($answer['cost'] ?? null) ? (float) $answer['cost'] : null;
            $summary = is_string($output['summary'] ?? null) ? trim($output['summary']) : '';
            $toCheck = array_values(array_filter((array) ($output['to_check'] ?? []), fn (mixed $item): bool => is_string($item) && trim($item) !== ''));

            if ($ended === 'gave_up') {
                $this->settle($run, self::GAVE_UP, mb_substr($secrets->filter($summary === '' ? 'Claude ended without saying why.' : $summary), 0, AgentPatch::TEXT_LENGTH), $cost);

                return;
            }

            $patch = $ended === 'resolved' && $result->successful() ? $this->plain("{$work}/security-audit.patch", 5_000_000) : null;

            if ($patch === null || trim($patch) === '') {
                $log = trim((string) ($this->plain("{$work}/security-audit.log", 500_000) ?? $result->output().$result->errorOutput()));
                $this->settle($run, self::FAILED, 'Claude\'s fix did not finish: '.($log === '' ? 'it left nothing to say why.' : mb_substr($secrets->filter($log), -self::NOTE_LENGTH)), $cost);

                return;
            }

            $problem = $this->patches->patchProblem($patch, $environment);

            if ($problem !== null) {
                $this->settle($run, self::FAILED, $problem, $cost, reason: self::PATCH_REFUSED);

                return;
            }

            File::put("{$directory}/claude.patch", $patch);

            try {
                $this->checkout->applyPatch($repository, $clone, "{$directory}/claude.patch");
            } catch (CheckoutFailed $exception) {
                $this->settle($run, self::FAILED, 'Claude\'s fix did not apply: '.mb_substr($secrets->filter($exception->getMessage()), 0, 500), $cost);

                return;
            }

            // What git staged, whatever the patch said of itself.
            $staged = $this->checkout->stagedChanges($repository, $clone);
            $problem = $this->patches->stagedProblem($staged);

            if ($problem === null && in_array('composer.lock', array_column($staged, 'path'), true)) {
                $locked = json_decode((string) $this->plain("{$clone}/composer.lock"), true);
                $problem = is_array($locked) && is_array($locked['packages'] ?? null) && $this->patches->readsAsLock($locked) ? null : 'it leaves no composer.lock that reads as one.';
            }

            if ($problem !== null) {
                $this->settle($run, self::FAILED, $secrets->filter($problem), $cost, reason: self::PATCH_REFUSED);

                return;
            }

            $title = mb_substr("Security fix: {$issue['title']}", 0, 200);

            // Looked up again: it may have left draft while Claude worked.
            $open = $host->findOpenPullRequestFromBranch($branch);

            if ($open !== null && ($open['draft'] ?? false) !== true) {
                $id = (int) $open['id'];
                $this->settle($run, self::FAILED, null, $cost, $id, $host->pullRequestUrl($id), self::LEFT_DRAFT);

                return;
            }

            try {
                $this->checkout->pushStaged($repository, $clone, $branch, $title);
            } catch (CheckoutFailed $exception) {
                $this->settle($run, self::FAILED, mb_substr($secrets->filter($exception->getMessage()), 0, 500), $cost, reason: self::PUSH_REFUSED);

                return;
            }

            $description = $secrets->filter($this->description($issue, $run, $commit, $summary, $toCheck, $cost));

            if ($open !== null) {
                // The branch was pushed over: the same pull request carries the new fix.
                $id = (int) $open['id'];
                $answer = $host->updatePullRequestDescription((string) $id, $title, $description);

                if (! $answer->successful()) {
                    $this->settle($run, self::FAILED, "The fix was pushed, but the host refused the new title and description of its pull request ({$answer->describe()}).", $cost, $id, $host->pullRequestUrl($id));

                    return;
                }

                $this->settle($run, self::OPEN, null, $cost, $id, $host->pullRequestUrl($id));

                return;
            }

            ['id' => $id, 'url' => $url] = $host->openPullRequest($branch, $run->branch, $title, $description, true);

            $this->settle($run, self::OPEN, null, $cost, (int) $id, $url);
        } catch (Throwable $exception) {
            report($exception);

            $this->settle($run, self::FAILED, class_basename($exception).': '.mb_substr($secrets->filter($exception->getMessage()), 0, 500));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * Ends a fix whose job died, so it does not stay queued for ever.
     */
    public function abandon(ReviewRun $run): void
    {
        if (($run->audit_fix['status'] ?? null) === self::QUEUED) {
            $this->settle($run, self::FAILED, null, null, $run->audit_fix['pull_request'] ?? null, $run->audit_fix['url'] ?? null, self::DID_NOT_FINISH);
        }
    }

    /**
     * The branch of a run's fix: this application's own, one per run, so a fix
     * for another branch of the repository is a pull request of its own. Pushed
     * over when the fix is asked for again, while its pull request is a draft.
     */
    public static function branch(ReviewRun $run): string
    {
        return rtrim((string) config('review.security_audits.branch'), '/-')."-{$run->security_audit_id}-{$run->getKey()}";
    }

    /**
     * What the run was told: kept with it when it was queued, else the audit as
     * it reads now, for a run from before that was kept; null with neither.
     *
     * @return array{title: string, prompt: string}|null
     */
    public static function issue(ReviewRun $run): ?array
    {
        $kept = $run->context['security_audit'] ?? null;

        if (is_array($kept) && is_string($kept['title'] ?? null) && is_string($kept['prompt'] ?? null)) {
            return ['title' => $kept['title'], 'prompt' => $kept['prompt']];
        }

        return $run->securityAudit?->issue();
    }

    /**
     * @param  array{title: string, prompt: string}  $issue
     * @param  list<string>  $toCheck
     * @param  string  $commit  the commit the fix was made on, which may be past the one the audit read
     */
    protected function description(array $issue, ReviewRun $run, string $commit, string $summary, array $toCheck, ?float $cost): string
    {
        $findings = array_map(
            fn (array $finding): string => '- '.$this->patches->text(trim(($finding['severity'] ?? '').' '.($finding['title'] ?? ''))).(isset($finding['path']) ? ' (`'.str_replace('`', '', (string) $finding['path']).(isset($finding['line']) ? ':'.(int) $finding['line'] : '').'`)' : ''),
            array_values(array_filter($run->findings ?? [], 'is_array')),
        );

        return implode("\n", [
            'The fix Claude made for what the security audit **'.$this->patches->text($issue['title']).'** found in this repository, at '.substr($run->commit, 0, 12)
                .($commit === $run->commit ? '' : '; the fix is made on '.substr($commit, 0, 12).', where the branch is now')
                .'. **A draft: check it before merging.**',
            '',
            '### What the audit found',
            '',
            ...$findings,
            '',
            '### What Claude changed',
            '',
            $summary === '' ? 'Claude said nothing of it.' : $this->patches->text($summary),
            '',
            ...($toCheck === [] ? [] : ['### To check', '', ...array_map(fn (string $item): string => '- '.$this->patches->text((string) preg_replace('/\s+/', ' ', $item)), $toCheck), '']),
            '---',
            '',
            'Made by Review Central'.($cost === null ? '' : sprintf(', for $%.2f', $cost)).'.',
        ]);
    }

    /**
     * @param  string|null  $note  what Claude or the host said, as it said it
     * @param  string|null  $reason  why, where it is this application's own to say: one of the codes above
     */
    protected function settle(ReviewRun $run, string $status, ?string $note, ?float $cost = null, ?int $pullRequest = null, ?string $url = null, ?string $reason = null): void
    {
        $run->forceFill(['audit_fix' => array_filter([
            'status' => $status,
            'reason' => $reason,
            'pull_request' => $pullRequest,
            'url' => $url,
            'note' => $note,
            'cost' => $cost,
            'at' => now()->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null)])->save();
    }

    /**
     * The repository's host, where this application may open a pull request on it.
     */
    protected function host(Repository $repository): (SourceControl&OpensPullRequests)|null
    {
        $client = $repository->sourceControl();

        return $client instanceof OpensPullRequests && $client->publishes() ? $client : null;
    }

    protected function plain(string $path, int $limit = 20_000_000): ?string
    {
        return is_file($path) && ! is_link($path) && filesize($path) <= $limit ? (string) File::get($path) : null;
    }
}
