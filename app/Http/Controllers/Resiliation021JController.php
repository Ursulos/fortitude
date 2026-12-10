<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Resiliation021J;
use App\Services\StockMateriel021I;
use App\Support\AccesResiliation021J as Acces;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class Resiliation021JController extends Controller
{
    private function societe(Request $request, string $permission = 'voir'): int
    {
        abort_unless(match ($permission) {
            'demander' => Acces::demander($request->user()),
            'valider' => Acces::valider($request->user()),
            'restituer' => Acces::restituer($request->user()),
            default => Acces::voir($request->user()),
        }, 403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request): View
    {
        $s = $this->societe($request);
        $f = $request->validate(['statut' => ['nullable', Rule::in(['demande', 'validee', 'cloturee', 'annulee'])]]);
        $dossiers = DB::table('dossiers_resiliation_021j as d')
            ->join('contrats_clients as ct', static function ($j): void {
                $j->on('ct.id', '=', 'd.contrat_id')->on('ct.societe_id', '=', 'd.societe_id');
            })->join('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'd.client_id')->on('c.societe_id', '=', 'd.societe_id');
            })->where('d.societe_id', $s);
        if (isset($f['statut'])) { $dossiers->where('d.statut', $f['statut']); }
        $dossiers = $dossiers->select('d.*', 'ct.reference as contrat_reference', 'c.nom as client_nom')
            ->orderByRaw("CASE d.statut WHEN 'demande' THEN 0 WHEN 'validee' THEN 1 ELSE 2 END")
            ->orderByDesc('d.id')->paginate(15)->withQueryString();
        $contrats = DB::table('contrats_clients as ct')->join('clients as c', static function ($j): void {
            $j->on('c.id', '=', 'ct.client_id')->on('c.societe_id', '=', 'ct.societe_id');
        })->where('ct.societe_id', $s)->whereIn('ct.statut', ['actif', 'suspendu'])
            ->select('ct.id', 'ct.reference', 'ct.statut', 'ct.client_id', 'c.nom as client_nom')
            ->orderBy('ct.reference')->get();
        $peutDemander = Acces::demander($request->user());
        return view('resiliations021j.index', compact('dossiers', 'contrats', 'f', 'peutDemander'));
    }

    public function show(Request $request, int $dossier, Resiliation021J $service): View
    {
        $s = $this->societe($request);
        $r = $service->dossier($s, $dossier);
        $contrat = DB::table('contrats_clients')->where('societe_id', $s)->where('id', $r->contrat_id)->first();
        $client = DB::table('clients')->where('societe_id', $s)->where('id', $r->client_id)->first();
        $parc = $service->lignes($s, $r);
        $impayes = DB::table('v_recouvrement_clients')->where('societe_id', $s)
            ->where('client_id', $r->client_id)->first(['total_du', 'impaye_echu', 'non_echu']);
        $echeances = DB::table('echeances_contrat')->where('societe_id', $s)
            ->where('contrat_id', $r->contrat_id)->orderBy('date_prevue')->get();
        $droits = [
            'demander' => Acces::demander($request->user()),
            'valider' => Acces::valider($request->user()),
            'restituer' => Acces::restituer($request->user()),
        ];
        return view('resiliations021j.show', compact('r', 'contrat', 'client', 'parc', 'impayes', 'echeances', 'droits'));
    }

    public function store(Request $request, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'demander');
        $d = $request->validate([
            'contrat_id' => ['required', 'integer', 'min:1'],
            'nature' => ['required', Rule::in(['resiliation', 'suspension', 'retrait'])],
            'date_effet' => ['required', 'date_format:Y-m-d'],
            'reference_demande' => ['required', 'string', 'max:80', Rule::unique('dossiers_resiliation_021j', 'reference_demande')->where('societe_id', $s)],
            'motif' => ['required', 'string', 'max:180'],
            'observations' => ['nullable', 'string', 'max:4000'],
        ]);
        $id = $service->creer($s, $d, (int)$request->user()->id);
        return redirect()->route('resiliations021j.show', $id)->with('succes', 'Demande enregistrée ; aucun stock ni facture modifiés.');
    }

    public function valider(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $service->valider($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Résiliation appliquée au contrat ; le matériel à récupérer a été relevé.');
    }

    public function restituer(Request $request, int $dossier, int $ligne, Resiliation021J $service, StockMateriel021I $stock): RedirectResponse
    {
        $s = $this->societe($request, 'restituer');
        $d = $request->validate([
            'date_mouvement' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantite' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'reference_document' => ['required', 'string', 'max:80'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'operation_uuid_021i' => ['required', 'uuid'],
            'controle_qualite' => ['accepted'],
        ]);
        $service->restituer($s, $dossier, $ligne, $d, (int)$request->user()->id, $stock);
        return back()->with('succes', 'Retour physique enregistré dans le journal de stock.');
    }

    public function cloturer(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $request->validate(['verification_financiere' => ['accepted']]);
        $service->cloturer($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Dossier clôturé ; les éventuels impayés restent inchangés.');
    }

    public function annuler(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $service->annuler($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Demande annulée avant validation ; historique conservé.');
    }
}
