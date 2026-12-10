<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnregistrerReference021Request;
use App\Support\AccesCatalogue021;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Gestion autonome du catalogue. Aucun lien automatique aux écritures financières V2. */
final class Catalogue021Controller extends Controller
{
    private function societe(Request $request): int
    {
        return SocieteActive::id($request->user());
    }

    public function index(Request $request): View
    {
        abort_unless(AccesCatalogue021::voir($request->user()), 403);
        $societe = $this->societe($request);
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'nature' => ['nullable', Rule::in(['produit', 'service'])],
            'actif' => ['nullable', Rule::in(['0', '1'])],
        ]);
        $q = trim((string) ($filtres['q'] ?? ''));
        $query = DB::table('catalogue_references_021')->where('societe_id', $societe);
        if ($q !== '') {
            $query->where(static function ($filtre) use ($q): void {
                $filtre->where('code', 'like', '%'.$q.'%')->orWhere('nom', 'like', '%'.$q.'%');
            });
        }
        if (isset($filtres['nature'])) {
            $query->where('nature', $filtres['nature']);
        }
        if (isset($filtres['actif']) && $filtres['actif'] !== '') {
            $query->where('actif', (int) $filtres['actif']);
        }
        $references = $query->orderBy('nom')->orderBy('id')->paginate(15)->withQueryString();
        $compteurs = DB::table('catalogue_references_021')->where('societe_id', $societe)
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN actif = 1 THEN 1 ELSE 0 END) AS actifs, SUM(CASE WHEN frequence <> ? THEN 1 ELSE 0 END) AS recurrentes', ['ponctuel'])
            ->first();
        $tvaDefaut = (string) (DB::table('societes')->where('id', $societe)->value('tva_taux') ?? '0.0000');
        $peutEcrire = AccesCatalogue021::ecrire($request->user());
        return view('catalogue021.index', compact('references', 'compteurs', 'peutEcrire', 'tvaDefaut', 'filtres'));
    }

    public function store(EnregistrerReference021Request $request): RedirectResponse
    {
        $donnees = $request->validated();
        $societe = $this->societe($request);
        DB::transaction(function () use ($request, $societe, $donnees): void {
            $id = DB::table('catalogue_references_021')->insertGetId(array_merge($donnees, [
                'societe_id' => $societe,
                'actif' => 1,
                'created_by' => (int) $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->journaliser($request, $societe, $id, 'create', null,
                DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $id)->first());
        });
        return redirect()->route('catalogue021.index')->with('succes', 'Référence créée.');
    }

    public function edit(Request $request, int $reference): View
    {
        abort_unless(AccesCatalogue021::voir($request->user()), 403);
        $societe = $this->societe($request);
        $element = DB::table('catalogue_references_021')
            ->where('societe_id', $societe)->where('id', $reference)->first();
        abort_if($element === null, 404);
        $historique = DB::table('audit_log')
            ->where('societe_id', $societe)->where('table_name', 'catalogue_references_021')
            ->where('row_id', $reference)->orderByDesc('id')->limit(15)->get();
        $peutEcrire = AccesCatalogue021::ecrire($request->user());
        return view('catalogue021.edit', compact('element', 'historique', 'peutEcrire'));
    }

    public function update(EnregistrerReference021Request $request, int $reference): RedirectResponse
    {
        $donnees = $request->validated();
        $societe = $this->societe($request);
        DB::transaction(function () use ($reference, $donnees, $societe, $request): void {
            $avant = DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->lockForUpdate()->first();
            abort_if($avant === null, 404);
            DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->update(array_merge($donnees, [
                    'updated_by' => (int) $request->user()->id,
                    'updated_at' => now(),
                ]));
            $apres = DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->first();
            $this->journaliser($request, $societe, $reference, 'update', $avant, $apres);
        });
        return redirect()->route('catalogue021.edit', ['reference' => $reference])
            ->with('succes', 'Référence mise à jour.');
    }

    public function statut(Request $request, int $reference): RedirectResponse
    {
        abort_unless(AccesCatalogue021::ecrire($request->user()), 403);
        $donnees = $request->validate(['actif' => ['required', 'boolean']]);
        $societe = $this->societe($request);
        DB::transaction(function () use ($request, $societe, $reference, $donnees): void {
            $query = DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $reference);
            $avant = (clone $query)->lockForUpdate()->first();
            abort_if($avant === null, 404);
            $nouveau = (int) $donnees['actif'];
            if ((int) $avant->actif === $nouveau) {
                return;
            }
            (clone $query)->update(['actif' => $nouveau, 'updated_by' => (int) $request->user()->id, 'updated_at' => now()]);
            $apres = (clone $query)->first();
            $this->journaliser($request, $societe, $reference, 'update', $avant, $apres);
        });
        return redirect()->route('catalogue021.index')->with('succes', 'Statut mis à jour.');
    }

    private function journaliser(Request $request, int $societe, int $reference, string $action,
        ?object $avant, ?object $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => (int) $request->user()->id,
            'table_name' => 'catalogue_references_021',
            'row_id' => $reference,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
