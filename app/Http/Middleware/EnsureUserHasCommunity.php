<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\RegistrationStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasCommunity
{
    /**
     * Rutas disponibles para un usuario registrado que aún no pertenece a
     * una comunidad: inicio, perfil, cuentas bancarias, notificaciones y el
     * propio endpoint para unirse a la comunidad.
     *
     * @var list<string>
     */
    private const ALLOWED_PATHS = [
        'api/user',
        'api/profile',
        'api/auth/logout',
        'api/register/community',
        'api/register/community/validate',
        'api/bank-accounts',
        'api/bank-accounts/*',
        'api/notifications',
        'api/notifications/*',
        'api/config/*',
        'api/token-movile',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // Solo se restringe a quien inició el registro y todavía no eligió
        // comunidad. Los usuarios históricos (activos) no se ven afectados.
        $isPendingCommunity = $user->community_id === null
            && $user->register_status === RegistrationStatus::Pending;

        if (! $isPendingCommunity) {
            return $next($request);
        }

        foreach (self::ALLOWED_PATHS as $path) {
            if ($request->is($path)) {
                return $next($request);
            }
        }

        return response()->json([
            'code' => 403,
            'error' => 'Debes unirte a una comunidad para continuar.',
        ], 403);
    }
}
