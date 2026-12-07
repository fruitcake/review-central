<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Services\SecurityOverview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
    Lists how your repositories stand with the security advisories on their Composer packages, as JSON: for each repository whose composer.lock is audited, the advisories the last audit found, worst first, with whether the main branch (`main`) and what is live (`production`, left out where that is not known) has them, and under `update` what became of the pull request with the updates.

    `update.status` is `open` (the pull request is there to be merged, with its number and address), `queued` (it is being made), `impossible` (Composer finds no versions without an advisory that fit composer.json: `note` has what it said, and someone has to change a requirement by hand), `failed` (it could not be made or opened, for the reason in `note`; the next audit tries again) or `closed` (someone closed it without a merge). For an open one, `builds` says how the builds of its head stand on the host right now (`state`: `successful`, `failed`, `in_progress`, `stopped` or `none`, with each that did not succeed under `not_successful`) and is left out when the host would not say; `review` is its newest AI review.

    Without `scope` it lists the repositories you work on: those you opened or were asked to review a pull request of. `scope: "all"` lists every repository of the tenants you are an admin of. With `repository` it reads that one.
    TXT)]
class SecurityAuditTool extends ReviewTool
{
    protected string $name = 'security-audit';

    public function handle(Request $request, SecurityOverview $overview): Response|ResponseFactory
    {
        $validated = $request->validate([
            'repository' => ['nullable', 'string', 'max:500'],
            'tenant' => ['nullable', 'string', 'max:255'],
            'connection' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', Rule::in([SecurityOverview::MINE, SecurityOverview::ALL])],
        ]);

        return $this->answer(fn (): array => ['repositories' => $overview->list(
            $this->user($request),
            $validated['scope'] ?? SecurityOverview::MINE,
            $validated['repository'] ?? null,
            $validated['tenant'] ?? null,
            $this->connection($request),
        )]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->repositorySchema($schema, required: false),
            'scope' => $schema->string()->enum([SecurityOverview::MINE, SecurityOverview::ALL])->description('`mine`: the repositories you work on, which is the default. `all`: every repository of the tenants you are an admin of.'),
        ];
    }
}
