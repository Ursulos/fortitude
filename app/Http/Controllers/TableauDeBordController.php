<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Client;
use App\Support\AccesComptable;
use App\Support\Montant;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TableauDeBordController extends Controller
{
    public function __invoke(Request $request): View
    {
        $societe = SocieteActive::id($request->user());
        $annee = (int) date('Y');
        $clients = Client::query()->count();
        $indicateurs = null;
        if (AccesComptable::voir($request->user())) {
            $factures = DB::table('factures')->where('societe_id', $societe)
                ->where('origine', 'facture')->whereYear('date_facture', $annee);
            $ht = (string) (clone $factures)->sum('montant_ht');
            $tva = (string) (clone $factures)->sum('tva');
            $encaisse = (string) DB::table('encaissements')->where('societe_id', $societe)
                ->whereYear('date_encaissement', $annee)->where('statut', '<>', 'rejete')->sum('montant');
            $impaye = (string) DB::table('v_factures_calc')->where('societe_id', $societe)
                ->where('reste_net', '>', 0)->where('statut', 'en_retard')->sum('reste_net');
            $indicateurs = [
                'facture_ttc' => Montant::addition($ht, $tva),
                'encaisse' => $encaisse,
                'retard' => $impaye,
            ];
        }
        return view('dashboard', compact('clients', 'indicateurs', 'annee'));
    }
}
