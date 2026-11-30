<?php

declare(strict_types=1);

namespace App\SourceControl;

use Illuminate\Http\Client\RequestException;

/**
 * A host that knows what was deployed where: the environments a repository
 * deploys to, and the commit each one runs. Only read.
 */
interface ReadsDeployments
{
    /**
     * The environments the repository deploys to, without the ones the host
     * made by itself and nobody uses.
     *
     * @return list<array{id: string, slug: string, name: string, production: bool}> production says the host calls it a production environment
     *
     * @throws RequestException when the token may not read them
     */
    public function environments(): array;

    /**
     * The last deployment to an environment that finished well.
     *
     * @param  string  $id  the environment's own, as environments() gives it
     * @return array{commit: string, deployed_at: string|null}|null null when nothing was deployed there yet
     *
     * @throws RequestException
     */
    public function lastDeployment(string $id): ?array;

    /**
     * A file as a commit has it; false when the commit has no such file, null
     * when the host would not show it.
     */
    public function fileAtCommit(string $commit, string $path): string|false|null;
}
