<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DevisCommerciaux025;
use App\Support\AccesDevis025;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PipelineGroupe025Controller extends Controller
{
    public function index(Request $request, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::consulterGroupe($request->user()), 403);
        $request->validate(['annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = $request->integer('annee', (int) date('Y'));
        return view('devis025.groupe', ['annee' => $annee, 'synthese' => $service->syntheseGroupe($annee)]);
    }
}
