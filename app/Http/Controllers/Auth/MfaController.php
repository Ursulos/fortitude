<?php
declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmerCodeMfaRequest;
use App\Http\Requests\RecupererMfaRequest;
use App\Services\MfaFortitude;
use App\Support\AccesMfa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Validation\ValidationException;

final class MfaController extends Controller
{
    public function configurer(Request $request, MfaFortitude $mfa): Response|RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);
        if (AccesMfa::confirme($user)) {
            return redirect()->route('mfa.verifier');
        }
        return response()->view('auth.mfa-configurer', ['secret' => $mfa->creerSecretSiAbsent($user), 'email' => $user->email])->header('Cache-Control', 'no-store, private');
    }

    public function enregistrer(ConfirmerCodeMfaRequest $request, MfaFortitude $mfa): Response
    {
        $user = $request->user();
        abort_if($user === null, 403);
        $codes = $mfa->confirmerInscription($user, $request->validated('code'));
        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'Code incorrect, expiré ou configuration déjà active.']);
        }
        $request->session()->regenerate();
        $request->session()->put('fortitude_mfa_user_id', (int) $user->id);
        return response()->view('auth.mfa-secours', ['codes' => $codes])->header('Cache-Control', 'no-store, private');
    }

    public function verifier(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);
        if (! AccesMfa::confirme($user)) {
            return redirect()->route('mfa.configurer');
        }
        if (AccesMfa::sessionValidee($user)) {
            return redirect()->route('tableau-de-bord');
        }
        return response()->view('auth.mfa-verifier')->header('Cache-Control', 'no-store, private');
    }

    public function valider(ConfirmerCodeMfaRequest $request, MfaFortitude $mfa): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);
        if (! $mfa->verifierCode($user, $request->validated('code'))) {
            throw ValidationException::withMessages(['code' => 'Code invalide ou déjà utilisé.']);
        }
        $request->session()->regenerate();
        $request->session()->put('fortitude_mfa_user_id', (int) $user->id);
        return redirect()->route('tableau-de-bord');
    }

    public function secours(RecupererMfaRequest $request, MfaFortitude $mfa): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);
        if (! $mfa->utiliserCodeSecours($user, $request->validated('code_secours'))) {
            throw ValidationException::withMessages(['code_secours' => 'Code de récupération invalide.']);
        }
        $request->session()->regenerate();
        $request->session()->put('fortitude_mfa_user_id', (int) $user->id);
        return redirect()->route('tableau-de-bord');
    }
}
