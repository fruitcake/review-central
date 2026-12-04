<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Runners\Local\ManualReviews;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
    Opens the AI review of a pull request's head to be done by hand: by you, in the user's own checkout and with their own login, without a sandbox of the review server. Only for whom the tenant allows it (its admins, unless it lets who works on the repository or everyone in it), and only after the user asked for a review by hand: what you send back with `submit-manual-review-run` is posted on the pull request as its review, and can approve it.

    It decides and gathers as any review does, and holds the pull request for an hour, so no other review of it starts meanwhile. It returns the run's id, the commit to review, the `files` the review reads (the pull request, its comments and earlier findings, the ticket, the instructions), the `prompt` to review by and the `report_schema` the report matches. Refused when there is nothing to review now.

    Follow its `steps`. When you cannot finish, give the run up with `submit-manual-review-run` and `abandon`.
    TXT)]
class StartManualReviewTool extends ReviewTool
{
    protected string $name = 'start-manual-review';

    public function handle(Request $request, ManualReviews $reviews): Response|ResponseFactory
    {
        $request->validate($this->pullRequestRules());

        return $this->answer(fn (): array => $reviews->start(
            $this->user($request),
            $this->repository($request),
            $request->integer('pull_request_id') ?: null,
            $request->get('branch'),
        ));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->pullRequestSchema($schema);
    }
}
