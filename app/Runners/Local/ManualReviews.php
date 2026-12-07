<?php

declare(strict_types=1);

namespace App\Runners\Local;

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
use App\Services\ReviewContext;
use App\Services\ReviewInstructions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * A review someone of the tenant does by hand, in their own coding agent and
 * checkout, without a sandbox.
 *
 * Starting it holds nothing: it gathers what the review reads, as any review
 * does, and says on the pull request that a review by hand started. That says
 * so for an hour; a report that comes back later is filed all the same. Sending
 * the report opens the review, files it and ends it in one go, as a machine's
 * review would.
 *
 * As with a machine of the team's own, the team trusts what comes back: who may
 * is the tenant's choice, its admins unless it chose more, and the run's log
 * names who started it and who sent it.
 */
class ManualReviews
{
    use KeepsRuns;

    public const RUNNER = 'manual';

    /**
     * Minutes the pull request says a review by hand started before it says the
     * review was not sent back: a report sent after that is still filed.
     */
    public const EXPIRES_MINUTES = 60;

    /**
     * The parts of the review that only run in the review server's sandbox, off
     * for one by hand: the run records what it really ran with.
     */
    public const MODULES = ['ocr' => false, 'scan' => false, 'floor_guard' => false, 'reach' => false, 'code_index' => false, 'extra_passes' => false, 'verify' => false];

    /**
     * The host a person signed in at for a repository's connection: who they are
     * there, whichever way the connection itself reaches the host.
     */
    protected const IDENTITY_HOSTS = ['bitbucket' => PersonalConnections::BITBUCKET, 'github' => PersonalConnections::GITHUB, 'github-app' => PersonalConnections::GITHUB];

    /** What the pull request says once a review by hand expired. */
    protected const NOT_SENT_BACK = 'The review by hand was not sent back';

    public function __construct(
        protected Precheck $precheck,
        protected Report $report,
        protected QueuedRuns $queued,
        protected RunConclusion $conclusion,
        protected RunLog $log,
        protected RepositoryAccess $access,
        protected PersonalConnections $personal,
    ) {}

    /**
     * Seconds the filing of a report may take.
     */
    public function lifetime(Repository $repository): int
    {
        return 600;
    }

    /**
     * Gathers what the reviewer reads for the pull request's head, and says on
     * the pull request that a review by hand started.
     *
     * @return array<string, mixed>
     *
     * @throws ActionRefused when the user may not, or there is nothing to review now
     */
    public function start(User $user, Repository $repository, ?int $pullRequestId, ?string $branch): array
    {
        $this->mustBeAllowed($user, $repository);

        ['id' => $id, 'branch' => $branch, 'commit' => $commit] = $this->head($repository, $pullRequestId, $branch);
        $directory = $this->directory();

        try {
            $outcome = $this->precheck->run($repository, $branch, $commit, 0, $directory, null, null, self::RUNNER, [ReviewProvider::ClaudeCode->value], self::MODULES, opens: false);

            if ($outcome['REVIEW_NEEDED'] !== 'true') {
                throw new ActionRefused("There is nothing to review on #{$id} now: its head was reviewed already and nobody commented since, it is a draft, or its reviews have cost its budget.");
            }

            $files = [];

            foreach ((new Finder)->files()->ignoreDotFiles(false)->in($directory) as $file) {
                $files[$file->getRelativePathname()] = $file->getContents();
            }
        } finally {
            File::deleteDirectory($directory);
        }

        $context = json_decode($files['review-context.json'] ?? '', true);
        $context = is_array($context) ? $context : [];
        [$files, $context] = $this->withInstructions($files, $context);
        $skill = $files['.review-instructions/skill.md'] ?? File::get(resource_path('review/skill/SKILL.md'));
        unset($files['.review-instructions/skill.md']);
        $destination = $outcome['REVIEW_DESTINATION_BRANCH'];

        $build = $this->nextBuild($repository);

        if ($this->queued->announce($repository, $branch, $commit, $build, "Review by hand started by {$user->name}", self::RUNNER) === null) {
            throw new ActionRefused("The review of #{$id} could not be put on record: the host did not answer.");
        }

        $run = ReviewRun::query()->where('repository_id', $repository->getKey())->where('build_number', $build)->firstOrFail();
        // Who it is for, and what it was handed: a report is only theirs to send, and
        // only while nothing that decides the review changed. The review takes the
        // record over when the report comes.
        $run->forceFill(['context' => ['manual' => ['by' => $user->getKey(), 'input_hash' => $context['input_hash'] ?? null]]])->save();
        $this->log->writer((int) $repository->getKey(), $build)?->note("Started by hand by {$user->name}, to review in their own setup without a sandbox.");

        $posted = $repository->sourceControl()->publishes()
            ? 'Review Central posts it on the pull request as its review.'
            : 'This repository\'s connection keeps its reviews in Review Central: the review is recorded there, and nothing is posted on the pull request.';

        return [
            'run' => $run->uuid,
            'repository' => $repository->fullName(),
            'pull_request_id' => $id,
            'branch' => $branch,
            'commit' => $commit,
            'destination_branch' => $destination,
            'steps' => [
                "Check out {$commit} in a clean worktree of the repository, and fetch origin/{$destination}.",
                'Make a new, empty directory outside that worktree, such as one from `mktemp -d`, and write each of `files` under its name there. Never into the worktree: a pull request can commit a link under those names that points elsewhere.',
                'Review from the worktree as `prompt` says, reading those files from that directory, and write the report as one JSON object that matches `report_schema`.',
                "Send it with `submit-manual-review-run`, with this `run` and `commit`. {$posted}",
            ],
            'prompt' => $this->prompt($skill, $context, isset($files['review-ticket.md']), $commit, $destination),
            'report_schema' => self::schema(),
            'files' => $files,
        ];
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
     * Files the report a reviewer wrote by hand: the review is opened as any is,
     * the report read as data, checked to be one, filed as the pull request's
     * review, and the review ended, all in this one call.
     *
     * @param  array<string, mixed>  $report  ai-review.json
     * @return array{filed: bool}
     *
     * @throws ActionRefused when the user may not, the run is not one to send, the pull request moved on, or it is no report
     */
    public function submit(User $user, Repository $repository, string $uuid, string $commit, array $report, ?int $seconds = null): array
    {
        $this->mustBeReport($report);
        $this->mustBeAllowed($user, $repository);

        $run = $this->access->run($user, $uuid);

        if ($run->repository_id !== $repository->getKey() || $run->runner !== self::RUNNER) {
            throw new ActionRefused('This is not a review by hand of '.$repository->fullName().'.');
        }

        // Until the review takes the record over; after, its status refuses.
        if (isset($run->context['manual']) && (int) ($run->context['manual']['by'] ?? 0) !== (int) $user->getKey()) {
            throw new ActionRefused('This review by hand was started by someone else: only they can send its report.');
        }

        $sending = Cache::lock(self::sendKey($run), $this->lifetime($repository));

        if (! $sending->get()) {
            throw new ActionRefused('This review is being sent already.');
        }

        try {
            return $this->file($user, $repository, $run->refresh(), $commit, $report, $seconds);
        } finally {
            $sending->release();
        }
    }

    /**
     * Says on the pull requests whose review by hand was not sent back within the
     * hour that it was not: their runs stay, and are taken up again when a report
     * still comes. Run every minute.
     *
     * @return int how many expired
     */
    public function expire(): int
    {
        $expired = ReviewRun::query()->with('repository')
            ->where('runner', self::RUNNER)
            ->where('status', ReviewRun::STATUS_QUEUED)
            ->where('started_at', '<', now()->subMinutes(self::EXPIRES_MINUTES))
            ->get();

        $count = 0;

        // One at a time with a report that comes now, on the run as it is then.
        foreach ($expired as $run) {
            $count += (int) Cache::lock(self::sendKey($run), $this->lifetime($run->repository))->get(function () use ($run): bool {
                if ($run->refresh()->status !== ReviewRun::STATUS_QUEUED) {
                    return false;
                }

                $this->queued->close($run->repository, (int) $run->build_number, ReviewRun::STATUS_TIMEOUT, self::NOT_SENT_BACK);

                return true;
            });
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{filed: bool}
     *
     * @throws ActionRefused
     */
    protected function file(User $user, Repository $repository, ReviewRun $run, string $commit, array $report, ?int $seconds): array
    {
        // Waiting for its report, or expired before it came: anything else was
        // sent already, or stopped.
        if (! in_array($run->status, [ReviewRun::STATUS_QUEUED, ReviewRun::STATUS_TIMEOUT], true)) {
            throw new ActionRefused("This review by hand is {$run->status}: nothing more is filed for it. Start a new one with `start-manual-review`.");
        }

        if (! ReviewContext::isSameCommit($run->commit, $commit)) {
            throw new ActionRefused("This review is of {$run->commit}; a report on {$commit} is not filed.");
        }

        $head = $this->head($repository, (int) $run->pull_request_id, null);

        if (! ReviewContext::isSameCommit($head['commit'], $run->commit)) {
            throw new ActionRefused("#{$run->pull_request_id} moved on to {$head['commit']} since this review started, and a report on {$run->commit} is not filed. Start a new one with `start-manual-review`.");
        }

        $build = (int) $run->build_number;
        $log = $this->log->writer((int) $repository->getKey(), $build);
        $handed = $run->context['manual']['input_hash'] ?? null;

        // Expired before it came: waiting again, so opening it takes it up.
        if ($run->status === ReviewRun::STATUS_TIMEOUT) {
            $run->forceFill(['status' => ReviewRun::STATUS_QUEUED, 'finished_at' => null, 'summary' => null])->save();
            $log?->note('The report came after the hour; the review is taken up again.');
        }

        $this->markRunning($repository, $build);
        $directory = $this->directory();
        $opened = false;

        try {
            $log?->note("Report sent by {$user->name}.");
            $log?->note('── precheck ──');

            $outcome = $this->precheck->run($repository, $run->branch, $run->commit, $build, $directory, null, $log, self::RUNNER, [ReviewProvider::ClaudeCode->value], self::MODULES);
            $opened = $outcome['REVIEW_NEEDED'] === 'true';

            if (! $opened) {
                $this->queued->close($repository, $build, ReviewRun::STATUS_SKIPPED, 'Not reviewed');

                throw new ActionRefused('The report is not filed: another review of this pull request is running, or its head was reviewed meanwhile. The run\'s log says which.');
            }

            // Something that decides the review changed since it was handed out: a
            // comment, a review that finished, the ticket or the instructions. The
            // report answers what was, so it is not filed.
            $current = ReviewRun::query()->whereKey($run->getKey())->value('input_hash');

            if (is_string($handed) && $current !== $handed) {
                ReviewRun::query()->whereKey($run->getKey())->update(['status' => ReviewRun::STATUS_SKIPPED, 'summary' => 'The pull request changed since the review by hand started.', 'finished_at' => now()]);

                throw new ActionRefused('The report is not filed: the pull request changed since this review started (a comment, a review, the ticket or the instructions). Start a new one with `start-manual-review`.');
            }

            File::put("{$directory}/ai-review.json", (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $log?->note('── report ──');

            // Nothing of the cost: it was spent on the reviewer's own account, not the team's budget.
            $filed = $this->report->run($repository, $run->branch, $run->commit, $build, (int) $run->pull_request_id, $directory, null, $log);

            // The server's clock counts from the start to the report; what the reviewer measured is the review.
            if ($seconds !== null) {
                ReviewRun::query()->whereKey($run->getKey())->update(['duration_seconds' => min($seconds, 86400)]);
            }

            return ['filed' => $filed];
        } catch (ActionRefused $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $log?->note('The report could not be filed: '.$exception->getMessage());
            $this->queued->close($repository, $build, ReviewRun::STATUS_FAILED, 'The review could not be filed');

            throw new ActionRefused('The report could not be filed: '.$exception->getMessage());
        } finally {
            File::deleteDirectory($directory);

            // Also when it failed halfway: the lock it may hold goes back.
            $this->conclusion->conclude($repository, $run->branch, $run->commit, $build, reviewing: $opened);
            $this->markEnded($repository, $build);
        }
    }

    /**
     * The open pull request a number or a branch names, as the host has it now.
     *
     * @return array{id: int, branch: string, commit: string}
     *
     * @throws ActionRefused
     */
    protected function head(Repository $repository, ?int $pullRequestId, ?string $branch): array
    {
        $branch = app(PullRequestFeedback::class)->resolve($repository, $pullRequestId, $branch)['branch'];
        $pullRequest = is_string($branch) && $branch !== '' ? $repository->sourceControl()->findOpenPullRequestByBranch($branch) : null;
        $head = (string) ($pullRequest['source']['commit']['hash'] ?? '');

        if ($pullRequest === null || $head === '') {
            throw new ActionRefused('There is no open pull request '.($pullRequestId === null ? "from {$branch}" : "#{$pullRequestId}").' to review.');
        }

        // A branch can have two open pull requests; a number is held to.
        if ($pullRequestId !== null && (int) $pullRequest['id'] !== $pullRequestId) {
            throw new ActionRefused("The open pull request from {$branch} is #{$pullRequest['id']}, not #{$pullRequestId}.");
        }

        return [
            'id' => (int) $pullRequest['id'],
            'branch' => (string) $branch,
            'commit' => $repository->sourceControl()->resolveCommit($head) ?? $head,
        ];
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

    protected function directory(): string
    {
        $directory = rtrim((string) config('review.container.work_directory'), '/').'/manual-'.Str::random(20);
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    protected static function sendKey(ReviewRun $run): string
    {
        return "review-manual-send:{$run->getKey()}";
    }
}
