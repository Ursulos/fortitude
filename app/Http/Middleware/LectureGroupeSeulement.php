<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Défense complémentaire aux Policies existantes : aucune écriture métier pour le groupe lecture. */
final class LectureGroupeSeulement
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if($user === null || ! $user->actif, 403);
        if ($user->acces_groupe === 'lecture' && ! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            // Changer de société active modifie uniquement la session, pas les données métier.
            if (! $request->routeIs('societe.changer')) {
                abort(403, 'Compte lecture groupe : modification interdite.');
            }
        }
        return $next($request);
    }
}
