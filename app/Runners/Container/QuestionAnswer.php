<?php

declare(strict_types=1);

namespace App\Runners\Container;

use App\Enums\FindingVerdictKind;
use App\Jobs\ApplySettledFindings;
use App\Models\FindingVerdict;
use App\Models\ReviewQuestion;
use App\Services\FindingSettlement;
use App\Services\PullRequestFeedback;
use App\Services\ReviewContext;
use App\Services\ReviewCredentials;
use App\Services\ReviewPublisher;
use App\Services\ReviewQuestions;
use App\Services\ReviewSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Has the reviewer answer one question about a pull request, and posts the answer
 * under the comment that asked; one asked on a review's page is answered there
 * alone, and nothing is posted.
 *
 * The branch is cloned and the reviewer runs once in the sandbox a review runs in,
 * with the AI provider's key and nothing else, and vendor/ as the review has it. Its home is a copy of the session
 * the last review of the branch ended in: the answer is no part of the review, and
 * a review may be using the home it was copied from.
 *
 * A recheck is asked by Review Central, not by a person: the reviewer checks the
 * findings the team called wrong against the code, and where the code does not
 * bear the person out, says so in the finding's thread, as the next review would.
 * The team's decision stands either way.
 */
class QuestionAnswer
{
    /** The longest answer that is posted; the rest is cut with a note. */
    protected const LONGEST = 6000;

    /** Where in the sandbox's home a recheck's findings are put, beside the review's session: too many for one variable of its environment. */
    protected const RECHECK_FILE = '.review-recheck';

    public function __construct(
        protected Checkout $checkout,
        protected Sandbox $sandbox,
        protected ReviewSessions $sessions,
        protected ReviewCredentials $credentials,
        protected ReviewQuestions $questions,
        protected Sandboxes $sandboxes,
        protected RunLog $log,
        protected ComposerCache $composerCache,
        protected PullRequestFeedback $feedback,
    ) {}

    public function give(ReviewQuestion $question): void
    {
        $repository = $question->repository;
        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-question-{$question->getKey()}";
        $home = "{$directory}-home";
        $environment = $this->credentials->environment($repository->tenant);
        // What it does while it answers, for the question's page, as a review's log is.
        $log = $this->log->questionWriter($question, $environment);

        try {
            $log?->note('── clone ──');

            File::ensureDirectoryExists(dirname($directory), 0700);
            File::deleteDirectory($directory);
            File::deleteDirectory($home);

            // A trial's own session for a question on its page, else the branch's.
            $resumed = $this->sessions->copy($repository, $question->run === null ? $question->branch : ReviewSessions::forRun($question->run), $home) !== null;
            File::ensureDirectoryExists($home, 0700);

            // A recheck reads the commit its review read, whatever was pushed since:
            // what it agrees to settles that review's findings.
            $this->checkout->clone($repository, $question->branch, $question->recheck === null ? null : $question->run?->commit, $directory);

            // The branch it merges into, so the reviewer can see the change itself and
            // not only the code as it is. Without it, it still answers from the code.
            $destination = $this->destination($question);

            if ($destination !== null) {
                rescue(fn () => $this->checkout->prepareRange($repository, $directory, $destination, null), null, false);
            }

            // The mount point of the scripts, the worker's own whatever the branch has there.
            foreach (["{$directory}/.review", "{$directory}/.review/skill", "{$directory}/review-answer.json"] as $path) {
                if (is_link($path)) {
                    unlink($path);
                }
            }

            File::delete("{$directory}/review-answer.json");

            // A recheck's findings, all of them, in the sandbox's own home, as its session is.
            if ($question->recheck !== null) {
                File::put("{$home}/".self::RECHECK_FILE, $this->asked($question));
            }
            File::ensureDirectoryExists("{$directory}/.review/skill");

            $settings = ReviewSettings::variables($repository, null, (string) $question->pull_request_id);
            $log?->note($resumed ? 'Answering from the session of the last review.' : 'No session of a review to answer from: answering from the code.');
            $log?->note('── reviewer ──');

            // Where the repository's reviews run.
            $result = $this->sandboxes->for(null, $repository, $this->sandbox)->run(
                "review-{$repository->getKey()}-question-{$question->getKey()}",
                'sh .review/skill/answer-question.sh',
                $directory,
                $environment
                    + array_intersect_key($settings, ['CLAUDE_REVIEW_MODEL' => true, 'REVIEW_QUESTION_WEB_SEARCH' => true])
                    + ['CI' => 'true']
                    + ($question->recheck === null ? ['REVIEW_QUESTION' => $this->asked($question)] : ['REVIEW_RECHECK' => 'true']),
                trusted: false,
                timeout: (int) config('review.container.question_timeout'),
                home: $home,
                output: $log === null ? null : $log->write(...),
                // vendor/ as the review has it: the packages' code is where many answers are.
                composerCache: $this->composerCache->directory($repository),
            );
            $log?->flush();

            $answer = $result->successful() ? $this->read("{$directory}/review-answer.json", $question->recheck !== null) : null;

            if ($answer === null) {
                Log::warning('A question for the reviewer got no answer', ['repository' => $repository->fullName(), 'question' => $question->getKey(), 'exit' => $result->exitCode()]);
                $log?->note("No answer: the reviewer ended with exit code {$result->exitCode()}.");
                $this->fail($question);

                return;
            }

            $log?->note('Answered.');

            if ($question->recheck !== null) {
                $answer['text'] = $this->rechecked($question, $answer['structured'] ?? []);
            }

            // Asked on the review's page: answered there alone.
            $reply = $question->comment_id === null ? null : $this->questions->reply($repository, $question->pull_request_id, $question->comment_id, $answer['text']);

            $question->update([
                'answer' => $answer['text'],
                'answer_comment_id' => $reply,
                'status' => ReviewQuestion::STATUS_ANSWERED,
                'resumed' => $resumed,
                'model' => $answer['model'],
                'cost' => $answer['cost'],
                'answered_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $log?->note('Stopped: '.$exception->getMessage());

            throw $exception;
        } finally {
            $log?->flush();
            File::deleteDirectory($directory);
            File::deleteDirectory($home);
        }
    }

    /**
     * The question as the reviewer gets it: a follow-up with what it follows, since
     * the session it answers from is the review's and not the thread's.
     */
    protected function asked(ReviewQuestion $question): string
    {
        return $this->review($question).($question->recheck === null ? $this->question($question) : $this->recheck($question));
    }

    /**
     * The findings the team dismissed, each with who did and why, and what was
     * said in its thread on the pull request.
     */
    protected function recheck(ReviewQuestion $question): string
    {
        $findings = collect($question->run->findings ?? [])->keyBy(fn (array $finding): string => (string) ($finding['id'] ?? ''));
        $threads = $this->threads($question);
        $verdicts = FindingVerdict::query()->with('user')
            ->where('review_run_id', $question->review_run_id)
            ->whereIn('finding_id', $question->recheck ?? [])
            ->where('verdict', '!=', FindingVerdictKind::Valid)
            ->get()
            ->groupBy('finding_id');
        $parts = [];

        foreach ($question->recheck ?? [] as $id) {
            $finding = $findings->get($id, []);
            $said = collect($threads[$id]['replies'] ?? [])
                ->reject(fn (array $reply): bool => (bool) $reply['by_review'])
                ->map(fn (array $reply): string => '- '.$reply['author'].': '.mb_substr(trim(str_replace(FindingSettlement::SETTLED_MARKER, '', (string) $reply['text'])), 0, 1000));

            $parts[] = "{$id}: ".($finding['title'] ?? '')
                .(isset($finding['path']) ? ' — '.$finding['path'].(isset($finding['line']) ? ':'.$finding['line'] : '') : '')
                .(filled($finding['details'] ?? null) ? "\n".mb_substr((string) $finding['details'], 0, 1500) : '')
                ."\n\nWho dismissed it, and why:\n".($verdicts->get($id)?->map(fn (FindingVerdict $verdict): string => '- '.$verdict->explanation())->implode("\n") ?: '- (no reason given)')
                .($said->isEmpty() ? '' : "\n\nWhat they said in its thread:\n".$said->implode("\n"));
        }

        return "The team dismissed these findings of the review. Check each against the code.\n\n".implode("\n\n---\n\n", $parts);
    }

    /**
     * The threads of the review's findings on the pull request, by finding id;
     * none where the host cannot be read.
     *
     * @return array<string, array{comment_id: mixed, resolved: bool, replies: array<int, array<string, mixed>>}>
     */
    protected function threads(ReviewQuestion $question): array
    {
        return rescue(fn (): array => $this->feedback->threads(ReviewContext::compactComments(
            $question->repository->sourceControl()->getPullRequestComments((string) $question->pull_request_id),
            null,
        )), [], false);
    }

    /**
     * Settles the findings the reviewer agreed to leave, posts its word in the
     * thread of each it did not, which stays open, and says what came of the
     * check for the review's page.
     *
     * @param  array<mixed>  $structured  Claude Code's structured output
     */
    protected function rechecked(ReviewQuestion $question, array $structured): string
    {
        // One answer a finding asked about, the first it gave.
        $answers = [];

        foreach ((array) ($structured['findings'] ?? []) as $checked) {
            $id = is_array($checked) ? (string) ($checked['id'] ?? '') : '';

            if (in_array($id, $question->recheck ?? [], true) && ! isset($answers[$id])) {
                $answers[$id] = $checked;
            }
        }

        // Pushed to since the review: the next review checks the code as it is. Null
        // where the host cannot say: nothing is posted, and settling asks it again.
        $moved = $this->moved($question);
        $threads = null;
        $lines = [];
        $agreed = [];

        foreach ($question->recheck ?? [] as $id) {
            $checked = $answers[$id] ?? null;
            $reply = mb_substr(trim((string) ($checked['reply'] ?? '')), 0, ReviewPublisher::MAX_DETAILS);

            if ($checked === null) {
                $lines[] = "{$id}: not answered; it stays open for the next review.";

                continue;
            }

            if (($checked['agrees'] ?? null) === true) {
                $agreed[] = $id;
                // Whether it holds the merge no longer is for settling to say: a verdict
                // changed meanwhile is asked about again.
                $lines[] = "{$id}: agreed.";

                continue;
            }

            if ($reply === '') {
                $lines[] = "{$id}: not agreed, without saying why; it stays open.";

                continue;
            }

            $lines[] = "{$id}: not agreed; it stays open. {$reply}";

            if ($moved !== false) {
                continue;
            }

            $threads ??= $this->threads($question);
            $parent = $threads[$id]['comment_id'] ?? null;

            if (is_numeric($parent) && ! $this->answeredAlready($threads[$id]['replies'])) {
                $this->questions->reply($question->repository, $question->pull_request_id, (int) $parent, $reply);
            }
        }

        // Settled by the job that publishes, under the branch's lock; never on a check
        // of code the review did not read.
        if ($agreed !== [] && $moved !== true && $question->review_run_id !== null) {
            ApplySettledFindings::dispatch($question->review_run_id, $agreed, $question->created_at->toIso8601String());
        }

        return implode("\n", $lines).match ($moved) {
            true => "\n\nNothing was said or settled on the pull request: it was pushed to after the review, and the next review checks the code as it is.",
            null => "\n\nNothing was said on the pull request: the host could not say whether it was pushed to after the review.",
            false => '',
        };
    }

    /**
     * Whether the pull request moved on from the commit its review read; null
     * where the host cannot say.
     */
    protected function moved(ReviewQuestion $question): ?bool
    {
        $commit = $question->run?->commit;

        if ($commit === null) {
            return true;
        }

        return rescue(function () use ($question, $commit): ?bool {
            $head = (string) ($question->repository->sourceControl()->getPullRequest((string) $question->pull_request_id)['source']['commit']['hash'] ?? '');

            return $head === '' ? null : ! ReviewContext::isSameCommit($head, $commit);
        }, null, false);
    }

    /**
     * The review the question is about, as the reviewer needs it to answer even
     * without the session it ended in: a trial keeps none, and an old or reset one
     * is gone. Its summary and its findings, with the branch to diff against.
     */
    protected function review(ReviewQuestion $question): string
    {
        $run = $question->run;
        $destination = $this->destination($question);
        $lines = [];

        if ($destination !== null) {
            $lines[] = "The pull request merges {$question->branch} into {$destination}: `git diff origin/{$destination}...HEAD` shows its change.";
        }

        if ($run !== null) {
            $lines[] = ($run->custom ? 'The review it is about was a trial, not posted on the pull request,' : 'The review it is about')
                .' ran on commit '.substr($run->commit, 0, 12).'.';

            if (filled($run->summary)) {
                $lines[] = "Its summary:\n".mb_substr((string) $run->summary, 0, 2000);
            }

            $findings = collect($run->findings ?? [])->filter(fn (array $finding): bool => isset($finding['id']))->take(25);

            if ($findings->isNotEmpty()) {
                $lines[] = "Its findings:\n".$findings->map(fn (array $finding): string => '- '.$finding['id']
                    .' ('.strtolower((string) ($finding['severity'] ?? '')).', '.($finding['status'] ?? 'new').') '
                    .($finding['title'] ?? '')
                    .(isset($finding['path']) ? ' — '.$finding['path'].(isset($finding['line']) ? ':'.$finding['line'] : '') : '')
                    .(filled($finding['details'] ?? null) ? "\n  ".mb_substr(preg_replace('/\s+/', ' ', (string) $finding['details']) ?? '', 0, 800) : ''))
                    ->implode("\n");
            }
        }

        return $lines === [] ? '' : implode("\n\n", $lines)."\n\n";
    }

    /**
     * The branch the pull request merges into, as its review recorded it.
     */
    protected function destination(ReviewQuestion $question): ?string
    {
        $destination = $question->run?->context['pull_request']['destination_branch'] ?? null;

        return is_string($destination) && preg_match('#^[\w./-]+$#', $destination) === 1 ? $destination : null;
    }

    protected function question(ReviewQuestion $question): string
    {
        $earlier = $question->follows;

        // Asked under one of the review's findings: that finding is what it is about.
        if (filled($question->about) && ($earlier === null || $earlier->answer === null)) {
            return "This is asked in the thread of a finding the review posted on the pull request.\n\n"
                ."The finding:\n".mb_substr((string) $question->about, 0, 4000)."\n\n"
                ."The question:\n".$question->question;
        }

        if ($earlier === null || $earlier->answer === null) {
            return $question->question;
        }

        return "This follows up on an earlier question in the same thread.\n\n"
            ."Earlier question:\n".mb_substr($earlier->question, 0, 1000)."\n\n"
            ."Your answer then:\n".mb_substr($earlier->answer, 0, 3000)."\n\n"
            ."The follow-up:\n".$question->question;
    }

    /**
     * Notes that there is no answer, and says so under the comment that asked, so
     * nobody waits for one. A question asked on a review's page shows it there.
     */
    public function fail(ReviewQuestion $question): void
    {
        $question->update(['status' => ReviewQuestion::STATUS_FAILED, 'answered_at' => now()]);

        if ($question->comment_id !== null) {
            $this->questions->reply($question->repository, $question->pull_request_id, $question->comment_id, 'I could not answer this question: the reviewer stopped without an answer. Asking again starts a new attempt.');
        }
    }

    /**
     * Whether the review already said its word in the thread since a person last
     * wrote there: it is said once. The line it marks a finding with when it has
     * nothing to add, as when the team's verdict was published, is no word.
     *
     * @param  array<int, array<string, mixed>>  $replies  oldest first
     */
    protected function answeredAlready(array $replies): bool
    {
        foreach (array_reverse($replies) as $reply) {
            if (! (bool) ($reply['by_review'] ?? false)) {
                return false;
            }

            if (trim(str_replace(ReviewPublisher::REPLY_MARKER, '', (string) ($reply['text'] ?? ''))) !== ReviewPublisher::FALSE_POSITIVE_LINE) {
                return true;
            }
        }

        return false;
    }

    /**
     * The answer Claude Code wrote, from a plain file of a sane size. A recheck's
     * is its structured output.
     *
     * @return array{text: string, cost: float|null, model: string|null, structured?: array<mixed>}|null
     */
    protected function read(string $path, bool $structured = false): ?array
    {
        if (! is_file($path) || is_link($path) || filesize($path) > 2_000_000) {
            return null;
        }

        $result = json_decode((string) File::get($path), true);
        $text = is_array($result) && is_string($result['result'] ?? null) && ($result['is_error'] ?? false) !== true ? trim($result['result']) : '';
        $output = is_array($result) && ($result['is_error'] ?? false) !== true && is_array($result['structured_output'] ?? null) ? $result['structured_output'] : null;

        if ($structured ? $output === null : $text === '') {
            return null;
        }

        if (mb_strlen($text) > self::LONGEST) {
            $text = mb_substr($text, 0, self::LONGEST)."\n\n(The answer was longer and is cut here.)";
        }

        $models = is_array($result['modelUsage'] ?? null) ? array_keys($result['modelUsage']) : [];

        return [
            'text' => $text,
            'cost' => is_numeric($result['total_cost_usd'] ?? null) ? (float) $result['total_cost_usd'] : null,
            'model' => is_string($models[0] ?? null) ? $models[0] : null,
        ] + ($structured ? ['structured' => $output] : []);
    }
}
