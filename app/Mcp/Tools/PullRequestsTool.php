<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Services\PullRequestOverview;
use App\Services\RepositoryAccess;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
    Lists the open pull requests of your repositories, as JSON, newest activity first: each with whose turn it is (the author, the reviewers, the team, the AI review or nobody), what they have to do and why, its newest AI review, and `conflicts` when it was last found not to merge into its destination.

    Use it for "what should I look at", "which of my pull requests are waiting" or "what is open on this repository". `only: "my-turn"` gives those waiting for you, `only: "mine"` those you opened. Who you are on the hosts is read from your profile in Review Central.

    A row's `review` is its newest review that reported, with `current` true when it is of the newest commit; a newer attempt that did not report, such as one that failed, is `latest_attempt`.

    Narrow it further with `search` (a part of a repository's name, where `repository` needs the exact one), `review: "none"` for those never reviewed or `review: "behind"` for those whose newest commit has no review yet, and `updated_since`, `updated_before`, `opened_since` and `opened_before`, each a date, a time or something like "7 days ago".
    TXT)]
class PullRequestsTool extends ReviewTool
{
    protected string $name = 'pull-requests';

    /** The times a list can be bounded by. */
    protected const TIMES = ['updated_since', 'updated_before', 'opened_since', 'opened_before'];

    public function handle(Request $request, RepositoryAccess $access, PullRequestOverview $overview): Response|ResponseFactory
    {
        $validated = $request->validate([
            'repository' => ['nullable', 'string', 'max:500'],
            'tenant' => ['nullable', 'string', 'max:255'],
            'connection' => ['nullable', 'integer', 'min:1'],
            'only' => ['nullable', Rule::in([PullRequestOverview::MINE, PullRequestOverview::MY_TURN])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'search' => ['nullable', 'string', 'max:200'],
            'review' => ['nullable', Rule::in([PullRequestOverview::UNREVIEWED, PullRequestOverview::BEHIND])],
            ...array_fill_keys(self::TIMES, ['nullable', 'string', 'max:100']),
        ]);

        $times = [];

        foreach (self::TIMES as $field) {
            if (filled($validated[$field] ?? null)) {
                try {
                    $time = Carbon::parse((string) $validated[$field]);
                    // A day that does not exist, such as 30 February, parses into the next month with a warning.
                    $errors = Carbon::getLastErrors();
                } catch (InvalidFormatException) {
                    $time = null;
                    $errors = false;
                }

                if ($time === null || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                    return Response::error("`{$field}` is not a time: give a date such as 2026-12-01, a time, or something like \"7 days ago\".");
                }

                // Stored in UTC: a time given with another offset is the same moment there.
                $times[$field] = $time->utc();
            }
        }

        return $this->answer(function () use ($request, $validated, $times, $access, $overview): array {
            $user = $this->user($request);
            $repositories = $access->scoped($user, $validated['repository'] ?? null, $validated['tenant'] ?? null, $this->connection($request));

            return ['pull_requests' => $overview->list($user, $repositories, $validated['only'] ?? null, (int) ($validated['limit'] ?? 50), [
                'repository' => $validated['search'] ?? null,
                'review' => $validated['review'] ?? null,
                ...$times,
            ])];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->repositorySchema($schema, required: false),
            'only' => $schema->string()->enum([PullRequestOverview::MINE, PullRequestOverview::MY_TURN])->description('`my-turn`: waiting for you. `mine`: opened by you. Leave out for all.'),
            'limit' => $schema->integer()->description('At most this many. 50 by default.'),
            'search' => $schema->string()->description('Only repositories whose name holds this, such as `shop`, or `acme/sh` for a slug of acme that starts with "sh".'),
            'review' => $schema->string()->enum([PullRequestOverview::UNREVIEWED, PullRequestOverview::BEHIND])->description('`none`: never reviewed. `behind`: its newest commit has no review yet, never reviewed included.'),
            'updated_since' => $schema->string()->description('Only those that changed since then: a date, a time, or something like "7 days ago".'),
            'updated_before' => $schema->string()->description('Only those that have not changed since then: quiet ones.'),
            'opened_since' => $schema->string()->description('Only those opened since then.'),
            'opened_before' => $schema->string()->description('Only those opened before then.'),
        ];
    }
}
