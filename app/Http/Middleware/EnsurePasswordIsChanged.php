<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access to normal application surfaces when the authenticated user
 * must change a temporary password before continuing.
 */
final class EnsurePasswordIsChanged
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! (bool) $user->must_change_password) {
            return $next($request);
        }

        if ($request->routeIs(
            'school.account.password.change-required',
            'school.account.password.change-required.store',
            'school.gateway.logout',
            'filament.*.auth.logout',
        )) {
            return $next($request);
        }

        return redirect()->route('school.account.password.change-required');
    }
}
