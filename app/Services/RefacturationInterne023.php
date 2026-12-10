<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesRefacturation023;
use App\Support\ResultatGestion021H as R;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refacturation interne de GESTION (hors facture, hors TVA, hors trésorerie).
 * Une ligne = produit interne chez l'émettrice + charge interne chez la bénéficiaire :
 * l'écart de groupe est nul par construction. Ne modifie ni factures, ni clients, ni 021H.
 */
final class RefacturationInterne023
{
    private const TABLE = 'refacturations_internes_023';

    public const CATEGORIES = [
        'comptabilite' => 'Comptabilité, facturation et recouvrement',
        'rh_juridique' => 'RH, juridique et administratif',
        'apport_affaires' => 'Apport d’affaires et coordination commerciale',
        'supervision' => 'Télésurveillance et vidéosurveillance',
        'intervention' => 'Intervention et sécurité terrain',
        'direction' => 'Frais de direction et de gouvernance',
        'autre' => 'Autre refacturation de gestion',
    ];

    public function creer(User $acteur, array $donnees): int
    {
        abort_unless(AccesRefacturation023::administrer($acteur), 403);
        $emettrice = (int) ($donnees['societe_emettrice_id'] ?? 0);
        $beneficiaire = (int) ($donnees['societe_beneficiaire_id'] ?? 0);
        if ($emettrice === $beneficiaire) {
            throw ValidationException::withMessages(['societe_beneficiaire_id' => 'La société émettrice et la bénéficiaire doivent être différentes.']);
        }
        $categorie = (string) ($donnees['categorie'] ?? '');
        if (! array_key_exists($categorie, self::CATEGORIES)) {
            throw ValidationException::withMessages(['categorie' => 'Catégorie de refacturation inconnue.']);
        }
        try {
            $montant = R::montant((string) ($donnees['montant'] ?? '0'));
        } catch (MathException) {
            throw ValidationException::withMessages(['montant' => 'Montant invalide (2 décimales maximum).']);
        }
        if ($montant->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages(['montant' => 'Le montant doit être strictement positif.']);
        }
        $date = (string) ($donnees['date_refacturation'] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date_refacturation' => 'Date invalide (AAAA-MM-JJ).']);
        }

        return DB::transaction(function () use ($acteur, $emettrice, $beneficiaire, $categorie, $montant, $date, $donnees): int {
            $actives = DB::table('societes')->whereIn('id', [$emettrice, $beneficiaire])
                ->where('actif', 1)->lockForUpdate()->pluck('id')->all();
            if (count($actives) !== 2) {
                throw ValidationException::withMessages(['societe_emettrice_id' => 'Les deux sociétés doivent exister et être actives.']);
            }
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'reference' => 'TMP-'.bin2hex(random_bytes(8)),
                'societe_emettrice_id' => $emettrice, 'societe_beneficiaire_id' => $beneficiaire,
                'date_refacturation' => $date, 'categorie' => $categorie,
                'libelle' => trim((string) $donnees['libelle']),
                'montant' => (string) $montant, 'created_by' => $acteur->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $reference = sprintf('RI-%s-%05d', substr($date, 0, 4), $id);
            DB::table(self::TABLE)->where('id', $id)->update(['reference' => $reference]);
            $this->auditer($acteur, $id, 'create', $emettrice, $beneficiaire, null, [
                'reference' => $reference, 'emettrice' => $emettrice, 'beneficiaire' => $beneficiaire,
                'montant' => (string) $montant, 'categorie' => $categorie, 'date' => $date,
            ]);
            return $id;
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        abort_unless(AccesRefacturation023::administrer($acteur), 403);
        $motif = trim($motif);
        if (mb_strlen($motif) < 5) {
            throw ValidationException::withMessages(['motif' => 'Motif d’annulation obligatoire (5 caractères minimum).']);
        }
        DB::transaction(function () use ($acteur, $id, $motif): void {
            $ligne = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            abort_if($ligne === null || $ligne->statut !== 'active', 404);
            DB::table(self::TABLE)->where('id', $id)->update([
                'statut' => 'annulee', 'annule_par' => $acteur->id, 'annule_le' => now(),
                'motif_annulation' => mb_substr($motif, 0, 200), 'updated_at' => now(),
            ]);
            $this->auditer($acteur, $id, 'update', (int) $ligne->societe_emettrice_id,
                (int) $ligne->societe_beneficiaire_id,
                ['statut' => 'active'], ['statut' => 'annulee', 'motif' => mb_substr($motif, 0, 200)]);
        });
    }

    /** Synthèse annuelle par société et pour le groupe (refacturations actives uniquement). */
    public function synthese(int $annee): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $base = static fn () => DB::table(self::TABLE)->where('statut', 'active')
            ->whereBetween('date_refacturation', [$du, $au]);
        $emis = $base()->groupBy('societe_emettrice_id')
            ->selectRaw('societe_emettrice_id AS id, SUM(montant) AS total')->pluck('total', 'id');
        $recus = $base()->groupBy('societe_beneficiaire_id')
            ->selectRaw('societe_beneficiaire_id AS id, SUM(montant) AS total')->pluck('total', 'id');
        $matrice = $base()->groupBy('societe_emettrice_id', 'societe_beneficiaire_id')
            ->selectRaw('societe_emettrice_id AS emettrice, societe_beneficiaire_id AS beneficiaire, SUM(montant) AS total, COUNT(*) AS nombre')
            ->get()->map(static fn (object $r): array => [
                'emettrice' => (int) $r->emettrice, 'beneficiaire' => (int) $r->beneficiaire,
                'total' => (string) R::montant((string) $r->total), 'nombre' => (int) $r->nombre,
            ])->all();

        $resultats = new CompteResultat021H();
        $lignes = [];
        $tot = ['emis' => '0.00', 'recu' => '0.00', 'avant' => '0.00', 'apres' => '0.00'];
        $societes = DB::table('societes')->orderBy('nom')->get(['id', 'code', 'nom', 'actif']);
        foreach ($societes as $s) {
            $id = (int) $s->id;
            $e = R::montant((string) ($emis[$id] ?? '0'));
            $r = R::montant((string) ($recus[$id] ?? '0'));
            if (! $s->actif && $e->isZero() && $r->isZero()) {
                continue;
            }
            $t = $resultats->lire($id, $annee)['total'];
            $avant = R::indicateur($t['ventes'], $t['autres'], $t['reductions'], $t['charges']);
            $apres = R::indicateur($t['ventes'], (string) R::montant($t['autres'])->plus($e),
                $t['reductions'], (string) R::montant($t['charges'])->plus($r));
            $lignes[] = [
                'id' => $id, 'code' => $s->code, 'nom' => $s->nom,
                'emis' => (string) $e, 'recu' => (string) $r,
                'solde' => (string) $e->minus($r)->toScale(2),
                'avant' => $avant, 'apres' => $apres,
            ];
            $tot['emis'] = (string) R::montant($tot['emis'])->plus($e);
            $tot['recu'] = (string) R::montant($tot['recu'])->plus($r);
            $tot['avant'] = (string) R::montant($tot['avant'])->plus($avant);
            $tot['apres'] = (string) R::montant($tot['apres'])->plus($apres);
        }
        $tot['ecart'] = (string) R::montant($tot['emis'])->minus($tot['recu'])->toScale(2);
        return ['lignes' => $lignes, 'groupe' => $tot, 'matrice' => $matrice];
    }

    public function liste(int $annee, int $limite = 200): array
    {
        return DB::table(self::TABLE.' as r')
            ->join('societes as e', 'e.id', '=', 'r.societe_emettrice_id')
            ->join('societes as b', 'b.id', '=', 'r.societe_beneficiaire_id')
            ->whereBetween('r.date_refacturation', [sprintf('%04d-01-01', $annee), sprintf('%04d-12-31', $annee)])
            ->orderByDesc('r.date_refacturation')->orderByDesc('r.id')->limit($limite)
            ->get(['r.id', 'r.reference', 'r.date_refacturation', 'r.categorie', 'r.libelle', 'r.montant',
                'r.statut', 'r.motif_annulation', 'e.nom as emettrice', 'b.nom as beneficiaire'])->all();
    }

    private function auditer(User $acteur, int $id, string $action, int $emettrice, int $beneficiaire, ?array $avant, array $apres): void
    {
        foreach ([$emettrice, $beneficiaire] as $societe) {
            DB::table('audit_log')->insert([
                'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => self::TABLE,
                'row_id' => $id, 'action' => $action,
                'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
                'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
