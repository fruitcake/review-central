<?php

declare(strict_types=1);

namespace App\SourceControl;

use App\Enums\BuildState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * A host that says how the builds of a commit went: its pipelines, checks and
 * whatever else reports on it. Only read.
 */
interface ReadsBuilds
{
    /**
     * The builds of a commit as they stand now, the newest of each, without the
     * review's own.
     *
     * @return list<array{name: string, state: BuildState, url: string|null}>
     *
     * @throws RequestException|ConnectionException when the host does not say: no builds is an answer, and this is none
     */
    public function builds(string $commit): array;
}
