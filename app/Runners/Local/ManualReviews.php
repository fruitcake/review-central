<?php

declare(strict_types=1);

namespace App\Runners\Local;

use App\Enums\BuildState;
use App\Enums\ManualReviewAccess;
use App\Enums\ReviewProvider;
use App\Exceptions\ActionRefused;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Runners\Container\Precheck;
use App\Runners\Container\Report;
use App\Runners\Container\RunLog;
use App\Runners\KeepsRuns;
use App\Runners\QueuedRuns;
use App\Runners\RunConclusion;
use App\Services\PullRequestFeedback;
use App\Services\RelevantRepositories;
use App\Services\RepositoryAccess;
use App\Services\ReviewStops;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * A review someone of the tenant does by hand, in their own coding agent and
 * checkout, without a sandbox: this server opens it as it opens any review,
 * deciding, gathering and locking, hands over what the reviewer reads, and files
 * the report that comes back, read as data, as the review of the pull request.
 *
 * As with a machine of the team's own, the team trusts what comes back: who may
 * open one is the tenant's choice, its admins unless it chose more, and the run's
 * log names who did.
 */
class ManualReviews
{
    use KeepsRuns;

    public const RUNNER = 'manual';

    /**
     * Seconds the review is held for the person who opened it. Nobody says they
     * are still at it, so a review that is never sent back frees the pull request
     * after this.
     */
    public const HOLD_SECONDS = 3600;

    public const REVIEWING = 'Reviewing by hand';

    public function __construct(
        protected Precheck $precheck,
        protected Report $report,
        protected QueuedRuns $queued,
        protected RunConclusion $conclusion,
        protected ReviewStops $stops,
        protected RunLog $log,
        protected RepositoryAccess $access,
        protected RelevantRepositories $relevant,
    ) {}

    public function lifetime(Repository $repository): int
    {
        return self::HOLD_SECONDS;
    }

    /**
     * Opens the review of the pull request's head for the user, and hands them
     * what the reviewer reads.
     *
     * @return array<string, mixed>
     *
     * @throws ActionRefused when the user may not, or there is nothing to review now
     */
    public function start(User $user, Repository $repository, ?int $pullRequestId, ?string $branch): array
    {
        if (! $this->mayStart($user, $repository)) {
            throw new ActionRefused(match ($repository->tenant->manual_review) {
                ManualReviewAccess::Contributors => "In {$repository->tenant->name} only an admin, or someone who works on {$repository->fullName()}, may review a pull request by hand.",
                default => "In {$repository->tenant->name} only an admin may review a pull request by hand. An admin can let more people under Review defaults.",
            });
        }

        // The host is asked whether it is open when the review is put on record.
        $branch = app(PullRequestFeedback::class)->resolve($repository, $pullRequestId, $branch)['branch'];

        if (! is_string($branch) || $branch === '') {
            throw new ActionRefused('Name the pull request by its number or its branch.');
        }
        $build = $this->nextBuild($repository);
        $this->markRunning($repository, $build);

        $commit = $this->queued->announce($repository, $branch, null, $build, self::REVIEWING, self::RUNNER);

        if ($commit === null) {
            $this->markEnded($repository, $build);

            throw new ActionRefused("The review of {$branch} could not be put on record: the host did not answer, or has no open pull request for it.");
        }

        $directory = $this->directory();
        $log = $this->log->writer((int) $repository->getKey(), $build);
        $needed = false;
        $handed = false;

        try {
            $log?->note("Opened by hand by {$user->name}, to review in their own setup without a sandbox.");
            $log?->note('── precheck ──');

            $outcome = $this->precheck->run($repository, $branch, $commit, $build, $directory, null, $log, self::RUNNER, [ReviewProvider::ClaudeCode->value]);
            $needed = $outcome['REVIEW_NEEDED'] === 'true';

            if (! $needed) {
                $this->queued->close($repository, $build, ReviewRun::STATUS_SKIPPED, 'Nothing to review');

                throw new ActionRefused('There is nothing to review now: the head was reviewed already and nobody commented since, the pull request is a draft, or another review of it is running. The run\'s log says which.');
            }

            $files = [];

            foreach ((new Finder)->files()->ignoreDotFiles(false)->in($directory) as $file) {
                $files[$file->getRelativePathname()] = $file->getContents();
            }

            $run = ReviewRun::query()
                ->where('repository_id', $repository->getKey())
                ->where('commit', $commit)
                ->where('build_number', $build)
                ->firstOrFail();

            Cache::put(self::holderKey($run), $user->getKey(), self::HOLD_SECONDS);
            $this->conclusion->show($repository, $commit, $build, BuildState::InProgress, self::REVIEWING);
            $log?->note('── review ──');
            $handed = true;

            $context = json_decode($files['review-context.json'] ?? '', true);
            $skill = $files['.review-instructions/skill.md'] ?? File::get(resource_path('review/skill/SKILL.md'));
            unset($files['.review-instructions/skill.md']);

            return [
                'run' => $run->uuid,
                'repository' => $repository->fullName(),
                'pull_request_id' => (int) $outcome['REVIEW_PR_ID'],
                'branch' => $branch,
                'commit' => $commit,
                'destination_branch' => $outcome['REVIEW_DESTINATION_BRANCH'],
                'held_until' => now()->addSeconds(self::HOLD_SECONDS)->toIso8601String(),
                'steps' => [
                    "Check out {$commit} in a clean worktree of the repository, and fetch origin/{$outcome['REVIEW_DESTINATION_BRANCH']}.",
                    'Write each of `files` under its name at the root of that worktree; never commit them.',
                    'Review as `prompt` says, and write the report as one JSON object that matches `report_schema`.',
                    'Send it with `submit-manual-review-run`, with this `run` and `commit`. Review Central posts it on the pull request as its review.',
                    'Cannot finish? Call `submit-manual-review-run` with `abandon` and the reason, so the pull request is not held until '.now()->addSeconds(self::HOLD_SECONDS)->format('H:i').'.',
                ],
                'prompt' => $this->prompt($skill, is_array($context) ? $context : [], isset($files['review-ticket.md']), $commit, $outcome['REVIEW_DESTINATION_BRANCH']),
                'report_schema' => json_decode(File::get(resource_path('review/skill/ai-review.schema.json')), true),
                'files' => $files,
            ];
        } catch (ActionRefused $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $log?->note('The review could not start: '.$exception->getMessage());
            $this->queued->close($repository, $build, ReviewRun::STATUS_FAILED, 'The review could not start');

            throw new ActionRefused('The review could not start: '.$exception->getMessage());
        } finally {
            File::deleteDirectory($directory);

            if (! $handed) {
                $this->end($repository, $branch, $commit, $build, reviewing: $needed);
            }
        }
    }

    /**
     * Whether the tenant lets the user review the repository's pull requests by
     * hand: its admins always, and who else its setting says.
     */
    public function mayStart(User $user, Repository $repository): bool
    {
        $tenant = $repository->tenant;

        return $this->access->manages($user, $tenant) || match ($tenant->manual_review) {
            ManualReviewAccess::Admins => false,
            ManualReviewAccess::Contributors => in_array($repository->getKey(), $this->relevant->for($user, $tenant), true),
            ManualReviewAccess::Members => $user->tenants()->whereKey($tenant->getKey())->exists(),
        };
    }

    /**
     * Files the report the user's reviewer wrote, as a container's report is
     * filed: read as data, checked to be a report, and posted on the pull request.
     *
     * @param  array<string, mixed>  $report  ai-review.json
     * @param  array<string, mixed>  $usage  ai-usage.json: `usage` and `cost`
     * @return array{filed: bool}
     *
     * @throws ActionRefused when the review is not this user's to send, or is of another commit
     */
    public function submit(User $user, Repository $repository, string $uuid, string $commit, array $report, array $usage = [], ?int $seconds = null): array
    {
        $run = $this->held($user, $repository, $uuid);
        $build = (int) $run->build_number;

        if (! hash_equals($run->commit, $commit)) {
            throw new ActionRefused("This review is of {$run->commit}; a report on {$commit} is not filed. Review that commit, or abandon this run and start again.");
        }

        if (($by = $this->stops->requested($repository, $build)) !== null) {
            $this->stops->stopped($repository, $build, $by);
            $this->end($repository, $run->branch, $run->commit, $build, reviewing: true);

            return ['filed' => false];
        }

        $directory = $this->directory();
        $filed = false;

        try {
            File::put("{$directory}/ai-review.json", (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            File::put("{$directory}/ai-usage.json", (string) json_encode($usage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            touch("{$directory}/.review-started", time() - max(0, min((int) $seconds, self::HOLD_SECONDS * 2)));

            $log = $this->log->writer((int) $repository->getKey(), $build);
            $log?->note("Report sent by {$user->name}.");
            $log?->note('── report ──');

            $filed = $this->report->run($repository, $run->branch, $run->commit, $build, (int) $run->pull_request_id, $directory, null, $log);
        } finally {
            File::deleteDirectory($directory);
            Cache::forget(self::holderKey($run));
            $this->end($repository, $run->branch, $run->commit, $build, reviewing: true);
        }

        return ['filed' => $filed];
    }

    /**
     * Gives the review up: the pull request is free for the next review at once.
     *
     * @throws ActionRefused when the review is not this user's
     */
    public function abandon(User $user, Repository $repository, string $uuid, string $reason): void
    {
        $run = $this->held($user, $repository, $uuid);

        $this->log->writer((int) $repository->getKey(), (int) $run->build_number)?->note("{$user->name} gave the review up: ".Str::limit($reason, 500));
        Cache::forget(self::holderKey($run));
        $this->end($repository, $run->branch, $run->commit, (int) $run->build_number, reviewing: true);
    }

    /**
     * The run, when it is a review by hand this user opened that is still theirs.
     *
     * @throws ActionRefused
     */
    protected function held(User $user, Repository $repository, string $uuid): ReviewRun
    {
        $run = $this->access->run($user, $uuid);

        if ($run->repository_id !== $repository->getKey()
            || $run->runner !== self::RUNNER
            || $run->status !== ReviewRun::STATUS_RUNNING
            || (int) Cache::get(self::holderKey($run)) !== (int) $user->getKey()
            || $this->isRunning($repository, (string) $run->build_number) !== true) {
            throw new ActionRefused('This is not a review by hand you opened that is still running: it was sent, given up, or held for longer than '.(self::HOLD_SECONDS / 60).' minutes. Start a new one with `start-manual-review`.');
        }

        return $run;
    }

    /**
     * What the reviewer is told: the review's own flow, with the steps that apply
     * to this run, and what differs from a review in a sandbox.
     *
     * @param  array<string, mixed>  $context
     */
    protected function prompt(string $skill, array $context, bool $ticket, string $commit, string $destination): string
    {
        $parts = resource_path('review/skill/parts');
        $followUp = ($context['ignored_existing'] ?? null) === null
            && (($context['last_reviewed_commit'] ?? null) !== null || ($context['handover'] ?? null) !== null || ($context['findings'] ?? []) !== []);

        $steps = ($followUp ? File::get("{$parts}/follow-up.md") : '').($ticket ? File::get("{$parts}/ticket.md") : '');

        return implode("\n", array_filter([
            "This review runs by hand, in the reviewer's own checkout, not in a sandbox of the review server. Wherever the text below names an environment variable, use these values: BITBUCKET_COMMIT is {$commit}, BITBUCKET_PR_DESTINATION_BRANCH is {$destination}. The files it names (review-context.json, review-ticket.md, .review-instructions/) are the `files` of this run, at the root of the checkout.",
            $skill,
            $steps === '' ? null : "\nThese steps of SKILL.md apply to this run, and are part of it:\n{$steps}",
            "\nTHIS RUN:\n\nIt runs outside the review server's sandbox, so these parts of the review are not part of it. This holds over anything the instructions above say about them, and their absence is not mentioned in the summary.\n- OpenCodeReview is not part of this review. Do not run `ocr` in any form. Review every file the range changed, against the repository's rules and the stack guides, with each file's diff from `git diff`.\n- The floor guard is not part of this review: there is no .review/skill/. Look for loosened checks in the diff as you read it.\n- The scan did not run: there is no review-scan.md to read.\n- REPOSITORY RULES are not listed here: read the rule files that apply to the change yourself, from origin/{$destination} (`.ai/rules`, `.claude/rules`, `.github/instructions`, `.cursor/rules`).\n- Change nothing in the checkout, push nothing and post nothing on the pull request: the review server does that with the report.",
            "\nREPORT:\n\nThe report is one JSON object that matches `report_schema`, as SKILL.md describes it under Report file. Do not write it to the checkout: send it as `report` with `submit-manual-review-run`.",
        ]));
    }

    /**
     * Ends the run as any run this server started ends: the lock goes back, a run
     * that never reported is closed, and the pull request is told.
     */
    protected function end(Repository $repository, string $branch, string $commit, int $build, bool $reviewing): void
    {
        $this->conclusion->conclude($repository, $branch, $commit, $build, $reviewing);
        $this->markEnded($repository, $build);
    }

    protected function directory(): string
    {
        $directory = rtrim((string) config('review.container.work_directory'), '/').'/manual-'.Str::random(20);
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    protected static function holderKey(ReviewRun $run): string
    {
        return "review-manual-holder:{$run->getKey()}";
    }
}
