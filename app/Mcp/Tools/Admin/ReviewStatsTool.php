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
    How the reviews of every tenant did over a period, as JSON, grouped: what they cost (failed attempts apart), their tokens and cache hits, how long they took, how many findings they raised, how those ended (fixed, acknowledged, false positive, still open, …), what people said of them (valid, not a problem, wrong, fair, unfair) with the reasons (nitpick, misread, intended, …), and from those the precision, fix rate, dismissal rate and cost per fixed finding. `definitions` says exactly what each figure counts.

    Group by a property of the review (`variant`: reviewer, model and effort together; `agent`, `model`, `effort`, `provider`, `tenant`, `repository`, `instructions_version`, `complexity`, `day`, `week`, `month`) or of the finding (`category`, `severity`, `confidence`, without cost). Narrow with the filters, such as one model or one tenant, and compare two periods by asking twice.
    TXT)]
class ReviewStatsTool extends AdminTool
{
    protected string $name = 'review-stats';

    public function handle(Request $request, ReviewAnalysis $analysis): Response|ResponseFactory
    {
        $request->validate(['group_by' => ['nullable', 'string', 'max:50']]);

        return $this->answer(fn (): array => $analysis->stats($this->filters($request), (string) ($request->get('group_by') ?? 'variant')));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_by' => $schema->string()->enum([...ReviewAnalysis::RUN_GROUPS, ...ReviewAnalysis::FINDING_GROUPS])->description('What to group by. `variant` by default.'),
            ...$this->filterSchema($schema),
        ];
    }
}
