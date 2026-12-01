<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\RunnerMachine;
use App\Runners\LocalRunner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a machine of the local runner in by the token it was given when an admin
 * added it. It is no user of the panels: the token opens the runner's own
 * addresses and nothing else.
 */
class AuthenticateRunner
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app(LocalRunner::class)->available(), 404);

        $machine = RunnerMachine::byToken((string) $request->bearerToken());

        abort_if($machine === null, 401, 'This runner\'s token is not known here.');
        // A machine is trusted as its owner is: out of the team, out of its reviews.
        abort_unless($machine->tenant->users()->whereKey($machine->user_id)->exists(), 401, 'This runner\'s owner is no longer in the team.');

        $request->attributes->set('machine', $machine);

        return $next($request);
    }
}
