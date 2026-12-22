<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        $user = $request->user();
        // These screens aggregate records across condominiums. Residents must
        // never reach them, even by changing query parameters or record IDs.
        abort_unless($user && ($user->isAdmin()
            || ($user->role === 'user' && $user->access_approved_at !== null)), 403,
            'El acceso administrativo requiere autorización de un administrador.');

        if (! $user->isAdmin()) {
            abort_unless($request->isMethodSafe() || $request->routeIs('amenities.reservations.store'), 403);
            abort_if($request->routeIs('settings*', 'altas'), 403);
        }

        return $next($request);
    }
}
