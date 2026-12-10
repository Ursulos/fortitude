<?php
declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\AccesMfa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class ConnexionController extends Controller
{
    public function form(): View
    {
        return view('auth.connexion');
    }

    public function connexion(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $key = strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Réessayez plus tard.']);
        }
        if (! Auth::attempt(['email' => $data['email'], 'password' => $data['password'], 'actif' => 1])) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['email' => 'Identifiants invalides.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->forget('fortitude_mfa_user_id');
        $user = Auth::user();
        $id = DB::table('user_societes')->where('user_id', $user->id)->value('societe_id');
        if (! $id && $user->acces_groupe !== 'aucun') {
            $id = DB::table('societes')->where('actif', 1)->value('id');
        }
        if (! $id) {
            Auth::logout();
            $request->session()->invalidate();
            throw ValidationException::withMessages(['email' => 'Aucune société autorisée.']);
        }
        $request->session()->put('societe_active_id', (int) $id);
        if (AccesMfa::requis($user)) {
            return redirect()->route(AccesMfa::confirme($user) ? 'mfa.verifier' : 'mfa.configurer');
        }
        return redirect()->route('tableau-de-bord');
    }

    public function deconnexion(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('connexion');
    }
}
