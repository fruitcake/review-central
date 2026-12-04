<?php

declare(strict_types=1);

namespace App\Runners\Local;

use App\Enums\BuildState;
use App\Enums\ManualReviewAccess;
use App\Enums\ReviewProvider;
use App\Exceptions\ActionRefused;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Runners\Container\Precheck;
use App\Runners\Container\Report;
use App\Runners\Container\RunLog;
use App\Runners\KeepsRuns;
use App\Runners\QueuedRuns;
use App\Runners\RunConclusion;
use App\Services\PersonalConnections;
use App\Services\PullRequestFeedback;
use App\Services\RepositoryAccess;
use App\Services\ReviewInstructions;
use App\Services\ReviewLock;
use App\Services\ReviewStops;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
     * Seconds the review is held for the person who opened it: the review lock,
     * the run and the holder all expire together. Nobody says they are still at
     * it, so a review that is never sent back frees the pull request after this.
     */
    public const HOLD_SECONDS = 3600;

    public const REVIEWING = 'Reviewing by hand';

    /**
     * The host a person signed in at for a repository's connection: who they are
     * there, whichever way the connection itself reaches the host.
     */
    protected const IDENTITY_HOSTS = ['bitbucket' => PersonalConnections::BITBUCKET, 'github' => PersonalConnections::GITHUB, 'github-app' => PersonalConnections::GITHUB];

    /**
     * The parts of the review that only run in the review server's sandbox, off
     * for one by hand: the run records what it really ran with.
     */
    public const MODULES = ['ocr' => false, 'scan' => false, 'floor_guard' => false, 'reach' => false, 'code_index' => false, 'extra_passes' => false, 'verify' => false];

    public function __construct(
        protected Precheck $precheck,
        protected Report $report,
        protected QueuedRuns $queued,
        protected RunConclusion $conclusion,
        protected ReviewStops $stops,
        protected RunLog $log,
        protected RepositoryAccess $access,
        protected PersonalConnections $personal,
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
        $this->mustBeAllowed($user, $repository);

        $resolved = app(PullRequestFeedback::class)->resolve($repository, $pullRequestId, $branch);
        $branch = $resolved['branch'];
        // Only a number someone named is held to: a branch alone is the host's open
        // pull request from it, whatever an older record here says.
        $wanted = $pullRequestId;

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
            $recorded = ReviewRun::query()->where('repository_id', $repository->getKey())->where('build_number', $build)->value('pull_request_id');

            if ($wanted !== null && $wanted !== (int) $recorded) {
                $this->queued->close($repository, $build, ReviewRun::STATUS_SKIPPED, 'Not reviewed');

                throw new ActionRefused("The open pull request from {$branch} is #{$recorded}, not #{$wanted}: nothing was opened.");
            }

            $log?->note("Opened by hand by {$user->name}, to review in their own setup without a sandbox.");
            $log?->note('── precheck ──');

            $outcome = $this->precheck->run($repository, $branch, $commit, $build, $directory, null, $log, self::RUNNER, [ReviewProvider::ClaudeCode->value], self::MODULES);
            $needed = $outcome['REVIEW_NEEDED'] === 'true';

            if (! $needed) {
                $this->queued->close($repository, $build, ReviewRun::STATUS_SKIPPED, 'Nothing to review');

                throw new ActionRefused('There is nothing to review now: the head was reviewed already and nobody commented since, the pull request is a draft, or another review of it is running. The run\'s log says which.');
            }

            // Opened for the pull request as the host has it now, which a second one
            // from the branch could have changed since it was put on record.
            if ((int) $outcome['REVIEW_PR_ID'] !== (int) ($wanted ?? $recorded)) {
                throw new ActionRefused("The review was opened for #{$outcome['REVIEW_PR_ID']}, not #".($wanted ?? $recorded).', which is no longer the open pull request from its branch alone: nothing was handed over.');
            }

            // Stopped while it was being opened: it stays stopped.
            if (($by = $this->stops->requested($repository, $build)) !== null) {
                $this->stops->stopped($repository, $build, $by);

                throw new ActionRefused("{$by} stopped this review while it was being opened.");
            }

            $files = [];

            foreach ((new Finder)->files()->ignoreDotFiles(false)->in($directory) as $file) {
                $files[$file->getRelativePathname()] = $file->getContents();
            }

            $context = json_decode($files['review-context.json'] ?? '', true);
            $context = is_array($context) ? $context : [];
            [$files, $context] = $this->withInstructions($files, $context);

            $run = ReviewRun::query()
                ->where('repository_id', $repository->getKey())
                ->where('commit', $commit)
                ->where('build_number', $build)
                ->firstOrFail();

            // Everything that can fail first: once the hold is given, the review is the
            // person's, and nothing of it may be left half handed over.
            $skill = $files['.review-instructions/skill.md'] ?? File::get(resource_path('review/skill/SKILL.md'));
            unset($files['.review-instructions/skill.md']);
            $destination = $outcome['REVIEW_DESTINATION_BRANCH'];
            $posted = $repository->sourceControl()->publishes()
                ? 'Review Central posts it on the pull request as its review.'
                : 'This repository\'s connection keeps its reviews in Review Central: the review is recorded there, and nothing is posted on the pull request.';
            $until = now()->addSeconds(self::HOLD_SECONDS);

            $handover = [
                'run' => $run->uuid,
                'repository' => $repository->fullName(),
                'pull_request_id' => (int) $outcome['REVIEW_PR_ID'],
                'branch' => $branch,
                'commit' => $commit,
                'destination_branch' => $destination,
                'held_until' => $until->toIso8601String(),
                'steps' => [
                    "Check out {$commit} in a clean worktree of the repository, and fetch origin/{$destination}.",
                    'Make a new, empty directory outside that worktree, such as one from `mktemp -d`, and write each of `files` under its name there. Never into the worktree: a pull request can commit a link under those names that points elsewhere.',
                    'Review from the worktree as `prompt` says, reading those files from that directory, and write the report as one JSON object that matches `report_schema`.',
                    "Send it with `submit-manual-review-run`, with this `run` and `commit`. {$posted}",
                    'Cannot finish? Call `submit-manual-review-run` with `abandon` and the reason, so the pull request is not held until '.$until->format('H:i').'.',
                ],
                'prompt' => $this->prompt($skill, $context, isset($files['review-ticket.md']), $commit, $destination),
                'report_schema' => self::schema(),
                'files' => $files,
            ];

            // The hold, the run and the lock end together, counted from now.
            $this->markRunning($repository, $build);
            ReviewLock::extend($repository, $branch, (string) $build, self::HOLD_SECONDS + 300);
            Cache::put(self::holderKey($run), $user->getKey(), self::HOLD_SECONDS);
            $this->conclusion->show($repository, $commit, $build, BuildState::InProgress, self::REVIEWING);
            $log?->note('── review ──');
            $handed = true;

            return $handover;
        } catch (ActionRefused $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $log?->note('The review could not start: '.$exception->getMessage());
            $this->queued->close($repository, $build, ReviewRun::STATUS_FAILED, 'The review could not start');

            throw new ActionRefused('The review could not start, and nothing is held: '.$exception->getMessage());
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
            ManualReviewAccess::Contributors => $this->worksOn($user, $repository),
            ManualReviewAccess::Members => $user->tenants()->whereKey($tenant->getKey())->exists(),
        };
    }

    /**
     * Files the report the user's reviewer wrote, as a container's report is
     * filed: read as data, checked to be a report, and posted on the pull request.
     *
     * @param  array<string, mixed>  $report  ai-review.json
     * @return array{filed: bool}
     *
     * @throws ActionRefused when the review is not this user's to send, is of another commit, or is no report
     */
    public function submit(User $user, Repository $repository, string $uuid, string $commit, array $report, ?int $seconds = null): array
    {
        $this->mustBeReport($report);

        return $this->claimed($user, $repository, $uuid, function (ReviewRun $run) use ($user, $repository, $commit, $report, $seconds): array {
            // Who may is asked again: the tenant can have narrowed it since.
            $this->mustBeAllowed($user, $repository);

            if (! hash_equals($run->commit, $commit)) {
                throw new ActionRefused("This review is of {$run->commit}; a report on {$commit} is not filed. Review that commit, or abandon this run and start again.");
            }

            $build = (int) $run->build_number;

            // Stopped before the stop could end it: nothing of it is filed.
            if (($by = $this->stops->requested($repository, $build)) !== null) {
                $this->stops->stopped($repository, $build, $by);
                Cache::forget(self::holderKey($run));
                $this->end($repository, $run->branch, $run->commit, $build, reviewing: true);

                throw new ActionRefused("{$by} stopped this review; the report is not filed.");
            }

            // This server's from here: filing may take longer than what is left of the hold.
            $this->markRunning($repository, $build);
            ReviewLock::extend($repository, $run->branch, (string) $build, self::HOLD_SECONDS);
            $directory = $this->directory();
            $filed = false;

            try {
                // Nothing of the cost: it was spent on the reviewer's own account, not the team's budget.
                File::put("{$directory}/ai-review.json", (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                $log = $this->log->writer((int) $repository->getKey(), $build);
                $log?->note("Report sent by {$user->name}.");
                $log?->note('── report ──');

                $filed = $this->report->run($repository, $run->branch, $run->commit, $build, (int) $run->pull_request_id, $directory, null, $log);

                // The server's clock counts from the start to the report, which holds
                // the time before the reviewer began; what the reviewer measured is the review.
                if ($seconds !== null) {
                    ReviewRun::query()->whereKey($run->getKey())->update(['duration_seconds' => min($seconds, self::HOLD_SECONDS * 24)]);
                }
            } finally {
                File::deleteDirectory($directory);
                Cache::forget(self::holderKey($run));
                $this->end($repository, $run->branch, $run->commit, $build, reviewing: true);
            }

            return ['filed' => $filed];
        });
    }

    /**
     * Gives the review up: the pull request is free for the next review at once.
     * The holder may always, also once the tenant no longer lets them start one.
     *
     * @throws ActionRefused when the review is not this user's
     */
    public function abandon(User $user, Repository $repository, string $uuid, string $reason): void
    {
        $this->claimed($user, $repository, $uuid, function (ReviewRun $run) use ($user, $repository, $reason): void {
            $this->log->writer((int) $repository->getKey(), (int) $run->build_number)?->note("{$user->name} gave the review up: ".Str::limit($reason, 500));
            Cache::forget(self::holderKey($run));
            $this->end($repository, $run->branch, $run->commit, (int) $run->build_number, reviewing: true);
        });
    }

    /**
     * Stops a review by hand someone pressed Stop on: nobody is asked whether it
     * is still at it, so it ends at once, and a report sent after is refused.
     */
    public function stop(ReviewRun $run, string $by): void
    {
        Cache::lock(self::claimKey($run), 120)->block(15, function () use ($run, $by): void {
            if ($run->refresh()->status !== ReviewRun::STATUS_RUNNING) {
                return;
            }

            $this->stops->stopped($run->repository, (int) $run->build_number, $by);
            Cache::forget(self::holderKey($run));
            $this->end($run->repository, $run->branch, $run->commit, (int) $run->build_number, reviewing: true);
        });
    }

    /**
     * Ends the reviews by hand whose hold ran out without a report: the pull
     * request is told, and what waited for the lock starts. Run every minute.
     *
     * @return int how many were ended
     */
    public function sweep(): int
    {
        $ended = 0;

        $running = ReviewRun::query()->with('repository')
            ->where('runner', self::RUNNER)
            ->where('status', ReviewRun::STATUS_RUNNING)
            ->get();

        foreach ($running as $run) {
            if ($this->isRunning($run->repository, (string) $run->build_number) === true) {
                continue;
            }

            $ended += (int) Cache::lock(self::claimKey($run), 120)->get(function () use ($run): bool {
                if ($run->refresh()->status !== ReviewRun::STATUS_RUNNING || $this->isRunning($run->repository, (string) $run->build_number) === true) {
                    return false;
                }

                $this->log->writer((int) $run->repository_id, (int) $run->build_number)?->note('No report came within the hold; the review is given up.');
                Cache::forget(self::holderKey($run));
                // A lock that ran out first is taken back for a moment, so ending the
                // run releases it and starts what waited, as a release in time would.
                ReviewLock::acquire($run->repository, $run->branch, (string) $run->build_number);
                $this->end($run->repository, $run->branch, $run->commit, (int) $run->build_number, reviewing: true);

                return true;
            });
        }

        return $ended;
    }

    /**
     * Runs a step that ends the review, one at a time per run, on the run as it is
     * once it is this request's turn: a report and an abandon that come together
     * cannot both go through.
     *
     * @template T
     *
     * @param  callable(ReviewRun): T  $step
     * @return T
     *
     * @throws ActionRefused
     */
    protected function claimed(User $user, Repository $repository, string $uuid, callable $step): mixed
    {
        $run = $this->access->run($user, $uuid);

        try {
            return Cache::lock(self::claimKey($run), 120)->block(15, function () use ($user, $repository, $run, $step): mixed {
                $run->refresh();

                if ($run->repository_id !== $repository->getKey()
                    || $run->runner !== self::RUNNER
                    || $run->status !== ReviewRun::STATUS_RUNNING
                    || (int) Cache::get(self::holderKey($run)) !== (int) $user->getKey()
                    || $this->isRunning($repository, (string) $run->build_number) !== true
                    || ReviewLock::heldBy($repository, $run->branch) !== (string) $run->build_number) {
                    throw new ActionRefused('This is not a review by hand you opened that is still running: it was sent, given up, stopped, or held for longer than '.(self::HOLD_SECONDS / 60).' minutes. Start a new one with `start-manual-review`.');
                }

                return $step($run);
            });
        } catch (LockTimeoutException) {
            throw new ActionRefused('This review is being sent or given up already; look at it again in a moment.');
        }
    }

    /**
     * @throws ActionRefused
     */
    protected function mustBeAllowed(User $user, Repository $repository): void
    {
        if ($this->mayStart($user, $repository)) {
            return;
        }

        throw new ActionRefused(match ($repository->tenant->manual_review) {
            ManualReviewAccess::Contributors => "In {$repository->tenant->name} only an admin, or someone who works on {$repository->fullName()} under an account they connected in their profile, may review a pull request by hand.",
            default => "In {$repository->tenant->name} only an admin may review a pull request by hand. An admin can let more people under Review defaults.",
        });
    }

    /**
     * Whether the user opened a pull request of the repository or was asked to
     * review one, as the account they signed in with at its host: what My work
     * counts, without the accounts a profile merely lists or a matching name,
     * which anyone can type.
     */
    protected function worksOn(User $user, Repository $repository): bool
    {
        $host = self::IDENTITY_HOSTS[(string) $repository->integration?->driver] ?? null;
        $account = $host === null ? null : $this->personal->of($user, $host)?->account_id;

        if (blank($account)) {
            return false;
        }

        $account = mb_strtolower((string) $account);

        return OpenPullRequest::query()
            ->withoutGlobalScope(OpenPullRequest::OPEN)
            ->where('repository_id', $repository->getKey())
            ->get(['author_id', 'reviewers'])
            ->contains(fn (OpenPullRequest $record): bool => mb_strtolower((string) $record->author_id) === $account
                || collect($record->reviewers ?? [])->contains(fn (array $reviewer): bool => mb_strtolower((string) $reviewer['account_id']) === $account));
    }

    /**
     * Checks the report against `report_schema`, the schema the reviewer was handed:
     * the filing reads what does not fit as nothing, so a report without its
     * findings, or with a note for a person that is no list, would publish as a
     * clean review.
     *
     * @param  array<string, mixed>  $report
     *
     * @throws ActionRefused
     */
    protected function mustBeReport(array $report): void
    {
        $problems = $this->problems($report, self::schema(), 'report');

        if ($problems !== []) {
            throw new ActionRefused('This is no report that can be filed; nothing was sent, and the run is still yours. Against `report_schema`: '.implode('; ', array_slice($problems, 0, 10)).'.');
        }
    }

    /**
     * What in a value does not fit the part of a JSON Schema the report's schema
     * uses: type, enum, const, pattern, minimum, maximum, required, properties
     * and items.
     *
     * @param  array<string, mixed>  $schema
     * @return array<int, string>
     */
    protected function problems(mixed $value, array $schema, string $path): array
    {
        $type = $schema['type'] ?? null;
        $fits = match ($type) {
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            default => true,
        };

        if (! $fits) {
            return ["{$path} is a {$type}"];
        }

        $problems = [];

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $problems[] = "{$path} is ".json_encode($schema['const']).' or left out';
        }

        if (is_array($schema['enum'] ?? null) && ! in_array($value, $schema['enum'], true)) {
            $problems[] = "{$path} is one of ".implode(', ', $schema['enum']);
        }

        if (is_string($value) && is_string($schema['pattern'] ?? null) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/', $value) !== 1) {
            $problems[] = "{$path} matches {$schema['pattern']}";
        }

        if (is_int($value) && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
            $problems[] = "{$path} is from ".($schema['minimum'] ?? '…').' to '.($schema['maximum'] ?? '…');
        }

        if ($type === 'object' && is_array($value)) {
            foreach ($schema['required'] ?? [] as $field) {
                if (! array_key_exists($field, $value)) {
                    $problems[] = "{$path}.{$field} is there";
                }
            }

            foreach ($schema['properties'] ?? [] as $field => $property) {
                if (array_key_exists($field, $value) && is_array($property)) {
                    array_push($problems, ...$this->problems($value[$field], $property, "{$path}.{$field}"));
                }
            }
        }

        if ($type === 'array' && is_array($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                array_push($problems, ...$this->problems($item, $schema['items'], "{$path}[{$index}]"));
            }
        }

        return $problems;
    }

    /**
     * The report's schema, as the reviewer in a sandbox is held to it.
     *
     * @return array<string, mixed>
     */
    protected static function schema(): array
    {
        return once(fn (): array => (array) json_decode(File::get(resource_path('review/skill/ai-review.schema.json')), true));
    }

    /**
     * The instruction files the review reads: the server's, or where it has none
     * the copy that ships, as a reviewer step in a sandbox would write it.
     *
     * @param  array<string, string>  $files
     * @param  array<string, mixed>  $context
     * @return array{0: array<string, string>, 1: array<string, mixed>}
     */
    protected function withInstructions(array $files, array $context): array
    {
        if (isset($files['.review-instructions/method.md'])) {
            return [$files, $context];
        }

        $stacks = array_values(array_filter($context['settings']['stack'] ?? [], is_string(...)));
        $bundled = ReviewInstructions::bundled($stacks) ?? [];

        foreach ($bundled as $file) {
            $files[".review-instructions/{$file['file']}"] = $file['body'];
        }

        $context['instructions'] = [
            ...(is_array($context['instructions'] ?? null) ? $context['instructions'] : []),
            'source' => 'bundled',
            'files' => array_map(fn (array $file): array => array_diff_key($file, ['body' => true]), $bundled),
        ];
        $files['review-context.json'] = (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [$files, $context];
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
            "This review runs by hand, in the reviewer's own checkout, not in a sandbox of the review server. Wherever the text below names an environment variable, use these values: BITBUCKET_COMMIT is {$commit}, BITBUCKET_PR_DESTINATION_BRANCH is {$destination}. The files it names (review-context.json, review-ticket.md, .review-instructions/) are the `files` of this run, in the directory you wrote them to outside the checkout: read them there, and run git in the checkout.",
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

    protected static function claimKey(ReviewRun $run): string
    {
        return "review-manual-claim:{$run->getKey()}";
    }
}
