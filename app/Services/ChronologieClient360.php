<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Presentation unifiee, sans copie de donnees financieres. */
final class ChronologieClient360
{
    /** @return Collection<int, array{date:string,type:string,detail:string}> */
    public function pourClient(Client $client): Collection
    {
        $societe = (int) $client->societe_id;
        $clientId = (int) $client->id;
        $evenements = collect();

        $factures = DB::table('factures')->where('societe_id', $societe)
            ->where('client_id', $clientId)->orderByDesc('date_facture')->limit(25)
            ->get(['numero', 'date_facture', 'origine']);
        foreach ($factures as $f) {
            $evenements->push(['date' => (string) $f->date_facture,
                'type' => 'Facture', 'detail' => (string) $f->numero.' ('.(string) $f->origine.')']);
        }

        $paiements = DB::table('encaissements as e')->where('e.societe_id', $societe)
            ->whereExists(static function ($q) use ($societe, $clientId): void {
                $q->selectRaw('1')->from('factures as f')
                    ->whereColumn('f.numero', 'e.numero_facture')
                    ->whereColumn('f.societe_id', 'e.societe_id')
                    ->where('f.societe_id', $societe)->where('f.client_id', $clientId);
            })->orderByDesc('e.date_encaissement')->limit(25)
            ->get(['e.date_encaissement', 'e.numero_facture', 'e.statut']);
        foreach ($paiements as $p) {
            $evenements->push(['date' => (string) $p->date_encaissement,
                'type' => 'Encaissement', 'detail' => (string) $p->numero_facture.' — '.(string) $p->statut]);
        }

        $avoirs = DB::table('avoirs as a')->where('a.societe_id', $societe)
            ->where(static function ($q) use ($societe, $clientId): void {
                $q->where('a.client_id', $clientId)
                    ->orWhereExists(static function ($f) use ($societe, $clientId): void {
                        $f->selectRaw('1')->from('factures as ff')
                            ->whereColumn('ff.numero', 'a.facture_numero')
                            ->whereColumn('ff.societe_id', 'a.societe_id')
                            ->where('ff.societe_id', $societe)->where('ff.client_id', $clientId);
                    });
            })->orderByDesc('a.date_avoir')->limit(25)
            ->get(['a.numero', 'a.date_avoir']);
        foreach ($avoirs as $a) {
            $evenements->push(['date' => (string) $a->date_avoir,
                'type' => 'Avoir', 'detail' => (string) $a->numero]);
        }

        foreach (DB::table('reclamations')->where('societe_id', $societe)
            ->where('client_id', $clientId)->orderByDesc('date_reclamation')
            ->limit(25)->get(['date_reclamation', 'motif', 'statut']) as $r) {
            $evenements->push(['date' => (string) $r->date_reclamation,
                'type' => 'Réclamation', 'detail' => (string) ($r->motif ?? 'Sans motif').' — '.(string) $r->statut]);
        }

        foreach (DB::table('actions_recouvrement')->where('societe_id', $societe)
            ->where('client_id', $clientId)->orderByDesc('date_action')
            ->limit(25)->get(['date_action', 'canal', 'commentaire']) as $a) {
            $evenements->push(['date' => (string) $a->date_action,
                'type' => 'Action de recouvrement', 'detail' => (string) ($a->canal ?? 'Action')
                    .' — '.(string) $a->commentaire]);
        }

        return $evenements->sortByDesc('date')->take(40)->values();
    }
}
