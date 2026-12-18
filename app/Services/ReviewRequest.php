<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BuildState;
use App\Enums\ReviewCommandAccess;
use App\Enums\ReviewsFrom;
use App\Exceptions\ActionRefused;
use App\Exceptions\RepositoryNotFound;
use App\Filament\App\Resources\PullRequests\PullRequestResource;
use App\Jobs\CheckReviewRules;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\Tenant;
use App\Runners\Container\ReviewSessions;
use App\Runners\Local\ManualReviews;
use App\SourceControl\GitHubClient;
use App\SourceControl\PullRef;
use App\SourceControl\WebhookEvent;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Starts the AI review from the connection's webhook: for every new head of a pull
 * request that is not a draft, for a draft marked ready, and for a `/review`
 * comment. A comment that starts with `@review` is a question for the reviewer,
 * which {@see ReviewQuestions} takes.
 *
 * A `/review` comment needs no override in the precheck: it is itself something the
 * last review has not seen, and that is what lets a run on a commit that was already
 * reviewed through, a draft too. Text after the command reaches the review the same
 * way, as a comment to weigh, never as an instruction for how to review.
 *
 * Only for a repository whose pull requests are reviewed: one added to try a review
 * on is left to a person. And only from someone the tenant lets start one by
 * comment ({@see Tenant::allowsReviewCommandFrom()}); anyone else is told so once,
 * in a reply under their comment.
 *
 * A pull request from a fork is reviewed only when the tenant turned that on, and
 * only where the host keeps its head in the repository itself ({@see PullRef}):
 * its code is anyone's, and it runs with the tenant's AI key and on its budget.
 *
 * A review that is already running is left alone: the run started here is turned
 * away by the review lock and waits for it like any other.
 */
class ReviewRequest
{
    public const COMMAND = '/review';

    /** What the pull requests with the security updates and the security rules change. */
    protected const DEPENDENCY_FILES = ['composer.json', 'composer.lock'];

    /** How long a review started by hand still has its draft reviewed, when its run has not got that far. */
    public const ASKED_DAYS = 2;

    /**
     * How long a second event for the same head of a pull request counts as the
     * same push.
     */
    protected const SAME_PUSH_SECONDS = 120;

    /**
     * A run in one of these on a commit means that commit is reviewed, or will be.
     */
    protected const REVIEWING = [
        ReviewRun::STATUS_QUEUED,
        ReviewRun::STATUS_PENDING,
        ReviewRun::STATUS_RUNNING,
        ReviewRun::STATUS_FINISHED,
    ];

    public function __construct(protected PullRequestTracking $tracking) {}

    /**
     * Whether this account's `/review` comment starts a review here: the team lets
     * it comment the command, and where only the trusted accounts' pull requests are
     * reviewed by themselves, it is one of them. handleComment() applies the same
     * two rules, each with its own refusal.
     */
    public static function mayStartByComment(Repository $repository, ?string $accountId, ?string $nickname): bool
    {
        return $repository->tenant->allowsReviewCommandFrom($accountId, $nickname)
            && ($repository->reviews_from !== ReviewsFrom::Trusted || $repository->tenant->trusts($accountId, $nickname));
    }

    public static function isRequest(string $comment): bool
    {
        return preg_match('~^'.preg_quote(self::COMMAND, '~').'(?:\s|$)~', ltrim($comment)) === 1;
    }

    /**
     * The comment that asks for a review, with what the person wants it to know.
     */
    public static function comment(?string $note): string
    {
        $note = trim((string) $note);

        return $note === '' ? self::COMMAND : self::COMMAND."\n\n".$note;
    }

    /**
     * @throws RequestException when the host refuses to start it
     */
    public function handle(Repository $repository, WebhookEvent $event): void
    {
        // Every pull request is kept, reviewed by itself or not: the overview lists
        // them, for a person to start the ones that wait.
        if ($event->type === WebhookEvent::PULL_REQUEST_CHANGED) {
            $this->handlePullRequest($repository, $event->pullRequest);

            return;
        }

        // An approval or a request for changes: whose turn it is, and nothing to start.
        if ($event->type === WebhookEvent::PULL_REQUEST_REVIEWED) {
            $this->handleReviewed($repository, $event->pullRequest);

            return;
        }

        // A comment is someone asking, by name: a `/review` or a question is answered
        // also where reviews do not start by themselves, as the panel's Review is.
        if ($event->type === WebhookEvent::COMMENT_CREATED) {
            $this->handleComment($repository, $event);
        }
    }

    protected function handleComment(Repository $repository, WebhookEvent $event): void
    {
        $questions = app(ReviewQuestions::class);

        // The command first: under one of the reviewer's answers it is still a command.
        // Anything else may be a question: asked by name, or a reply under one of
        // the reviewer's answers or findings. The question service decides.
        if (! self::isRequest((string) $event->comment)) {
            $questions->ask($repository, $event);

            return;
        }

        $pullRequest = $event->pullRequest;

        if (($pullRequest['state'] ?? null) !== 'OPEN') {
            return;
        }

        if (! $repository->tenant->allowsReviewCommandFrom($event->commentAuthorId, $event->commentAuthorNickname)) {
            $this->refuse($repository, $event, match ($repository->tenant->review_command) {
                ReviewCommandAccess::Nobody => 'A review is not started by comment here.',
                default => 'Only the accounts this team has listed in Review Central can start a review by comment.',
            }.($repository->reviewsByThemselves() ? ' A review still starts on every push to the pull request.' : ' Someone in the team can start it from Review Central.'));

            return;
        }

        // Where only the trusted accounts' pull requests are reviewed by themselves,
        // only they start one by comment too, whoever else may comment /review.
        if ($repository->reviews_from === ReviewsFrom::Trusted
            && ! $repository->tenant->trusts($event->commentAuthorId, $event->commentAuthorNickname)) {
            $this->refuse($repository, $event, 'On this repository only the accounts this team trusts start a review. Someone in the team can start it from Review Central.');

            return;
        }

        $fork = self::forkRefusal($repository, $pullRequest);

        if ($fork !== null) {
            $this->refuse($repository, $event, $fork);

            return;
        }

        $this->start($repository, $pullRequest['source']['branch']['name'] ?? null);
    }

    /**
     * Why a pull request from a fork is not reviewed by itself, or null when it is
     * not from one, or may be.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public static function forkRefusal(Repository $repository, array $pullRequest): ?string
    {
        if (! self::reviewable($pullRequest)) {
            return 'This pull request comes from a fork, and its host keeps no copy of its branch in this repository, so it cannot be reviewed here.';
        }

        return ($pullRequest['from_fork'] ?? false) === true && ! $repository->tenant->review_forks
            ? 'Pull requests from forks are not reviewed here by themselves: their code would run with this team\'s AI key and on its budget. Someone in the team can start one from Review Central, or turn it on under Review settings.'
            : null;
    }

    /**
     * Whether the pull request's code can be reviewed from its branch in this
     * repository: any but a fork's whose host keeps no copy of it here.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public static function reviewable(array $pullRequest): bool
    {
        return ($pullRequest['from_fork'] ?? false) !== true
            || PullRef::id((string) ($pullRequest['source']['branch']['name'] ?? '')) !== null;
    }

    /**
     * Whether the pull request is one this application opens for the security
     * updates or the security rules, and its diff changes nothing but composer.json
     * and composer.lock. Those it opens go from their own branch to the main
     * branch; one whose diff or main branch cannot be read is reviewed.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    protected static function isOwnDependencyChange(Repository $repository, array $pullRequest): bool
    {
        $branch = $pullRequest['source']['branch']['name'] ?? null;
        $destination = $pullRequest['destination']['branch']['name'] ?? null;

        if (($pullRequest['from_fork'] ?? false) === true
            || ! in_array($branch, [config('review.security_updates.branch'), config('review.security_rules.branch')], true)
            || ! is_string($destination) || $destination === $branch) {
            return false;
        }

        try {
            $host = $repository->sourceControl();

            if (($host->getRepository()['mainbranch']['name'] ?? null) !== $destination) {
                return false;
            }

            $diff = $host->getPullRequestDiff((string) $pullRequest['id']);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return self::changesOnly($diff, self::DEPENDENCY_FILES);
    }

    /**
     * Whether every file the diff touches, on both sides of a rename, is one of
     * these: a header that is not read as a/path b/path, such as a quoted one,
     * counts as another file.
     *
     * @param  list<string>  $paths
     */
    protected static function changesOnly(string $diff, array $paths): bool
    {
        $headers = 0;

        foreach (preg_split('/\R/', $diff) ?: [] as $line) {
            if (! str_starts_with($line, 'diff --git ')) {
                continue;
            }

            $headers++;

            if (preg_match('#^diff --git a/(\S+) b/(\S+)$#', $line, $match) !== 1
                || ! in_array($match[1], $paths, true) || ! in_array($match[2], $paths, true)) {
                return false;
            }
        }

        return $headers > 0;
    }

    /**
     * Says under a comment why it started nothing: once, however often the host
     * delivers it.
     */
    protected function refuse(Repository $repository, WebhookEvent $event, string $reason): void
    {
        $pullRequestId = $event->pullRequest['id'] ?? null;

        if ($event->commentId === null || ! is_numeric($pullRequestId)
            || ! Cache::add("review-command-refused:{$repository->getKey()}:{$event->commentId}", true, now()->addDay())) {
            return;
        }

        app(ReviewQuestions::class)->reply($repository, (int) $pullRequestId, $event->commentId, $reason);
    }

    /**
     * Keeps the open pull request for the overview, and starts the review of a new
     * head, or of a draft marked ready, unless its head is reviewed or being
     * reviewed. Marked ready again without new commits, it has nothing new to
     * review. One the repository does not review by itself waits for a person.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handlePullRequest(Repository $repository, array $data): void
    {
        if (! isset($data['id']) || ! is_bool($data['draft'] ?? null)) {
            return;
        }

        $key = ['repository_id' => $repository->getKey(), 'pull_request_id' => (int) $data['id']];

        if (($data['state'] ?? null) !== 'OPEN') {
            // Merged with findings still open: they go on the repository's backlog.
            // First, so a failure leaves the pull request listed for the next sync.
            if (($data['state'] ?? null) === 'MERGED') {
                app(OpenFindings::class)->record($repository, (int) $data['id'], is_string($data['merge_commit']['hash'] ?? null) ? $data['merge_commit']['hash'] : null, is_string($data['destination']['branch']['name'] ?? null) ? $data['destination']['branch']['name'] : null);
                // It may have brought rules into the repository's own rule files.
                CheckReviewRules::afterMerge($repository);
            }

            OpenPullRequest::close($key['repository_id'], $key['pull_request_id'], ($data['state'] ?? null) === 'MERGED', self::timestamp($data['updated_on'] ?? null));

            // Merged or declined: what the reviewer kept of it has no further use.
            if (is_string($data['source']['branch']['name'] ?? null)) {
                app(ReviewSessions::class)->forget($repository, $data['source']['branch']['name']);
            }

            return;
        }

        $updatedOn = self::timestamp($data['updated_on'] ?? null);

        if (OpenPullRequest::staysClosed($key, $updatedOn)) {
            return;
        }

        // Created outside the transaction, so a second delivery racing to create the
        // same row finds it instead of failing on the unique key.
        OpenPullRequest::query()->createOrFirst($key, ['draft' => $data['draft'], 'source_updated_on' => $updatedOn]);

        $commit = $data['source']['commit']['hash'] ?? null;

        $markedReady = DB::transaction(function () use ($repository, $key, $data, $updatedOn, $commit): bool {
            $record = OpenPullRequest::query()->where($key)->lockForUpdate()->firstOrFail();

            // Deliveries arrive out of order, so an older snapshot says nothing.
            if ($updatedOn !== null && $record->source_updated_on !== null && $updatedOn < $record->source_updated_on) {
                return false;
            }

            $wasDraft = $record->draft;
            $this->tracking->track($repository, $record, $data);
            $this->fill($record, $data);
            $record->source_updated_on = $updatedOn ?? $record->source_updated_on;

            // A new head waits afresh, if it waits at all: decided below.
            if (is_string($commit) && $commit !== '' && $record->commit !== $commit) {
                $record->commit = $commit;
                $record->awaiting_approval = false;
            }

            $record->save();

            return $wasDraft && ! $record->draft;
        });

        $this->describe($key);

        // Nothing else starts a review: every new head of a pull request that is
        // not a draft is started here. The review's own edit of the description
        // arrives as an update too, with a head that is reviewed by then.
        $wanted = $markedReady || ! $data['draft'];

        if (! $wanted || ! is_string($commit) || $commit === '' || $this->isReviewing($repository, (int) $data['id'], $commit)) {
            return;
        }

        // Turned off, or added to try a review on: listed, and left to a person.
        if (! $this->runsTheReview($repository)) {
            return;
        }

        // A fork whose branch its host keeps nowhere in this repository, as on
        // Bitbucket, cannot be reviewed from it at all: there is nothing to wait for.
        if (! self::reviewable($data)) {
            return;
        }

        // The pull requests with the security updates and the security rules are
        // this application's own work: as long as they change only composer.json
        // and composer.lock, listed, and reviewed when a person asks.
        if (self::isOwnDependencyChange($repository, $data)) {
            return;
        }

        // A fork's pull request that may not be reviewed by itself, or one by an
        // account the team does not trust where only theirs are: it waits for
        // someone in the team, and says so on the pull request, once per head.
        if (self::forkRefusal($repository, $data) !== null || ! $this->reviewsAuthorOf($repository, $data)) {
            if (Cache::add("review-await:{$repository->getKey()}:{$data['id']}:{$commit}", true, self::SAME_PUSH_SECONDS)) {
                $this->await($repository, $key, $commit);
            }

            return;
        }

        // A host sends more than one event for one push, and the first has no run
        // on record yet when the second arrives.
        if (! Cache::add("review-start:{$repository->getKey()}:{$data['id']}:{$commit}", true, self::SAME_PUSH_SECONDS)) {
            return;
        }

        $this->start($repository, $data['source']['branch']['name'] ?? null);
    }

    /**
     * Brings a listed pull request up to date with the host's own word of it, for
     * a delivery that was missed or came before its turn was kept: gone when it is
     * no longer open, and nothing started.
     *
     * @param  array<string, mixed>|null  $data  the pull request as the host gives it, null when it has none
     */
    public function sync(Repository $repository, int $pullRequestId, ?array $data): void
    {
        if ($data === null || ($data['state'] ?? null) !== 'OPEN') {
            if (($data['state'] ?? null) === 'MERGED') {
                app(OpenFindings::class)->record($repository, $pullRequestId, is_string($data['merge_commit']['hash'] ?? null) ? $data['merge_commit']['hash'] : null, is_string($data['destination']['branch']['name'] ?? null) ? $data['destination']['branch']['name'] : null);
                CheckReviewRules::afterMerge($repository);
            }

            // None at all, as for one the host deleted: nothing to keep of it.
            if ($data === null) {
                OpenPullRequest::query()->where(['repository_id' => $repository->getKey(), 'pull_request_id' => $pullRequestId])->delete();
            } else {
                OpenPullRequest::close($repository->getKey(), $pullRequestId, ($data['state'] ?? null) === 'MERGED', self::timestamp($data['updated_on'] ?? null));
            }

            return;
        }

        $this->handleReviewed($repository, $data);
    }

    /**
     * Keeps an approval, a request for changes or the withdrawal of either, which
     * changes whose turn it is and starts nothing. A pull request not seen before
     * is listed from it.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleReviewed(Repository $repository, array $data): void
    {
        if (! isset($data['id']) || ($data['state'] ?? null) !== 'OPEN') {
            return;
        }

        $key = ['repository_id' => $repository->getKey(), 'pull_request_id' => (int) $data['id']];

        $updatedOn = self::timestamp($data['updated_on'] ?? null);

        if (OpenPullRequest::staysClosed($key, $updatedOn)) {
            return;
        }

        OpenPullRequest::query()->createOrFirst($key, ['draft' => ($data['draft'] ?? false) === true]);

        DB::transaction(function () use ($repository, $key, $data, $updatedOn): void {
            $record = OpenPullRequest::query()->where($key)->lockForUpdate()->firstOrFail();

            // A snapshot older than the one kept says nothing of the head or the
            // title: only what the reviewers did, which is the delivery's own news.
            if ($updatedOn !== null && $record->source_updated_on !== null && $updatedOn < $record->source_updated_on) {
                $this->tracking->track($repository, $record, ['source' => [], 'draft' => null] + $data);
                $record->save();

                return;
            }

            $this->tracking->track($repository, $record, $data);
            $this->fill($record, $data);
            $record->source_updated_on = $updatedOn ?? $record->source_updated_on;

            $commit = $data['source']['commit']['hash'] ?? null;

            // A new head waits afresh, if it waits at all: its own delivery decides.
            if (is_string($commit) && $commit !== '' && $record->commit !== $commit) {
                $record->commit = $commit;
                $record->awaiting_approval = false;
            }

            $record->save();
        });

        $this->describe($key);
    }

    /**
     * The fields a delivery says of the pull request. A new head waits afresh for
     * the review: whether it waits at all is decided by the caller.
     *
     * @param  array<string, mixed>  $data
     */
    protected function fill(OpenPullRequest $record, array $data): void
    {
        $record->forceFill([
            'draft' => is_bool($data['draft'] ?? null) ? $data['draft'] : $record->draft,
            'title' => self::text($data['title'] ?? null),
            'author' => self::text($data['author']['display_name'] ?? null),
            'author_id' => self::text($data['author']['account_id'] ?? null),
            'author_nickname' => self::text($data['author']['nickname'] ?? null),
            'branch' => self::text($data['source']['branch']['name'] ?? null),
            'from_fork' => ($data['from_fork'] ?? false) === true,
        ]);
    }

    /**
     * @param  array{repository_id: mixed, pull_request_id: int}  $key
     */
    protected function describe(array $key): void
    {
        $record = OpenPullRequest::query()->with('repository.tenant')->where($key)->first();

        if ($record !== null) {
            rescue(fn () => $this->tracking->describe($record), null, true);
        }
    }

    /**
     * Whether the repository reviews this pull request's author's work by itself.
     *
     * @param  array<string, mixed>  $data
     */
    protected function reviewsAuthorOf(Repository $repository, array $data): bool
    {
        return $repository->reviews_from === ReviewsFrom::Everyone
            || $repository->tenant->trusts(self::text($data['author']['account_id'] ?? null), self::text($data['author']['nickname'] ?? null));
    }

    /**
     * Marks the pull request as waiting for someone to start its review, and shows
     * that on its head as the review's build status, which leads to the overview;
     * as a GitHub App, as a check with a button that starts it. The review's own
     * status replaces it once it starts.
     *
     * @param  array{repository_id: mixed, pull_request_id: int}  $key
     */
    protected function await(Repository $repository, array $key, string $commit): void
    {
        OpenPullRequest::query()->where($key)->where('commit', $commit)->update(['awaiting_approval' => true]);

        $url = PullRequestResource::getUrl('index', panel: 'app', tenant: $repository->tenant);
        $description = 'Waiting for someone in the team to start the review in Review Central';

        try {
            $sourceControl = $repository->sourceControl();

            // As a GitHub App: a check with a button that starts it, on GitHub itself.
            $sourceControl instanceof GitHubClient
                ? $sourceControl->requestApproval($commit, $url, $description)
                : $sourceControl->setBuildStatus($commit, BuildState::InProgress, $url, $description);
        } catch (Throwable $exception) {
            // Best effort: the pull request is listed either way.
            report($exception);
        }
    }

    protected static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Starts the review of an open pull request for someone who asked by name,
     * outside the panel, as a push would: refused when it would review another
     * pull request, or find nothing to do.
     *
     * @return array{id: int, branch: string}
     *
     * @throws RepositoryNotFound when the pull request is unknown
     * @throws ActionRefused when it cannot be reviewed now
     */
    public function request(Repository $repository, ?int $pullRequestId, ?string $branch = null): array
    {
        $feedback = app(PullRequestFeedback::class);
        $pullRequest = $feedback->resolve($repository, $pullRequestId, $branch);
        $record = $pullRequest['record'];

        if ($record === null || blank($record->branch)) {
            throw new ActionRefused("Pull request #{$pullRequest['id']} is not open, as far as Review Central knows: only an open pull request is reviewed.");
        }

        // A run is started for a branch, and finds its pull request by it.
        $siblings = OpenPullRequest::query()->where('repository_id', $repository->getKey())->where('branch', $record->branch)->whereKeyNot($record->getKey())->pluck('pull_request_id');

        if ($siblings->isNotEmpty()) {
            throw new ActionRefused("{$record->branch} has more than one open pull request (#{$record->pull_request_id} and #{$siblings->implode(', #')}), and a review started here could land on another than #{$record->pull_request_id}.".($repository->reviewsByThemselves() ? ' Push to start the review instead.' : ''));
        }

        if ($feedback->hasNothingNew($repository, $record)) {
            throw new ActionRefused("The newest review already covers the head of #{$record->pull_request_id}, and nobody commented since, so a review now would be skipped. Reply under the findings first".($repository->reviewsByThemselves() ? ' (a resolved thread alone is read at the next push), or push.' : '.'));
        }

        try {
            $this->start($repository, $record->branch, strict: true);
        } catch (RuntimeException $exception) {
            throw new ActionRefused($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            throw new ActionRefused('The review could not be started: '.$exception->getMessage());
        }

        return ['id' => $record->pull_request_id, 'branch' => $record->branch];
    }

    /**
     * Starts the review on the branch of an open pull request, on the runner the
     * repository chose.
     *
     * @param  bool  $strict  a person asked for it: throw when the repository's runner is not set up, and review a draft
     * @return ReviewRun|null the run as it was queued, for a link to it; null when none was recorded, as for a branch without an open pull request
     *
     * @throws RuntimeException when $strict and the runner is not set up
     * @throws Throwable when the runner could not start it
     */
    public function start(Repository $repository, mixed $branch, bool $strict = false): ?ReviewRun
    {
        if (! is_string($branch) || $branch === '') {
            return null;
        }

        $runner = $repository->runner();

        // Said at once to a person who asked. A webhook's review goes ahead, and
        // ends as one that did not finish, with the reason in its log.
        if ($strict && ! $runner->available()) {
            throw new RuntimeException(__(':repository reviews on :runner, which is not set up on this installation. :hint Or pick another runner under "Runs on".', ['repository' => $repository->fullName(), 'runner' => $runner->label(), 'hint' => $runner->setupHint()]));
        }

        // A person asked for this review by name, so a draft is reviewed, as on a
        // /review comment. Kept by branch, which is all a run starts with: the pull
        // request may not be listed here yet. Noted before the run starts, which may
        // be at once.
        if ($strict) {
            Cache::put(self::askedKey($repository, $branch), now()->toIso8601String(), now()->addDays(self::ASKED_DAYS));
        }

        // Not pinned to a commit: the delivery only carries an abbreviated hash, and
        // the branch as it is now is what the person asked to have reviewed.
        $build = $repository->runner()->start($repository, $branch);

        // Started, by a person or by itself: none of its pull requests waits any more.
        OpenPullRequest::query()->where('repository_id', $repository->getKey())->where('branch', $branch)->update(['awaiting_approval' => false]);

        return $build === null ? null : $repository->reviewRuns()->where('build_number', $build)->latest('id')->first();
    }

    /**
     * When someone last started the review of a branch by hand, if they did in the
     * last ASKED_DAYS.
     */
    public static function askedAt(Repository $repository, string $branch): ?string
    {
        $askedAt = Cache::get(self::askedKey($repository, $branch));

        return is_string($askedAt) ? $askedAt : null;
    }

    protected static function askedKey(Repository $repository, string $branch): string
    {
        return "review-asked:{$repository->getKey()}:".hash('sha256', $branch);
    }

    /**
     * The host's timestamp as a UTC string to the microsecond, which sorts as it
     * reads: two updates within one second still come in the right order.
     */
    protected static function timestamp(mixed $time): ?string
    {
        return is_string($time) ? Carbon::parse($time)->utc()->format('Y-m-d\TH:i:s.u') : null;
    }

    protected function runsTheReview(Repository $repository): bool
    {
        // Added to try a review on, or turned off here or for the whole team: only
        // a person starts one, in the panel or by comment.
        return $repository->reviewsByThemselves();
    }

    /**
     * Whether a review of `$commit` in this pull request finished, runs or waits for
     * the lock. A custom run is not published, so it does not count.
     */
    protected function isReviewing(Repository $repository, int $pullRequestId, string $commit): bool
    {
        return ReviewRun::query()
            ->where('repository_id', $repository->getKey())
            ->where('pull_request_id', $pullRequestId)
            ->where('custom', false)
            ->whereIn('status', self::REVIEWING)
            // A review by hand that was started is no review of the commit until its
            // report comes, which it may never.
            ->where(fn ($query) => $query->where('status', '!=', ReviewRun::STATUS_QUEUED)->orWhereNull('runner')->orWhere('runner', '!=', ManualReviews::RUNNER))
            ->where('commit', 'like', substr($commit, 0, 7).'%')
            ->pluck('commit')
            ->contains(fn (string $runCommit): bool => ReviewContext::isSameCommit($runCommit, $commit));
    }
}
