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

    /** The most of what went wrong that is kept as the note. */
    protected const NOTE_LENGTH = 1500;

    /** The files the worker hands over and reads back: whatever the project has under these names goes first. */
    protected const WORKER_FILES = ['.review', '.review/skill', 'security-audit.issue.md', 'security-audit.report.json', 'security-audit.result', 'security-audit.patch', 'security-audit.agent.json', 'security-audit.log', 'security-audit.transcript.jsonl'];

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
     * Queues the fix of a run's findings.
     */
    public function request(ReviewRun $run): void
    {
        $run->forceFill(['audit_fix' => ['status' => self::QUEUED, 'at' => now()->toIso8601String()]])->save();

        RunSecurityAuditFix::dispatch((int) $run->getKey())
            ->onConnection(config('review.container.connection') ?: null)
            // Beside the security updates, on the queue they share: one at a time.
            ->onQueue(config('review.security_updates.queue'));
    }

    /**
     * Has Claude make the fix, and opens it as a draft pull request.
     */
    public function run(ReviewRun $run): void
    {
        $repository = $run->repository;
        $audit = $run->securityAudit;

        if ($repository->trashed() || $audit === null) {
            $this->settle($run, self::FAILED, 'The repository or the audit was removed while the fix waited.');

            return;
        }

        $host = $this->host($repository);

        if ($host === null) {
            $this->settle($run, self::FAILED, 'This repository\'s connection opens no pull requests: it may only read, or its host has none.');

            return;
        }

        $environment = $this->patches->environment($repository);

        if ($environment === null) {
            $this->settle($run, self::FAILED, 'This team has no Anthropic connection, which a fix needs. Add one under AI providers.');

            return;
        }

        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-audit-fix-{$run->getKey()}";
        $secrets = SecretFilter::forTenant($repository->tenant_id);

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);

            $clone = "{$directory}/clone";
            $work = "{$directory}/claude";
            $commit = $this->checkout->clone($repository, $run->branch, null, $clone);
            $this->checkout->export($clone, $work);

            foreach (self::WORKER_FILES as $path) {
                if (is_link("{$work}/{$path}") || is_file("{$work}/{$path}")) {
                    unlink("{$work}/{$path}");
                }
            }

            File::ensureDirectoryExists("{$work}/.review/skill");
            File::put("{$work}/security-audit.issue.md", "# {$audit->title}\n\n".trim($audit->prompt)."\n");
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
                $this->settle($run, self::FAILED, "Claude's fix was not used: {$problem}", $cost);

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
                $this->settle($run, self::FAILED, "Claude's fix was not used: ".$secrets->filter($problem), $cost);

                return;
            }

            $branch = self::branch($audit);
            $title = mb_substr("Security fix: {$audit->title}", 0, 200);

            try {
                $this->checkout->pushStaged($repository, $clone, $branch, $title);
            } catch (CheckoutFailed $exception) {
                $this->settle($run, self::FAILED, "The fix could not be pushed to {$branch}. The connection's token needs write access to the repository's contents. ".mb_substr($secrets->filter($exception->getMessage()), 0, 500), $cost);

                return;
            }

            $description = $secrets->filter($this->description($audit, $run, $commit, $summary, $toCheck, $cost));
            $open = $host->findOpenPullRequestFromBranch($branch);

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
            $this->settle($run, self::FAILED, 'The fix did not finish.');
        }
    }

    /**
     * The branch of an audit's fixes: this application's own, one per audit in
     * each repository, pushed over each time.
     */
    public static function branch(SecurityAudit $audit): string
    {
        return rtrim((string) config('review.security_audits.branch'), '/-').'-'.$audit->getKey();
    }

    /**
     * @param  list<string>  $toCheck
     */
    protected function description(SecurityAudit $audit, ReviewRun $run, string $commit, string $summary, array $toCheck, ?float $cost): string
    {
        $findings = array_map(
            fn (array $finding): string => '- '.$this->patches->text(trim(($finding['severity'] ?? '').' '.($finding['title'] ?? ''))).(isset($finding['path']) ? ' (`'.str_replace('`', '', (string) $finding['path']).(isset($finding['line']) ? ':'.(int) $finding['line'] : '').'`)' : ''),
            array_values(array_filter($run->findings ?? [], 'is_array')),
        );

        return implode("\n", [
            'The fix Claude made for what the security audit **'.$this->patches->text($audit->title).'** found in this repository, at '.substr($commit, 0, 12).'. **A draft: check it before merging.**',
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

    protected function settle(ReviewRun $run, string $status, ?string $note, ?float $cost = null, ?int $pullRequest = null, ?string $url = null): void
    {
        $run->forceFill(['audit_fix' => array_filter([
            'status' => $status,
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
