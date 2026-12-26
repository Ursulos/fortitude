<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Notifications039;
use App\Support\SocieteActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class NotificationsController039 extends Controller
{
    public function index(Request $request, Notifications039 $notifications): View
    {
        $user = $request->user();
        try {
            $societe = SocieteActive::id($user);
            $elements = $notifications->elements((int) $user->id, $societe);
        } catch (AuthorizationException) {
            $elements = [];
        }

        return view('notifications039.index', ['elements' => $elements, 'niveaux' => Notifications039::NIVEAUX, 'maintenant' => now()]);
    }

    public function compteur(Request $request, Notifications039 $notifications): JsonResponse
    {
        return response()->json($notifications->compter($request->user()))->header('Cache-Control', 'no-store');
    }

    public function lire(Request $request, Notifications039 $notifications): RedirectResponse
    {
        $data = $request->validate(['cle' => ['required', 'string', 'max:120']]);
        $notifications->marquerLue($request->user(), $data['cle']);

        return redirect()->route('notifications.index');
    }

    public function toutLire(Request $request, Notifications039 $notifications): RedirectResponse
    {
        $user = $request->user();
        try {
            $n = $notifications->toutLire($user, SocieteActive::id($user));
        } catch (AuthorizationException) {
            $n = 0;
        }

        return redirect()->route('notifications.index')->with('succes', $n > 0 ? $n.' information(s) marquée(s) comme lue(s).' : 'Aucune information à marquer comme lue.');
    }

    public function preferences(Request $request): View
    {
        $p = DB::table('preferences_notifications_039')->where('user_id', $request->user()->id)->first();
        $email = (string) $request->user()->email;

        return view('notifications039.preferences', ['emailActif' => $p !== null && (bool) $p->email_actif, 'niveau' => $p === null ? 2 : (int) $p->niveau_email, 'niveaux' => Notifications039::NIVEAUX, 'email' => $email,
            'adresseUtilisable' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($email), '.test') && ! str_ends_with(strtolower($email), '.invalid')]);
    }

    public function enregistrerPreferences(Request $request): RedirectResponse
    {
        $data = $request->validate(['niveau_email' => ['required', 'integer', 'between:1,3']]);
        DB::table('preferences_notifications_039')->updateOrInsert(['user_id' => $request->user()->id], ['email_actif' => $request->boolean('email_actif') ? 1 : 0, 'niveau_email' => (int) $data['niveau_email'], 'updated_at' => now()]);

        return redirect()->route('notifications.preferences')->with('succes', 'Préférences enregistrées.');
    }
}
