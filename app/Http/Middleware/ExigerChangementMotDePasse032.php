<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte dont le mot de passe est temporaire (création ou réinitialisation par la direction groupe) ne peut rien faire
 * d'autre que configurer sa double authentification, changer son mot de passe ou se déconnecter.
 */
final class ExigerChangementMotDePasse032
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! (bool) $user->getAttribute('doit_changer_mot_de_passe')) {
            return $next($request);
        }
        if ($request->routeIs('compte032.*', 'mfa.*', 'deconnexion', 'connexion')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403, 'Changement de mot de passe obligatoire.');
        }

        return redirect()->route('compte032.mot-de-passe');
    }
}
