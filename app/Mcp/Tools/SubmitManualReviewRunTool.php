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
    Sends the report of a review by hand that `start-manual-review` opened, and Review Central files it as the pull request's review: posted on it, with the summary, a comment per finding, and an approval or a request for changes, unless the repository's connection keeps its reviews in Review Central. Only the person who opened the run may send it, for the commit it was opened for, while the tenant still lets them.

    `report` is the review as `report_schema` describes it; one that is not is refused, and the run stays yours to send again. `seconds` is how long the review took, when you know it. No cost is recorded: the review ran on the reviewer's own account, not the team's budget. With `abandon` and a reason instead of a report, the run is given up and the pull request is free for the next review at once.
    TXT)]
class SubmitManualReviewRunTool extends ReviewTool
{
    protected string $name = 'submit-manual-review-run';

    public function handle(Request $request, ManualReviews $reviews): Response|ResponseFactory
    {
        $validated = $request->validate([
            'repository' => ['required', 'string', 'max:500'],
            'tenant' => ['nullable', 'string', 'max:255'],
            'connection' => ['nullable', 'integer', 'min:1'],
            'run' => ['required', 'string', 'max:64'],
            'commit' => ['required_without:abandon', 'nullable', 'string', 'max:64'],
            'report' => ['required_without:abandon', 'nullable', 'array'],
            'seconds' => ['nullable', 'integer', 'min:0', 'max:'.ManualReviews::HOLD_SECONDS * 24],
            'abandon' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->answer(function () use ($request, $reviews, $validated): array {
            $user = $this->user($request);
            $repository = $this->repository($request);

            if (filled($validated['abandon'] ?? null)) {
                $reviews->abandon($user, $repository, $validated['run'], $validated['abandon']);

                return ['abandoned' => true, 'run' => $validated['run']];
            }

            $filed = $reviews->submit(
                $user,
                $repository,
                $validated['run'],
                $validated['commit'],
                $validated['report'],
                isset($validated['seconds']) ? (int) $validated['seconds'] : null,
            );

            return [
                ...$filed,
                'run' => $validated['run'],
                'next' => $filed['filed']
                    ? 'Read it back with `pull-request-feedback`.'
                    : 'Nothing was posted: the report was no report that can be published, or the review was stopped. `review-run` with this run shows its log.',
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->repositorySchema($schema),
            'run' => $schema->string()->description('The run\'s id, as `start-manual-review` returned it.')->required(),
            'commit' => $schema->string()->description('The commit you reviewed: the one `start-manual-review` returned.'),
            'report' => $schema->object()->description('The review: one object matching `report_schema` from `start-manual-review`.'),
            'seconds' => $schema->integer()->description('How long the review took, in seconds; at most a day.'),
            'abandon' => $schema->string()->description('Instead of a report: why the review is given up.'),
        ];
    }
}
