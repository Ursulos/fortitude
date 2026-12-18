<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ExportMainCourante033;
use App\Services\IncidentsGarde031;
use App\Support\AccesGardiennage030;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class ExportMainCourante033Controller extends Controller
{
    public function __invoke(Request $request, ExportMainCourante033 $export): Response
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(IncidentsGarde031::STATUTS))], 'gravite' => ['nullable', Rule::in(array_keys(IncidentsGarde031::GRAVITES))],
            'type' => ['nullable', Rule::in(array_keys(IncidentsGarde031::TYPES))], 'poste_id' => ['nullable', 'integer'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);
        $r = $export->csv($request->user(), $f);

        return response($r['contenu'], 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="main-courante-'.now()->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
