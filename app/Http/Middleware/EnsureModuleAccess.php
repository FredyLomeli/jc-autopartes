<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleAccess
{
    /**
     * Verifica que el usuario autenticado esté activo y tenga permiso al menos a uno de los módulos indicados.
     */
    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(403, 'Acceso no autorizado.');
        }

        if ($user->is_active === false) {
            abort(403, 'Tu usuario está desactivado. Contacta al Administrador.');
        }

        if ($modules === []) {
            return $next($request);
        }

        foreach ($modules as $module) {
            if ($user->canAccessModule($module)) {
                return $next($request);
            }
        }

        abort(403, 'No cuentas con permisos para acceder a este módulo.');
    }
}
