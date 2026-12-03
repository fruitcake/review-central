<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Services\CommentReplies;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
    Replies under a comment a person left on a pull request, in its thread, under the user's own name. Take the comment's `id` from `pull-request-feedback` with `comments: true`.

    The reply is posted as the user where they connected their own Bitbucket or GitHub account on their profile (on GitHub, for repositories reviewed through the GitHub App), else by Review Central with the user's name above it; `replied_as` says which. It mentions nobody: the thread's people hear of it from the host.

    A colleague reads it as the user's own words, so post only text the user agreed to. It cannot be taken back from here, and it resolves no thread.

    Not for the review's own comments: a finding is replied to with `settle-findings`, and the reviewer is asked with `ask-reviewer`.
    TXT)]
class ReplyToCommentTool extends ReviewTool
{
    protected string $name = 'reply-to-comment';

    public function handle(Request $request, CommentReplies $replies): Response|ResponseFactory
    {
        $validated = $request->validate([
            ...$this->pullRequestRules(),
            'comment_id' => ['required', 'integer', 'min:1'],
            'reply' => ['required', 'string', 'max:4000'],
        ]);

        return $this->answer(fn (): array => $replies->reply(
            $this->user($request),
            $this->repository($request),
            isset($validated['pull_request_id']) ? (int) $validated['pull_request_id'] : null,
            $validated['branch'] ?? null,
            (int) $validated['comment_id'],
            (string) $validated['reply'],
        ));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->pullRequestSchema($schema),
            'comment_id' => $schema->integer()->description('The id of the comment to reply under, from `comments` in `pull-request-feedback`.')->required(),
            'reply' => $schema->string()->description('The reply, as Markdown, in the words the user agreed to.')->required(),
        ];
    }
}
