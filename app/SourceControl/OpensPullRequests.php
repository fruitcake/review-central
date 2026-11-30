<?php

declare(strict_types=1);

namespace App\SourceControl;

use Illuminate\Http\Client\RequestException;

/**
 * A host a person can open a pull request on, with their own token: what an
 * agent does for them through `create-pull-request`.
 */
interface OpensPullRequests
{
    /**
     * The open pull request of a branch of this repository itself, not of a
     * fork's branch that happens to have the same name.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenPullRequestFromBranch(string $branch): ?array;

    /**
     * Opens a pull request of a pushed branch.
     *
     * @param  string|null  $destination  the branch to merge into; null for the repository's main branch
     * @return array{id: int, url: string}
     *
     * @throws RequestException when the host refuses it
     */
    public function openPullRequest(string $branch, ?string $destination, string $title, string $description, bool $draft): array;

    /**
     * Closes an open pull request without merging it: declined, on Bitbucket.
     *
     * @throws RequestException when the host refuses it
     */
    public function closePullRequest(int $id): void;
}
