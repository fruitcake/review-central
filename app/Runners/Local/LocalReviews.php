<?php

declare(strict_types=1);

namespace App\Runners\Local;

use App\Enums\BuildState;
use App\Enums\ReviewProvider;
use App\Exceptions\ActionRefused;
use App\Models\ReviewRun;
use App\Models\RunnerMachine;
use App\Runners\Container\Precheck;
use App\Runners\Container\Report;
use App\Runners\Container\RunLog;
use App\Runners\LocalRunner;
use App\Runners\QueuedRuns;
use App\Runners\RunConclusion;
use App\Services\ReviewStops;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * The reviews a machine of the tenant's own takes off the queue of the local
 * runner, from the moment it asks for one until its report is filed.
 *
 * The machine does what a container does for the other runners, and nothing
 * more: this server decides whether there is anything to review and gathers what
 * the reviewer reads when the machine takes the review, and files what comes
 * back, read as data. The machine never gets a credential of this server's, of
 * the repository's host or of an AI provider.
 */
class LocalReviews
{
    /** The reviewers a machine can run with a login of its own. */
    public const REVIEWERS = [ReviewProvider::ClaudeCode, ReviewProvider::CodexCli];

    /** Seconds this server may take to file a report, before the review counts as abandoned. */
    public const FILING_SECONDS = 900;

    /** The most bytes of log a machine sends in one go. */
    public const LOG_BYTES = 512_000;

    public function __construct(
        protected LocalRunner $runner,
        protected Precheck $precheck,
        protected Report $report,
        protected QueuedRuns $queued,
        protected RunConclusion $conclusion,
        protected ReviewStops $stops,
        protected RunLog $log,
    ) {}

    /**
     * Whether a review waits that this machine may take, without taking it: what
     * a machine asks before it starts anything.
     */
    public function waiting(RunnerMachine $machine): int
    {
        $this->seen($machine);

        return $this->candidates($machine)->count();
    }

    /**
     * Hands the machine the review that waited longest, with everything its
     * reviewer reads, or null when there is none for it.
     *
     * @param  array<int, string>  $reviewers  the reviewers the machine is logged in for; the review runs the one its settings pick where the machine has it, as the tenant's keys decide elsewhere
     * @return array<string, mixed>|null
     */
    public function claim(RunnerMachine $machine, array $reviewers = []): ?array
    {
        $this->seen($machine);

        $reviewers = array_values(array_intersect(array_column(self::REVIEWERS, 'value'), $reviewers)) ?: [ReviewProvider::ClaudeCode->value];

        foreach ($this->candidates($machine) as $run) {
            $job = Cache::lock(self::lock($run), 120)->get(fn (): ?array => $this->open($machine, $run, $reviewers));

            if (is_array($job)) {
                return $job;
            }
        }

        return null;
    }

    /**
     * A word from the machine while it reviews: it keeps the review, and what its
     * reviewer printed since the last word goes into the run's log.
     *
     * @return array{stop: bool} whether someone stopped the review meanwhile
     *
     * @throws ActionRefused when the review is no longer this machine's
     */
    public function heartbeat(RunnerMachine $machine, ReviewRun $run, ?string $output = null): array
    {
        $this->seen($machine);
        $this->keep($machine, $run);
        $this->write($run, $output);

        return ['stop' => $this->stops->requested($run->repository, (int) $run->build_number) !== null];
    }

    /**
     * Files what the machine's reviewer wrote, as a container's report is filed:
     * read as data, checked to be a report, and posted on the pull request.
     *
     * @param  array<string, mixed>  $report  ai-review.json
     * @param  array<string, mixed>  $usage  ai-usage.json
     * @param  int|null  $seconds  how long the reviewer took
     * @return array{filed: bool}
     *
     * @throws ActionRefused when the review is no longer this machine's, or is of another commit
     */
    public function report(RunnerMachine $machine, ReviewRun $run, string $commit, array $report, array $usage = [], ?int $seconds = null, ?string $output = null): array
    {
        $this->seen($machine);
        // Filing can take longer than a machine may stay quiet: a review with many
        // comments on a slow host. It is this server's from here, not a machine's
        // that stopped answering.
        $this->keep($machine, $run, self::FILING_SECONDS);

        $repository = $run->repository;
        $build = (int) $run->build_number;
        $this->write($run, $output);

        if (! hash_equals($run->commit, $commit)) {
            $this->fail($machine, $run, "It reviewed {$commit}, not the commit it was handed.");

            throw new ActionRefused("This review is of {$run->commit}; a report on {$commit} is not filed.");
        }

        // Stopped while the machine was at it: nothing of it is filed.
        if (($by = $this->stops->requested($repository, $build)) !== null) {
            $this->stops->stopped($repository, $build, $by);
            $this->end($run, reviewing: true);

            return ['filed' => false];
        }

        $directory = $this->directory();
        $filed = false;

        try {
            File::put("{$directory}/ai-review.json", (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            File::put("{$directory}/ai-usage.json", (string) json_encode($usage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            // How long the reviewer took, which the report reads from this file's age.
            touch("{$directory}/.review-started", time() - max(0, min((int) $seconds, $this->runner->timeout() * 2)));

            $log = $this->log->writer((int) $repository->getKey(), $build);
            $log?->note('── report ──');

            $filed = $this->report->run($repository, $run->branch, $run->commit, $build, (int) $run->pull_request_id, $directory, null, $log);
        } finally {
            File::deleteDirectory($directory);
            $this->end($run, reviewing: true);
        }

        return ['filed' => $filed];
    }

    /**
     * The machine could not finish the review: it could not clone, its sandbox
     * failed, or its reviewer left no report. Another runner takes the review,
     * unless someone stopped it.
     *
     * @throws ActionRefused when the review is no longer this machine's
     */
    public function fail(RunnerMachine $machine, ReviewRun $run, string $reason, ?string $output = null): void
    {
        $this->seen($machine);
        // Held until this server is done with it, so the sweep does not hand the
        // same review on a second time.
        $this->keep($machine, $run, self::FILING_SECONDS);

        $repository = $run->repository;
        $build = (int) $run->build_number;
        $this->write($run, $output);
        $this->log->writer((int) $repository->getKey(), $build)?->note("The machine {$machine->name} gave the review up: ".Str::limit($reason, 500));

        if (($by = $this->stops->requested($repository, $build)) !== null) {
            $this->stops->stopped($repository, $build, $by);
            $this->end($run, reviewing: true);

            return;
        }

        $this->end($run, reviewing: true);
        $this->handOn($run);
    }

    /**
     * The reviews no machine took in time, and the ones whose machine stopped
     * answering, handed to the fallback runner. Run every minute.
     *
     * @return int how many were handed on
     */
    public function sweep(): int
    {
        $handed = 0;

        // Waited out: closed here, and started again on the runner that is there.
        // With the runner turned off no machine is answered, so nothing is waited for.
        $wait = $this->runner->available() ? $this->runner->wait() : 0;

        if ($wait !== null && $this->runner->fallback() !== null) {
            $waiting = ReviewRun::query()->with('repository')
                ->where('runner', LocalRunner::NAME)
                ->where('status', ReviewRun::STATUS_QUEUED)
                ->where('custom', false)
                ->where('started_at', '<', now()->subSeconds($wait))
                ->get();

            foreach ($waiting as $run) {
                $handed += (int) Cache::lock(self::lock($run), 120)->get(function () use ($run): bool {
                    if ($run->refresh()->status !== ReviewRun::STATUS_QUEUED) {
                        return false;
                    }

                    $this->queued->close($run->repository, (int) $run->build_number, ReviewRun::STATUS_SKIPPED, 'No local runner took it');
                    $this->runner->markEnded($run->repository, (int) $run->build_number);

                    return $this->handOn($run);
                });
            }
        }

        // Also one whose machine was removed while it reviewed, which no longer
        // names a machine.
        $running = ReviewRun::query()->with('repository')
            ->where('runner', LocalRunner::NAME)
            ->where('status', ReviewRun::STATUS_RUNNING)
            ->where('custom', false)
            ->get();

        foreach ($running as $run) {
            $build = (int) $run->build_number;

            if ($this->runner->isRunning($run->repository, (string) $build) !== false) {
                continue;
            }

            // Under the lock a machine's word is taken under, and looked at again in
            // it: a report that came in as the lease ran out keeps the review, and is
            // not filed next to a second review of the same commit.
            $handed += (int) Cache::lock(self::lock($run), 120)->get(function () use ($run, $build): bool {
                if ($run->refresh()->status !== ReviewRun::STATUS_RUNNING || $this->runner->isRunning($run->repository, (string) $build) !== false) {
                    return false;
                }

                $this->log->writer((int) $run->repository_id, $build)?->note('The machine stopped answering; the review is given up.');

                // Stopped by a person, on a machine that never heard of it: it stays stopped.
                if (($by = $this->stops->requested($run->repository, $build)) !== null) {
                    $this->stops->stopped($run->repository, $build, $by);
                    $this->end($run, reviewing: true);

                    return false;
                }

                $this->end($run, reviewing: true);

                return $this->handOn($run);
            });
        }

        return $handed;
    }

    /**
     * Takes the review for the machine: decides, gathers and locks as the worker
     * does for a container, into a directory of its own, and hands what it wrote
     * to the machine.
     *
     * @param  array<int, string>  $reviewers
     * @return array<string, mixed>|null null when there turned out to be nothing to review
     */
    protected function open(RunnerMachine $machine, ReviewRun $run, array $reviewers): ?array
    {
        $repository = $run->repository;

        // Taken, closed or handed on while it was looked up.
        if ($run->refresh()->status !== ReviewRun::STATUS_QUEUED) {
            return null;
        }

        $build = (int) $run->build_number;
        $waited = max(0, (int) $run->started_at->diffInSeconds(now()));
        $directory = $this->directory();
        $log = $this->log->writer((int) $repository->getKey(), $build);
        $needed = false;
        // Whether the machine got the review: until then it is this server's to end.
        $handed = false;

        try {
            $log?->note("Taken by {$machine->name}, a machine of {$machine->user->name}.");
            $log?->note('── precheck ──');

            $outcome = $this->precheck->run($repository, $run->branch, $run->commit, $build, $directory, null, $log, LocalRunner::NAME, $reviewers);
            $needed = $outcome['REVIEW_NEEDED'] === 'true';

            if (! $needed) {
                // Told there is nothing to review; turned away by the lock, its
                // record is waiting for that by now and is left alone.
                $this->queued->close($repository, $build, ReviewRun::STATUS_SKIPPED, 'Nothing to review');

                return null;
            }

            $files = [];

            foreach ((new Finder)->files()->ignoreDotFiles(false)->in($directory) as $file) {
                $files[$file->getRelativePathname()] = $file->getContents();
            }

            ReviewRun::query()
                ->where('repository_id', $repository->getKey())
                ->where('commit', $run->commit)
                ->where('build_number', $build)
                ->update(['runner_machine_id' => $machine->getKey(), 'queue_seconds' => $waited]);

            $this->runner->hold($repository, $build);
            $this->conclusion->show($repository, $run->commit, $build, BuildState::InProgress, "Reviewing on {$machine->name}");
            $log?->note('── review ──');

            $context = is_array($decoded = json_decode($files['review-context.json'] ?? '', true)) ? $decoded : [];
            $handed = true;

            return [
                // The run by the name its page has, not its number in the table.
                'id' => $run->uuid,
                'repository' => $repository->fullName(),
                'clone_url' => $repository->sourceControl()->cloneAccess()['url'],
                'branch' => $run->branch,
                'commit' => $run->commit,
                'destination' => $outcome['REVIEW_DESTINATION_BRANCH'],
                'last_reviewed_commit' => is_string($context['last_reviewed_commit'] ?? null) ? $context['last_reviewed_commit'] : null,
                'pull_request' => (int) $outcome['REVIEW_PR_ID'],
                'reviewer' => $outcome['REVIEW_REVIEWER'],
                // What the scripts read about the run, under the names Bitbucket
                // Pipelines gave them. The machine adds where its checkout is.
                'environment' => [
                    'BITBUCKET_BRANCH' => $run->branch,
                    'BITBUCKET_COMMIT' => $run->commit,
                    'BITBUCKET_BUILD_NUMBER' => (string) $build,
                    'BITBUCKET_WORKSPACE' => $repository->workspace,
                    'BITBUCKET_REPO_SLUG' => $repository->slug,
                    'CI' => 'true',
                    'REVIEW_REVIEWER' => $outcome['REVIEW_REVIEWER'],
                    'REVIEW_PR_ID' => $outcome['REVIEW_PR_ID'],
                    'REVIEW_DESTINATION_BRANCH' => $outcome['REVIEW_DESTINATION_BRANCH'],
                ],
                'files' => $files,
                'skill' => SkillArchive::version(),
                'timeout' => $this->runner->timeout(),
                'lease' => $this->runner->lease(),
            ];
        } catch (Throwable $exception) {
            // A review that cannot start is not this machine's to try again, and
            // must not keep the next one from being handed out.
            report($exception);
            $log?->note('The review could not start: '.$exception->getMessage());
            // Where it failed before its record was taken over, that one still
            // waits, and would be handed out again with every question for work.
            $this->queued->close($repository, $build, ReviewRun::STATUS_FAILED, 'The review could not start');

            return null;
        } finally {
            File::deleteDirectory($directory);

            // Nothing to review, or it broke after its record was opened and its
            // lock taken: ended here, as no machine will.
            if (! $handed) {
                $this->end($run, reviewing: $needed);
            }
        }
    }

    /**
     * The reviews that wait for a machine of this tenant, the one that waited
     * longest first. Also those of the machine's own user: the team trusted the
     * machine with its reviews, and the reviewer is the same whoever starts it.
     *
     * @return Collection<int, ReviewRun>
     */
    protected function candidates(RunnerMachine $machine): Collection
    {
        return ReviewRun::query()->with('repository')
            ->where('tenant_id', $machine->tenant_id)
            ->where('runner', LocalRunner::NAME)
            ->where('status', ReviewRun::STATUS_QUEUED)
            ->where('custom', false)
            ->oldest('started_at')
            ->limit(50)
            ->get();
    }

    /**
     * Ends the run as any run this server started ends: the lock goes back, a run
     * that never reported is closed, and the pull request is told.
     */
    protected function end(ReviewRun $run, bool $reviewing): void
    {
        $this->conclusion->conclude($run->repository, $run->branch, $run->commit, (int) $run->build_number, $reviewing);
        $this->runner->markEnded($run->repository, (int) $run->build_number);
    }

    /**
     * Starts the review again on the runner that takes what no machine does.
     */
    protected function handOn(ReviewRun $run): bool
    {
        $fallback = $this->runner->fallback();

        if ($fallback === null) {
            return false;
        }

        try {
            $fallback->start($run->repository, $run->branch, $run->commit !== '' ? $run->commit : null);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Takes a machine's word that it still has the review, and keeps the review
     * its for the seconds given. Under the lock the sweep gives a review up under,
     * and on the run as it is now: once the sweep gave it up, the machine is told
     * so, and nothing of it is filed.
     *
     * @throws ActionRefused when the review is no longer this machine's
     */
    protected function keep(RunnerMachine $machine, ReviewRun $run, ?int $seconds = null): void
    {
        try {
            Cache::lock(self::lock($run), 120)->block(15, function () use ($machine, $run, $seconds): void {
                $this->held($machine, $run->refresh());
                $this->runner->hold($run->repository, (int) $run->build_number, $seconds);
            });
        } catch (LockTimeoutException) {
            throw new ActionRefused('This review is being handed on; try again in a moment.');
        }
    }

    /**
     * @throws ActionRefused
     */
    protected function held(RunnerMachine $machine, ReviewRun $run): void
    {
        if ($run->runner !== LocalRunner::NAME
            || (int) $run->runner_machine_id !== (int) $machine->getKey()
            || $run->status !== ReviewRun::STATUS_RUNNING) {
            throw new ActionRefused('This review is not this machine\'s, or is no longer running.');
        }
    }

    /**
     * What the machine's reviewer printed, into the run's log.
     */
    protected function write(ReviewRun $run, ?string $output): void
    {
        if ($output === null || $output === '') {
            return;
        }

        $log = $this->log->writer((int) $run->repository_id, (int) $run->build_number);
        $log?->write('out', substr($output, 0, self::LOG_BYTES));
        $log?->flush();
    }

    protected function seen(RunnerMachine $machine): void
    {
        $machine->forceFill(['last_seen_at' => now()])->saveQuietly();
    }

    /**
     * A directory of this server's own for the precheck and the report to work
     * in, as they do in a checkout: there is none here.
     */
    protected function directory(): string
    {
        $directory = rtrim((string) config('review.container.work_directory'), '/').'/local-'.Str::random(20);
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    protected static function lock(ReviewRun $run): string
    {
        return "review-local-claim:{$run->getKey()}";
    }
}
