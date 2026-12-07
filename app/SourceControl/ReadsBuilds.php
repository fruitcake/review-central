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
     * review's own. Not complete where the host kept part of them back: a kind it
     * would not show this token, or more of them than are read. What is missing
     * may be the one that failed.
     *
     * @return array{builds: list<array{name: string, state: BuildState, url: string|null}>, complete: bool}
     *
     * @throws RequestException|ConnectionException when the host does not answer
     */
    public function builds(string $commit): array;
}
