<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRoleAccess
{
    /**
     * Verifica que el usuario autenticado esté activo y cuente con uno de los roles permitidos.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active === false) {
            abort(403, 'Acceso no autorizado.');
        }

        if ($roles === [] || ! $user->hasRole(...$roles)) {
            abort(403, 'No cuentas con permisos para realizar esta acción.');
        }

        return $next($request);
    }
}
