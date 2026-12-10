<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AccesMfa;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifierMfaFortitude
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if($user === null || ! $user->actif, 403);
        if (AccesMfa::requis($user) && ! AccesMfa::sessionValidee($user)) {
            $destination = AccesMfa::confirme($user) ? 'mfa.verifier' : 'mfa.configurer';
            if ($request->expectsJson()) {
                abort(403, 'Verification supplementaire requise.');
            }
            return redirect()->route($destination);
        }
        return $next($request);
    }
}
