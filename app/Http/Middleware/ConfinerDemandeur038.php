<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AccesAchats038;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte « demandeur » (coursier, responsable d'agence) n'a accès qu'aux demandes d'achat : toute autre page le renvoie vers
 * « Demandes d'achat ». Le blocage se fait ici, pour toutes les routes, afin qu'aucune page ne l'oublie.
 */
final class ConfinerDemandeur038
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! AccesAchats038::demandeurLimite($user)) {
            return $next($request);
        }
        if ($request->routeIs('achats.*', 'notifications.*', 'mfa.*', 'compte032.*', 'deconnexion', 'connexion')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403);
        }

        return redirect()->route('achats.index');
    }
}
