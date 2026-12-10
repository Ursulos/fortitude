<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ModulesSocietes022;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifierModuleSociete022
{
    public function handle(Request $request, Closure $next): Response
    {
        $module = ModulesSocietes022::moduleRoute($request->route()?->getName());
        if ($module !== null && ! ModulesSocietes022::installationDisponible()) {
            abort(503, 'Configuration des modules indisponible : migration 022 à effectuer.');
        }
        if (! ModulesSocietes022::accesRoute($request)) {
            abort(403, 'Module désactivé ou accès restreint pour cette société.');
        }
        return $next($request);
    }
}
