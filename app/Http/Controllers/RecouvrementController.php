<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererRecouvrement;
use App\Http\Requests\EnregistrerActionRecouvrementRequest;
use App\Http\Requests\EnregistrerDossierRecouvrementRequest;
use App\Models\Client;
use App\Models\RecouvrementDossier;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class RecouvrementController extends Controller
{
    // Risque calculé exclusivement sur le montant échu, jamais sur les factures en cours.
    private const RISQUE_SQL = <<<'SQL'
CASE
 WHEN v.impaye_echu <= 0 AND v.credit_client_disponible > 0 THEN 'credit_client'
 WHEN v.impaye_echu <= 0 THEN 'a_jour'
 WHEN v.tranche_plus_60 > 0 AND (v.tranche_plus_60 * 2) >= v.impaye_echu THEN 'critique'
 WHEN v.tranche_plus_60 > 0 THEN 'eleve'
 WHEN v.tranche_31_60 > 0 THEN 'moyen'
 ELSE 'faible'
END
SQL;

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', RecouvrementDossier::class);
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'agence_id' => ['nullable', 'integer'],
            'risque' => ['nullable', Rule::in(['a_jour', 'credit_client', 'faible', 'moyen', 'eleve', 'critique'])],
            'tranche' => ['nullable', Rule::in(['0_30', '31_60', 'plus_60', 'non_echu'])],
            'suivi' => ['nullable', Rule::in(['relance', 'promesse', 'tous'])],
        ]);
        $societe = SocieteActive::id($request->user());
        $aujourdhui = now()->toDateString();
        $q = trim((string) ($filtres['q'] ?? ''));
        $risque = (string) ($filtres['risque'] ?? '');
        $tranche = (string) ($filtres['tranche'] ?? '');
        $suivi = (string) ($filtres['suivi'] ?? 'tous');
        $agenceId = isset($filtres['agence_id']) ? (int) $filtres['agence_id'] : null;

        $dernieres = DB::table('actions_recouvrement')
            ->where('societe_id', $societe)
            ->selectRaw('societe_id, client_id, date_action, commentaire, ROW_NUMBER() OVER (PARTITION BY societe_id, client_id ORDER BY date_action DESC, id DESC) AS position');

        $base = DB::table('v_recouvrement_clients as v')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'v.client_id')->on('c.societe_id', '=', 'v.societe_id');
            })
            ->leftJoin('recouvrement_dossiers as d', static function ($j): void {
                $j->on('d.client_id', '=', 'v.client_id')->on('d.societe_id', '=', 'v.societe_id');
            })
            ->leftJoinSub($dernieres, 'la', static function ($j): void {
                $j->on('la.client_id', '=', 'v.client_id')
                    ->on('la.societe_id', '=', 'v.societe_id')
                    ->where('la.position', '=', 1);
            })
            ->where('v.societe_id', $societe)
            ->when($q !== '', static fn ($s) => $s->where(static function ($r) use ($q): void {
                $r->where('v.nom', 'like', '%'.$q.'%')->orWhere('v.code', 'like', '%'.$q.'%');
            }))
            ->when($agenceId !== null, static fn ($s) => $s->where('c.agence_id', $agenceId))
            ->when($risque !== '', static fn ($s) => $s->whereRaw('('.self::RISQUE_SQL.') = ?', [$risque]))
            ->when($tranche !== '', static function ($s) use ($tranche): void {
                $colonne = [
                    '0_30' => 'v.tranche_0_30', '31_60' => 'v.tranche_31_60',
                    'plus_60' => 'v.tranche_plus_60', 'non_echu' => 'v.non_echu',
                ][$tranche];
                $s->where($colonne, '>', 0);
            })
            ->when($suivi === 'relance', static fn ($s) => $s
                ->where('v.impaye_echu', '>', 0)->where('d.prochaine_relance', '<=', $aujourdhui))
            ->when($suivi === 'promesse', static fn ($s) => $s
                ->where('v.impaye_echu', '>', 0)->where('d.promesse_date', '<', $aujourdhui))
            ->select(['v.*', 'c.agence_id', 'c.telephone', 'd.statut_dossier',
                'd.promesse_date', 'd.promesse_montant', 'd.prochaine_relance',
                'la.date_action as derniere_action_date', 'la.commentaire as dernier_commentaire'])
            ->selectRaw('('.self::RISQUE_SQL.') AS niveau_risque');

        $lignes = $base->orderByDesc('v.total_du')->orderBy('v.nom')
            ->paginate(20)->withQueryString();
        $agences = DB::table('agences')->where('societe_id', $societe)
            ->orderBy('nom')->get(['id', 'code', 'nom']);
        $totaux = DB::table('v_recouvrement_clients')->where('societe_id', $societe)
            ->selectRaw('SUM(impaye_echu) AS echu, SUM(non_echu) AS non_echu, SUM(total_du) AS total_du, SUM(credit_client_disponible) AS credit')
            ->first();
        $relances = DB::table('v_recouvrement_clients as v')
            ->join('recouvrement_dossiers as d', static function ($j): void {
                $j->on('d.societe_id', '=', 'v.societe_id')->on('d.client_id', '=', 'v.client_id');
            })
            ->where('v.societe_id', $societe)->where('v.impaye_echu', '>', 0)
            ->where('d.prochaine_relance', '<=', $aujourdhui)->count();
        $promesses = DB::table('v_recouvrement_clients as v')
            ->join('recouvrement_dossiers as d', static function ($j): void {
                $j->on('d.societe_id', '=', 'v.societe_id')->on('d.client_id', '=', 'v.client_id');
            })
            ->where('v.societe_id', $societe)->where('v.impaye_echu', '>', 0)
            ->where('d.promesse_date', '<', $aujourdhui)->count();

        return view('recouvrement.index', compact(
            'lignes', 'agences', 'totaux', 'relances', 'promesses',
            'q', 'risque', 'tranche', 'suivi', 'agenceId', 'aujourdhui'
        ));
    }

    public function show(Request $request, Client $client): View
    {
        Gate::authorize('viewAny', RecouvrementDossier::class);
        $societe = SocieteActive::id($request->user());
        $situation = DB::table('v_recouvrement_clients')
            ->where('societe_id', $societe)->where('client_id', $client->id)->first();
        abort_if($situation === null, 404);
        $dossier = RecouvrementDossier::query()->where('client_id', $client->id)->first();
        $factures = DB::table('v_factures_calc')->where('societe_id', $societe)
            ->where('client_id', $client->id)->where('reste_net', '>', 0)
            ->orderBy('date_facture')->orderBy('id')->get([
                'id', 'numero', 'date_facture', 'echeance', 'reste_net', 'statut', 'tranche',
            ]);
        $actions = DB::table('actions_recouvrement as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.societe_id', $societe)->where('a.client_id', $client->id)
            ->orderByDesc('a.date_action')->orderByDesc('a.id')
            ->select(['a.*', 'u.nom as auteur'])->paginate(15)->withQueryString();
        $peutEcrire = Gate::allows('create', RecouvrementDossier::class);
        $dateDuJour = now()->toDateString();
        return view('recouvrement.show', compact(
            'client', 'situation', 'dossier', 'factures', 'actions', 'peutEcrire', 'dateDuJour'
        ));
    }

    public function enregistrerDossier(
        EnregistrerDossierRecouvrementRequest $request,
        Client $client,
        GererRecouvrement $gestion
    ): RedirectResponse {
        $gestion->dossier($client, $request->validated());
        return redirect()->route('recouvrement.show', $client)->with('succes', 'Suivi du dossier enregistré.');
    }

    public function enregistrerAction(
        EnregistrerActionRecouvrementRequest $request,
        Client $client,
        GererRecouvrement $gestion
    ): RedirectResponse {
        $gestion->action($client, $request->validated());
        return redirect()->route('recouvrement.show', $client)->with('succes', 'Action ajoutée à l’historique.');
    }

    public function rapport(Request $request): View
    {
        Gate::authorize('viewAny', RecouvrementDossier::class);
        $filtres = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = (string) ($filtres['date'] ?? now()->toDateString());
        $societe = SocieteActive::id($request->user());
        $actions = DB::table('actions_recouvrement as a')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'a.client_id')->on('c.societe_id', '=', 'a.societe_id');
            })
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.societe_id', $societe)->whereDate('a.date_action', $date)
            ->select(['a.id', 'a.date_action', 'a.canal', 'a.commentaire',
                'c.id as client_id', 'c.code', 'c.nom as client_nom', 'u.nom as auteur'])
            ->orderBy('c.nom')->orderBy('a.id')->paginate(30)->withQueryString();
        return view('recouvrement.rapport', compact('actions', 'date'));
    }
}
