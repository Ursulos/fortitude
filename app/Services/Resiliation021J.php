<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\ReglesResiliation021J as Regles;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dossier lié au contrat 014, à la résiliation V2 et aux mouvements 021-I.
 * Aucun encaissement, avoir, facture ni mouvement de stock n'est créé lors de
 * la validation administrative. Le retour n'existe qu'après constat physique.
 */
final class Resiliation021J
{
    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    private static function nombre(mixed $val): BigDecimal
    {
        return BigDecimal::of((string) ($val ?? '0'))->toScale(2);
    }

    private static function audit(int $societe, ?int $user, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $user, 'table_name' => $table, 'row_id' => $id,
            'action' => $action, 'avant' => $avant === null ? null : json_encode($avant, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public function creer(int $societe, array $d, ?int $user): int
    {
        return DB::transaction(function () use ($societe, $d, $user): int {
            $contrat = DB::table('contrats_clients')->where('societe_id', $societe)
                ->where('id', (int) $d['contrat_id'])->lockForUpdate()->first();
            if (!$contrat || !in_array($contrat->statut, ['actif', 'suspendu'], true)) {
                self::erreur('contrat_id', 'Contrat inexistant, hors société ou non actif/suspendu.');
            }
            if ($d['date_effet'] < (string)$contrat->date_debut) {
                self::erreur('date_effet', 'La date d’effet ne peut pas précéder le début du contrat.');
            }
            if (DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)
                ->where('contrat_id', $contrat->id)->whereIn('statut', ['demande', 'validee'])->exists()) {
                self::erreur('contrat_id', 'Ce contrat a déjà un dossier non clôturé.');
            }
            if ($d['nature'] === 'retrait' && $contrat->statut !== 'actif') {
                self::erreur('nature', 'Un retrait de matériel exige un contrat actif.');
            }
            $legacy = (int)DB::table('resiliations')->insertGetId([
                'societe_id' => $societe, 'client_id' => $contrat->client_id,
                'nature' => $d['nature'], 'date_resiliation' => $d['date_effet'],
                'affectation' => 'Contrat '.$contrat->reference,
                'observations' => $d['motif'].' — '.($d['observations'] ?? ''),
            ]);
            $id = (int)DB::table('dossiers_resiliation_021j')->insertGetId([
                'societe_id' => $societe, 'resiliation_id' => $legacy,
                'contrat_id' => $contrat->id, 'client_id' => $contrat->client_id,
                'site_client_id' => $contrat->site_client_id, 'nature' => $d['nature'],
                'statut' => 'demande', 'date_effet' => $d['date_effet'],
                'motif' => $d['motif'], 'observations' => $d['observations'] ?? null,
                'reference_demande' => $d['reference_demande'], 'created_by' => $user,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'create', null,
                ['contrat_id' => $contrat->id, 'resiliation_id' => $legacy, 'nature' => $d['nature'], 'date_effet' => $d['date_effet'], 'statut' => 'demande']);
            return $id;
        }, 3);
    }

    public function dossier(int $societe, int $id, bool $verrou = false): object
    {
        $q = DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id);
        if ($verrou) { $q->lockForUpdate(); }
        $d = $q->first();
        abort_unless($d !== null, 404);
        return $d;
    }

    /** Matériels installés au moment de la validation, sans présumer qui en est propriétaire. */
    private function photographier(int $societe, object $dossier): void
    {
        if ($dossier->nature === 'suspension') { return; }
        $query = DB::table('mouvements_stock')->where('societe_id', $societe)
            ->where('client_id', $dossier->client_id)
            ->whereIn('type', ['sortie_installation', 'entree_retour_resiliation']);
        if ($dossier->site_client_id !== null) {
            $query->where('site_client_id_021i', $dossier->site_client_id);
        }
        $rows = $query->select(['article_id', 'site_client_id_021i', 'numero_serie'])
            ->selectRaw("SUM(CASE WHEN type='sortie_installation' THEN quantite ELSE -quantite END) AS restant")
            ->groupBy('article_id', 'site_client_id_021i', 'numero_serie')
            ->havingRaw('restant > 0')->get();
        foreach ($rows as $m) {
            DB::table('materiel_resiliation_021j')->insert([
                'societe_id' => $societe, 'dossier_id' => $dossier->id,
                'article_id' => $m->article_id, 'site_client_id' => $m->site_client_id_021i,
                'numero_serie' => $m->numero_serie, 'quantite_attendue' => (string) self::nombre($m->restant),
            ]);
        }
    }

    public function valider(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'valider')) { self::erreur('statut', 'Ce dossier ne peut plus être validé.'); }
            if ($d->date_effet > now()->toDateString()) {
                self::erreur('date_effet', 'Date future : valider au jour de prise d’effet, afin de ne pas arrêter prématurément le contrat.');
            }
            $c = DB::table('contrats_clients')->where('societe_id', $societe)->where('id', $d->contrat_id)
                ->lockForUpdate()->first();
            if (!$c || !in_array($c->statut, ['actif', 'suspendu'], true)) {
                self::erreur('contrat_id', 'État du contrat incompatible avec la validation.');
            }
            if ($d->nature === 'suspension' && $c->statut !== 'actif') {
                self::erreur('contrat_id', 'Le contrat doit être actif pour être suspendu.');
            }
            if ($d->nature === 'retrait' && $c->statut !== 'actif') {
                self::erreur('contrat_id', 'Le retrait exige un contrat actif.');
            }
            $this->photographier($societe, $d);
            if ($d->nature !== 'retrait') {
                DB::table('contrats_clients')->where('id', $c->id)->where('societe_id', $societe)->update([
                    'statut' => $d->nature === 'suspension' ? 'suspendu' : 'clos', 'updated_at' => now(),
                ]);
                // Pas de suppression ni de modification du montant des échéances déjà produites.
                // Toute période qui chevauche la date d'effet est bloquée pour revue humaine.
                DB::table('echeances_contrat')->where('societe_id', $societe)
                    ->where('contrat_id', $c->id)->where('date_fin_periode', '>=', $d->date_effet)
                    ->update(['bloquee_021j' => 1, 'dossier_blocage_021j' => $id]);
                self::audit($societe, $user, 'contrats_clients', (int)$c->id, 'update', ['statut' => $c->statut],
                    ['statut' => $d->nature === 'suspension' ? 'suspendu' : 'clos', 'dossier' => $id]);
            }
            DB::table('dossiers_resiliation_021j')->where('id', $id)->where('societe_id', $societe)
                ->update(['statut' => 'validee', 'valide_le' => now(), 'valide_by' => $user, 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'demande'],
                ['statut' => 'validee', 'date_effet' => $d->date_effet]);
        }, 3);
    }

    /** Quantités attendues et effectivement revenues, issues UNIQUEMENT des mouvements de stock. */
    public function lignes(int $societe, object $d): array
    {
        $attendues = DB::table('materiel_resiliation_021j as r')
            ->join('articles as a', static function ($j): void {
                $j->on('a.id', '=', 'r.article_id')->on('a.societe_id', '=', 'r.societe_id');
            })->where('r.societe_id', $societe)->where('r.dossier_id', $d->id)
            ->select('r.*', 'a.reference as article_reference', 'a.designation as article_nom')
            ->orderBy('a.designation')->get();
        $revenus = DB::table('mouvements_stock')->where('societe_id', $societe)
            ->where('resiliation_id_021i', $d->resiliation_id)
            ->where('type', 'entree_retour_resiliation')
            ->select(['article_id', 'site_client_id_021i', 'numero_serie'])
            ->selectRaw('SUM(quantite) AS total')
            ->groupBy('article_id', 'site_client_id_021i', 'numero_serie')->get();
        $map = [];
        foreach ($revenus as $r) {
            $key = Regles::cleMateriel((int)$r->article_id, $r->site_client_id_021i === null ? null : (int)$r->site_client_id_021i, $r->numero_serie);
            $map[$key] = self::nombre($r->total);
        }
        $totalRestant = BigDecimal::of('0.00');
        $lignes = [];
        foreach ($attendues as $r) {
            $key = Regles::cleMateriel((int)$r->article_id, $r->site_client_id === null ? null : (int)$r->site_client_id, $r->numero_serie);
            $retour = $map[$key] ?? BigDecimal::of('0.00');
            $prevu = self::nombre($r->quantite_attendue);
            $reste = $prevu->minus($retour);
            if ($reste->isLessThan(BigDecimal::zero())) {
                throw new \LogicException('Retours supérieurs au stock attendu : audit manuel requis.');
            }
            $r->quantite_revenue = (string)$retour;
            $r->quantite_restante = (string)$reste;
            $lignes[] = $r;
            $totalRestant = $totalRestant->plus($reste);
        }
        return ['lignes' => $lignes, 'reste' => (string)$totalRestant];
    }

    public function restituer(int $societe, int $dossier, int $ligne, array $d, ?int $user, StockMateriel021I $stock): void
    {
        DB::transaction(function () use ($societe, $dossier, $ligne, $d, $user, $stock): void {
            $r = $this->dossier($societe, $dossier, true);
            if ($r->statut !== 'validee' || !in_array($r->nature, ['resiliation', 'retrait'], true)) {
                self::erreur('statut', 'Une restitution exige une résiliation ou un retrait validé et non clôturé.');
            }
            $attendu = DB::table('materiel_resiliation_021j')->where('societe_id', $societe)
                ->where('dossier_id', $dossier)->where('id', $ligne)->first();
            abort_unless($attendu !== null, 404);
            $solde = collect($this->lignes($societe, $r)['lignes'])->firstWhere('id', $ligne);
            if (!$solde || self::nombre($d['quantite'])->isGreaterThan(self::nombre($solde->quantite_restante))) {
                self::erreur('quantite', 'Quantité supérieure au solde à récupérer dans ce dossier.');
            }
            $stock->mouvement($societe, [
                'article_id' => $attendu->article_id, 'date_mouvement' => $d['date_mouvement'],
                'type' => 'entree_retour_resiliation', 'quantite' => $d['quantite'],
                'client_id' => $r->client_id, 'site_client_id_021i' => $attendu->site_client_id,
                'resiliation_id_021i' => $r->resiliation_id, 'numero_serie' => $attendu->numero_serie,
                'reference_document' => $d['reference_document'], 'observations' => $d['observations'] ?? null,
                'operation_uuid_021i' => $d['operation_uuid_021i'],
            ], $user);
        }, 3);
    }

    public function cloturer(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'cloturer')) { self::erreur('statut', 'Seul un dossier validé peut être clôturé.'); }
            if (self::nombre($this->lignes($societe, $d)['reste'])->isGreaterThan(BigDecimal::zero())) {
                self::erreur('materiel', 'Restitution incomplète : le matériel attendu reste chez le client.');
            }
            DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id)
                ->update(['statut' => 'cloturee', 'cloture_le' => now(), 'cloture_by' => $user,
                    'controle_financier_effectue' => 1, 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'validee'],
                ['statut' => 'cloturee', 'controle_financier_effectue' => true,
                    'note' => 'Vérification manuelle des impayés et des échéances déclarée, sans modification de facture.']);
        }, 3);
    }

    public function annuler(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'annuler')) { self::erreur('statut', 'Annulation possible uniquement avant validation.'); }
            DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id)
                ->update(['statut' => 'annulee', 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'demande'], ['statut' => 'annulee']);
        }, 3);
    }
}
