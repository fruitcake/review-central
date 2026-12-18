<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Services\ReviewAnalysis;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
    The pull requests of every tenant that took the most reviews over a period, as JSON: how many reviews and attempts, what they cost, how many findings each round raised, the longest chain of findings that each follow up on the one before (a review that does not converge), how the findings ended and how many were dismissed, the last result, and the models.

    Use it to find reviews that keep finding something new on every push, and read one with `review-run` or `pull-request-feedback`.
    TXT)]
class ReviewRoundsTool extends AdminTool
{
    protected string $name = 'review-rounds';

    public function handle(Request $request, ReviewAnalysis $analysis): Response|ResponseFactory
    {
        $validated = $request->validate([
            'min_reviews' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return $this->answer(fn (): array => $analysis->rounds($this->filters($request), (int) ($validated['min_reviews'] ?? 3), $this->limit($request, 25)));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'min_reviews' => $schema->integer()->description('Only pull requests with at least this many reviews in the period. 3 by default.'),
            'limit' => $schema->integer()->description('At most this many, 25 by default.'),
            ...$this->filterSchema($schema),
        ];
    }
}
