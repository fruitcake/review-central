<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ActionRefused;
use App\Exceptions\RepositoryNotFound;
use App\Models\Repository;
use App\Models\User;
use App\SourceControl\SourceControl;
use Closure;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * A reply under a comment someone left on a pull request, for the user and in
 * their name: what they would type in the thread on the host themselves.
 */
class CommentReplies
{
    public function __construct(protected PullRequestFeedback $feedback, protected PersonalConnections $personal) {}

    /**
     * Replies under a person's comment. The review's own comments are not
     * answered this way: a finding is settled, and the reviewer is asked.
     *
     * @return array{pull_request: int, comment_id: int, replied_to: string|null, replied_as: string}
     *
     * @throws RepositoryNotFound
     * @throws ActionRefused
     */
    public function reply(User $user, Repository $repository, ?int $pullRequestId, ?string $branch, int $commentId, string $reply): array
    {
        $id = $this->feedback->resolve($repository, $pullRequestId, $branch)['id'];

        try {
            $host = $repository->sourceControl();
            $comments = ReviewContext::compactComments($host->getPullRequestComments((string) $id), null);
        } catch (Throwable $exception) {
            throw new ActionRefused('The pull request\'s comments could not be read: '.$exception->getMessage().' Nothing was posted.');
        }

        $comment = collect($comments)->first(fn (array $comment): bool => (int) $comment['id'] === $commentId)
            ?? throw new ActionRefused("Pull request #{$id} has no comment {$commentId}. Read them with pull-request-feedback and `comments: true`.");

        if ($comment['is_review']) {
            throw new ActionRefused("Comment {$commentId} is the review's own. Reply to a finding with settle-findings, and ask the reviewer with ask-reviewer.");
        }

        try {
            $as = $this->post(
                $this->personal->writerFor($user, $repository),
                $host,
                $user,
                fn (SourceControl $writer, string $body): array => $writer->addPullRequestComment((string) $id, $body, parentId: $commentId),
                $reply,
            );
        } catch (Throwable $exception) {
            throw new ActionRefused('The reply could not be posted: '.$exception->getMessage());
        }

        return ['pull_request' => $id, 'comment_id' => $commentId, 'replied_to' => $comment['author'], 'replied_as' => $as];
    }

    /**
     * Posts a reply as the user where their own account is connected, else by the
     * tenant's connection, with their name above it. A reply the host refuses
     * from their account, as on a repository it cannot reach, goes the second
     * way; one whose answer was lost may have been posted, and is not posted again.
     *
     * @param  SourceControl|null  $own  the pull requests as the user writes on them, as PersonalConnections::writerFor() gives it
     * @param  Closure(SourceControl, string): mixed  $post  posts a body with the given writer
     * @return string whose account the reply is on: FindingSettlement::AS_USER or AS_CONNECTION
     *
     * @throws Throwable when it could not be posted
     */
    public function post(?SourceControl $own, SourceControl $host, User $user, Closure $post, string $reply): string
    {
        if ($own !== null) {
            try {
                $post($own, FindingSettlement::ownBody($reply));

                return FindingSettlement::AS_USER;
            } catch (RequestException $exception) {
                // Only a refusal says nothing was posted; any other failure is the caller's to report.
                if (! in_array($exception->response->status(), [401, 403, 404], true)) {
                    throw $exception;
                }

                report($exception);
            }
        }

        $post($host, FindingSettlement::body($user, $reply));

        return FindingSettlement::AS_CONNECTION;
    }
}
