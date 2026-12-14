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
    Lists how your repositories stand with the security advisories on their Composer packages, as JSON: for each repository whose composer.lock is audited, the advisories the last audit found, worst first. `main` and `production` say whether the main branch and what is live are affected, each with the version it installs and whether it requires the package only for development (`dev`); `production` is left out where that is not known. Under `update` is what became of the pull request with the updates.

    `update.status` is `open` (the pull request is there to be merged, with its number and address), `queued` (it is being made), `impossible` (Composer finds no versions without an advisory that fit composer.json: `note` has what it said, and someone has to change a requirement by hand), `failed` (it could not be made or opened, for the reason in `note`; the next audit tries again) or `closed` (someone closed it without a merge). `closed_as` (`merged` or `declined`) is there when an open one was closed since, which the next audit takes in.

    For an open one, `builds` says how the builds of its head stand on the host right now: `state` is `failed`, `in_progress`, `stopped`, `successful` or `none`, with each that did not succeed under `not_successful`. `incomplete` (and `complete: false`) means the host kept part of them back, such as GitHub's checks from a token without Checks read access, and none of the rest failed: do not take it for success. `builds` is left out when the host was not asked or would not say; in a list the hosts are only asked for some seconds, so name the `repository` to be sure of a fresh answer. `review` is its newest AI review that reported, with the `commit` it read and whether that is the head the builds are of (`current`): one that is not current says nothing of the newest commits.

    `security_rules` lists what the composer.json on the main branch does not set of the team's security rules, such as Composer's cooldown, as last checked; it is left out where every rule is met, the team has none, or the rules changed since the last check. An admin opens a pull request that sets them from the repository's page.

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
