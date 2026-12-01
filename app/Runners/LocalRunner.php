<?php

declare(strict_types=1);

namespace App\Runners;

use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\RunnerMachine;
use App\Services\PlatformSettings;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The review on a machine of the tenant's own people: a colleague's laptop takes
 * it off a queue, clones the repository with its own access, runs the reviewer in
 * a sandbox there with its own login at the AI provider, and sends the report
 * back. This server decides, gathers and files, as it does for a container; it
 * starts nothing itself.
 *
 * A machine is not always there. A review that no machine takes in time, and one
 * whose machine stops answering, goes to the fallback runner.
 */
class LocalRunner implements ReviewRunner
{
    use KeepsRuns;

    public const NAME = 'local';

    public const FOR_A_MACHINE = 'Waiting for a local runner';

    /**
     * Seconds a machine may go without a word while it reviews. It says it is
     * there every third of this, so two missed calls do not cost it the review.
     */
    public const LEASE_SECONDS = 180;

    /** Minutes a review waits for a machine where an administrator set none. */
    public const WAIT_MINUTES = 15;

    public function __construct(protected QueuedRuns $queued) {}

    public function label(): string
    {
        return __('A machine of your own team');
    }

    public function shortLabel(): string
    {
        return 'Local';
    }

    public function description(): string
    {
        return __('A machine an admin added, such as a colleague\'s laptop, takes the review, runs the reviewer in a sandbox with its own login at the AI provider and sends the report back. When no machine takes it in time, another runner does.');
    }

    public function setupHint(): string
    {
        return __('Turn on Local runners under Settings in the admin panel, and add a machine under Local runners in the tenant.');
    }

    public function available(): bool
    {
        return app(PlatformSettings::class)->localEnabled();
    }

    public function start(Repository $repository, string $branch, ?string $commit = null): ?int
    {
        // Nobody to wait for: a laptop that is closed asks for no work, and the
        // push should not sit out the wait to find that out.
        if (! $this->hasMachine($repository) && ($fallback = $this->fallback()) !== null) {
            return $fallback->start($repository, $branch, $commit);
        }

        $build = $this->nextBuild($repository);
        $this->markRunning($repository, $build);

        // The record is the queue here: no job is behind it that would find the
        // pull request later. Where it could not be made, because the host did not
        // answer or has no open pull request for the branch, nothing waits for a
        // machine, and the runner that starts a job of its own takes the review.
        if ($this->queued->announce($repository, $branch, $commit, $build, self::FOR_A_MACHINE, self::NAME) === null) {
            $this->markEnded($repository, $build);

            if (($fallback = $this->fallback()) !== null) {
                return $fallback->start($repository, $branch, $commit);
            }

            throw new RuntimeException("The review of {$branch} could not be put on record for a local runner, and no other runner is set to take it.");
        }

        return $build;
    }

    /**
     * Says a machine has the review and is working on it, until its next word is
     * due. One that goes quiet stops counting as running, and the lock it holds
     * can be taken from it.
     *
     * @param  int|null  $seconds  for longer than a machine's lease: while this server files its report
     */
    public function hold(Repository $repository, int $build, ?int $seconds = null): void
    {
        Cache::put($this->heartbeat($repository, (string) $build), true, $seconds ?? $this->lease());
    }

    /**
     * Seconds a machine may go without a word while it reviews.
     */
    public function lease(): int
    {
        return self::LEASE_SECONDS;
    }

    /**
     * Seconds a review waits for a machine before the fallback takes it: what an
     * administrator set under Settings, else the usual. Null waits for as long as
     * it takes, which is what no fallback comes to.
     */
    public function wait(): ?int
    {
        $minutes = app(PlatformSettings::class)->localWaitMinutes() ?? self::WAIT_MINUTES;

        return $this->fallback() !== null ? $minutes * 60 : null;
    }

    /**
     * Seconds the reviewer may take on a machine: what it may in a container.
     */
    public function timeout(): int
    {
        return (int) config('review.container.timeout');
    }

    public function lifetime(Repository $repository): int
    {
        // The wait for a machine, then the review itself. Where it waits for as long
        // as it takes, that is until the sweep closes a run nobody began.
        return ($this->wait() ?? ReviewRun::QUEUED_TIMEOUT_MINUTES * 60) + $this->timeout() + 900;
    }

    /**
     * The runner that takes a review no machine does: the one an administrator
     * picked under Settings, else the platform's, else the first that is set up. Never this one, and none at all where "none" was picked.
     */
    public function fallback(): ?ReviewRunner
    {
        $name = $this->fallbackName();

        return $name === null ? null : app(Runners::class)->get($name);
    }

    /**
     * The fallback by the name it is registered under, or null when there is none.
     */
    public function fallbackName(): ?string
    {
        $runners = app(Runners::class);
        $picked = app(PlatformSettings::class)->localFallback();

        if ($picked === PlatformSettings::NO_FALLBACK) {
            return null;
        }

        $options = array_diff(array_keys($runners->options()), [self::NAME]);

        foreach ([$picked, $runners->default(), ...Runners::PREFERRED, ...$options] as $name) {
            if (is_string($name) && in_array($name, $options, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Whether a machine of the repository's tenant asked for work a short while ago.
     */
    public function hasMachine(Repository $repository): bool
    {
        return RunnerMachine::query()
            ->where('tenant_id', $repository->tenant_id)
            ->where('last_seen_at', '>', now()->subSeconds(RunnerMachine::SEEN_SECONDS))
            ->exists();
    }
}
