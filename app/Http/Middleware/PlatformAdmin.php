<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only a platform admin through: someone who sees every tenant, as the
 * admin panel and Horizon do.
 */
class PlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_admin, 403, 'Only a platform admin may use this.');

        return $next($request);
    }
}
