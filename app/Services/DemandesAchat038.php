<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesAchats038;
use App\Support\CatalogueAchats038;
use App\Support\SocieteActive;
use App\Support\ValidationDates034;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Demandes d'achat. Circuit court : demande → approbation (ou refus) par la direction → achat → justificatif. Sous le seuil
 * d'approbation automatique, la demande est approuvée immédiatement. Une autorisation a une durée de validité ; le montant réel
 * peut dépasser le montant autorisé : l'écart est alors signalé et seule la direction peut vérifier le justificatif.
 */
final class DemandesAchat038
{
    /** @param array{statut?: ?string, agence_id?: mixed, du?: ?string, au?: ?string, a_valider?: mixed} $f */
    public function liste(User $user, array $f = []): Builder
    {
        $q = DB::table('demandes_achat_038 as d')->join('users as u', 'u.id', '=', 'd.demandeur_id')->leftJoin('agences as a', 'a.id', '=', 'd.agence_id')
            ->leftJoin('users as dp', 'dp.id', '=', 'd.decide_par')->where('d.societe_id', SocieteActive::id($user))
            ->select('d.*', 'u.nom as demandeur_nom', 'a.nom as agence_nom', 'a.code as agence_code', 'dp.nom as decideur_nom');
        if (! AccesAchats038::voirTout($user)) {
            $q->where('d.demandeur_id', $user->id);
        }
        if (! empty($f['statut'])) {
            $q->where('d.statut', $f['statut']);
        }
        if (! empty($f['a_valider'])) {
            $q->where('d.statut', 'demandee');
        }
        if (! empty($f['agence_id'])) {
            $q->where('d.agence_id', (int) $f['agence_id']);
        }
        if (! empty($f['du'])) {
            $q->where('d.created_at', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where('d.created_at', '<=', $f['au'].' 23:59:59');
        }

        return $q->orderByRaw("FIELD(d.statut, 'demandee', 'approuvee', 'achetee', 'verifiee', 'refusee', 'annulee')")->orderByRaw("(d.urgence = 'urgente') DESC")->orderByDesc('d.id');
    }

    /** @return array{a_valider:int, a_acheter:int, a_verifier:int, depassements:int, depenses_mois:string} */
    public function resume(User $user): array
    {
        $q = fn () => DB::table('demandes_achat_038')->where('societe_id', SocieteActive::id($user))->when(! AccesAchats038::voirTout($user), fn ($x) => $x->where('demandeur_id', $user->id));
        $debutMois = CarbonImmutable::now()->startOfMonth()->toDateString();

        return ['a_valider' => $q()->where('statut', 'demandee')->count(), 'a_acheter' => $q()->where('statut', 'approuvee')->where('valide_jusqu_au', '>=', now()->toDateString())->count(),
            'a_verifier' => $q()->where('statut', 'achetee')->count(), 'depassements' => $q()->whereIn('statut', ['achetee', 'verifiee'])->where('depassement', 1)->where('achat_le', '>=', $debutMois)->count(),
            'depenses_mois' => (string) ($q()->whereIn('statut', ['achetee', 'verifiee'])->where('achat_le', '>=', $debutMois)->sum('montant_reel') ?? '0')];
    }

    /** @param array<string, mixed> $d objet, montant_estime, categorie?, urgence?, fournisseur?, justification?, agence_id? */
    public function creer(User $acteur, array $d): int
    {
        abort_unless(AccesAchats038::demander($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $objet = trim((string) ($d['objet'] ?? ''));
        if (mb_strlen($objet) < 3 || mb_strlen($objet) > 200) {
            throw ValidationException::withMessages(['objet' => 'Que voulez-vous acheter ? (3 à 200 caractères)']);
        }
        $montant = $this->montant($d['montant_estime'] ?? null, 'montant_estime', 'Montant estimé');
        $categorie = (string) ($d['categorie'] ?? 'autre');
        if (! array_key_exists($categorie, CatalogueAchats038::CATEGORIES)) {
            throw ValidationException::withMessages(['categorie' => 'Catégorie inconnue.']);
        }
        $urgence = (string) ($d['urgence'] ?? 'normale');
        if (! array_key_exists($urgence, CatalogueAchats038::URGENCES)) {
            throw ValidationException::withMessages(['urgence' => 'Urgence inconnue.']);
        }
        $fournisseur = trim((string) ($d['fournisseur'] ?? ''));
        $justification = trim((string) ($d['justification'] ?? ''));
        if (mb_strlen($fournisseur) > 100 || mb_strlen($justification) > 500) {
            throw ValidationException::withMessages(['justification' => 'Magasin : 100 caractères maximum ; justification : 500 caractères maximum.']);
        }
        $agenceId = trim((string) ($d['agence_id'] ?? '')) === '' ? app(DemandeursAchat038::class)->agenceDe($acteur) : (int) $d['agence_id'];
        if ($agenceId !== null && ! DB::table('agences')->where('id', $agenceId)->where('societe_id', $societe)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['agence_id' => 'Agence introuvable dans cette société.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $objet, $montant, $categorie, $urgence, $fournisseur, $justification, $agenceId): int {
            $parametres = app(ParametresAchats038::class)->lire($societe);
            $auto = (float) $parametres['seuil_approbation_auto'] > 0 && (float) $montant <= (float) $parametres['seuil_approbation_auto'];
            $valeurs = ['societe_id' => $societe, 'agence_id' => $agenceId, 'demandeur_id' => $acteur->id, 'objet' => $objet, 'categorie' => $categorie, 'fournisseur' => $fournisseur === '' ? null : $fournisseur,
                'montant_estime' => $montant, 'urgence' => $urgence, 'justification' => $justification === '' ? null : $justification, 'created_at' => now(), 'updated_at' => now()];
            if ($auto) {
                $valeurs += ['statut' => 'approuvee', 'auto_approuvee' => 1, 'montant_autorise' => $montant, 'decide_le' => now(), 'valide_jusqu_au' => now()->addDays($parametres['validite_jours'])->toDateString()];
            }
            $id = (int) DB::table('demandes_achat_038')->insertGetId($valeurs);
            DB::table('demandes_achat_038')->where('id', $id)->update(['numero' => sprintf('DA-%d-%05d', now()->year, $id)]);
            $this->auditer($societe, $id, 'create', null, ['statut' => $auto ? 'approuvee' : 'demandee', 'montant_estime' => $montant, 'auto_approuvee' => $auto]);

            return $id;
        });
    }

    public function approuver(User $acteur, int $id, mixed $montantAutorise = null): void
    {
        $this->exigerValidation($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $montantAutorise): void {
            $d = $this->charger($societe, $id);
            if ($d->statut !== 'demandee') {
                throw ValidationException::withMessages(['statut' => 'Cette demande a déjà été traitée.']);
            }
            $autorise = trim((string) $montantAutorise) === '' ? (string) $d->montant_estime : $this->montant($montantAutorise, 'montant_autorise', 'Montant autorisé');
            if ((float) $autorise > (float) $d->montant_estime) {
                throw ValidationException::withMessages(['montant_autorise' => 'Le montant autorisé ne peut pas dépasser le montant demandé ('.$this->mga($d->montant_estime).').']);
            }
            $validite = app(ParametresAchats038::class)->lire($societe)['validite_jours'];
            DB::table('demandes_achat_038')->where('id', $id)->update(['statut' => 'approuvee', 'montant_autorise' => $autorise, 'decide_par' => $acteur->id, 'decide_le' => now(),
                'valide_jusqu_au' => now()->addDays($validite)->toDateString(), 'updated_at' => now()]);
            $this->auditer($societe, $id, 'update', ['statut' => 'demandee'], ['statut' => 'approuvee', 'montant_autorise' => $autorise]);
        });
    }

    public function refuser(User $acteur, int $id, ?string $motif): void
    {
        $this->exigerValidation($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_decision' => 'Motif du refus obligatoire (3 à 300 caractères).']);
        }
        DB::transaction(function () use ($acteur, $societe, $id, $motif): void {
            $d = $this->charger($societe, $id);
            if ($d->statut !== 'demandee') {
                throw ValidationException::withMessages(['statut' => 'Cette demande a déjà été traitée.']);
            }
            DB::table('demandes_achat_038')->where('id', $id)->update(['statut' => 'refusee', 'decide_par' => $acteur->id, 'decide_le' => now(), 'motif_decision' => $motif, 'updated_at' => now()]);
            $this->auditer($societe, $id, 'update', ['statut' => 'demandee'], ['statut' => 'refusee']);
        });
    }

    /** Le demandeur annule sa demande tant qu'elle n'est pas traitée ; la direction peut aussi retirer une autorisation non utilisée. */
    public function annuler(User $acteur, int $id, ?string $motif = null): void
    {
        abort_unless(AccesAchats038::voir($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_decision' => 'Motif : 300 caractères maximum.']);
        }
        DB::transaction(function () use ($acteur, $societe, $id, $motif): void {
            $d = $this->charger($societe, $id);
            $estDemandeur = (int) $d->demandeur_id === (int) $acteur->id;
            $estDirection = AccesAchats038::valider($acteur);
            if (! $estDemandeur && ! $estDirection) {
                abort(403);
            }
            if (! ($d->statut === 'demandee' || ($d->statut === 'approuvee' && $estDirection))) {
                throw ValidationException::withMessages(['statut' => $d->statut === 'approuvee' ? 'Seule la direction peut retirer une autorisation.' : 'Cette demande ne peut plus être annulée.']);
            }
            if ($estDirection && ! $estDemandeur && mb_strlen($motif) < 3) {
                throw ValidationException::withMessages(['motif_decision' => 'Motif obligatoire pour annuler la demande d’un collaborateur.']);
            }
            DB::table('demandes_achat_038')->where('id', $id)->update(['statut' => 'annulee', 'motif_decision' => $motif === '' ? null : $motif, 'updated_at' => now()]);
            $this->auditer($societe, $id, 'update', ['statut' => $d->statut], ['statut' => 'annulee']);
        });
    }

    /** @param array<string, mixed> $d montant_reel, reference_piece, achat_le? */
    public function acheter(User $acteur, int $id, array $d): void
    {
        abort_unless(AccesAchats038::demander($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $d): void {
            $demande = $this->charger($societe, $id);
            abort_unless((int) $demande->demandeur_id === (int) $acteur->id, 403);
            if ($demande->statut !== 'approuvee') {
                throw ValidationException::withMessages(['statut' => 'Seule une demande approuvée peut être suivie d’un achat.']);
            }
            if ((string) $demande->valide_jusqu_au < now()->toDateString()) {
                throw ValidationException::withMessages(['statut' => 'L’autorisation a expiré le '.CarbonImmutable::parse((string) $demande->valide_jusqu_au)->format('d/m/Y').' : faites une nouvelle demande.']);
            }
            $reel = $this->montant($d['montant_reel'] ?? null, 'montant_reel', 'Montant payé');
            $reference = trim((string) ($d['reference_piece'] ?? ''));
            if (mb_strlen($reference) < 3 || mb_strlen($reference) > 100) {
                throw ValidationException::withMessages(['reference_piece' => 'Numéro de facture ou de reçu obligatoire (3 à 100 caractères). Sans pièce : écrivez « sans reçu » et la raison.']);
            }
            $date = ValidationDates034::jour($d['achat_le'] ?? null, 'achat_le') ?? CarbonImmutable::now()->startOfDay();
            if ($date > CarbonImmutable::now()->startOfDay()) {
                throw ValidationException::withMessages(['achat_le' => 'La date d’achat ne peut pas être dans le futur.']);
            }
            if ($date->format('Y-m-d') < CarbonImmutable::parse((string) $demande->decide_le)->format('Y-m-d')) {
                throw ValidationException::withMessages(['achat_le' => 'L’achat ne peut pas précéder l’autorisation.']);
            }
            $depasse = (float) $reel > (float) $demande->montant_autorise;
            DB::table('demandes_achat_038')->where('id', $id)->update(['statut' => 'achetee', 'achat_le' => $date->format('Y-m-d'), 'montant_reel' => $reel, 'reference_piece' => $reference,
                'depassement' => $depasse ? 1 : 0, 'updated_at' => now()]);
            $this->auditer($societe, $id, 'update', ['statut' => 'approuvee'], ['statut' => 'achetee', 'montant_reel' => $reel, 'depassement' => $depasse]);
        });
    }

    public function verifier(User $acteur, int $id): void
    {
        abort_unless(AccesAchats038::verifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id): void {
            $d = $this->charger($societe, $id);
            if ($d->statut !== 'achetee') {
                throw ValidationException::withMessages(['statut' => 'Seul un achat déclaré peut être vérifié.']);
            }
            if ((bool) $d->depassement && ! AccesAchats038::valider($acteur)) {
                throw ValidationException::withMessages(['statut' => 'Le montant payé dépasse l’autorisation : seule la direction peut vérifier ce justificatif.']);
            }
            DB::table('demandes_achat_038')->where('id', $id)->update(['statut' => 'verifiee', 'verifie_par' => $acteur->id, 'verifie_le' => now(), 'updated_at' => now()]);
            $this->auditer($societe, $id, 'update', ['statut' => 'achetee'], ['statut' => 'verifiee']);
        });
    }

    private function exigerValidation(User $acteur): void
    {
        abort_unless(AccesAchats038::valider($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function charger(int $societe, int $id): object
    {
        $d = DB::table('demandes_achat_038')->where('id', $id)->where('societe_id', $societe)->lockForUpdate()->first();
        abort_if($d === null, 404);

        return $d;
    }

    private function montant(mixed $v, string $champ, string $libelle): string
    {
        $s = str_replace([' ', ','], ['', '.'], trim((string) $v));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s) || (float) $s <= 0 || (float) $s > CatalogueAchats038::MONTANT_MAX) {
            throw ValidationException::withMessages([$champ => $libelle.' : un montant en MGA supérieur à 0.']);
        }

        return number_format((float) $s, 2, '.', '');
    }

    private function mga(mixed $v): string
    {
        return number_format((float) $v, 0, ',', ' ').' MGA';
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'demandes_achat_038', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
