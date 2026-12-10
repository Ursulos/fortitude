<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ComparerRapprochementRequest;
use App\Models\Facture;
use App\Services\RapprochementFinancier;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class RapprochementController extends Controller
{
    public function index(Request $request, RapprochementFinancier $service): View
    {
        Gate::authorize('viewAny', Facture::class);
        $filtres = $request->validate(['annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = (int) ($filtres['annee'] ?? now()->year);

        return $this->rapport($request, $service, $annee, []);
    }

    public function comparer(ComparerRapprochementRequest $request, RapprochementFinancier $service): View
    {
        $valide = $request->validated();
        $annee = (int) $valide['annee'];
        $references = [];
        foreach (['facture_ttc', 'encaisse_annee', 'echu', 'total_du'] as $cle) {
            $references[$cle] = (string) ($valide[$cle] ?? '');
        }

        return $this->rapport($request, $service, $annee, $references);
    }

    /** @param array<string, string> $references */
    private function rapport(Request $request, RapprochementFinancier $service, int $annee, array $references): View
    {
        $utilisateur = $request->user();
        abort_if($utilisateur === null, 403);
        $societeId = SocieteActive::id($utilisateur);

        $annuel = $service->totauxAnnuels($societeId, $annee);
        $precedent = $service->totauxAnnuels($societeId, $annee - 1);
        $situation = $service->situation($societeId);
        $anomalies = $service->anomalies($societeId);
        $valeurs = [
            'facture_ttc' => (string) $annuel['facture_ttc'],
            'encaisse_annee' => (string) $annuel['encaisse_annee'],
            'echu' => $situation['echu'],
            'total_du' => $situation['total_du'],
        ];
        $comparaison = $service->comparer($references, $valeurs);

        return view('rapprochement.index', compact(
            'annee', 'annuel', 'precedent', 'situation', 'anomalies', 'references', 'comparaison'
        ));
    }
}
