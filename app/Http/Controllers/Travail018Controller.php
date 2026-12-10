<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GestionTaches018;
use App\Http\Requests\CreerTacheOperationnelleRequest;
use App\Models\TacheOperationnelle;
use App\Support\AccesTravail018;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class Travail018Controller extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TacheOperationnelle::class);
        $user = $request->user();
        $societe = SocieteActive::id($user);
        $base = AccesTravail018::filtrerLecture(TacheOperationnelle::query(), $user);
        $statut = $request->query('statut', 'ouvertes');
        abort_unless(in_array($statut, ['ouvertes', 'terminee', 'annulee', 'toutes'], true), 422);
        if ($statut === 'ouvertes') {
            $base->whereIn('statut', ['a_faire', 'en_cours']);
        } elseif ($statut !== 'toutes') {
            $base->where('statut', $statut);
        }
        $taches = $base->orderBy('echeance_le')->orderByDesc('id')->paginate(25)->withQueryString();
        $mesOuvertes = TacheOperationnelle::query()->where('responsable_user_id', $user->id)
            ->whereIn('statut', ['a_faire', 'en_cours'])->count();
        $mesRetards = TacheOperationnelle::query()->where('responsable_user_id', $user->id)
            ->whereIn('statut', ['a_faire', 'en_cours'])->where('echeance_le', '<', Carbon::today()->toDateString())->count();
        $notifications = DB::table('notifications')->where('societe_id', $societe)
            ->where('user_id', $user->id)->whereIn('type', ['tache_attribuee', 'tache_statut'])
            ->orderByDesc('id')->limit(20)->get();
        $nonLues = DB::table('notifications')->where('societe_id', $societe)
            ->where('user_id', $user->id)->whereIn('type', ['tache_attribuee', 'tache_statut'])
            ->whereNull('lue_at')->count();
        $peutEcrire = AccesTravail018::ecrire($user);
        $utilisateurs = $peutEcrire
            ? DB::table('users as u')->where('u.actif', 1)
                ->where(static function ($q) use ($societe): void {
                    $q->where('u.acces_groupe', 'complet')
                        ->orWhereExists(static function ($sous) use ($societe): void {
                            $sous->selectRaw('1')->from('user_societes as us')
                                ->whereColumn('us.user_id', 'u.id')->where('us.societe_id', $societe);
                        });
                })->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']) : collect();
        $clients = $peutEcrire ? DB::table('clients')->where('societe_id', $societe)
            ->orderBy('nom')->limit(300)->get(['id', 'code', 'nom']) : collect();
        return view('travail018.index', compact('taches', 'mesOuvertes', 'mesRetards',
            'notifications', 'nonLues', 'utilisateurs', 'clients', 'peutEcrire', 'statut'));
    }

    public function show(Request $request, int $tache): View
    {
        $fiche = TacheOperationnelle::query()->findOrFail($tache);
        Gate::authorize('view', $fiche);
        $peutChanger = Gate::allows('update', $fiche);
        return view('travail018.show', compact('fiche', 'peutChanger'));
    }

    public function store(CreerTacheOperationnelleRequest $request, GestionTaches018 $gestion): RedirectResponse
    {
        $gestion->creer($request->user(), $request->validated());
        return redirect()->route('travail018.index')->with('succes', 'Tâche enregistrée.');
    }

    public function statut(Request $request, int $tache, GestionTaches018 $gestion): RedirectResponse
    {
        $fiche = TacheOperationnelle::query()->findOrFail($tache);
        Gate::authorize('update', $fiche);
        $data = $request->validate(['statut' => ['required', Rule::in(['en_cours', 'terminee', 'annulee'])]]);
        $gestion->changerStatut($request->user(), $fiche, $data['statut']);
        return redirect()->route('travail018.show', $fiche->id)->with('succes', 'Statut enregistré.');
    }

    public function lire(Request $request, int $notification, GestionTaches018 $gestion): RedirectResponse
    {
        abort_unless($gestion->marquerNotificationLue($request->user(), $notification), 404);
        return redirect()->route('travail018.index')->with('succes', 'Notification marquée comme lue.');
    }
}
