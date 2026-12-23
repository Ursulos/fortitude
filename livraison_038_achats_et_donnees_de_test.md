# Livraison 038 — Demandes d'achat, comptes demandeurs, données de test et correctif des limiteurs de débit

Installation : voir GUIDE_038_ACHATS_ET_DONNEES_DE_TEST.md.
1. `php apply_patch.php livraison_038_achats_et_donnees_de_test.md`
2. `php apply_nav_038.php`
3. `php apply_correctifs_038.php`
4. `php artisan migrate`
5. `php artisan fortitude:donnees-test` (environnement local uniquement)

### FILE: database/migrations/2026_12_08_038000_create_achats_038.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes d'achat : un coursier ou un responsable d'agence demande l'accord de la direction avant d'acheter, puis déclare l'achat
 * (montant réel et référence de la pièce) que la direction ou la comptabilité vérifie. Un seuil d'approbation automatique, fixé par
 * la direction, évite les validations pour les petits montants. Les « demandeurs » sont des comptes à accès limité aux achats.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('demandeurs_achat_038', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('user_id');
            $t->unsignedInteger('agence_id')->nullable();
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'user_id'], 'uq_038_demandeur');
            $t->foreign('societe_id', 'fk_038_demandeur_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_038_demandeur_user')->references('id')->on('users');
            $t->foreign('agence_id', 'fk_038_demandeur_agence')->references('id')->on('agences');
            $t->foreign('created_by', 'fk_038_demandeur_created_by')->references('id')->on('users');
        });

        Schema::create('parametres_achats_038', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('societe_id')->primary();
            $t->decimal('seuil_approbation_auto', 15, 2)->default(0);
            $t->unsignedTinyInteger('validite_jours')->default(14);
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->foreign('societe_id', 'fk_038_parametres_societe')->references('id')->on('societes');
            $t->foreign('updated_by', 'fk_038_parametres_updated_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE parametres_achats_038 ADD CONSTRAINT chk_038_parametres CHECK (seuil_approbation_auto >= 0 AND validite_jours BETWEEN 1 AND 60)');

        Schema::create('demandes_achat_038', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('numero', 20)->nullable();
            $t->unsignedInteger('agence_id')->nullable();
            $t->unsignedInteger('demandeur_id');
            $t->string('objet', 200);
            $t->enum('categorie', ['fournitures', 'carburant', 'transport', 'entretien', 'equipement', 'autre'])->default('autre');
            $t->string('fournisseur', 100)->nullable();
            $t->decimal('montant_estime', 15, 2);
            $t->enum('urgence', ['normale', 'urgente'])->default('normale');
            $t->string('justification', 500)->nullable();
            $t->enum('statut', ['demandee', 'approuvee', 'refusee', 'annulee', 'achetee', 'verifiee'])->default('demandee');
            $t->decimal('montant_autorise', 15, 2)->nullable();
            $t->boolean('auto_approuvee')->default(false);
            $t->unsignedInteger('decide_par')->nullable();
            $t->dateTime('decide_le')->nullable();
            $t->string('motif_decision', 300)->nullable();
            $t->date('valide_jusqu_au')->nullable();
            $t->date('achat_le')->nullable();
            $t->decimal('montant_reel', 15, 2)->nullable();
            $t->string('reference_piece', 100)->nullable();
            $t->boolean('depassement')->default(false);
            $t->unsignedInteger('verifie_par')->nullable();
            $t->dateTime('verifie_le')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'numero'], 'uq_038_demande_numero');
            $t->index(['societe_id', 'statut', 'created_at'], 'ix_038_demande_statut');
            $t->index(['demandeur_id', 'created_at'], 'ix_038_demande_demandeur');
            $t->foreign('societe_id', 'fk_038_demande_societe')->references('id')->on('societes');
            $t->foreign('agence_id', 'fk_038_demande_agence')->references('id')->on('agences');
            $t->foreign('demandeur_id', 'fk_038_demande_demandeur')->references('id')->on('users');
            $t->foreign('decide_par', 'fk_038_demande_decide_par')->references('id')->on('users');
            $t->foreign('verifie_par', 'fk_038_demande_verifie_par')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE demandes_achat_038 ADD CONSTRAINT chk_038_demande CHECK ("
            ."montant_estime > 0 AND montant_estime <= 1000000000"
            ." AND (montant_autorise IS NULL OR (montant_autorise > 0 AND montant_autorise <= montant_estime))"
            ." AND (statut NOT IN ('approuvee', 'achetee', 'verifiee') OR (montant_autorise IS NOT NULL AND decide_le IS NOT NULL AND valide_jusqu_au IS NOT NULL AND (decide_par IS NOT NULL OR auto_approuvee = 1)))"
            ." AND (statut <> 'refusee' OR (decide_par IS NOT NULL AND decide_le IS NOT NULL AND motif_decision IS NOT NULL))"
            ." AND (statut NOT IN ('achetee', 'verifiee') OR (achat_le IS NOT NULL AND montant_reel IS NOT NULL AND montant_reel > 0 AND reference_piece IS NOT NULL))"
            ." AND (statut <> 'verifiee' OR (verifie_par IS NOT NULL AND verifie_le IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('demandes_achat_038');
        Schema::dropIfExists('parametres_achats_038');
        Schema::dropIfExists('demandeurs_achat_038');
    }
};
```

### FILE: app/Support/CatalogueAchats038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

final class CatalogueAchats038
{
    public const CATEGORIES = ['fournitures' => 'Fournitures et papeterie', 'carburant' => 'Carburant', 'transport' => 'Transport et déplacement', 'entretien' => 'Entretien et réparation',
        'equipement' => 'Équipement et matériel', 'autre' => 'Autre'];
    public const URGENCES = ['normale' => 'Normale', 'urgente' => 'Urgente'];
    public const STATUTS = ['demandee' => 'En attente de validation', 'approuvee' => 'Approuvée : achat autorisé', 'refusee' => 'Refusée', 'annulee' => 'Annulée',
        'achetee' => 'Achat déclaré', 'verifiee' => 'Justificatif vérifié'];
    public const MONTANT_MAX = 1000000000;
    public const VALIDITE_DEFAUT_JOURS = 14;
}
```

### FILE: app/Support/AccesAchats038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits des demandes d'achat. Demander : tout compte « demandeur » (coursier, responsable d'agence) et les membres directs de la
 * société hors simple lecteur. Tout voir : direction, comptable et accès groupe. Valider ou refuser : direction (et groupe complet).
 * Vérifier le justificatif d'achat : direction et comptable. Régler le seuil automatique et les demandeurs : direction.
 * Un demandeur ne voit que ses propres demandes.
 */
final class AccesAchats038
{
    private const ROLES_DEMANDEURS = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'juridique', 'intervenant'];

    public static function demandeurLimite(?User $user): bool
    {
        if ($user === null || ! (bool) $user->actif || $user->acces_groupe !== 'aucun') {
            return false;
        }
        $societe = self::societe($user);
        if ($societe === null) {
            return false;
        }
        return DB::table('demandeurs_achat_038')->where('user_id', $user->id)->where('societe_id', $societe)->where('actif', 1)->exists();
    }

    public static function demander(?User $user): bool
    {
        return self::demandeurLimite($user) || self::roleDirect($user, self::ROLES_DEMANDEURS);
    }

    public static function voirTout(?User $user): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }

        return in_array($user->acces_groupe, ['lecture', 'complet'], true) || self::roleDirect($user, ['direction', 'comptable']);
    }

    public static function voir(?User $user): bool
    {
        return self::demander($user) || self::voirTout($user);
    }

    public static function valider(?User $user): bool
    {
        return $user !== null && (bool) $user->actif && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction']));
    }

    public static function verifier(?User $user): bool
    {
        return $user !== null && (bool) $user->actif && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction', 'comptable']));
    }

    public static function gerer(?User $user): bool
    {
        return self::valider($user);
    }

    /** @param list<string> $roles */
    private static function roleDirect(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif || $user->acces_groupe !== 'aucun') {
            return false;
        }
        $societe = self::societe($user);

        return $societe !== null && DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }

    private static function societe(User $user): ?int
    {
        try {
            return SocieteActive::id($user);
        } catch (AuthorizationException) {
            return null; // société active non autorisée : aucun droit, sans exception (ex. affichage du menu)
        }
    }
}
```

### FILE: app/Services/ParametresAchats038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesAchats038;
use App\Support\CatalogueAchats038;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Réglages des achats d'une société : seuil d'approbation automatique (0 = désactivé) et durée de validité d'une autorisation. */
final class ParametresAchats038
{
    /** @return array{seuil_approbation_auto: string, validite_jours: int} */
    public function lire(int $societe): array
    {
        $l = DB::table('parametres_achats_038')->where('societe_id', $societe)->first();

        return ['seuil_approbation_auto' => $l === null ? '0.00' : (string) $l->seuil_approbation_auto, 'validite_jours' => $l === null ? CatalogueAchats038::VALIDITE_DEFAUT_JOURS : (int) $l->validite_jours];
    }

    public function enregistrer(User $acteur, mixed $seuil, mixed $validiteJours): void
    {
        abort_unless(AccesAchats038::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $seuil = str_replace([' ', ','], ['', '.'], trim((string) $seuil));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $seuil) || (float) $seuil > CatalogueAchats038::MONTANT_MAX) {
            throw ValidationException::withMessages(['seuil_approbation_auto' => 'Seuil : un montant en MGA (0 pour désactiver l’approbation automatique).']);
        }
        $validite = trim((string) $validiteJours);
        if (! preg_match('/^\d{1,2}$/', $validite) || (int) $validite < 1 || (int) $validite > 60) {
            throw ValidationException::withMessages(['validite_jours' => 'Durée de validité : de 1 à 60 jours.']);
        }
        DB::transaction(function () use ($acteur, $societe, $seuil, $validite): void {
            $avant = $this->lire($societe);
            $existait = DB::table('parametres_achats_038')->where('societe_id', $societe)->exists();
            $apres = ['seuil_approbation_auto' => number_format((float) $seuil, 2, '.', ''), 'validite_jours' => (int) $validite];
            DB::table('parametres_achats_038')->updateOrInsert(['societe_id' => $societe], $apres + ['updated_by' => $acteur->id, 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'parametres_achats_038', 'row_id' => $societe, 'action' => $existait ? 'update' : 'create',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
        });
    }
}
```

### FILE: app/Services/DemandeursAchat038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesAchats038;
use App\Support\SocieteActive;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Comptes « demandeurs » (coursiers, responsables d'agence) : accès limité aux demandes d'achat, rien d'autre. Un compte n'est
 * éligible que s'il est membre direct de la société avec le seul rôle « lecteur » : les comptes de gestion ne sont jamais confinés.
 */
final class DemandeursAchat038
{
    /** @return Collection<int, object> */
    public function liste(User $acteur): Collection
    {
        $societe = SocieteActive::id($acteur);

        return DB::table('demandeurs_achat_038 as d')->join('users as u', 'u.id', '=', 'd.user_id')->leftJoin('agences as a', 'a.id', '=', 'd.agence_id')
            ->where('d.societe_id', $societe)->orderByDesc('d.actif')->orderBy('u.nom')->get(['d.id', 'd.user_id', 'd.actif', 'u.nom', 'u.email', 'u.actif as compte_actif', 'a.nom as agence_nom', 'a.code as agence_code']);
    }

    /** @return Collection<int, object> comptes éligibles : membres directs avec le seul rôle lecteur, pas encore demandeurs */
    public function eligibles(User $acteur): Collection
    {
        $societe = SocieteActive::id($acteur);

        return DB::table('users as u')->join('user_societes as us', static function ($j) use ($societe): void {
            $j->on('us.user_id', '=', 'u.id')->where('us.societe_id', $societe)->whereNull('us.mandat_id');
        })->where('u.actif', 1)->where('u.acces_groupe', 'aucun')->groupBy('u.id', 'u.nom', 'u.email')
            ->havingRaw("SUM(us.role <> 'lecteur') = 0")->orderBy('u.nom')
            ->get(['u.id', 'u.nom', 'u.email'])->reject(fn ($u) => DB::table('demandeurs_achat_038')->where('societe_id', $societe)->where('user_id', $u->id)->exists())->values();
    }

    public function ajouter(User $acteur, int $userId, ?int $agenceId): int
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $userId, $agenceId): int {
            $cible = DB::table('users')->where('id', $userId)->where('actif', 1)->first();
            $roles = DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societe)->whereNull('mandat_id')->pluck('role')->all();
            if ($cible === null || $roles === []) {
                throw ValidationException::withMessages(['user_id' => 'Compte actif introuvable dans cette société.']);
            }
            if ($cible->acces_groupe !== 'aucun' || array_diff($roles, ['lecteur']) !== []) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte a un rôle de gestion : un demandeur doit avoir le seul rôle « lecteur » dans la société.']);
            }
            if (DB::table('demandeurs_achat_038')->where('societe_id', $societe)->where('user_id', $userId)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà demandeur.']);
            }
            $this->verifierAgence($agenceId, $societe);
            $id = (int) DB::table('demandeurs_achat_038')->insertGetId(['societe_id' => $societe, 'user_id' => $userId, 'agence_id' => $agenceId, 'actif' => 1, 'created_by' => $acteur->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'demandeurs_achat_038', 'row_id' => $id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['user_id' => $userId, 'agence_id' => $agenceId], JSON_THROW_ON_ERROR)]);

            return $id;
        });
    }

    public function changer(User $acteur, int $id, bool $actif, ?int $agenceId): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $actif, $agenceId): void {
            $d = DB::table('demandeurs_achat_038')->where('id', $id)->where('societe_id', $societe)->lockForUpdate()->first();
            abort_if($d === null, 404);
            $this->verifierAgence($agenceId, $societe);
            DB::table('demandeurs_achat_038')->where('id', $id)->update(['actif' => $actif ? 1 : 0, 'agence_id' => $agenceId, 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'demandeurs_achat_038', 'row_id' => $id, 'action' => 'update',
                'avant' => json_encode(['actif' => (int) $d->actif, 'agence_id' => $d->agence_id], JSON_THROW_ON_ERROR), 'apres' => json_encode(['actif' => $actif ? 1 : 0, 'agence_id' => $agenceId], JSON_THROW_ON_ERROR)]);
        });
    }

    public function agenceDe(User $user): ?int
    {
        $v = DB::table('demandeurs_achat_038')->where('user_id', $user->id)->where('societe_id', SocieteActive::id($user))->where('actif', 1)->value('agence_id');

        return $v === null ? null : (int) $v;
    }

    private function verifierAgence(?int $agenceId, int $societe): void
    {
        if ($agenceId !== null && ! DB::table('agences')->where('id', $agenceId)->where('societe_id', $societe)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['agence_id' => 'Agence introuvable dans cette société.']);
        }
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesAchats038::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }
}
```

### FILE: app/Services/DemandesAchat038.php | MODE: create
```php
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
```

### FILE: app/Http/Middleware/ConfinerDemandeur038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AccesAchats038;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte « demandeur » (coursier, responsable d'agence) n'a accès qu'aux demandes d'achat : toute autre page le renvoie vers
 * « Demandes d'achat ». Le blocage se fait ici, pour toutes les routes, afin qu'aucune page ne l'oublie.
 */
final class ConfinerDemandeur038
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! AccesAchats038::demandeurLimite($user)) {
            return $next($request);
        }
        if ($request->routeIs('achats.*', 'mfa.*', 'compte032.*', 'deconnexion', 'connexion')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403);
        }

        return redirect()->route('achats.index');
    }
}
```

### FILE: app/Http/Controllers/DemandesAchat038Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DemandesAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use App\Support\CatalogueAchats038;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DemandesAchat038Controller extends Controller
{
    public function index(Request $request, DemandesAchat038 $demandes, ParametresAchats038 $parametres): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::voir($user), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAchats038::STATUTS))], 'agence_id' => ['nullable', 'integer'],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);
        $societe = SocieteActive::id($user);

        return view('achats038.index', ['resume' => $demandes->resume($user), 'aValider' => AccesAchats038::valider($user) ? $demandes->liste($user, ['a_valider' => 1])->limit(50)->get() : collect(),
            'demandes' => $demandes->liste($user, $f)->paginate(30)->withQueryString(), 'filtres' => $f, 'categories' => CatalogueAchats038::CATEGORIES, 'statuts' => CatalogueAchats038::STATUTS,
            'agences' => DB::table('agences')->where('societe_id', $societe)->orderBy('nom')->get(['id', 'code', 'nom']), 'peutDemander' => AccesAchats038::demander($user),
            'peutValider' => AccesAchats038::valider($user), 'peutVerifier' => AccesAchats038::verifier($user), 'voirTout' => AccesAchats038::voirTout($user),
            'limite' => AccesAchats038::demandeurLimite($user), 'aujourdhui' => now()->toDateString(), 'seuil' => $parametres->lire($societe)['seuil_approbation_auto']]);
    }

    public function create(Request $request, ParametresAchats038 $parametres): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::demander($user), 403);
        $societe = SocieteActive::id($user);

        return view('achats038.formulaire', ['categories' => CatalogueAchats038::CATEGORIES, 'urgences' => CatalogueAchats038::URGENCES, 'seuil' => $parametres->lire($societe)['seuil_approbation_auto'],
            'agences' => DB::table('agences')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']), 'agenceParDefaut' => app(\App\Services\DemandeursAchat038::class)->agenceDe($user)]);
    }

    public function store(Request $request, DemandesAchat038 $demandes): RedirectResponse
    {
        $id = $demandes->creer($request->user(), $request->only(['objet', 'montant_estime', 'categorie', 'urgence', 'fournisseur', 'justification', 'agence_id']));
        $d = DB::table('demandes_achat_038')->where('id', $id)->first(['numero', 'statut']);

        return redirect()->route('achats.index')->with('succes', $d->statut === 'approuvee'
            ? 'Demande '.$d->numero.' approuvée automatiquement : vous pouvez acheter.'
            : 'Demande '.$d->numero.' envoyée à la direction. Vous la retrouvez ici dès qu’elle est validée.');
    }

    public function approuver(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->approuver($request->user(), $demande, $request->input('montant_autorise'));

        return redirect()->route('achats.index')->with('succes', 'Demande approuvée : le demandeur peut acheter.');
    }

    public function refuser(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->refuser($request->user(), $demande, $request->input('motif_decision'));

        return redirect()->route('achats.index')->with('succes', 'Demande refusée.');
    }

    public function annuler(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->annuler($request->user(), $demande, $request->input('motif_decision'));

        return redirect()->route('achats.index')->with('succes', 'Demande annulée.');
    }

    public function acheter(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->acheter($request->user(), $demande, $request->only(['montant_reel', 'reference_piece', 'achat_le']));

        return redirect()->route('achats.index')->with('succes', 'Achat déclaré. La direction vérifiera le justificatif.');
    }

    public function verifier(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->verifier($request->user(), $demande);

        return redirect()->route('achats.index')->with('succes', 'Justificatif vérifié.');
    }
}
```

### FILE: app/Http/Controllers/ReglagesAchats038Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DemandeursAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Réglages des achats par la direction : seuil d'approbation automatique, durée de validité, comptes demandeurs. */
final class ReglagesAchats038Controller extends Controller
{
    public function index(Request $request, ParametresAchats038 $parametres, DemandeursAchat038 $demandeurs): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::gerer($user), 403);
        $societe = SocieteActive::id($user);

        return view('achats038.reglages', ['parametres' => $parametres->lire($societe), 'demandeurs' => $demandeurs->liste($user), 'eligibles' => $demandeurs->eligibles($user),
            'agences' => DB::table('agences')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom'])]);
    }

    public function parametres(Request $request, ParametresAchats038 $parametres): RedirectResponse
    {
        $parametres->enregistrer($request->user(), $request->input('seuil_approbation_auto'), $request->input('validite_jours'));

        return redirect()->route('achats.reglages')->with('succes', 'Réglages enregistrés.');
    }

    public function ajouter(Request $request, DemandeursAchat038 $demandeurs): RedirectResponse
    {
        $agence = trim((string) $request->input('agence_id'));
        $demandeurs->ajouter($request->user(), (int) $request->input('user_id'), $agence === '' ? null : (int) $agence);

        return redirect()->route('achats.reglages')->with('succes', 'Demandeur ajouté : son compte ne donne accès qu’aux demandes d’achat.');
    }

    public function changer(Request $request, int $demandeur, DemandeursAchat038 $demandeurs): RedirectResponse
    {
        $agence = trim((string) $request->input('agence_id'));
        $demandeurs->changer($request->user(), $demandeur, (bool) $request->input('actif'), $agence === '' ? null : (int) $agence);

        return redirect()->route('achats.reglages')->with('succes', 'Demandeur mis à jour.');
    }
}
```

### FILE: routes/achats038.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\DemandesAchat038Controller as Demandes;
use App\Http\Controllers\ReglagesAchats038Controller as Reglages;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use Illuminate\Support\Facades\Route;

// Chargé par Achats038ServiceProvider avec le groupe « web ». Pas de module du commutateur 022 : l'accès se règle par AccesAchats038.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, 'throttle:60,1,achats038'])->prefix('achats')->name('achats.')->group(function (): void {
    Route::get('/', [Demandes::class, 'index'])->name('index');
    Route::get('/nouvelle', [Demandes::class, 'create'])->name('create');
    Route::post('/', [Demandes::class, 'store'])->name('store');

    Route::get('/reglages', [Reglages::class, 'index'])->name('reglages');
    Route::post('/reglages/parametres', [Reglages::class, 'parametres'])->name('reglages.parametres');
    Route::post('/reglages/demandeurs', [Reglages::class, 'ajouter'])->name('reglages.demandeurs');
    Route::post('/reglages/demandeurs/{demandeur}', [Reglages::class, 'changer'])->whereNumber('demandeur')->name('reglages.demandeurs.changer');

    Route::post('/{demande}/approuver', [Demandes::class, 'approuver'])->whereNumber('demande')->name('approuver');
    Route::post('/{demande}/refuser', [Demandes::class, 'refuser'])->whereNumber('demande')->name('refuser');
    Route::post('/{demande}/annuler', [Demandes::class, 'annuler'])->whereNumber('demande')->name('annuler');
    Route::post('/{demande}/acheter', [Demandes::class, 'acheter'])->whereNumber('demande')->name('acheter');
    Route::post('/{demande}/verifier', [Demandes::class, 'verifier'])->whereNumber('demande')->name('verifier');
});
```

### FILE: app/Providers/Achats038ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ConfinerDemandeur038;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Demandes d'achat (038) : routes du module et confinement des comptes demandeurs. */
final class Achats038ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::pushMiddlewareToGroup('web', ConfinerDemandeur038::class);
        if (! $this->app->routesAreCached() && is_file(base_path('routes/achats038.php'))) {
            Route::middleware('web')->group(base_path('routes/achats038.php'));
        }
    }
}
```

### FILE: bootstrap/providers.php | MODE: replace
```php
<?php

use App\Providers\AppServiceProvider;

// Seuls les fournisseurs de services dont la classe existe sont chargés : une livraison non encore appliquée n'empêche pas les autres.
return array_values(array_filter([
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
    \App\Providers\Rh034ServiceProvider::class,
    \App\Providers\Alarmes035ServiceProvider::class,
    \App\Providers\Apporteurs036ServiceProvider::class,
    \App\Providers\Interventions037ServiceProvider::class,
    \App\Providers\Achats038ServiceProvider::class,
], static fn (string $classe): bool => class_exists($classe)));
```

### FILE: resources/views/achats038/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Demandes d’achat')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $mga = fn ($x) => number_format((float) $x, 0, ',', ' ').' MGA';
    $date = fn ($x) => $x ? \Illuminate\Support\Carbon::parse($x)->format('d/m/Y') : '—';
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Demandes d’achat</h1>
        <p class="x28-actions">@if($peutDemander)<a class="x28-bouton" href="{{ route('achats.create') }}" style="font-size:1.1em;padding:.6em 1.2em">+ Nouvelle demande</a>@endif
            @if($peutValider)<a class="x28-bouton" href="{{ route('achats.reglages') }}">Réglages</a>@endif</p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if($peutDemander && (float) $seuil > 0)<p class="x28-note">Les demandes jusqu’à {{ $mga($seuil) }} sont approuvées automatiquement.</p>@endif

    <section class="x28-panel"><div class="x28-kpis">
        @if($peutValider)<div><span>À valider</span><strong class="{{ $resume['a_valider'] > 0 ? 'x30-alerte' : '' }}">{{ $resume['a_valider'] }}</strong></div>@endif
        <div><span>{{ $voirTout ? 'Autorisées, pas encore achetées' : 'À acheter (autorisées)' }}</span><strong class="{{ $resume['a_acheter'] > 0 ? 'x30-note-alerte' : '' }}">{{ $resume['a_acheter'] }}</strong></div>
        @if($peutVerifier)<div><span>Justificatifs à vérifier</span><strong class="{{ $resume['a_verifier'] > 0 ? 'x30-note-alerte' : '' }}">{{ $resume['a_verifier'] }}</strong></div>@endif
        @if($voirTout)<div><span>Dépenses du mois</span><strong>{{ $mga($resume['depenses_mois']) }}</strong></div>
        <div><span>Dépassements du mois</span><strong class="{{ $resume['depassements'] > 0 ? 'x30-alerte' : '' }}">{{ $resume['depassements'] }}</strong></div>@endif
    </div></section>

    @if($peutValider && $aValider->isNotEmpty())
    <section class="x28-panel"><h2>À valider ({{ $aValider->count() }})</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Demande</th><th>Montant demandé</th><th>Décision</th></tr></thead>
            <tbody>
            @foreach($aValider as $d)
                <tr>
                    <td><strong>{{ $d->objet }}</strong>@if($d->urgence === 'urgente') <span class="x30-alerte">URGENT</span>@endif<br><small>{{ $d->numero }} · {{ $d->demandeur_nom }}@if($d->agence_nom) · {{ $d->agence_nom }}@endif · {{ $categories[$d->categorie] }}@if($d->fournisseur) · {{ $d->fournisseur }}@endif</small>@if($d->justification)<br><small>{{ $d->justification }}</small>@endif</td>
                    <td><strong>{{ $mga($d->montant_estime) }}</strong></td>
                    <td class="x28-actions">
                        <form method="POST" action="{{ route('achats.approuver', $d->id) }}" class="x28-inline">@csrf
                            <input type="text" name="montant_autorise" inputmode="decimal" value="{{ (int) $d->montant_estime == (float) $d->montant_estime ? (int) $d->montant_estime : $d->montant_estime }}" aria-label="Montant autorisé" style="width:8em">
                            <button type="submit" class="x28-bouton">Approuver</button></form>
                        <form method="POST" action="{{ route('achats.refuser', $d->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_decision" minlength="3" maxlength="300" placeholder="motif du refus" aria-label="Motif du refus" required>
                            <button type="submit">Refuser</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @endif

    <section class="x28-panel">
        <h2>{{ $voirTout ? 'Toutes les demandes' : 'Mes demandes' }}</h2>
        @if($voirTout)
        <form method="GET" action="{{ route('achats.index') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Agence<select name="agence_id"><option value="">Toutes</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['agence_id'] ?? 0) === (int) $a->id)>{{ $a->nom }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label><label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        @endif
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Demande</th><th>Montants</th><th>État</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($demandes as $d)
                @php $expiree = $d->statut === 'approuvee' && (string) $d->valide_jusqu_au < $aujourdhui; $miens = (int) $d->demandeur_id === (int) auth()->id(); @endphp
                <tr>
                    <td><strong>{{ $d->objet }}</strong>@if($d->urgence === 'urgente') <span class="x30-alerte">URGENT</span>@endif<br><small>{{ $d->numero }} · {{ $date($d->created_at) }}@if($voirTout) · {{ $d->demandeur_nom }}@endif @if($d->agence_nom) · {{ $d->agence_nom }}@endif</small></td>
                    <td>Demandé : {{ $mga($d->montant_estime) }}@if($d->montant_autorise)<br>Autorisé : <strong>{{ $mga($d->montant_autorise) }}</strong>@if($d->auto_approuvee) <small>(automatique)</small>@endif @endif
                        @if($d->montant_reel)<br>Payé : {{ $mga($d->montant_reel) }}@if($d->depassement) <span class="x30-alerte">dépassement</span>@endif @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$d->statut] }}</span>@if($d->statut === 'approuvee')<br><small class="{{ $expiree ? 'x30-alerte' : '' }}">{{ $expiree ? 'Autorisation expirée' : 'Valable jusqu’au '.$date($d->valide_jusqu_au) }}</small>@endif
                        @if($d->motif_decision)<br><small>{{ $d->motif_decision }}</small>@endif @if($d->decideur_nom && in_array($d->statut, ['approuvee', 'refusee'], true))<br><small>par {{ $d->decideur_nom }}</small>@endif
                        @if($d->reference_piece)<br><small>Pièce : {{ $d->reference_piece }}</small>@endif</td>
                    <td class="x28-actions">
                        @if($d->statut === 'demandee' && $miens)
                            <form method="POST" action="{{ route('achats.annuler', $d->id) }}" class="x28-inline">@csrf<button type="submit">Annuler ma demande</button></form>
                        @endif
                        @if($d->statut === 'approuvee' && $miens && ! $expiree)
                            <form method="POST" action="{{ route('achats.acheter', $d->id) }}" class="x28-bloc">@csrf
                                <label>Montant payé (MGA)<input type="text" name="montant_reel" inputmode="decimal" value="{{ (int) $d->montant_autorise == (float) $d->montant_autorise ? (int) $d->montant_autorise : $d->montant_autorise }}" required></label>
                                <label>N° facture ou reçu<input type="text" name="reference_piece" minlength="3" maxlength="100" required></label>
                                <button type="submit" class="x28-bouton">J’ai acheté</button></form>
                        @endif
                        @if($d->statut === 'approuvee' && $peutValider)
                            <form method="POST" action="{{ route('achats.annuler', $d->id) }}" class="x28-inline">@csrf
                                <input type="text" name="motif_decision" minlength="3" maxlength="300" placeholder="motif" aria-label="Motif" required><button type="submit">Retirer l’autorisation</button></form>
                        @endif
                        @if($d->statut === 'achetee' && $peutVerifier && (! $d->depassement || $peutValider))
                            <form method="POST" action="{{ route('achats.verifier', $d->id) }}" class="x28-inline">@csrf<button type="submit" class="x28-bouton">Justificatif vérifié</button></form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">Aucune demande.@if($peutDemander) Cliquez sur « Nouvelle demande » pour en faire une.@endif</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $demandes->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/achats038/formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Nouvelle demande d’achat')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Nouvelle demande d’achat</h1>
    <p class="x28-note">Vous achetez seulement après l’accord de la direction. @if((float) $seuil > 0)Jusqu’à {{ number_format((float) $seuil, 0, ',', ' ') }} MGA, l’accord est immédiat.@endif</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('achats.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label class="x28-large">Que voulez-vous acheter ?<input type="text" name="objet" minlength="3" maxlength="200" value="{{ old('objet') }}" required autofocus></label>
            <label>Combien ça coûte environ (MGA)<input type="text" name="montant_estime" inputmode="decimal" value="{{ old('montant_estime') }}" required></label>
            <label>Urgence<select name="urgence">@foreach($urgences as $k => $l)<option value="{{ $k }}" @selected(old('urgence', 'normale') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type d’achat<select name="categorie">@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(old('categorie', 'autre') === $k)>{{ $l }}</option>@endforeach</select></label>
            @if($agences->isNotEmpty())<label>Agence<select name="agence_id"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected((int) old('agence_id', $agenceParDefaut) === (int) $a->id)>{{ $a->nom }}</option>@endforeach</select></label>@endif
            <label>Où acheter (facultatif)<input type="text" name="fournisseur" maxlength="100" value="{{ old('fournisseur') }}"></label>
            <label class="x28-large">Pourquoi (facultatif)<input type="text" name="justification" maxlength="500" value="{{ old('justification') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton" style="font-size:1.1em;padding:.6em 1.4em">Envoyer la demande</button> <a href="{{ route('achats.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/achats038/reglages.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Réglages des achats')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Réglages des achats</h1><p class="x28-actions"><a class="x28-bouton" href="{{ route('achats.index') }}">Demandes d’achat</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <h2>Approbation automatique et validité</h2>
        <form method="POST" action="{{ route('achats.reglages.parametres') }}" class="x28-bloc">@csrf
            <label>Approuver automatiquement les demandes jusqu’à (MGA, 0 = jamais)<input type="text" name="seuil_approbation_auto" inputmode="decimal" value="{{ old('seuil_approbation_auto', (int) $parametres['seuil_approbation_auto']) }}" required></label>
            <label>Durée de validité d’une autorisation (jours)<input type="number" name="validite_jours" min="1" max="60" value="{{ old('validite_jours', $parametres['validite_jours']) }}" required></label>
            <p class="x28-note">Une autorisation non utilisée dans ce délai expire : le demandeur doit refaire une demande. Les approbations automatiques sont tracées.</p>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
    </section>
    <section class="x28-panel">
        <h2>Demandeurs (coursiers, responsables d’agence)</h2>
        <p class="x28-note">Un demandeur ne voit que les demandes d’achat : aucune autre page de l’application. Pour en créer un : le compte est créé par la direction groupe avec le seul rôle « lecteur » dans cette société, puis ajouté ici.</p>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Nom</th><th>E-mail</th><th>Agence</th><th>État</th><th>Modifier</th></tr></thead>
            <tbody>
            @forelse($demandeurs as $d)
                <tr><td>{{ $d->nom }}</td><td>{{ $d->email }}</td><td>{{ $d->agence_nom ?? '—' }}</td><td>{{ $d->actif ? 'Actif' : 'Désactivé' }}@if(! $d->compte_actif) · compte désactivé @endif</td>
                    <td><form method="POST" action="{{ route('achats.reglages.demandeurs.changer', $d->id) }}" class="x28-inline">@csrf
                        <select name="agence_id" aria-label="Agence"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected($d->agence_code === $a->code)>{{ $a->nom }}</option>@endforeach</select>
                        <select name="actif" aria-label="État"><option value="1" @selected($d->actif)>Actif</option><option value="0" @selected(! $d->actif)>Désactivé</option></select>
                        <button type="submit">Enregistrer</button></form></td></tr>
            @empty
                <tr><td colspan="5">Aucun demandeur.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <form method="POST" action="{{ route('achats.reglages.demandeurs') }}" class="x28-bloc">@csrf
            <label>Compte à ajouter<select name="user_id" required><option value="">—</option>@foreach($eligibles as $u)<option value="{{ $u->id }}">{{ $u->nom }} — {{ $u->email }}</option>@endforeach</select></label>
            <label>Agence<select name="agence_id"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}">{{ $a->nom }}</option>@endforeach</select></label>
            <p><button type="submit" class="x28-bouton">Ajouter comme demandeur</button></p>
        </form>
    </section>
</main>
@endsection
```

### FILE: config/fortitude.php | MODE: create
```php
<?php

return [
    /*
     | Comptes de test (commande « fortitude:donnees-test »). Quand FORTITUDE_TEST_SANS_MFA=true, les comptes du domaine de test
     | ne sont pas soumis à la double authentification, UNIQUEMENT en environnement local (APP_ENV=local) : pratique pour essayer
     | tous les rôles sans configurer une application d'authentification par compte. Laisser à false (défaut) en toute autre situation.
     */
    'test_sans_mfa' => env('FORTITUDE_TEST_SANS_MFA', false),
    'domaine_test' => 'fortitude.test',
];
```

### FILE: app/Support/AccesMfa.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesMfa
{
    /**
     * 038 : exception de commodité réservée aux comptes de test (domaine @fortitude.test), uniquement en environnement local ou de test
     * et seulement si FORTITUDE_TEST_SANS_MFA=true. Jamais appliquée en production ni à un compte réel.
     */
    private static function compteDeTest(User $user): bool
    {
        return (bool) config('fortitude.test_sans_mfa', false) && app()->environment('local', 'testing')
            && str_ends_with(mb_strtolower((string) $user->email), '@'.config('fortitude.domaine_test', 'fortitude.test'));
    }

    public static function requis(User $user): bool
    {
        if (self::compteDeTest($user)) {
            return false;
        }
        if (in_array((string) $user->acces_groupe, ['complet', 'lecture'], true)) {
            return true;
        }

        // 024 : tout accès issu d'un mandat (accès à une autre société) exige la double authentification.
        $mandats = \App\Services\MandatsService024::installe();

        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where(static function ($q) use ($mandats): void {
                $q->whereIn('role', ['direction', 'comptable', 'juridique']); // 034 : le rôle juridique (RH) accède aux dossiers du personnel
                if ($mandats) {
                    $q->orWhereNotNull('mandat_id');
                }
            })
            ->exists();
    }

    public static function confirme(User $user): bool
    {
        return DB::table('user_mfa_credentials')->where('user_id', $user->id)
            ->whereNotNull('confirmed_at')->exists();
    }

    public static function sessionValidee(User $user): bool
    {
        return (int) session('fortitude_mfa_user_id', 0) === (int) $user->id;
    }
}
```

### FILE: app/Services/DonneesTest038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Données de démonstration et de test : un compte par rôle, des comptes demandeurs (coursier, responsable d'agence), des comptes
 * d'accès groupe, des agences, des clients (avec sites, contacts et contrats) pour chaque société, et quelques exemples pour essayer
 * les modules (abonnés de télésurveillance, agents et véhicule de Sentinel, mandat d'intervention). Idempotent. À ne JAMAIS utiliser
 * en production : tous les comptes partagent le même mot de passe connu.
 */
final class DonneesTest038
{
    public const MOT_DE_PASSE = 'FortitudeTest#2026';
    public const MOT_DE_PASSE_VERBAL = 'Mot-De-Passe-Test-01';

    /** @var array<string, string> rôle => libellé */
    public const ROLES = ['direction' => 'Direction', 'comptable' => 'Comptable', 'recouvrement' => 'Recouvrement', 'commercial' => 'Commercial', 'stock' => 'Stock',
        'lecteur' => 'Lecteur', 'juridique' => 'Juridique et RH', 'intervenant' => 'Intervenant'];

    /** @var list<array{0:string,1:string,2:string,3:string}> nom, adresse, ville, téléphone */
    public const CLIENTS = [
        ['Hôtel Le Palmier', 'Lot IVG 12, Analakely', 'Antananarivo', '+261 20 22 100 01'],
        ['Pharmacie Centrale', '15 avenue de l’Indépendance', 'Antananarivo', '+261 20 22 100 02'],
        ['Banque Océan Indien', '3 rue Rainandriamampandry', 'Toamasina', '+261 20 53 100 03'],
        ['École Les Cèdres', 'Lot II M 45, Ivandry', 'Antananarivo', '+261 20 22 100 04'],
        ['Supermarché Mada Plus', 'Route des Hydrocarbures', 'Antananarivo', '+261 20 22 100 05'],
        ['Clinique Saint-Michel', '8 rue Dr Raseta', 'Mahajanga', '+261 20 62 100 06'],
    ];

    private const OBJETS = ['NEXORA' => 'Apport d’affaires et suivi commercial', 'ARGOS' => 'Vidéosurveillance 24/7', 'AEGIS24' => 'Télésurveillance et gestion des alarmes',
        'SENTINEL' => 'Gardiennage et intervention', 'ASTERIA' => 'Gestion RH et administrative', 'AURION' => 'Facturation et recouvrement'];

    /** @return array{societes: int, comptes: list<array{email:string,nom:string,profil:string}>, clients: int, exemples: bool} */
    public function installer(bool $exemples = true): array
    {
        return DB::transaction(function () use ($exemples): array {
            app(InstallationGroupe032::class)->installer(true);
            $societes = DB::table('societes')->whereIn('code', array_keys(CatalogueGroupe032::SOCIETES))->pluck('id', 'code')->map(fn ($i) => (int) $i)->all();
            $agences = $this->agences($societes);
            $comptes = $this->comptes($societes, $agences);
            $clients = $this->clients($societes, $agences);
            if ($exemples) {
                $this->exemples($societes, $comptes['complet']);
            }

            return ['societes' => count($societes), 'comptes' => $comptes['liste'], 'clients' => $clients, 'exemples' => $exemples];
        });
    }

    /** Désactive les comptes de test et leurs rôles de demandeur ; ne supprime rien. */
    public function desactiver(): int
    {
        return DB::transaction(function (): int {
            $ids = DB::table('users')->where('email', 'like', '%@'.config('fortitude.domaine_test', 'fortitude.test'))->pluck('id')->all();
            DB::table('demandeurs_achat_038')->whereIn('user_id', $ids)->update(['actif' => 0, 'updated_at' => now()]);

            return DB::table('users')->whereIn('id', $ids)->where('actif', 1)->update(['actif' => 0]);
        });
    }

    private function email(string $local): string
    {
        return $local.'.test@'.config('fortitude.domaine_test', 'fortitude.test');
    }

    /** @param array<string,int> $societes @return array<string, array{siege:int, toamasina:int}> */
    private function agences(array $societes): array
    {
        $r = [];
        foreach ($societes as $code => $id) {
            foreach (['SIEGE' => 'Siège — Antananarivo', 'TOAMASINA' => 'Agence Toamasina'] as $c => $nom) {
                $existe = DB::table('agences')->where('societe_id', $id)->where('code', $c)->value('id');
                $r[$code][strtolower($c)] = (int) ($existe ?? DB::table('agences')->insertGetId(['societe_id' => $id, 'code' => $c, 'nom' => $nom, 'actif' => 1]));
            }
        }

        return $r;
    }

    private function compte(string $local, string $nom, string $groupe = 'aucun'): int
    {
        $email = $this->email($local);
        $valeurs = ['nom' => $nom, 'password_hash' => Hash::make(self::MOT_DE_PASSE), 'acces_groupe' => $groupe, 'actif' => 1, 'doit_changer_mot_de_passe' => 0, 'mot_de_passe_change_le' => now()];
        $id = DB::table('users')->where('email', $email)->value('id');
        if ($id === null) {
            return (int) DB::table('users')->insertGetId(['email' => $email] + $valeurs);
        }
        DB::table('users')->where('id', $id)->update($valeurs);

        return (int) $id;
    }

    private function role(int $user, int $societe, string $role): void
    {
        if (! DB::table('user_societes')->where(['user_id' => $user, 'societe_id' => $societe, 'role' => $role])->whereNull('mandat_id')->exists()) {
            DB::table('user_societes')->insert(['user_id' => $user, 'societe_id' => $societe, 'role' => $role]);
        }
    }

    /** @param array<string,int> $societes @param array<string, array{siege:int, toamasina:int}> $agences @return array{liste: list<array{email:string,nom:string,profil:string}>, complet: int} */
    private function comptes(array $societes, array $agences): array
    {
        $liste = [];
        foreach (self::ROLES as $role => $libelle) {
            $id = $this->compte($role, 'Test '.$libelle);
            foreach ($societes as $societeId) {
                $this->role($id, $societeId, $role);
            }
            $liste[] = ['email' => $this->email($role), 'nom' => 'Test '.$libelle, 'profil' => 'Rôle « '.$role.' » dans les 6 sociétés'];
        }
        foreach (['coursier' => ['Test Coursier', 'siege'], 'responsable.agence' => ['Test Responsable d’agence', 'toamasina']] as $local => [$nom, $agence]) {
            $id = $this->compte($local, $nom);
            foreach ($societes as $code => $societeId) {
                $this->role($id, $societeId, 'lecteur');
                DB::table('demandeurs_achat_038')->updateOrInsert(['societe_id' => $societeId, 'user_id' => $id],
                    ['agence_id' => $agences[$code][$agence], 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            $liste[] = ['email' => $this->email($local), 'nom' => $nom, 'profil' => 'Demandeur d’achat (accès limité aux achats), agence '.($agence === 'siege' ? 'Siège' : 'Toamasina')];
        }
        $lecture = $this->compte('groupe.lecture', 'Test Groupe lecture', 'lecture');
        $complet = $this->compte('groupe.complet', 'Test Groupe complet', 'complet');
        $liste[] = ['email' => $this->email('groupe.lecture'), 'nom' => 'Test Groupe lecture', 'profil' => 'Accès groupe : lecture'];
        $liste[] = ['email' => $this->email('groupe.complet'), 'nom' => 'Test Groupe complet', 'profil' => 'Accès groupe : complet (holding)'];
        unset($lecture);

        return ['liste' => $liste, 'complet' => $complet];
    }

    /** @param array<string,int> $societes @param array<string, array{siege:int, toamasina:int}> $agences */
    private function clients(array $societes, array $agences): int
    {
        $n = 0;
        $i = 0;
        foreach ($societes as $code => $societeId) {
            foreach ([0, 1, 2] as $k) {
                [$nom, $adresse, $ville, $tel] = self::CLIENTS[($i + $k) % count(self::CLIENTS)];
                $numero = $k + 1;
                $codeClient = 'TEST-'.$code.'-'.$numero;
                $clientId = DB::table('clients')->where('societe_id', $societeId)->where('code', $codeClient)->value('id');
                if ($clientId === null) {
                    $clientId = DB::table('clients')->insertGetId(['societe_id' => $societeId, 'code' => $codeClient, 'nom' => $nom.' (TEST)', 'agence_id' => $agences[$code]['siege'], 'telephone' => $tel,
                        'email' => 'contact'.$numero.'@'.strtolower($code).'.client.'.config('fortitude.domaine_test', 'fortitude.test'), 'observations' => 'Client de test : peut être supprimé.', 'actif' => 1]);
                    $n++;
                }
                $sites = $k === 0 ? [['S1', 'Siège'], ['S2', 'Annexe']] : [['S1', 'Siège']];
                foreach ($sites as [$cs, $libelle]) {
                    $codeSite = $codeClient.'-'.$cs; // le code d'un site est unique dans la société
                    if (! DB::table('sites_clients')->where('societe_id', $societeId)->where('code', $codeSite)->exists()) {
                        DB::table('sites_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'code' => $codeSite, 'nom' => $nom.' — '.$libelle, 'adresse' => $adresse, 'ville' => $ville,
                            'consignes_non_sensibles' => 'Site de test.', 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                if (! DB::table('contacts_clients')->where('societe_id', $societeId)->where('client_id', $clientId)->exists()) {
                    DB::table('contacts_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'nom' => 'Responsable '.$nom, 'fonction' => 'Responsable', 'telephone' => $tel,
                        'email' => 'responsable'.$numero.'@'.strtolower($code).'.client.'.config('fortitude.domaine_test', 'fortitude.test'), 'est_principal' => 1, 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
                }
                if (! DB::table('contrats_clients')->where('societe_id', $societeId)->where('client_id', $clientId)->exists()) {
                    DB::table('contrats_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'site_client_id' => DB::table('sites_clients')->where('client_id', $clientId)->orderBy('id')->value('id'),
                        'reference' => 'K-TEST-'.$code.'-'.$numero, 'objet' => self::OBJETS[$code], 'statut' => 'actif', 'date_debut' => now()->subMonths(2)->startOfMonth()->toDateString(),
                        'periodicite' => 'mensuel', 'montant_ht_previsionnel' => number_format(150000 * $numero, 2, '.', ''), 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $i++;
        }

        return $n;
    }

    /** @param array<string,int> $societes */
    private function exemples(array $societes, int $complet): void
    {
        // Aegis : deux abonnés de télésurveillance avec contacts d'urgence et mot de passe verbal
        $aegis = $societes['AEGIS24'];
        foreach ([1, 2] as $k) {
            $site = DB::table('sites_clients')->where('societe_id', $aegis)->where('code', 'TEST-AEGIS24-'.$k.'-S1')->value('id');
            if ($site === null || DB::table('abonnes_alarme_035')->where('site_client_id', $site)->exists()) {
                continue;
            }
            $abonne = DB::table('abonnes_alarme_035')->insertGetId(['societe_id' => $aegis, 'site_client_id' => $site, 'numero_abonne' => 'TEST-AB-00'.$k, 'statut' => 'actif',
                'transmetteur_reference' => 'GSM-TEST-'.$k, 'consignes_operateur' => 'Abonné de test.', 'mot_de_passe_chiffre' => Crypt::encryptString(self::MOT_DE_PASSE_VERBAL), 'created_at' => now(), 'updated_at' => now()]);
            foreach ([1 => ['Contact urgence 1', 'responsable'], 2 => ['Contact urgence 2', 'gardien']] as $ordre => [$nom, $lien]) {
                DB::table('contacts_urgence_035')->insert(['societe_id' => $aegis, 'abonne_id' => $abonne, 'ordre' => $ordre, 'nom' => $nom, 'lien' => $lien, 'telephone' => '+261 34 00 000 0'.$ordre, 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Sentinel : deux agents et un véhicule d'intervention
        $sentinel = $societes['SENTINEL'];
        foreach ([1, 2] as $k) {
            if (! DB::table('agents_030')->where('societe_id', $sentinel)->where('matricule', 'TEST-AG-'.$k)->exists()) {
                DB::table('agents_030')->insert(['societe_id' => $sentinel, 'matricule' => 'TEST-AG-'.$k, 'nom' => 'Agent'.$k, 'prenom' => 'Test', 'statut' => 'actif', 'date_entree' => now()->subYear()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        if (! DB::table('vehicules_033')->where('societe_id', $sentinel)->where('immatriculation', '0000 TEST')->exists()) {
            DB::table('vehicules_033')->insert(['societe_id' => $sentinel, 'immatriculation' => '0000 TEST', 'libelle' => 'Pick-up d’intervention (test)', 'type' => 'intervention', 'statut' => 'actif', 'kilometrage' => 12000,
                'assurance_jusqu_au' => now()->addYear()->toDateString(), 'visite_technique_jusqu_au' => now()->addYear()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
        // Mandat d'intervention Sentinel → Aegis (nécessaire à la demande d'intervention entre sociétés)
        if (! DB::table('mandats_service_024')->where('societe_prestataire_id', $sentinel)->where('societe_cliente_id', $aegis)->where('service', 'intervention')->where('actif', 1)->exists()) {
            DB::table('mandats_service_024')->insert(['societe_prestataire_id' => $sentinel, 'societe_cliente_id' => $aegis, 'service' => 'intervention', 'actif' => 1, 'created_by' => $complet, 'created_at' => now(), 'updated_at' => now()]);
            if (MandatsService024::installe()) {
                app(MandatsService024::class)->synchroniser(null);
            }
        }
    }
}
```

### FILE: app/Console/Commands/DonneesTest038.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DonneesTest038 as Service;
use Illuminate\Console\Command;

final class DonneesTest038 extends Command
{
    protected $signature = 'fortitude:donnees-test {--sans-exemples : Ne pas créer les exemples (abonnés Aegis, agents et véhicule Sentinel, mandat d\'intervention)} {--desactiver : Désactiver les comptes de test au lieu d\'en créer}';
    protected $description = 'Crée (ou met à jour) des comptes de test pour chaque rôle, des agences et des clients de test. Refuse de s\'exécuter en production.';

    public function handle(Service $service): int
    {
        if (app()->isProduction()) {
            $this->error('Refusé : cette commande crée des comptes à mot de passe connu et ne doit jamais s\'exécuter en production.');

            return self::FAILURE;
        }
        if ($this->option('desactiver')) {
            $this->info($service->desactiver().' compte(s) de test désactivé(s).');

            return self::SUCCESS;
        }
        $r = $service->installer(! $this->option('sans-exemples'));
        $this->info('Données de test prêtes : '.$r['societes'].' sociétés, '.count($r['comptes']).' comptes, '.$r['clients'].' nouveau(x) client(s) de test.');
        $this->table(['Identifiant (e-mail)', 'Nom', 'Profil'], array_map(static fn ($c) => [$c['email'], $c['nom'], $c['profil']], $r['comptes']));
        $this->line('Mot de passe commun de tous les comptes : '.Service::MOT_DE_PASSE);
        $this->line('Mot de passe verbal des abonnés de télésurveillance de test : '.Service::MOT_DE_PASSE_VERBAL);
        $this->newLine();
        $this->comment('Les rôles direction, comptable, juridique et les accès groupe exigent la double authentification. Pour les essayer sans elle, en local uniquement,');
        $this->comment('ajoutez FORTITUDE_TEST_SANS_MFA=true dans le fichier .env (APP_ENV=local), puis : php artisan config:clear');

        return self::SUCCESS;
    }
}
```

### FILE: tests/Feature/DemandesAchat038FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\DemandesAchat038;
use App\Services\DemandeursAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class DemandesAchat038FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private DemandesAchat038 $achats;
    private DemandeursAchat038 $demandeurs;
    private ParametresAchats038 $parametres;
    private User $coursier;
    private User $autreCoursier;
    private User $lecteur;
    private int $agence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('038');
        $this->achats = app(DemandesAchat038::class);
        $this->demandeurs = app(DemandeursAchat038::class);
        $this->parametres = app(ParametresAchats038::class);
        $this->agence = (int) DB::table('agences')->insertGetId(['societe_id' => $this->a, 'code' => 'TANA', 'nom' => 'Agence Antananarivo', 'actif' => 1]);
        $this->coursier = $this->membre('lecteur', $this->a);
        $this->autreCoursier = $this->membre('lecteur', $this->a);
        $this->lecteur = $this->membre('lecteur', $this->a);
        $this->connecter($this->direction, $this->a);
        $this->demandeurs->ajouter($this->direction, $this->coursier->id, $this->agence);
        $this->demandeurs->ajouter($this->direction, $this->autreCoursier->id, null);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function demande(?User $acteur = null, array $sur = []): int
    {
        $acteur ??= $this->coursier;
        $this->connecter($acteur, $this->a);

        return $this->achats->creer($acteur, $sur + ['objet' => 'Cartouches d’encre pour l’agence', 'montant_estime' => '120000', 'categorie' => 'fournitures']);
    }

    private function approuvee(array $sur = [], ?string $montantAutorise = null): int
    {
        $id = $this->demande(null, $sur);
        $this->connecter($this->direction, $this->a);
        $this->achats->approuver($this->direction, $id, $montantAutorise);

        return $id;
    }

    private function statut(int $id): string
    {
        return (string) DB::table('demandes_achat_038')->where('id', $id)->value('statut');
    }

    // ---------------------------------------------------------------- droits et demandeurs

    public function test_matrice_des_droits(): void
    {
        // demander, voirTout, valider, verifier, gerer, limite
        $attendu = ['coursier' => [$this->coursier, true, false, false, false, false, true], 'direction' => [$this->direction, true, true, true, true, true, false],
            'comptable' => [$this->comptable, true, true, false, true, false, false], 'stock' => [$this->stock, true, false, false, false, false, false],
            'lecteur non demandeur' => [$this->lecteur, false, false, false, false, false, false], 'groupe lecture' => [$this->lecteurGroupe, false, true, false, false, false, false],
            'groupe complet' => [$this->admin, false, true, true, true, true, false]];
        foreach ($attendu as $nom => [$u, $dem, $tout, $val, $ver, $ger, $lim]) {
            $this->connecter($u, $this->a);
            self::assertSame([$dem, $tout, $val, $ver, $ger, $lim], [AccesAchats038::demander($u), AccesAchats038::voirTout($u), AccesAchats038::valider($u), AccesAchats038::verifier($u),
                AccesAchats038::gerer($u), AccesAchats038::demandeurLimite($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesAchats038::voir($this->directionB));
        self::assertFalse(AccesAchats038::voir(null));
    }

    public function test_gestion_des_demandeurs(): void
    {
        $this->connecter($this->direction, $this->a);
        $eligibles = $this->demandeurs->eligibles($this->direction)->pluck('id')->map(fn ($i) => (int) $i)->all();
        self::assertContains((int) $this->lecteur->id, $eligibles);
        self::assertNotContains((int) $this->coursier->id, $eligibles, 'déjà demandeur');
        self::assertNotContains((int) $this->stock->id, $eligibles, 'rôle de gestion');
        self::assertNotContains((int) $this->admin->id, $eligibles, 'accès groupe');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->stock->id, null), 'user_id', 'rôle de gestion');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->direction->id, null), 'user_id', 'direction');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->coursier->id, null), 'user_id', 'déjà demandeur');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, 999999999, null), 'user_id', 'compte inconnu');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->lecteur->id, 999999999), 'agence_id', 'agence inconnue');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->directionB->id, null), 'user_id', 'compte d’une autre société');
        $id = $this->demandeurs->ajouter($this->direction, $this->lecteur->id, $this->agence);
        $this->connecter($this->lecteur, $this->a);
        self::assertTrue(AccesAchats038::demandeurLimite($this->lecteur));
        $this->connecter($this->direction, $this->a);
        $this->demandeurs->changer($this->direction, $id, false, $this->agence);
        $this->connecter($this->lecteur, $this->a);
        self::assertFalse(AccesAchats038::demandeurLimite($this->lecteur));
        self::assertFalse(AccesAchats038::demander($this->lecteur));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'demandeurs_achat_038')->where('row_id', $id)->count());
        foreach ([$this->comptable, $this->stock, $this->coursier] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->demandeurs->ajouter($intrus, $this->lecteur->id, null);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    // ---------------------------------------------------------------- création

    public function test_creation_numero_agence_et_validations(): void
    {
        $id = $this->demande();
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['demandee', sprintf('DA-%d-%05d', now()->year, $id), $this->agence, $this->a, 0], [$d->statut, $d->numero, (int) $d->agence_id, (int) $d->societe_id, (int) $d->auto_approuvee]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'demandes_achat_038')->where('row_id', $id)->where('action', 'create')->count());
        $c = fn (array $sur) => fn () => $this->achats->creer($this->coursier, $sur + ['objet' => 'Papier A4', 'montant_estime' => '50000']);
        $this->connecter($this->coursier, $this->a);
        $this->refus($c(['objet' => 'ab']), 'objet', 'objet trop court');
        $this->refus($c(['objet' => str_repeat('a', 201)]), 'objet', 'objet trop long');
        foreach (['0', '-5', 'abc', '', '10000000000', '12,345'] as $mauvais) {
            $this->refus($c(['montant_estime' => $mauvais]), 'montant_estime', 'montant '.$mauvais);
        }
        $this->refus($c(['categorie' => 'luxe']), 'categorie', 'catégorie inconnue');
        $this->refus($c(['urgence' => 'immediate']), 'urgence', 'urgence inconnue');
        $this->refus($c(['agence_id' => 999999999]), 'agence_id', 'agence inconnue');
        $this->refus($c(['justification' => str_repeat('a', 501)]), 'justification', 'justification trop longue');
        $ok = $this->achats->creer($this->coursier, ['objet' => 'Carburant moto', 'montant_estime' => '35 000,50', 'urgence' => 'urgente', 'categorie' => 'carburant', 'fournisseur' => 'Jovenna']);
        self::assertSame('35000.50', (string) DB::table('demandes_achat_038')->where('id', $ok)->value('montant_estime'));
    }

    public function test_seuls_les_demandeurs_et_les_roles_de_gestion_peuvent_demander(): void
    {
        $this->connecter($this->lecteur, $this->a);
        foreach ([$this->lecteur, $this->lecteurGroupe, $this->admin] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->achats->creer($intrus, ['objet' => 'Tentative', 'montant_estime' => '1000']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        foreach ([$this->stock, $this->comptable, $this->direction] as $ok) {
            self::assertGreaterThan(0, $this->demande($ok, ['objet' => 'Achat de '.$ok->nom]));
        }
    }

    // ---------------------------------------------------------------- décision

    public function test_approbation_montant_autorise_et_refus(): void
    {
        $id = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, '999999'), 'montant_autorise', 'plus que demandé');
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, '0'), 'montant_autorise', 'montant nul');
        $this->achats->approuver($this->direction, $id, '100000');
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['approuvee', '100000.00', $this->direction->id, now()->addDays(14)->toDateString()], [$d->statut, (string) $d->montant_autorise, (int) $d->decide_par, (string) $d->valide_jusqu_au]);
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, null), 'statut', 'déjà traitée');
        $this->refus(fn () => $this->achats->refuser($this->direction, $id, 'Trop tard'), 'statut', 'refus après approbation');

        $sans = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->achats->approuver($this->direction, $sans, '');
        self::assertSame('120000.00', (string) DB::table('demandes_achat_038')->where('id', $sans)->value('montant_autorise'), 'sans montant : le montant demandé');

        $refus = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->refuser($this->direction, $refus, ' '), 'motif_decision', 'motif obligatoire');
        $this->achats->refuser($this->direction, $refus, 'Budget épuisé ce mois-ci');
        $r = DB::table('demandes_achat_038')->find($refus);
        self::assertSame(['refusee', 'Budget épuisé ce mois-ci'], [$r->statut, $r->motif_decision]);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'demandes_achat_038')->where('row_id', $refus)->count());
    }

    public function test_seule_la_direction_decide(): void
    {
        $id = $this->demande();
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->achats->approuver($intrus, $id, null), fn () => $this->achats->refuser($intrus, $id, 'Motif valide')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $this->connecter($this->admin, $this->a);
        $this->achats->approuver($this->admin, $id, null);
        self::assertSame('approuvee', $this->statut($id));
    }

    public function test_approbation_automatique_sous_le_seuil(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, 'abc', 14), 'seuil_approbation_auto', 'seuil invalide');
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, '1000', 0), 'validite_jours', 'validité nulle');
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, '1000', 61), 'validite_jours', 'validité excessive');
        $this->connecter($this->comptable, $this->a);
        try {
            $this->parametres->enregistrer($this->comptable, '1000', 14);
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->connecter($this->direction, $this->a);
        $this->parametres->enregistrer($this->direction, '50 000', 7);
        self::assertSame(['50000.00', 7], [$this->parametres->lire($this->a)['seuil_approbation_auto'], $this->parametres->lire($this->a)['validite_jours']]);

        $petit = $this->demande(null, ['montant_estime' => '40000']);
        $d = DB::table('demandes_achat_038')->find($petit);
        self::assertSame(['approuvee', 1, '40000.00', null, now()->addDays(7)->toDateString()], [$d->statut, (int) $d->auto_approuvee, (string) $d->montant_autorise, $d->decide_par, (string) $d->valide_jusqu_au]);
        self::assertSame('approuvee', $this->statut($this->demande(null, ['montant_estime' => '50000'])), 'le seuil est inclusif');
        self::assertSame('demandee', $this->statut($this->demande(null, ['montant_estime' => '50000.01'])));
        $this->connecter($this->direction, $this->a);
        $this->parametres->enregistrer($this->direction, '0', 14);
        self::assertSame('demandee', $this->statut($this->demande(null, ['montant_estime' => '1000'])), 'seuil 0 : jamais automatique');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'parametres_achats_038')->count());
    }

    public function test_annulation(): void
    {
        $mienne = $this->demande();
        $autre = $this->demande($this->autreCoursier);
        $this->connecter($this->coursier, $this->a);
        try {
            $this->achats->annuler($this->coursier, $autre);
            self::fail('403 attendu : demande d’un autre');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->achats->annuler($this->coursier, $mienne);
        self::assertSame('annulee', $this->statut($mienne));
        $this->refus(fn () => $this->achats->annuler($this->coursier, $mienne), 'statut', 'déjà annulée');

        $approuvee = $this->approuvee();
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->annuler($this->coursier, $approuvee), 'statut', 'le demandeur ne retire pas une autorisation');
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->annuler($this->direction, $approuvee, ''), 'motif_decision', 'motif obligatoire pour la direction');
        $this->achats->annuler($this->direction, $approuvee, 'Besoin couvert par le stock central');
        self::assertSame('annulee', $this->statut($approuvee));
    }

    // ---------------------------------------------------------------- achat et justificatif

    public function test_declaration_d_achat_et_depassement(): void
    {
        $id = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '0', 'reference_piece' => 'FAC-1']), 'montant_reel', 'montant nul');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'ab']), 'reference_piece', 'pièce obligatoire');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1', 'achat_le' => now()->addDay()->toDateString()]), 'achat_le', 'achat futur');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1', 'achat_le' => now()->subDays(3)->toDateString()]), 'achat_le', 'avant l’autorisation');
        $this->connecter($this->autreCoursier, $this->a);
        try {
            $this->achats->acheter($this->autreCoursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1']);
            self::fail('403 attendu : demande d’un autre');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90 000', 'reference_piece' => 'FAC-2026-77']);
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['achetee', '90000.00', 'FAC-2026-77', 0, now()->toDateString()], [$d->statut, (string) $d->montant_reel, $d->reference_piece, (int) $d->depassement, (string) $d->achat_le]);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-2']), 'statut', 'déjà acheté');

        $depasse = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $depasse, ['montant_reel' => '100000.01', 'reference_piece' => 'sans reçu : marché informel']);
        self::assertSame(1, (int) DB::table('demandes_achat_038')->where('id', $depasse)->value('depassement'));
        $nonApprouvee = $this->demande();
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $nonApprouvee, ['montant_reel' => '1000', 'reference_piece' => 'FAC-3']), 'statut', 'non approuvée');
    }

    public function test_une_autorisation_expiree_ne_permet_plus_d_acheter(): void
    {
        $id = $this->approuvee();
        DB::table('demandes_achat_038')->where('id', $id)->update(['valide_jusqu_au' => now()->subDay()->toDateString()]);
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '1000', 'reference_piece' => 'FAC-9']), 'statut', 'autorisation expirée');
        self::assertSame('approuvee', $this->statut($id));
        self::assertSame(0, $this->achats->resume($this->coursier)['a_acheter'], 'une autorisation expirée n’est plus « à acheter »');
    }

    public function test_verification_du_justificatif(): void
    {
        $normal = $this->approuvee([], '100000');
        $depasse = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $normal, ['montant_reel' => '95000', 'reference_piece' => 'FAC-A']);
        $this->achats->acheter($this->coursier, $depasse, ['montant_reel' => '130000', 'reference_piece' => 'FAC-B']);
        foreach ([$this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->achats->verifier($intrus, $normal);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->achats->verifier($this->comptable, $depasse), 'statut', 'dépassement : direction seulement');
        $this->achats->verifier($this->comptable, $normal);
        self::assertSame('verifiee', $this->statut($normal));
        $this->refus(fn () => $this->achats->verifier($this->comptable, $normal), 'statut', 'déjà vérifié');
        $this->connecter($this->direction, $this->a);
        $this->achats->verifier($this->direction, $depasse);
        self::assertSame($this->direction->id, (int) DB::table('demandes_achat_038')->where('id', $depasse)->value('verifie_par'));
        $encours = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->verifier($this->direction, $encours), 'statut', 'pas encore acheté');
    }

    // ---------------------------------------------------------------- visibilité

    public function test_visibilite_des_demandes_et_resume(): void
    {
        $this->demande($this->coursier);
        $this->demande($this->autreCoursier);
        $this->demande($this->stock);
        $this->connecter($this->coursier, $this->a);
        self::assertSame(1, $this->achats->liste($this->coursier)->count());
        $this->connecter($this->stock, $this->a);
        self::assertSame(1, $this->achats->liste($this->stock)->count());
        foreach ([$this->direction, $this->comptable, $this->lecteurGroupe, $this->admin] as $u) {
            $this->connecter($u, $this->a);
            self::assertSame(3, $this->achats->liste($u)->count());
        }
        $this->connecter($this->direction, $this->a);
        self::assertSame(3, $this->achats->resume($this->direction)['a_valider']);
        $this->connecter($this->coursier, $this->a);
        self::assertSame(1, $this->achats->resume($this->coursier)['a_valider']);
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->achats->liste($this->directionB)->count(), 'isolation entre sociétés');
        $id = DB::table('demandes_achat_038')->where('demandeur_id', $this->coursier->id)->value('id');
        try {
            $this->achats->approuver($this->directionB, (int) $id, null);
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function test_la_base_garde_la_coherence(): void
    {
        $id = $this->demande();
        foreach ([['statut' => 'approuvee'], ['montant_autorise' => '999999.00'], ['statut' => 'refusee'], ['statut' => 'achetee', 'montant_autorise' => '1000.00', 'decide_le' => now(), 'valide_jusqu_au' => now()->toDateString(), 'decide_par' => $this->direction->id],
            ['montant_estime' => '0'], ['statut' => 'verifiee']] as $incoherent) {
            try {
                DB::table('demandes_achat_038')->where('id', $id)->update($incoherent);
                self::fail('contrainte attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- écrans et confinement

    public function test_le_demandeur_est_confine_aux_achats(): void
    {
        $this->http($this->coursier, $this->a)->get('/achats')->assertOk()->assertSee('Nouvelle demande');
        $this->http($this->coursier, $this->a)->get('/achats/nouvelle')->assertOk();
        foreach (['/', '/clients', '/operations/garde', '/rh', '/groupe/gouvernance', '/commercial/apporteurs', '/operations/alarmes'] as $url) {
            $this->http($this->coursier, $this->a)->get($url)->assertRedirect(route('achats.index'));
        }
        $this->http($this->coursier, $this->a)->getJson('/clients')->assertForbidden();
        $this->http($this->coursier, $this->a)->get('/achats/reglages')->assertForbidden();
        $page = $this->http($this->coursier, $this->a)->get('/achats')->assertOk();
        $page->assertDontSee('Gouvernance groupe')->assertDontSee('Dossiers du personnel')->assertDontSee('Réglages');
        $this->http($this->coursier, $this->a)->get('/compte/mot-de-passe')->assertOk();

        $this->connecter($this->direction, $this->a);
        $this->demandeurs->changer($this->direction, (int) DB::table('demandeurs_achat_038')->where('user_id', $this->coursier->id)->value('id'), false, null);
        $this->http($this->coursier, $this->a)->get('/')->assertOk();
        $this->http($this->direction, $this->a)->get('/')->assertOk()->assertSee('Demandes d’achat');
        $this->http($this->lecteur, $this->a)->get('/')->assertOk()->assertDontSee('Demandes d’achat');
    }

    public function test_parcours_complet_par_formulaires(): void
    {
        $this->http($this->lecteur, $this->a)->post('/achats', ['objet' => 'Tentative', 'montant_estime' => '1000'])->assertForbidden();
        $this->http($this->coursier, $this->a)->post('/achats', ['objet' => '', 'montant_estime' => '1000'])->assertSessionHasErrors('objet');
        $this->http($this->coursier, $this->a)->post('/achats', ['objet' => 'Pneu moto de livraison', 'montant_estime' => '85000', 'urgence' => 'urgente', 'categorie' => 'entretien'])->assertRedirect(route('achats.index'));
        $id = (int) DB::table('demandes_achat_038')->value('id');
        $this->http($this->coursier, $this->a)->get('/achats')->assertSee('Pneu moto de livraison')->assertSee('URGENT')->assertSee('Annuler ma demande');
        $this->http($this->direction, $this->a)->get('/achats')->assertSee('À valider')->assertSee('Approuver')->assertSee('Refuser');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/approuver", [])->assertForbidden();
        $this->http($this->direction, $this->a)->post("/achats/{$id}/refuser", ['motif_decision' => ''])->assertSessionHasErrors('motif_decision');
        $this->http($this->direction, $this->a)->post("/achats/{$id}/approuver", ['montant_autorise' => '80000'])->assertRedirect(route('achats.index'));
        $this->http($this->coursier, $this->a)->get('/achats')->assertSee('Approuvée : achat autorisé')->assertSee('J’ai acheté')->assertSee('80 000 MGA');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/acheter", ['montant_reel' => '78000', 'reference_piece' => ''])->assertSessionHasErrors('reference_piece');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/acheter", ['montant_reel' => '78000', 'reference_piece' => 'REC-2026-15'])->assertRedirect(route('achats.index'));
        $this->http($this->stock, $this->a)->post("/achats/{$id}/verifier")->assertForbidden();
        $this->http($this->comptable, $this->a)->get('/achats')->assertSee('Justificatif vérifié')->assertSee('Justificatifs à vérifier');
        $this->http($this->comptable, $this->a)->post("/achats/{$id}/verifier")->assertRedirect(route('achats.index'));
        self::assertSame('verifiee', $this->statut($id));
        $this->http($this->direction, $this->a)->get('/achats')->assertSee('Dépenses du mois')->assertSee('78 000 MGA');
    }

    public function test_reglages_http(): void
    {
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->http($intrus, $this->a)->get('/achats/reglages')->assertForbidden();
        }
        $this->http($this->direction, $this->a)->get('/achats/reglages')->assertOk()->assertSee('Approbation automatique')->assertSee($this->lecteur->nom);
        $this->http($this->direction, $this->a)->post('/achats/reglages/parametres', ['seuil_approbation_auto' => '30000', 'validite_jours' => '10'])->assertRedirect(route('achats.reglages'));
        self::assertSame('30000.00', $this->parametres->lire($this->a)['seuil_approbation_auto']);
        $this->http($this->direction, $this->a)->post('/achats/reglages/parametres', ['seuil_approbation_auto' => 'x', 'validite_jours' => '10'])->assertSessionHasErrors('seuil_approbation_auto');
        $this->http($this->direction, $this->a)->post('/achats/reglages/demandeurs', ['user_id' => $this->lecteur->id, 'agence_id' => $this->agence])->assertRedirect(route('achats.reglages'));
        $id = (int) DB::table('demandeurs_achat_038')->where('user_id', $this->lecteur->id)->value('id');
        $this->http($this->direction, $this->a)->post("/achats/reglages/demandeurs/{$id}", ['actif' => '0', 'agence_id' => ''])->assertRedirect(route('achats.reglages'));
        self::assertSame(0, (int) DB::table('demandeurs_achat_038')->where('id', $id)->value('actif'));
        $this->http($this->direction, $this->a)->post('/achats/reglages/demandeurs', ['user_id' => $this->stock->id])->assertSessionHasErrors('user_id');
    }
}
```

### FILE: tests/Feature/DonneesTest038FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\DonneesTest038;
use App\Support\AccesMfa;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class DonneesTest038FeatureTest extends TestCase
{
    private bool $transactionOuverte = false;
    private DonneesTest038 $donnees;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || ($config['database'] ?? '') !== 'fortitude_test' || ($config['username'] ?? '') !== 'fortitude_test_user' || (string) ($config['port'] ?? '') !== '3307') {
            throw new LogicException('ARRÊT : tests 038 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test' || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->donnees = app(DonneesTest038::class);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            CompteurSocietes024::restaurer();
            parent::tearDown();
        }
    }

    private function user(string $local): User
    {
        return User::query()->where('email', $local.'.test@fortitude.test')->firstOrFail();
    }

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->where('code', $code)->value('id');
    }

    /** @return array<string,int> */
    private function compteurs(): array
    {
        $t = static fn (string $table, ?callable $f = null) => (int) ($f ? $f(DB::table($table)) : DB::table($table))->count();

        return ['users' => $t('users', fn ($q) => $q->where('email', 'like', '%@fortitude.test')), 'clients' => $t('clients', fn ($q) => $q->where('code', 'like', 'TEST-%')),
            'sites' => $t('sites_clients', fn ($q) => $q->where('code', 'like', 'TEST-%')), 'contacts' => $t('contacts_clients', fn ($q) => $q->where('nom', 'like', 'Responsable %')),
            'contrats' => $t('contrats_clients', fn ($q) => $q->where('reference', 'like', 'K-TEST-%')), 'roles' => $t('user_societes'), 'demandeurs' => $t('demandeurs_achat_038'),
            'abonnes' => $t('abonnes_alarme_035'), 'contacts_urgence' => $t('contacts_urgence_035'), 'agents' => $t('agents_030'), 'vehicules' => $t('vehicules_033'),
            'mandats' => $t('mandats_service_024'), 'agences' => $t('agences'), 'societes' => $t('societes')];
    }

    public function test_installation_complete(): void
    {
        $r = $this->donnees->installer();
        self::assertSame([6, 12], [$r['societes'], count($r['comptes'])]);
        $societes = DB::table('societes')->whereIn('code', ['NEXORA', 'ARGOS', 'AEGIS24', 'SENTINEL', 'ASTERIA', 'AURION'])->pluck('id', 'code')->all();
        self::assertCount(6, $societes);

        foreach (DonneesTest038::ROLES as $role => $libelle) {
            $u = $this->user($role);
            self::assertSame(['aucun', 1, 0], [$u->acces_groupe, (int) $u->actif, (int) $u->doit_changer_mot_de_passe], $role);
            self::assertTrue(Hash::check(DonneesTest038::MOT_DE_PASSE, (string) $u->password_hash), $role);
            foreach ($societes as $id) {
                self::assertTrue(DB::table('user_societes')->where(['user_id' => $u->id, 'societe_id' => $id, 'role' => $role])->whereNull('mandat_id')->exists(), $role.' dans la société '.$id);
            }
        }
        self::assertSame(['lecture', 'complet'], [$this->user('groupe.lecture')->acces_groupe, $this->user('groupe.complet')->acces_groupe]);
        foreach (['coursier', 'responsable.agence'] as $local) {
            $u = $this->user($local);
            self::assertSame(6, DB::table('demandeurs_achat_038')->where('user_id', $u->id)->where('actif', 1)->whereNotNull('agence_id')->count(), $local);
            self::assertSame(['lecteur'], DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societes['AEGIS24'])->pluck('role')->all(), $local);
        }
        self::assertSame(12, DB::table('agences')->whereIn('societe_id', $societes)->whereIn('code', ['SIEGE', 'TOAMASINA'])->count());

        $c = $this->compteurs();
        self::assertSame([18, 24, 18, 18], [$c['clients'], $c['sites'], $c['contacts'], $c['contrats']]);
        self::assertSame(18, DB::table('clients')->where('code', 'like', 'TEST-%')->where('nom', 'like', '% (TEST)')->count());
        self::assertSame(3, DB::table('clients')->where('societe_id', $societes['AURION'])->where('code', 'like', 'TEST-%')->count());
        self::assertSame(2, DB::table('abonnes_alarme_035')->where('societe_id', $societes['AEGIS24'])->where('numero_abonne', 'like', 'TEST-AB-%')->count());
        self::assertSame(4, DB::table('contacts_urgence_035')->where('societe_id', $societes['AEGIS24'])->count());
        self::assertSame(DonneesTest038::MOT_DE_PASSE_VERBAL, Crypt::decryptString((string) DB::table('abonnes_alarme_035')->where('numero_abonne', 'TEST-AB-001')->value('mot_de_passe_chiffre')));
        self::assertSame([2, 1], [DB::table('agents_030')->where('societe_id', $societes['SENTINEL'])->where('matricule', 'like', 'TEST-AG-%')->count(), DB::table('vehicules_033')->where('societe_id', $societes['SENTINEL'])->where('immatriculation', '0000 TEST')->count()]);
        self::assertTrue(DB::table('mandats_service_024')->where('societe_prestataire_id', $societes['SENTINEL'])->where('societe_cliente_id', $societes['AEGIS24'])->where('service', 'intervention')->where('actif', 1)->exists());
    }

    public function test_installation_idempotente(): void
    {
        $this->donnees->installer();
        $avant = $this->compteurs();
        $r = $this->donnees->installer();
        self::assertSame($avant, $this->compteurs());
        self::assertSame(0, $r['clients'], 'aucun nouveau client à la seconde exécution');
        DB::table('users')->where('email', 'direction.test@fortitude.test')->update(['password_hash' => Hash::make('autre-mot-de-passe-12')]);
        $this->donnees->installer();
        self::assertTrue(Hash::check(DonneesTest038::MOT_DE_PASSE, (string) $this->user('direction')->password_hash), 'le mot de passe de test est rétabli');
    }

    public function test_sans_exemples_et_desactivation(): void
    {
        $avant = $this->compteurs();
        $this->donnees->installer(false);
        $apres = $this->compteurs();
        foreach (['abonnes', 'contacts_urgence', 'agents', 'vehicules', 'mandats'] as $cle) {
            self::assertSame($avant[$cle], $apres[$cle], $cle);
        }
        self::assertSame(12, $apres['users'] - $avant['users']);

        self::assertSame(12, $this->donnees->desactiver());
        self::assertSame(0, DB::table('users')->where('email', 'like', '%@fortitude.test')->where('actif', 1)->count());
        self::assertSame(0, DB::table('demandeurs_achat_038')->where('actif', 1)->count());
        self::assertSame(0, $this->donnees->desactiver(), 'rien à désactiver la seconde fois');
        $this->donnees->installer(false);
        self::assertSame(12, DB::table('users')->where('email', 'like', '%@fortitude.test')->where('actif', 1)->count(), 'la commande réactive les comptes de test');
    }

    public function test_la_commande_refuse_la_production(): void
    {
        $avant = $this->compteurs();
        $this->app->detectEnvironment(static fn () => 'production');
        $this->artisan('fortitude:donnees-test')->expectsOutputToContain('Refusé')->assertFailed();
        $this->artisan('fortitude:donnees-test', ['--desactiver' => true])->assertFailed();
        $this->app->detectEnvironment(static fn () => 'testing');
        self::assertSame($avant, $this->compteurs());
        $this->artisan('fortitude:donnees-test')->expectsOutputToContain('Mot de passe commun de tous les comptes : '.DonneesTest038::MOT_DE_PASSE)->assertSuccessful();
        self::assertSame(12, DB::table('users')->where('email', 'like', '%@fortitude.test')->count() - $avant['users']);
    }

    public function test_exception_mfa_limitee_aux_comptes_de_test_en_local(): void
    {
        $this->donnees->installer(false);
        $reel = User::query()->create(['nom' => 'Vrai directeur', 'email' => 'directeur@entreprise-reelle.mg', 'password_hash' => Hash::make('MotDePasseReel2026x'), 'acces_groupe' => 'aucun', 'actif' => 1]);
        DB::table('user_societes')->insert(['user_id' => $reel->id, 'societe_id' => $this->societe('AEGIS24'), 'role' => 'direction']);
        $test = $this->user('direction');
        $groupe = $this->user('groupe.complet');

        config(['fortitude.test_sans_mfa' => false]);
        self::assertSame([true, true, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'par défaut : double authentification exigée');
        config(['fortitude.test_sans_mfa' => true]);
        self::assertSame([false, false, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'comptes de test dispensés, comptes réels non');
        $this->app->detectEnvironment(static fn () => 'production');
        self::assertSame([true, true, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'jamais en production');
        $this->app->detectEnvironment(static fn () => 'testing');
        $faux = User::query()->create(['nom' => 'Imposteur', 'email' => 'direction.test@fortitude.test.evil.com', 'password_hash' => Hash::make('MotDePasseReel2026x'), 'acces_groupe' => 'complet', 'actif' => 1]);
        self::assertTrue(AccesMfa::requis($faux), 'un domaine qui ressemble au domaine de test n’est pas dispensé');
    }

    public function test_chaque_compte_de_test_arrive_sur_une_page_adaptee(): void
    {
        config(['fortitude.test_sans_mfa' => true]);
        $this->donnees->installer();
        $aegis = $this->societe('AEGIS24');
        $parcours = ['direction' => ['/', '/rh', '/achats', '/operations/alarmes'], 'comptable' => ['/', '/commercial/apporteurs/commissions', '/achats'], 'recouvrement' => ['/'], 'commercial' => ['/', '/commercial/apporteurs'],
            'stock' => ['/', '/operations/garde', '/achats'], 'lecteur' => ['/'], 'juridique' => ['/rh'], 'intervenant' => ['/operations/alarmes', '/achats'],
            'groupe.lecture' => ['/', '/operations/alarmes'], 'groupe.complet' => ['/', '/groupe/utilisateurs', '/achats']];
        foreach ($parcours as $local => $pages) {
            $u = $this->user($local);
            foreach ($pages as $page) {
                $this->actingAs($u)->withSession(['societe_active_id' => $aegis, 'fortitude_mfa_user_id' => $u->id])->get($page)->assertOk();
            }
        }
        foreach (['coursier', 'responsable.agence'] as $local) {
            $u = $this->user($local);
            $s = ['societe_active_id' => $aegis, 'fortitude_mfa_user_id' => $u->id];
            $this->actingAs($u)->withSession($s)->get('/achats')->assertOk()->assertSee('Nouvelle demande');
            $this->actingAs($u)->withSession($s)->get('/')->assertRedirect(route('achats.index'));
        }
    }

    public function test_connexion_reelle_avec_un_compte_de_test(): void
    {
        config(['fortitude.test_sans_mfa' => true]);
        $this->donnees->installer(false);
        $this->post('/connexion', ['email' => 'direction.test@fortitude.test', 'password' => DonneesTest038::MOT_DE_PASSE])->assertRedirect();
        $this->assertAuthenticated();
        $this->post('/deconnexion');
        $this->post('/connexion', ['email' => 'coursier.test@fortitude.test', 'password' => 'mauvais-mot-de-passe-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
```

### FILE: phpunit.fortitude038.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 038 — Demandes d'achat, demandeurs et données de test">
        <file>tests/Feature/DemandesAchat038FeatureTest.php</file>
        <file>tests/Feature/DonneesTest038FeatureTest.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

### FILE: apply_nav_038.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 038 : ajoute au menu le lien « Demandes d'achat » (demandeurs, direction, comptable, accès groupe). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('achats.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "@can('viewAny', \\App\\Models\\TacheOperationnelle::class)";
if (substr_count($contenu, $ancre) < 1) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$bloc = <<<'BLADE'
@if(\App\Support\AccesAchats038::voir(auth()->user()))
    <a href="{{ route('achats.index') }}" @if(request()->routeIs('achats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Demandes d’achat</span></a>
@endif

BLADE;
$position = strpos($contenu, $ancre);
$debutLigne = strrpos(substr($contenu, 0, $position), "\n");
$debutLigne = $debutLigne === false ? 0 : $debutLigne + 1;
$dir = __DIR__.'/.fortitude_backups/nav038_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, substr($contenu, 0, $debutLigne).$bloc.substr($contenu, $debutLigne));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: apply_correctifs_038.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 038 — correctif : limiteurs de débit. Les anciennes routes partageaient un même compteur « throttle » : après une dizaine de
// pages consultées en une minute, des pages sensibles (changement de mot de passe, export, calcul des commissions...) répondaient
// « trop de requêtes ». Chaque limiteur reçoit désormais son propre compteur. Ne modifie que les fichiers présents, idempotent,
// avec sauvegarde dans .fortitude_backups.
$remplacements = [
    'routes/groupe032.php' => [["'throttle:30,1'])", "'throttle:30,1,groupe032'])"], ["'throttle:10,1'])", "'throttle:10,1,mdp032'])"]],
    'routes/gardiennage033.php' => [["'throttle:60,1'])", "'throttle:60,1,garde033'])"], ["->middleware('throttle:10,1')->name('incidents.export')", "->middleware('throttle:10,1,export033')->name('incidents.export')"]],
    'routes/rh034.php' => [["'throttle:60,1'])", "'throttle:60,1,rh034'])"]],
    'routes/alarmes035.php' => [["'throttle:120,1'])", "'throttle:120,1,alarmes035'])"], ["->middleware('throttle:10,1')->name('abonnes.mot-de-passe')", "->middleware('throttle:10,1,mdp035')->name('abonnes.mot-de-passe')"],
        ["->middleware('throttle:20,1')->name('abonnes.mot-de-passe.afficher')", "->middleware('throttle:20,1,mdp035afficher')->name('abonnes.mot-de-passe.afficher')"]],
    'routes/apporteurs036.php' => [["'throttle:60,1'])", "'throttle:60,1,apporteurs036'])"], ["->middleware('throttle:10,1')->name('commissions.calculer')", "->middleware('throttle:10,1,calcul036')->name('commissions.calculer')"]],
    'routes/interventions037.php' => [["'throttle:60,1'])", "'throttle:60,1,interventions037'])"]],
];
$dir = __DIR__.'/.fortitude_backups/correctifs038_'.date('Ymd_His');
$modifies = 0;
foreach ($remplacements as $fichier => $paires) {
    $chemin = __DIR__.'/'.$fichier;
    if (! is_file($chemin)) {
        echo "Ignoré (livraison non appliquée) : $fichier\n";
        continue;
    }
    $contenu = (string) file_get_contents($chemin);
    $nouveau = $contenu;
    foreach ($paires as [$cherche, $remplace]) {
        if (str_contains($nouveau, $remplace)) {
            continue; // déjà corrigé
        }
        if (substr_count($nouveau, $cherche) !== 1) {
            fwrite(STDERR, "Motif introuvable ou ambigu dans $fichier : $cherche (fichier non modifié)\n");
            $nouveau = $contenu;
            break;
        }
        $nouveau = str_replace($cherche, $remplace, $nouveau);
    }
    if ($nouveau !== $contenu) {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
        copy($chemin, $dir.'/'.str_replace('/', '_', $fichier));
        file_put_contents($chemin, $nouveau);
        echo "Corrigé : $fichier\n";
        $modifies++;
    }
}
echo $modifies === 0 ? "Aucune modification nécessaire.\n" : "Terminé ($modifies fichier(s)). Sauvegarde : $dir\n";
```
