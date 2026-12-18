# Livraison 034 — Ressources humaines (Asteria) : dossiers du personnel et congés

Installation : voir GUIDE_034_RESSOURCES_HUMAINES.md.
1. `php apply_patch.php livraison_034_ressources_humaines.md`
2. `php apply_nav_034.php`
3. `php artisan migrate`

### FILE: database/migrations/2026_11_25_034000_create_rh_034.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ressources humaines (Asteria) — dossiers du personnel et congés. Données volontairement minimales : ni salaire, ni pièce
 * d'identité, ni donnée de santé ou de famille. Un congé ne chevauche jamais l'année civile suivante (à scinder).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('salaries_034', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('matricule', 30);
            $t->string('nom', 100);
            $t->string('prenom', 100);
            $t->string('fonction', 150);
            $t->enum('type_contrat', ['cdi', 'cdd', 'essai', 'stage', 'prestataire'])->default('cdi');
            $t->date('date_entree');
            $t->date('date_fin_contrat')->nullable();
            $t->date('date_sortie')->nullable();
            $t->enum('statut', ['actif', 'suspendu', 'sorti'])->default('actif');
            $t->string('telephone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->unsignedInteger('user_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedTinyInteger('conges_annuels_jours')->default(30);
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'matricule'], 'uq_034_matricule');
            $t->unique(['societe_id', 'user_id'], 'uq_034_salarie_user');
            $t->unique(['societe_id', 'agent_id'], 'uq_034_salarie_agent');
            $t->index(['societe_id', 'statut'], 'ix_034_salarie_statut');
            $t->foreign('societe_id', 'fk_034_salarie_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_034_salarie_user')->references('id')->on('users');
            $t->foreign('agent_id', 'fk_034_salarie_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_034_salarie_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE salaries_034 ADD CONSTRAINT chk_034_salarie CHECK ("
            ."(date_sortie IS NULL OR date_sortie >= date_entree) AND (date_fin_contrat IS NULL OR date_fin_contrat >= date_entree)"
            ." AND ((statut = 'sorti' AND date_sortie IS NOT NULL) OR (statut <> 'sorti' AND date_sortie IS NULL))"
            ." AND conges_annuels_jours <= 60)");

        Schema::create('conges_034', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('salarie_id');
            $t->enum('type', ['annuel', 'maladie', 'maternite', 'paternite', 'permission', 'sans_solde', 'autre']);
            $t->date('debut');
            $t->date('fin');
            $t->decimal('jours', 4, 1);
            $t->enum('statut', ['demande', 'approuve', 'refuse', 'annule'])->default('demande');
            $t->string('motif', 300)->nullable();
            $t->unsignedInteger('decide_par')->nullable();
            $t->dateTime('decide_le')->nullable();
            $t->string('motif_decision', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'debut'], 'ix_034_conge_statut');
            $t->index(['salarie_id', 'debut'], 'ix_034_conge_salarie');
            $t->foreign('societe_id', 'fk_034_conge_societe')->references('id')->on('societes');
            $t->foreign('salarie_id', 'fk_034_conge_salarie')->references('id')->on('salaries_034');
            $t->foreign('decide_par', 'fk_034_conge_decide_par')->references('id')->on('users');
            $t->foreign('created_by', 'fk_034_conge_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE conges_034 ADD CONSTRAINT chk_034_conge CHECK ("
            ."fin >= debut AND YEAR(debut) = YEAR(fin) AND jours > 0 AND jours <= 200"
            ." AND (statut NOT IN ('approuve', 'refuse') OR (decide_par IS NOT NULL AND decide_le IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('conges_034');
        Schema::dropIfExists('salaries_034');
    }
};
```

### FILE: app/Support/AccesRh034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits des ressources humaines. Les dossiers du personnel sont des données personnelles : seuls les membres DIRECTS de la
 * société (jamais un accès dérivé d'un mandat de service) et la direction groupe « complet » y accèdent ; un accès groupe
 * « lecture » n'y a pas accès. Voir et tenir les dossiers : direction et juridique (RH). Décider d'un congé : direction.
 */
final class AccesRh034
{
    public static function voir(?User $user): bool
    {
        return self::autorise($user, ['direction', 'juridique']);
    }

    public static function gerer(?User $user): bool
    {
        return self::autorise($user, ['direction', 'juridique']);
    }

    public static function decider(?User $user): bool
    {
        return self::autorise($user, ['direction']);
    }

    /** @param list<string> $roles */
    private static function autorise(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        if ($user->acces_groupe === 'lecture') {
            return false;
        }
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return false; // société active non autorisée : aucun droit, sans exception (ex. affichage du menu)
        }

        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)
            ->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }
}
```

### FILE: app/Support/ValidationDates034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Lecture stricte d'une date AAAA-MM-JJ : jamais d'exception brute, toujours un message de validation. */
final class ValidationDates034
{
    public static function jour(mixed $valeur, string $champ, bool $obligatoire = false): ?CarbonImmutable
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            if ($obligatoire) {
                throw ValidationException::withMessages([$champ => 'Date obligatoire.']);
            }

            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $s);
        } catch (\Throwable) {
            $d = false;
        }
        if (! $d instanceof CarbonImmutable || $d->format('Y-m-d') !== $s || $d->year < 2000 || $d->year > 2100) {
            throw ValidationException::withMessages([$champ => 'Date invalide (format AAAA-MM-JJ).']);
        }

        return $d;
    }
}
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
    public static function requis(User $user): bool
    {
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

### FILE: app/Models/Salarie034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Salarié ou collaborateur d'une société (dossier minimal, sans salaire ni pièce d'identité). Isolé par société. */
final class Salarie034 extends Model
{
    use AppartientASociete;

    protected $table = 'salaries_034';
    protected $fillable = ['matricule', 'nom', 'prenom', 'fonction', 'type_contrat', 'date_entree', 'date_fin_contrat', 'date_sortie', 'statut',
        'telephone', 'email', 'user_id', 'agent_id', 'conges_annuels_jours', 'observations', 'created_by'];
}
```

### FILE: app/Models/Conge034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Demande ou décision de congé d'un salarié. Isolée par société. */
final class Conge034 extends Model
{
    use AppartientASociete;

    protected $table = 'conges_034';
    protected $fillable = ['salarie_id', 'type', 'debut', 'fin', 'jours', 'statut', 'motif', 'decide_par', 'decide_le', 'motif_decision', 'created_by'];
}
```

### FILE: app/Services/SalariesRh034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\Conge034;
use App\Models\Salarie034;
use App\Models\User;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use App\Support\ValidationDates034;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dossiers du personnel d'une société. Données minimales : identité professionnelle, fonction, contrat, dates, coordonnées
 * professionnelles. Aucun salaire, aucune pièce d'identité, aucune donnée de santé ou de famille.
 */
final class SalariesRh034
{
    public const TYPES_CONTRAT = ['cdi' => 'CDI', 'cdd' => 'CDD', 'essai' => 'Période d’essai', 'stage' => 'Stage', 'prestataire' => 'Prestataire'];
    public const STATUTS = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'sorti' => 'Sorti'];
    public const ECHEANCE_PROCHE_JOURS = 30;
    public const CONGES_ANNUELS_DEFAUT = 30;

    /** @param array{statut?: ?string, type_contrat?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Salarie034::query();
        foreach (['statut', 'type_contrat'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($champ, $f[$champ]);
            }
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)->orWhere('matricule', 'like', $terme)->orWhere('fonction', 'like', $terme));
        }

        return $q->orderByRaw("FIELD(statut, 'actif', 'suspendu', 'sorti')")->orderBy('nom')->orderBy('prenom')->orderBy('id');
    }

    /** Contrats à durée limitée (hors CDI) arrivant à échéance sous 30 jours ou déjà échus, pour les salariés non sortis. */
    public function echeances(): Builder
    {
        return Salarie034::query()->where('statut', '!=', 'sorti')->whereNotNull('date_fin_contrat')
            ->where('date_fin_contrat', '<=', now()->addDays(self::ECHEANCE_PROCHE_JOURS)->toDateString())->orderBy('date_fin_contrat')->orderBy('nom');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Salarie034
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);

        return DB::transaction(function () use ($acteur, $societe, $v): Salarie034 {
            $s = Salarie034::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $s->refresh();
            $this->auditer($societe, (int) $s->id, 'create', null, $s->getAttributes());

            return $s;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Salarie034
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): Salarie034 {
            $s = Salarie034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $societe, $s);
            $avant = $s->getAttributes();
            $s->fill($v);
            if ($s->isDirty()) {
                $s->save();
                $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());
            }

            return $s;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut, ?string $dateSortie = null): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut, $dateSortie): void {
            $s = Salarie034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'Le salarié est déjà dans cet état.']);
            }
            $sortie = null;
            if ($statut === 'sorti') {
                $ouverts = Conge034::query()->where('salarie_id', $s->id)->where('fin', '>=', now()->toDateString())->whereIn('statut', ['demande', 'approuve'])->count();
                if ($ouverts > 0) {
                    throw ValidationException::withMessages(['statut' => 'Annulez d’abord les '.$ouverts.' congé(s) demandé(s) ou approuvé(s) à venir ou en cours.']);
                }
                $sortie = ValidationDates034::jour($dateSortie, 'date_sortie')?->format('Y-m-d') ?? now()->toDateString();
                if ($sortie < (string) $s->date_entree) {
                    throw ValidationException::withMessages(['date_sortie' => 'La sortie ne peut pas précéder l’entrée.']);
                }
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => $statut, 'date_sortie' => $sortie])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesRh034::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?Salarie034 $existant): array
    {
        $matricule = trim((string) ($d['matricule'] ?? ''));
        if ($matricule === '' || mb_strlen($matricule) > 30) {
            throw ValidationException::withMessages(['matricule' => 'Matricule obligatoire (30 caractères maximum).']);
        }
        $doublon = Salarie034::query()->where('matricule', $matricule);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['matricule' => 'Ce matricule existe déjà dans la société.']);
        }
        $texte = static function (string $champ, int $max, string $libelle) use ($d): string {
            $v = trim((string) ($d[$champ] ?? ''));
            if ($v === '' || mb_strlen($v) > $max) {
                throw ValidationException::withMessages([$champ => $libelle.' obligatoire ('.$max.' caractères maximum).']);
            }

            return $v;
        };
        $nom = $texte('nom', 100, 'Nom');
        $prenom = $texte('prenom', 100, 'Prénom');
        $fonction = $texte('fonction', 150, 'Fonction');
        $type = (string) ($d['type_contrat'] ?? '');
        if (! array_key_exists($type, self::TYPES_CONTRAT)) {
            throw ValidationException::withMessages(['type_contrat' => 'Type de contrat inconnu.']);
        }
        $entree = ValidationDates034::jour($d['date_entree'] ?? null, 'date_entree', true);
        if ($entree > CarbonImmutable::now()->addYear()) {
            throw ValidationException::withMessages(['date_entree' => 'Entrée trop lointaine (un an maximum).']);
        }
        $fin = ValidationDates034::jour($d['date_fin_contrat'] ?? null, 'date_fin_contrat');
        if ($type === 'cdi' && $fin !== null) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'Un CDI n’a pas de date de fin.']);
        }
        if (in_array($type, ['cdd', 'essai', 'stage'], true) && $fin === null) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'Date de fin obligatoire pour ce type de contrat.']);
        }
        if ($fin !== null && $fin < $entree) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'La fin du contrat ne peut pas précéder l’entrée.']);
        }
        $telephone = trim((string) ($d['telephone'] ?? ''));
        if ($telephone !== '' && ! preg_match('/^[0-9+ ().-]{6,40}$/', $telephone)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide.']);
        }
        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && (mb_strlen($email) > 150 || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw ValidationException::withMessages(['email' => 'Adresse e-mail invalide.']);
        }
        $conges = trim((string) ($d['conges_annuels_jours'] ?? ''));
        $conges = $conges === '' ? ($existant?->conges_annuels_jours ?? self::CONGES_ANNUELS_DEFAUT) : $conges;
        if (! preg_match('/^\d{1,2}$/', (string) $conges) || (int) $conges > 60) {
            throw ValidationException::withMessages(['conges_annuels_jours' => 'Droit annuel : nombre entier de jours entre 0 et 60.']);
        }
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($observations) > 500) {
            throw ValidationException::withMessages(['observations' => 'Observations : 500 caractères maximum.']);
        }

        return ['matricule' => $matricule, 'nom' => $nom, 'prenom' => $prenom, 'fonction' => $fonction, 'type_contrat' => $type,
            'date_entree' => $entree->format('Y-m-d'), 'date_fin_contrat' => $fin?->format('Y-m-d'),
            'telephone' => $telephone === '' ? null : $telephone, 'email' => $email === '' ? null : $email,
            'user_id' => $this->lienUtilisateur($d['user_id'] ?? null, $societe, $existant), 'agent_id' => $this->lienAgent($d['agent_id'] ?? null, $existant),
            'conges_annuels_jours' => (int) $conges, 'observations' => $observations === '' ? null : $observations];
    }

    private function lienUtilisateur(mixed $valeur, int $societe, ?Salarie034 $existant): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            return null;
        }
        $id = (int) $s;
        $membre = DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', $societe)->whereNull('us.mandat_id')
            ->where('u.id', $id)->where('u.actif', 1)->exists();
        if (! $membre) {
            throw ValidationException::withMessages(['user_id' => 'Compte utilisateur introuvable dans cette société.']);
        }
        $pris = Salarie034::query()->where('user_id', $id);
        if ($existant !== null) {
            $pris->where('id', '!=', $existant->id);
        }
        if ($pris->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà lié à un autre salarié.']);
        }

        return $id;
    }

    private function lienAgent(mixed $valeur, ?Salarie034 $existant): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            return null;
        }
        $id = (int) $s;
        if (! Agent030::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['agent_id' => 'Agent de sécurité introuvable dans cette société.']);
        }
        $pris = Salarie034::query()->where('agent_id', $id);
        if ($existant !== null) {
            $pris->where('id', '!=', $existant->id);
        }
        if ($pris->exists()) {
            throw ValidationException::withMessages(['agent_id' => 'Cet agent est déjà lié à un autre salarié.']);
        }

        return $id;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'salaries_034', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/CongesRh034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Conge034;
use App\Models\Salarie034;
use App\Models\User;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use App\Support\ValidationDates034;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Congés. Demander : direction et juridique (RH). Décider (approuver, refuser) : direction. Annuler : RH ou direction.
 * Jours comptés en jours ouvrables (lundi au samedi) ; les jours fériés ne sont pas déduits automatiquement : le nombre de jours
 * peut être réduit à la saisie (par pas d'un demi-jour). Un congé ne chevauche jamais deux années civiles. Aucun détail médical.
 */
final class CongesRh034
{
    public const TYPES = ['annuel' => 'Congé annuel', 'maladie' => 'Maladie', 'maternite' => 'Maternité', 'paternite' => 'Paternité', 'permission' => 'Permission exceptionnelle',
        'sans_solde' => 'Sans solde', 'autre' => 'Autre'];
    public const STATUTS = ['demande' => 'Demandé', 'approuve' => 'Approuvé', 'refuse' => 'Refusé', 'annule' => 'Annulé'];
    public const DUREE_MAX_JOURS = 180;
    public const ANCIENNETE_MAX_JOURS = 90;
    public const HORIZON_MAX_JOURS = 400;

    /** @param array{statut?: ?string, salarie_id?: mixed, annee?: mixed, type?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'conges_034';
        $q = Conge034::query()->join('salaries_034 as s', 's.id', '=', $t.'.salarie_id')
            ->leftJoin('users as u', 'u.id', '=', $t.'.decide_par')
            ->select($t.'.*', 's.matricule', 's.nom as salarie_nom', 's.prenom as salarie_prenom', 'u.nom as decideur_nom');
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['type'])) {
            $q->where($t.'.type', $f['type']);
        }
        if (! empty($f['salarie_id'])) {
            $q->where($t.'.salarie_id', (int) $f['salarie_id']);
        }
        if (! empty($f['annee'])) {
            $q->whereYear($t.'.debut', (int) $f['annee']);
        }

        return $q->orderByRaw("FIELD($t.statut, 'demande', 'approuve', 'refuse', 'annule')")->orderByDesc($t.'.debut')->orderByDesc($t.'.id');
    }

    public function joursOuvrables(CarbonImmutable $debut, CarbonImmutable $fin): int
    {
        $n = 0;
        for ($j = $debut; $j <= $fin; $j = $j->addDay()) {
            if ($j->dayOfWeekIso !== 7) {
                $n++;
            }
        }

        return $n;
    }

    /** Droit annuel de l'année civile, proratisé l'année d'entrée et l'année de sortie (arrondi au demi-jour inférieur). */
    public function droitAnnuel(Salarie034 $s, int $annee): float
    {
        $debutAnnee = CarbonImmutable::create($annee, 1, 1)->startOfDay();
        $finAnnee = CarbonImmutable::create($annee, 12, 31)->startOfDay();
        $entree = CarbonImmutable::parse((string) $s->date_entree)->startOfDay();
        $sortie = $s->date_sortie === null ? null : CarbonImmutable::parse((string) $s->date_sortie)->startOfDay();
        $debut = $entree > $debutAnnee ? $entree : $debutAnnee;
        $fin = ($sortie !== null && $sortie < $finAnnee) ? $sortie : $finAnnee;
        if ($debut > $fin) {
            return 0.0;
        }
        $joursAnnee = $debutAnnee->isLeapYear() ? 366 : 365;
        $jours = (int) $debut->diffInDays($fin) + 1;
        if ($jours >= $joursAnnee) {
            return (float) $s->conges_annuels_jours;
        }

        return floor(((int) $s->conges_annuels_jours) * $jours / $joursAnnee * 2) / 2;
    }

    /** @return array{droit: float, pris: float, en_attente: float, disponible: float} */
    public function solde(Salarie034 $s, int $annee, ?int $exclureId = null): array
    {
        $base = Conge034::query()->where('salarie_id', $s->id)->where('type', 'annuel')->whereYear('debut', $annee);
        if ($exclureId !== null) {
            $base->where('id', '!=', $exclureId);
        }
        $pris = (float) (clone $base)->where('statut', 'approuve')->sum('jours');
        $attente = (float) (clone $base)->where('statut', 'demande')->sum('jours');
        $droit = $this->droitAnnuel($s, $annee);

        return ['droit' => $droit, 'pris' => $pris, 'en_attente' => $attente, 'disponible' => $droit - $pris - $attente];
    }

    /** @param array<string, mixed> $d salarie_id, type, debut, fin, jours?, motif? */
    public function demander(User $acteur, array $d): Conge034
    {
        $this->exigerRh($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): Conge034 {
            $s = Salarie034::query()->whereKey((int) ($d['salarie_id'] ?? 0))->lockForUpdate()->first();
            if ($s === null) {
                throw ValidationException::withMessages(['salarie_id' => 'Salarié introuvable dans cette société.']);
            }
            if ($s->statut !== 'actif') {
                throw ValidationException::withMessages(['salarie_id' => 'Seul un salarié actif peut avoir une demande de congé.']);
            }
            $type = (string) ($d['type'] ?? '');
            if (! array_key_exists($type, self::TYPES)) {
                throw ValidationException::withMessages(['type' => 'Type de congé inconnu.']);
            }
            $debut = ValidationDates034::jour($d['debut'] ?? null, 'debut', true);
            $fin = ValidationDates034::jour($d['fin'] ?? null, 'fin', true);
            $aujourdhui = CarbonImmutable::now()->startOfDay();
            if ($fin < $debut) {
                throw ValidationException::withMessages(['fin' => 'La fin ne peut pas précéder le début.']);
            }
            if ($debut->year !== $fin->year) {
                throw ValidationException::withMessages(['fin' => 'Un congé ne peut pas chevaucher deux années : saisissez deux demandes.']);
            }
            if ($debut < $aujourdhui->subDays(self::ANCIENNETE_MAX_JOURS)) {
                throw ValidationException::withMessages(['debut' => 'Un congé commencé il y a plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se saisit plus.']);
            }
            if ($fin > $aujourdhui->addDays(self::HORIZON_MAX_JOURS)) {
                throw ValidationException::withMessages(['fin' => 'Congé trop lointain ('.self::HORIZON_MAX_JOURS.' jours maximum).']);
            }
            if ((int) $debut->diffInDays($fin) + 1 > self::DUREE_MAX_JOURS) {
                throw ValidationException::withMessages(['fin' => 'Durée maximale : '.self::DUREE_MAX_JOURS.' jours.']);
            }
            if ($debut < CarbonImmutable::parse((string) $s->date_entree)->startOfDay()) {
                throw ValidationException::withMessages(['debut' => 'Le congé ne peut pas précéder l’entrée du salarié.']);
            }
            $ouvrables = $this->joursOuvrables($debut, $fin);
            if ($ouvrables < 1) {
                throw ValidationException::withMessages(['debut' => 'La période ne contient aucun jour ouvrable (dimanches uniquement).']);
            }
            $jours = (float) $ouvrables;
            $saisi = trim((string) ($d['jours'] ?? ''));
            if ($saisi !== '') {
                $valeur = str_replace(',', '.', $saisi);
                if (! preg_match('/^\d{1,3}(\.[05])?$/', $valeur) || (float) $valeur <= 0 || (float) $valeur > $ouvrables) {
                    throw ValidationException::withMessages(['jours' => 'Nombre de jours invalide : entre 0,5 et '.$ouvrables.' (jours ouvrables de la période), par pas de 0,5.']);
                }
                $jours = (float) $valeur;
            }
            $motif = trim((string) ($d['motif'] ?? ''));
            if (mb_strlen($motif) > 300) {
                throw ValidationException::withMessages(['motif' => 'Motif : 300 caractères maximum.']);
            }
            $this->verifierChevauchement((int) $s->id, $debut, $fin, null);
            if ($type === 'annuel') {
                $solde = $this->solde($s, (int) $debut->year);
                if ($jours > $solde['disponible']) {
                    throw ValidationException::withMessages(['jours' => 'Solde insuffisant : '.$this->nombre($solde['disponible']).' jour(s) disponible(s) en '.$debut->year.'.']);
                }
            }
            $c = Conge034::query()->create(['salarie_id' => $s->id, 'type' => $type, 'debut' => $debut->format('Y-m-d'), 'fin' => $fin->format('Y-m-d'), 'jours' => $jours,
                'statut' => 'demande', 'motif' => $motif === '' ? null : $motif, 'created_by' => $acteur->id]);
            $c->refresh();
            $this->auditer($societe, (int) $c->id, 'create', null, $c->getAttributes());

            return $c;
        });
    }

    public function decider(User $acteur, int $id, string $decision, ?string $motif): Conge034
    {
        abort_unless(AccesRh034::decider($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        if (! in_array($decision, ['approuve', 'refuse'], true)) {
            throw ValidationException::withMessages(['decision' => 'Décision inconnue.']);
        }
        $motif = trim((string) $motif);
        if ($decision === 'refuse' && mb_strlen($motif) < 3) {
            throw ValidationException::withMessages(['motif_decision' => 'Le motif du refus est obligatoire (3 caractères minimum).']);
        }
        if (mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_decision' => 'Motif : 300 caractères maximum.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $id, $decision, $motif): Conge034 {
            $c = Conge034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($c->statut !== 'demande') {
                throw ValidationException::withMessages(['statut' => 'Cette demande a déjà été traitée.']);
            }
            $s = Salarie034::query()->whereKey($c->salarie_id)->lockForUpdate()->firstOrFail();
            if ($decision === 'approuve') {
                if ($s->statut !== 'actif') {
                    throw ValidationException::withMessages(['statut' => 'Le salarié n’est plus actif.']);
                }
                $debut = CarbonImmutable::parse((string) $c->debut);
                $fin = CarbonImmutable::parse((string) $c->fin);
                $this->verifierChevauchement((int) $s->id, $debut, $fin, (int) $c->id, true);
                if ($c->type === 'annuel') {
                    $solde = $this->solde($s, (int) $debut->year, (int) $c->id);
                    if ((float) $c->jours > $solde['disponible']) {
                        throw ValidationException::withMessages(['statut' => 'Solde insuffisant : '.$this->nombre($solde['disponible']).' jour(s) disponible(s).']);
                    }
                }
            }
            $avant = $c->getAttributes();
            $c->forceFill(['statut' => $decision, 'decide_par' => $acteur->id, 'decide_le' => now(), 'motif_decision' => $motif === '' ? null : $motif])->save();
            $this->auditer($societe, (int) $c->id, 'update', $avant, $c->getAttributes());

            return $c;
        });
    }

    public function annuler(User $acteur, int $id, ?string $motif): Conge034
    {
        $this->exigerRh($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_annulation' => 'Motif d’annulation obligatoire (3 à 300 caractères).']);
        }

        return DB::transaction(function () use ($societe, $id, $motif): Conge034 {
            $c = Conge034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! in_array($c->statut, ['demande', 'approuve'], true)) {
                throw ValidationException::withMessages(['statut' => 'Seule une demande ou un congé approuvé peut être annulé.']);
            }
            if ($c->statut === 'approuve' && (string) $c->debut <= now()->toDateString()) {
                throw ValidationException::withMessages(['statut' => 'Un congé approuvé déjà commencé ne s’annule plus.']);
            }
            $avant = $c->getAttributes();
            $c->forceFill(['statut' => 'annule', 'motif_decision' => $motif])->save();
            $this->auditer($societe, (int) $c->id, 'update', $avant, $c->getAttributes());

            return $c;
        });
    }

    private function verifierChevauchement(int $salarieId, CarbonImmutable $debut, CarbonImmutable $fin, ?int $exclureId, bool $approuvesSeulement = false): void
    {
        $q = Conge034::query()->where('salarie_id', $salarieId)->whereIn('statut', $approuvesSeulement ? ['approuve'] : ['demande', 'approuve'])
            ->where('debut', '<=', $fin->format('Y-m-d'))->where('fin', '>=', $debut->format('Y-m-d'));
        if ($exclureId !== null) {
            $q->where('id', '!=', $exclureId);
        }
        if ($q->exists()) {
            throw ValidationException::withMessages(['debut' => 'Cette période chevauche un autre congé de ce salarié.']);
        }
    }

    private function exigerRh(User $acteur): void
    {
        abort_unless(AccesRh034::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function nombre(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ' '), '0'), ',') ?: '0';
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'conges_034', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/IndicateursRh034.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Conge034;
use App\Models\Salarie034;
use Carbon\CarbonImmutable;

/** Tableau de bord RH d'une société : effectif, congés du jour, demandes en attente, échéances de contrats. Lecture seule. */
final class IndicateursRh034
{
    /** @return array{effectif:int, par_contrat: array<string,int>, en_conge:int, demandes_attente:int, echeances:int, entrees_mois:int, sorties_mois:int} */
    public function lire(): array
    {
        $aujourdhui = CarbonImmutable::now()->toDateString();
        $debutMois = CarbonImmutable::now()->startOfMonth()->toDateString();
        $finMois = CarbonImmutable::now()->endOfMonth()->toDateString();
        $parContrat = Salarie034::query()->where('statut', 'actif')->selectRaw('type_contrat, COUNT(*) AS n')->groupBy('type_contrat')->pluck('n', 'type_contrat');

        return [
            'effectif' => (int) $parContrat->sum(),
            'par_contrat' => $parContrat->map(static fn ($n): int => (int) $n)->all(),
            'en_conge' => Conge034::query()->where('statut', 'approuve')->where('debut', '<=', $aujourdhui)->where('fin', '>=', $aujourdhui)->distinct()->count('salarie_id'),
            'demandes_attente' => Conge034::query()->where('statut', 'demande')->count(),
            'echeances' => app(SalariesRh034::class)->echeances()->count(),
            'entrees_mois' => Salarie034::query()->whereBetween('date_entree', [$debutMois, $finMois])->count(),
            'sorties_mois' => Salarie034::query()->whereBetween('date_sortie', [$debutMois, $finMois])->count(),
        ];
    }
}
```

### FILE: app/Http/Requests/GestionRh034Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRh034;
use Illuminate\Foundation\Http\FormRequest;

/** Dossiers et demandes de congé : direction et juridique (RH). Le contrôle de fond est fait par les services. */
final class GestionRh034Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRh034::gerer($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
```

### FILE: app/Http/Requests/DecisionRh034Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRh034;
use Illuminate\Foundation\Http\FormRequest;

/** Décision sur un congé : direction uniquement. */
final class DecisionRh034Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRh034::decider($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
```

### FILE: app/Http/Controllers/TableauRh034Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\IndicateursRh034;
use App\Services\SalariesRh034;
use App\Support\AccesRh034;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TableauRh034Controller extends Controller
{
    public function index(Request $request, IndicateursRh034 $indicateurs, SalariesRh034 $salaries): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);

        return view('rh034.tableau', ['t' => $indicateurs->lire(), 'echeances' => $salaries->echeances()->limit(15)->get(), 'aujourdhui' => now()->toDateString(),
            'types' => SalariesRh034::TYPES_CONTRAT, 'peutGerer' => AccesRh034::gerer($request->user())]);
    }
}
```

### FILE: app/Http/Controllers/SalariesRh034Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionRh034Request;
use App\Models\Agent030;
use App\Models\Salarie034;
use App\Services\SalariesRh034;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class SalariesRh034Controller extends Controller
{
    private const CHAMPS = ['matricule', 'nom', 'prenom', 'fonction', 'type_contrat', 'date_entree', 'date_fin_contrat', 'telephone', 'email', 'user_id', 'agent_id',
        'conges_annuels_jours', 'observations'];

    public function index(Request $request, SalariesRh034 $salaries): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(SalariesRh034::STATUTS))], 'type_contrat' => ['nullable', Rule::in(array_keys(SalariesRh034::TYPES_CONTRAT))],
            'q' => ['nullable', 'string', 'max:60']]);

        return view('rh034.salaries', ['salaries' => $salaries->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'statuts' => SalariesRh034::STATUTS,
            'types' => SalariesRh034::TYPES_CONTRAT, 'peutGerer' => AccesRh034::gerer($request->user()), 'aujourdhui' => now()->toDateString(),
            'proche' => now()->addDays(SalariesRh034::ECHEANCE_PROCHE_JOURS)->toDateString()]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesRh034::gerer($request->user()), 403);

        return view('rh034.salarie_formulaire', ['salarie' => null, 'valeurs' => ['date_entree' => now()->toDateString(), 'type_contrat' => 'cdi', 'conges_annuels_jours' => SalariesRh034::CONGES_ANNUELS_DEFAUT],
            'types' => SalariesRh034::TYPES_CONTRAT, 'utilisateurs' => $this->utilisateurs($request), 'agents' => $this->agents()]);
    }

    public function store(GestionRh034Request $request, SalariesRh034 $salaries): RedirectResponse
    {
        $s = $salaries->creer($request->user(), $request->only(self::CHAMPS));

        return redirect()->route('rh.salaries')->with('succes', 'Dossier de '.$s->prenom.' '.$s->nom.' enregistré.');
    }

    public function edit(Request $request, int $salarie): View
    {
        abort_unless(AccesRh034::gerer($request->user()), 403);
        $s = Salarie034::query()->findOrFail($salarie);

        return view('rh034.salarie_formulaire', ['salarie' => $s, 'valeurs' => $s->getAttributes(), 'types' => SalariesRh034::TYPES_CONTRAT,
            'utilisateurs' => $this->utilisateurs($request), 'agents' => $this->agents()]);
    }

    public function update(GestionRh034Request $request, int $salarie, SalariesRh034 $salaries): RedirectResponse
    {
        $salaries->modifier($request->user(), $salarie, $request->only(self::CHAMPS));

        return redirect()->route('rh.salaries')->with('succes', 'Dossier mis à jour.');
    }

    public function statut(GestionRh034Request $request, int $salarie, SalariesRh034 $salaries): RedirectResponse
    {
        $salaries->changerStatut($request->user(), $salarie, (string) $request->input('statut'), $request->input('date_sortie'));

        return redirect()->route('rh.salaries')->with('succes', 'Statut du salarié enregistré.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function utilisateurs(Request $request)
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id($request->user()))
            ->whereNull('us.mandat_id')->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }

    /** @return \Illuminate\Support\Collection<int, Agent030> */
    private function agents()
    {
        return Agent030::query()->where('statut', '!=', 'sorti')->orderBy('nom')->get(['id', 'nom', 'prenom', 'matricule']);
    }
}
```

### FILE: app/Http/Controllers/CongesRh034Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DecisionRh034Request;
use App\Http\Requests\GestionRh034Request;
use App\Models\Salarie034;
use App\Services\CongesRh034;
use App\Support\AccesRh034;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class CongesRh034Controller extends Controller
{
    public function index(Request $request, CongesRh034 $conges): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CongesRh034::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(CongesRh034::TYPES))],
            'salarie_id' => ['nullable', 'integer'], 'annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = (int) ($f['annee'] ?? now()->year);
        $salaries = Salarie034::query()->where('statut', 'actif')->orderBy('nom')->orderBy('prenom')->get();
        $soldes = [];
        foreach ($salaries as $s) {
            $soldes[$s->id] = $conges->solde($s, $annee);
        }

        return view('rh034.conges', ['conges' => $conges->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'salaries' => $salaries, 'soldes' => $soldes, 'annee' => $annee,
            'types' => CongesRh034::TYPES, 'statuts' => CongesRh034::STATUTS, 'peutGerer' => AccesRh034::gerer($request->user()), 'peutDecider' => AccesRh034::decider($request->user()),
            'aujourdhui' => now()->toDateString()]);
    }

    public function store(GestionRh034Request $request, CongesRh034 $conges): RedirectResponse
    {
        $c = $conges->demander($request->user(), $request->only(['salarie_id', 'type', 'debut', 'fin', 'jours', 'motif']));

        return redirect()->route('rh.conges')->with('succes', 'Demande n° '.$c->id.' enregistrée ('.rtrim(rtrim(number_format((float) $c->jours, 1, ',', ''), '0'), ',').' jour(s) ouvrable(s)).');
    }

    public function decision(DecisionRh034Request $request, int $conge, CongesRh034 $conges): RedirectResponse
    {
        $c = $conges->decider($request->user(), $conge, (string) $request->input('decision'), $request->input('motif_decision'));

        return redirect()->route('rh.conges')->with('succes', $c->statut === 'approuve' ? 'Congé approuvé.' : 'Demande refusée.');
    }

    public function annuler(GestionRh034Request $request, int $conge, CongesRh034 $conges): RedirectResponse
    {
        $conges->annuler($request->user(), $conge, $request->input('motif_annulation'));

        return redirect()->route('rh.conges')->with('succes', 'Congé annulé.');
    }
}
```

### FILE: routes/rh034.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\CongesRh034Controller as Conges;
use App\Http\Controllers\SalariesRh034Controller as Salaries;
use App\Http\Controllers\TableauRh034Controller as Tableau;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Rh034ServiceProvider avec le groupe « web ». Droits fins : AccesRh034 (membres directs uniquement, jamais par mandat).
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('rh')->name('rh.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');

        Route::get('/salaries', [Salaries::class, 'index'])->name('salaries');
        Route::get('/salaries/nouveau', [Salaries::class, 'create'])->name('salaries.create');
        Route::post('/salaries', [Salaries::class, 'store'])->name('salaries.store');
        Route::get('/salaries/{salarie}/modifier', [Salaries::class, 'edit'])->whereNumber('salarie')->name('salaries.edit');
        Route::put('/salaries/{salarie}', [Salaries::class, 'update'])->whereNumber('salarie')->name('salaries.update');
        Route::post('/salaries/{salarie}/statut', [Salaries::class, 'statut'])->whereNumber('salarie')->name('salaries.statut');

        Route::get('/conges', [Conges::class, 'index'])->name('conges');
        Route::post('/conges', [Conges::class, 'store'])->name('conges.store');
        Route::post('/conges/{conge}/decision', [Conges::class, 'decision'])->whereNumber('conge')->name('conges.decision');
        Route::post('/conges/{conge}/annuler', [Conges::class, 'annuler'])->whereNumber('conge')->name('conges.annuler');
    });
```

### FILE: app/Providers/Rh034ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Ressources humaines (034) : enregistre les routes du module. */
final class Rh034ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/rh034.php'))) {
            Route::middleware('web')->group(base_path('routes/rh034.php'));
        }
    }
}
```

### FILE: bootstrap/providers.php | MODE: replace
```php
<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
    \App\Providers\Rh034ServiceProvider::class,
];
```

### FILE: resources/views/rh034/tableau.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Ressources humaines')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Ressources humaines</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('rh.salaries') }}">Dossiers du personnel</a> <a class="x28-bouton" href="{{ route('rh.conges') }}">Congés</a></p></div>
    <p class="x28-note">Dossiers minimaux : ni salaire, ni pièce d’identité, ni donnée de santé ou de famille. Accès réservé à la direction et au service RH (rôle juridique) de la société.</p>
    <section class="x28-panel">
        <h2>Effectif</h2>
        <div class="x28-kpis">
            <div><span>Effectif actif</span><strong>{{ $t['effectif'] }}</strong></div>
            @foreach($types as $k => $l)<div><span>{{ $l }}</span><strong>{{ $t['par_contrat'][$k] ?? 0 }}</strong></div>@endforeach
            <div><span>En congé aujourd’hui</span><strong>{{ $t['en_conge'] }}</strong></div>
            <div><span>Demandes de congé en attente</span><strong class="{{ $t['demandes_attente'] > 0 ? 'x30-note-alerte' : '' }}">{{ $t['demandes_attente'] }}</strong><small><a href="{{ route('rh.conges', ['statut' => 'demande']) }}">traiter</a></small></div>
            <div><span>Contrats à échéance (30 jours)</span><strong class="{{ $t['echeances'] > 0 ? 'x30-alerte' : '' }}">{{ $t['echeances'] }}</strong></div>
            <div><span>Entrées ce mois</span><strong>{{ $t['entrees_mois'] }}</strong></div>
            <div><span>Sorties ce mois</span><strong>{{ $t['sorties_mois'] }}</strong></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Contrats arrivant à échéance</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Salarié</th><th>Fonction</th><th>Contrat</th><th>Fin</th></tr></thead>
            <tbody>
            @forelse($echeances as $e)
                <tr><td>{{ $e->matricule }}</td><td>{{ $e->prenom }} {{ $e->nom }}</td><td>{{ $e->fonction }}</td><td>{{ $types[$e->type_contrat] ?? $e->type_contrat }}</td>
                    <td class="{{ (string) $e->date_fin_contrat < $aujourdhui ? 'x30-alerte' : 'x30-note-alerte' }}">{{ \Illuminate\Support\Carbon::parse($e->date_fin_contrat)->format('d/m/Y') }}@if((string) $e->date_fin_contrat < $aujourdhui) (échu)@endif</td></tr>
            @empty
                <tr><td colspan="5">Aucune échéance dans les 30 prochains jours.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: resources/views/rh034/salaries.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Dossiers du personnel')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Dossiers du personnel</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('rh.salaries.create') }}">Nouveau dossier</a>@endif
            <a class="x28-bouton" href="{{ route('rh.conges') }}">Congés</a> <a class="x28-bouton" href="{{ route('rh.index') }}">Ressources humaines</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('rh.salaries') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Contrat<select name="type_contrat"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type_contrat'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Nom, prénom, matricule, fonction"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Salarié</th><th>Fonction</th><th>Contrat</th><th>Entrée</th><th>Fin de contrat</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($salaries as $s)
                <tr>
                    <td>{{ $s->matricule }}</td><td>{{ $s->prenom }} {{ $s->nom }}<br><small>{{ $s->telephone ?? '' }} {{ $s->email ?? '' }}</small></td><td>{{ $s->fonction }}</td>
                    <td>{{ $types[$s->type_contrat] ?? $s->type_contrat }}</td><td>{{ \Illuminate\Support\Carbon::parse($s->date_entree)->format('d/m/Y') }}</td>
                    <td class="{{ $s->date_fin_contrat !== null && $s->statut !== 'sorti' && (string) $s->date_fin_contrat < $aujourdhui ? 'x30-alerte' : ($s->date_fin_contrat !== null && $s->statut !== 'sorti' && (string) $s->date_fin_contrat <= $proche ? 'x30-note-alerte' : '') }}">{{ $s->date_fin_contrat ? \Illuminate\Support\Carbon::parse($s->date_fin_contrat)->format('d/m/Y') : '—' }}</td>
                    <td><span class="x28-statut">{{ $statuts[$s->statut] }}</span>@if($s->date_sortie) <small>({{ \Illuminate\Support\Carbon::parse($s->date_sortie)->format('d/m/Y') }})</small>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('rh.salaries.edit', $s->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('rh.salaries.statut', $s->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $s->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 8 : 7 }}">Aucun dossier.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $salaries->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/rh034/salarie_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $salarie === null ? 'Nouveau dossier' : 'Modifier le dossier')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $salarie === null ? 'Nouveau dossier' : 'Modifier le dossier' }}</h1>
    <p class="x28-note">Ne saisissez ni salaire, ni numéro de pièce d’identité, ni information de santé ou de famille.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $salarie === null ? route('rh.salaries.store') : route('rh.salaries.update', $salarie->id) }}" class="x28-form">@csrf
        @if($salarie !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Matricule<input type="text" name="matricule" maxlength="30" value="{{ $v('matricule') }}" required></label>
            <label>Nom<input type="text" name="nom" maxlength="100" value="{{ $v('nom') }}" required></label>
            <label>Prénom<input type="text" name="prenom" maxlength="100" value="{{ $v('prenom') }}" required></label>
            <label>Fonction<input type="text" name="fonction" maxlength="150" value="{{ $v('fonction') }}" required></label>
            <label>Type de contrat<select name="type_contrat">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type_contrat') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Date d’entrée<input type="date" name="date_entree" value="{{ $v('date_entree') }}" required></label>
            <label>Fin de contrat (CDD, essai, stage)<input type="date" name="date_fin_contrat" value="{{ $v('date_fin_contrat') }}"></label>
            <label>Droit annuel de congés (jours ouvrables)<input type="number" name="conges_annuels_jours" min="0" max="60" value="{{ $v('conges_annuels_jours', 30) }}" required></label>
            <label>Téléphone professionnel<input type="text" name="telephone" maxlength="40" value="{{ $v('telephone') }}"></label>
            <label>E-mail professionnel<input type="email" name="email" maxlength="150" value="{{ $v('email') }}"></label>
            <label>Compte utilisateur lié (facultatif)<select name="user_id"><option value="">—</option>@foreach($utilisateurs as $u)<option value="{{ $u->id }}" @selected((string) $v('user_id') === (string) $u->id)>{{ $u->nom }}</option>@endforeach</select></label>
            <label>Agent de sécurité lié (facultatif)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((string) $v('agent_id') === (string) $a->id)>{{ $a->matricule }} — {{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('rh.salaries') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/rh034/conges.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Congés')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $nb = fn ($x) => rtrim(rtrim(number_format((float) $x, 1, ',', ' '), '0'), ',') ?: '0'; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Congés</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('rh.salaries') }}">Dossiers du personnel</a> <a class="x28-bouton" href="{{ route('rh.index') }}">Ressources humaines</a></p></div>
    <p class="x28-note">Jours comptés en jours ouvrables (lundi au samedi). Les jours fériés ne sont pas déduits automatiquement : réduisez le nombre de jours à la saisie si besoin. Ne saisissez aucun détail médical.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutGerer)
    <section class="x28-panel">
        <details @if($errors->any()) open @endif><summary><strong>Enregistrer une demande de congé</strong></summary>
            <form method="POST" action="{{ route('rh.conges.store') }}" class="x28-bloc">@csrf
                <label>Salarié<select name="salarie_id" required><option value="">—</option>@foreach($salaries as $s)<option value="{{ $s->id }}" @selected((int) old('salarie_id') === (int) $s->id)>{{ $s->prenom }} {{ $s->nom }} — solde {{ $annee }} : {{ $nb($soldes[$s->id]['disponible']) }} j</option>@endforeach</select></label>
                <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type', 'annuel') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Du<input type="date" name="debut" value="{{ old('debut') }}" required></label>
                <label>Au (inclus)<input type="date" name="fin" value="{{ old('fin') }}" required></label>
                <label>Jours (vide = jours ouvrables de la période)<input type="text" name="jours" inputmode="decimal" maxlength="5" value="{{ old('jours') }}"></label>
                <label class="x28-large">Motif (facultatif)<input type="text" name="motif" maxlength="300" value="{{ old('motif') }}"></label>
                <p><button type="submit" class="x28-bouton">Enregistrer la demande</button></p>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('rh.conges') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Salarié<select name="salarie_id"><option value="">Tous</option>@foreach($salaries as $s)<option value="{{ $s->id }}" @selected((int) ($filtres['salarie_id'] ?? 0) === (int) $s->id)>{{ $s->prenom }} {{ $s->nom }}</option>@endforeach</select></label>
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ $filtres['annee'] ?? '' }}" placeholder="{{ $annee }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Salarié</th><th>Type</th><th>Période</th><th>Jours</th><th>État</th><th>Décision</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($conges as $c)
                <tr>
                    <td>{{ $c->id }}</td><td>{{ $c->salarie_prenom }} {{ $c->salarie_nom }}<br><small>{{ $c->matricule }}</small></td><td>{{ $types[$c->type] ?? $c->type }}@if($c->motif)<br><small>{{ $c->motif }}</small>@endif</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($c->debut)->format('d/m/Y') }} → {{ \Illuminate\Support\Carbon::parse($c->fin)->format('d/m/Y') }}</td><td>{{ $nb($c->jours) }}</td>
                    <td><span class="x28-statut">{{ $statuts[$c->statut] }}</span></td>
                    <td>@if($c->decideur_nom){{ $c->decideur_nom }}<br><small>{{ $c->decide_le ? \Illuminate\Support\Carbon::parse($c->decide_le)->format('d/m/Y H:i') : '' }}</small>@endif @if($c->motif_decision)<br><small>{{ $c->motif_decision }}</small>@endif @if(! $c->decideur_nom && ! $c->motif_decision) — @endif</td>
                    @if($peutGerer)
                    <td class="x28-actions">
                        @if($c->statut === 'demande' && $peutDecider)
                        <form method="POST" action="{{ route('rh.conges.decision', $c->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_decision" maxlength="300" placeholder="motif (obligatoire si refus)" aria-label="Motif de la décision">
                            <button type="submit" name="decision" value="approuve">Approuver</button>
                            <button type="submit" name="decision" value="refuse">Refuser</button></form>
                        @endif
                        @if($c->statut === 'demande' || ($c->statut === 'approuve' && (string) $c->debut > $aujourdhui))
                        <form method="POST" action="{{ route('rh.conges.annuler', $c->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_annulation" minlength="3" maxlength="300" placeholder="motif d’annulation" aria-label="Motif d’annulation" required>
                            <button type="submit">Annuler</button></form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 8 : 7 }}">Aucun congé.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $conges->links() }}
    </section>
</main>
@endsection
```

### FILE: tests/Feature/RessourcesHumaines034FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\Conge034;
use App\Models\Salarie034;
use App\Services\AgentsGarde030;
use App\Services\CongesRh034;
use App\Services\IndicateursRh034;
use App\Services\MandatsService024;
use App\Services\SalariesRh034;
use App\Support\AccesMfa;
use App\Support\AccesRh034;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RessourcesHumaines034FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private SalariesRh034 $salaries;
    private CongesRh034 $conges;
    private \App\Models\User $rh;
    private int $an;
    private CarbonImmutable $lundi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('034');
        $this->salaries = app(SalariesRh034::class);
        $this->conges = app(CongesRh034::class);
        $this->rh = $this->membre('juridique', $this->a);
        // Dates de test dans l'année suivante : toujours dans l'horizon de saisie et sans chevauchement d'année civile.
        $this->an = (int) now()->year + 1;
        $premier = CarbonImmutable::create($this->an, 1, 5)->startOfDay();
        $this->lundi = $premier->dayOfWeekIso === 1 ? $premier : $premier->next(CarbonImmutable::MONDAY);
        $this->connecter($this->direction, $this->a);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function salarie(array $sur = [], $acteur = null): Salarie034
    {
        $acteur ??= $this->direction;
        $this->connecter($acteur, $this->a);

        return $this->salaries->creer($acteur, $sur + ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante administrative', 'type_contrat' => 'cdi',
            'date_entree' => now()->subYears(2)->toDateString(), 'conges_annuels_jours' => 30]);
    }

    private function demande(Salarie034 $s, array $sur = [], $acteur = null): Conge034
    {
        $acteur ??= $this->rh;
        $this->connecter($acteur, $this->a);

        return $this->conges->demander($acteur, $sur + ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->addDays(5)->format('Y-m-d')]);
    }

    // ---------------------------------------------------------------- droits

    public function test_matrice_des_droits_et_double_authentification(): void
    {
        $lecteur = $this->membre('lecteur', $this->a);
        $prestataire = $this->membre('juridique', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'juridique');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataire->id)->where('societe_id', $this->a)->where('role', 'juridique')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé créé');
        $attendu = ['direction' => [$this->direction, true, true, true], 'juridique (RH)' => [$this->rh, true, true, false], 'stock' => [$this->stock, false, false, false],
            'comptable' => [$this->comptable, false, false, false], 'lecteur' => [$lecteur, false, false, false], 'groupe lecture' => [$this->lecteurGroupe, false, false, false],
            'groupe complet' => [$this->admin, true, true, true], 'juridique par mandat' => [$prestataire, false, false, false]];
        foreach ($attendu as $nom => [$u, $voir, $gerer, $decider]) {
            $this->connecter($u, $this->a);
            self::assertSame([$voir, $gerer, $decider], [AccesRh034::voir($u), AccesRh034::gerer($u), AccesRh034::decider($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesRh034::voir($this->directionB), 'direction d’une autre société');
        self::assertFalse(AccesRh034::voir(null));
        self::assertTrue(AccesMfa::requis($this->rh), 'le rôle juridique exige désormais la double authentification');
        self::assertFalse(AccesMfa::requis($lecteur));
    }

    public function test_les_services_refusent_les_roles_sans_droit(): void
    {
        $s = $this->salarie();
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->salaries->creer($intrus, ['matricule' => 'X']), fn () => $this->conges->demander($intrus, ['salarie_id' => $s->id]),
                fn () => $this->conges->annuler($intrus, 1, 'motif')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $c = $this->demande($s);
        $this->connecter($this->rh, $this->a);
        try {
            $this->conges->decider($this->rh, $c->id, 'approuve', null);
            self::fail('403 attendu : seule la direction décide');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    // ---------------------------------------------------------------- dossiers

    public function test_creation_du_dossier_et_audit(): void
    {
        $s = $this->salarie(['matricule' => ' S-100 ', 'email' => 'Marie.Rasoa@Exemple.MG', 'telephone' => '+261 34 00 000 00'], $this->rh);
        self::assertSame(['S-100', 'marie.rasoa@exemple.mg', 'actif', $this->a], [$s->matricule, $s->email, $s->statut, (int) $s->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'salaries_034')->where('row_id', $s->id)->where('action', 'create')->count());
    }

    public function test_validations_du_dossier(): void
    {
        $this->salarie();
        $c = fn (array $sur) => fn () => $this->salaries->creer($this->direction, $sur + ['matricule' => 'S-002', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdi',
            'date_entree' => now()->toDateString()]);
        $this->refus($c(['matricule' => 'S-001']), 'matricule', 'doublon');
        $this->refus($c(['matricule' => '']), 'matricule', 'matricule vide');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['fonction' => str_repeat('a', 151)]), 'fonction', 'fonction trop longue');
        $this->refus($c(['type_contrat' => 'cdx']), 'type_contrat', 'type inconnu');
        $this->refus($c(['date_entree' => '']), 'date_entree', 'entrée obligatoire');
        $this->refus($c(['date_entree' => '2026-02-30']), 'date_entree', 'date inexistante');
        $this->refus($c(['date_entree' => now()->addYears(2)->toDateString()]), 'date_entree', 'entrée trop lointaine');
        $this->refus($c(['type_contrat' => 'cdi', 'date_fin_contrat' => now()->addYear()->toDateString()]), 'date_fin_contrat', 'CDI sans fin');
        $this->refus($c(['type_contrat' => 'cdd']), 'date_fin_contrat', 'CDD sans fin');
        $this->refus($c(['type_contrat' => 'cdd', 'date_fin_contrat' => now()->subDay()->toDateString(), 'date_entree' => now()->toDateString()]), 'date_fin_contrat', 'fin avant entrée');
        $this->refus($c(['telephone' => 'abc']), 'telephone', 'téléphone invalide');
        $this->refus($c(['email' => 'pas-un-email']), 'email', 'e-mail invalide');
        $this->refus($c(['conges_annuels_jours' => '61']), 'conges_annuels_jours', 'droit trop élevé');
        $this->refus($c(['user_id' => 999999999]), 'user_id', 'compte inconnu');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        $this->refus($c(['observations' => str_repeat('a', 501)]), 'observations', 'observations trop longues');
    }

    public function test_liens_avec_comptes_et_agents(): void
    {
        $agent = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-34', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $s = $this->salarie(['agent_id' => $agent->id, 'user_id' => $this->stock->id]);
        self::assertSame([$agent->id, $this->stock->id], [(int) $s->agent_id, (int) $s->user_id]);
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-3', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'agent_id' => $agent->id]), 'agent_id', 'agent déjà lié');
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-4', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'user_id' => $this->stock->id]), 'user_id', 'compte déjà lié');
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-5', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'user_id' => $this->directionB->id]), 'user_id', 'compte d’une autre société');
        $maj = $this->salaries->modifier($this->direction, $s->id, ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Responsable RH', 'type_contrat' => 'cdi',
            'date_entree' => (string) $s->date_entree, 'agent_id' => $agent->id, 'user_id' => $this->stock->id, 'conges_annuels_jours' => 30]);
        self::assertSame('Responsable RH', $maj->fonction);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'salaries_034')->where('row_id', $s->id)->where('action', 'update')->count());
    }

    public function test_isolation_entre_societes(): void
    {
        $this->salarie();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Salarie034::query()->count());
        $b = $this->salaries->creer($this->directionB, ['matricule' => 'S-001', 'nom' => 'Autre', 'prenom' => 'Soc', 'fonction' => 'Gardien', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString()]);
        self::assertSame($this->b, (int) $b->societe_id);
        $this->connecter($this->direction, $this->a);
        self::assertSame(1, Salarie034::query()->count());
        $this->refus(fn () => $this->conges->demander($this->direction, ['salarie_id' => $b->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->format('Y-m-d')]), 'salarie_id', 'salarié d’une autre société');
    }

    public function test_sortie_du_salarie(): void
    {
        $s = $this->salarie();
        $c = $this->demande($s);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti'), 'statut', 'congé à venir');
        $this->conges->annuler($this->direction, $c->id, 'Départ de l’entreprise');
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti', now()->subYears(5)->toDateString()), 'date_sortie', 'sortie avant entrée');
        $this->salaries->changerStatut($this->direction, $s->id, 'sorti', now()->toDateString());
        $f = Salarie034::query()->findOrFail($s->id);
        self::assertSame(['sorti', now()->toDateString()], [$f->statut, (string) $f->date_sortie]);
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti'), 'statut', 'déjà sorti');
        $this->refus(fn () => $this->conges->demander($this->direction, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->format('Y-m-d')]), 'salarie_id', 'salarié sorti');
        $this->salaries->changerStatut($this->direction, $s->id, 'actif');
        self::assertNull(Salarie034::query()->findOrFail($s->id)->date_sortie);
    }

    // ---------------------------------------------------------------- congés

    public function test_comptage_des_jours_ouvrables_et_saisie_de_la_duree(): void
    {
        $s = $this->salarie();
        self::assertSame(6, $this->conges->joursOuvrables($this->lundi, $this->lundi->addDays(6)));
        self::assertSame(1, $this->conges->joursOuvrables($this->lundi->addDays(5), $this->lundi->addDays(6)));
        $c = $this->demande($s);
        self::assertSame(['demande', '6.0'], [$c->statut, (string) $c->jours]);

        $c2 = $this->demande($s, ['debut' => $this->lundi->addDays(7)->format('Y-m-d'), 'fin' => $this->lundi->addDays(12)->format('Y-m-d'), 'jours' => '5,5']);
        self::assertSame('5.5', (string) $c2->jours);
        $dim = $this->lundi->addDays(20);
        $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $dim->format('Y-m-d'), 'fin' => $dim->format('Y-m-d')]), 'debut', 'dimanche seul');
        $mardi = $this->lundi->addDays(15);
        foreach (['0', '0,3', '7', 'abc', '-1'] as $mauvais) {
            $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $mardi->format('Y-m-d'), 'fin' => $mardi->addDays(2)->format('Y-m-d'), 'jours' => $mauvais]), 'jours', 'jours '.$mauvais);
        }
    }

    public function test_droit_annuel_au_prorata(): void
    {
        $this->connecter($this->direction, $this->a);
        $s = $this->salarie(['date_entree' => $this->an.'-07-01']);
        self::assertSame(15.0, $this->conges->droitAnnuel($s, $this->an));
        self::assertSame(0.0, $this->conges->droitAnnuel($s, $this->an - 1));
        self::assertSame(30.0, $this->conges->droitAnnuel($s, $this->an + 1));
        $plein = $this->salarie(['matricule' => 'S-PLEIN', 'date_entree' => ($this->an - 3).'-03-10', 'conges_annuels_jours' => 24]);
        self::assertSame(24.0, $this->conges->droitAnnuel($plein, $this->an));
        $this->conges->droitAnnuel($plein, $this->an);
        $this->salaries->changerStatut($this->direction, $plein->id, 'sorti', $this->an.'-06-30');
        $sorti = Salarie034::query()->findOrFail($plein->id);
        self::assertSame(floor(24 * 181 / 365 * 2) / 2, $this->conges->droitAnnuel($sorti, $this->an));
    }

    public function test_solde_et_refus_si_insuffisant(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $this->demande($s, ['jours' => '6']);
        $solde = $this->conges->solde($s, $this->an);
        self::assertSame([10.0, 0.0, 6.0, 4.0], [$solde['droit'], $solde['pris'], $solde['en_attente'], $solde['disponible']]);
        $debut = $this->lundi->addDays(14);
        $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $debut->format('Y-m-d'), 'fin' => $debut->addDays(4)->format('Y-m-d'), 'jours' => '5']), 'jours', 'solde insuffisant');
        $maladie = $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'maladie', 'debut' => $debut->format('Y-m-d'), 'fin' => $debut->addDays(4)->format('Y-m-d')]);
        self::assertSame('maladie', $maladie->type);
        self::assertSame(4.0, $this->conges->solde($s, $this->an)['disponible']);
    }

    public function test_regles_de_la_demande(): void
    {
        $s = $this->salarie();
        $this->demande($s);
        $c = fn (array $sur) => fn () => $this->conges->demander($this->rh, $sur + ['salarie_id' => $s->id, 'type' => 'permission', 'debut' => $this->lundi->addDays(30)->format('Y-m-d'), 'fin' => $this->lundi->addDays(31)->format('Y-m-d')]);
        $this->connecter($this->rh, $this->a);
        $this->refus($c(['type' => 'vacances']), 'type', 'type inconnu');
        $this->refus($c(['debut' => 'demain']), 'debut', 'date invalide');
        $this->refus($c(['fin' => $this->lundi->addDays(29)->format('Y-m-d')]), 'fin', 'fin avant début');
        $this->refus($c(['debut' => ($this->an - 1).'-12-30', 'fin' => $this->an.'-01-02']), 'fin', 'deux années civiles');
        $this->refus($c(['debut' => now()->subDays(120)->format('Y-m-d'), 'fin' => now()->subDays(119)->format('Y-m-d')]), 'debut', 'trop ancien');
        $this->refus($c(['debut' => now()->addDays(500)->format('Y-m-d'), 'fin' => now()->addDays(501)->format('Y-m-d')]), 'fin', 'trop lointain');
        $this->refus($c(['debut' => $this->an.'-01-02', 'fin' => $this->an.'-09-30']), 'fin', 'durée excessive');
        $this->refus($c(['debut' => $this->lundi->addDays(2)->format('Y-m-d'), 'fin' => $this->lundi->addDays(8)->format('Y-m-d')]), 'debut', 'chevauchement');
        $this->refus($c(['motif' => str_repeat('a', 301)]), 'motif', 'motif trop long');
        $this->refus($c(['salarie_id' => 999999999]), 'salarie_id', 'salarié inconnu');
        $recent = $this->salarie(['matricule' => 'S-NEW', 'date_entree' => $this->lundi->addDays(20)->format('Y-m-d')]);
        $this->connecter($this->rh, $this->a);
        $this->refus($c(['salarie_id' => $recent->id, 'debut' => $this->lundi->addDays(10)->format('Y-m-d'), 'fin' => $this->lundi->addDays(11)->format('Y-m-d')]), 'debut', 'avant l’entrée du salarié');
        $suivant = $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'permission', 'debut' => $this->lundi->addDays(6)->format('Y-m-d'), 'fin' => $this->lundi->addDays(8)->format('Y-m-d')]);
        self::assertSame('demande', $suivant->statut);
    }

    public function test_decision_approbation_refus_et_annulation(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $a = $this->demande($s, ['jours' => '6']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'peut-etre', null), 'decision', 'décision inconnue');
        $ok = $this->conges->decider($this->direction, $a->id, 'approuve', null);
        self::assertSame(['approuve', $this->direction->id], [$ok->statut, (int) $ok->decide_par]);
        self::assertNotNull($ok->decide_le);
        self::assertSame([6.0, 0.0], [$this->conges->solde($s, $this->an)['pris'], $this->conges->solde($s, $this->an)['en_attente']]);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'refuse', 'Trop tard'), 'statut', 'déjà traitée');

        $b = $this->demande($s, ['debut' => $this->lundi->addDays(14)->format('Y-m-d'), 'fin' => $this->lundi->addDays(16)->format('Y-m-d'), 'type' => 'permission']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->conges->decider($this->direction, $b->id, 'refuse', ' '), 'motif_decision', 'refus sans motif');
        $r = $this->conges->decider($this->direction, $b->id, 'refuse', 'Période de forte activité');
        self::assertSame(['refuse', 'Période de forte activité'], [$r->statut, $r->motif_decision]);

        $this->connecter($this->rh, $this->a);
        $this->refus(fn () => $this->conges->annuler($this->rh, $a->id, ''), 'motif_annulation', 'motif obligatoire');
        $an = $this->conges->annuler($this->rh, $a->id, 'Report à la demande du salarié');
        self::assertSame('annule', $an->statut);
        self::assertSame(0.0, $this->conges->solde($s, $this->an)['pris']);
        $this->refus(fn () => $this->conges->annuler($this->rh, $a->id, 'encore'), 'statut', 'déjà annulé');

        $commence = Conge034::query()->create(['salarie_id' => $s->id, 'type' => 'permission', 'debut' => now()->subDay()->toDateString(), 'fin' => now()->addDay()->toDateString(), 'jours' => 3,
            'statut' => 'approuve', 'decide_par' => $this->direction->id, 'decide_le' => now()]);
        $this->refus(fn () => $this->conges->annuler($this->rh, $commence->id, 'Trop tard pour annuler'), 'statut', 'congé déjà commencé');
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'conges_034')->where('row_id', $a->id)->count());
    }

    public function test_une_approbation_reverifie_solde_et_chevauchement(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $a = $this->demande($s, ['jours' => '6']);
        $this->connecter($this->direction, $this->a);
        // Le droit baisse après la demande : l'approbation doit refuser.
        $this->salaries->modifier($this->direction, $s->id, ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante', 'type_contrat' => 'cdi',
            'date_entree' => (string) $s->date_entree, 'conges_annuels_jours' => 4]);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'approuve', null), 'statut', 'solde devenu insuffisant');
        self::assertSame('demande', Conge034::query()->findOrFail($a->id)->statut);
    }

    // ---------------------------------------------------------------- indicateurs et écrans

    public function test_indicateurs(): void
    {
        $s1 = $this->salarie();
        $s2 = $this->salarie(['matricule' => 'S-002', 'type_contrat' => 'cdd', 'date_fin_contrat' => now()->addDays(10)->toDateString(), 'date_entree' => now()->subMonth()->toDateString()]);
        $this->salarie(['matricule' => 'S-003', 'type_contrat' => 'stage', 'date_fin_contrat' => now()->subDays(2)->toDateString(), 'date_entree' => now()->subMonths(3)->toDateString()]);
        $this->salarie(['matricule' => 'S-004', 'type_contrat' => 'cdd', 'date_fin_contrat' => now()->addMonths(6)->toDateString(), 'date_entree' => now()->subMonth()->toDateString()]);
        Conge034::query()->create(['salarie_id' => $s1->id, 'type' => 'permission', 'debut' => now()->subDay()->toDateString(), 'fin' => now()->addDay()->toDateString(), 'jours' => 3,
            'statut' => 'approuve', 'decide_par' => $this->direction->id, 'decide_le' => now()]);
        $this->demande($s2, ['type' => 'permission']);
        $this->connecter($this->direction, $this->a);
        $i = app(IndicateursRh034::class)->lire();
        self::assertSame([4, 1, 1, 2], [$i['effectif'], $i['en_conge'], $i['demandes_attente'], $i['echeances']]);
        self::assertSame(['cdi' => 1, 'cdd' => 2, 'stage' => 1], $i['par_contrat']);
    }

    public function test_ecrans_et_droits_http(): void
    {
        $s = $this->salarie();
        $c = $this->demande($s);
        foreach (['/rh', '/rh/salaries', '/rh/salaries/nouveau', "/rh/salaries/{$s->id}/modifier", '/rh/conges'] as $url) {
            $this->http($this->direction, $this->a)->get($url)->assertOk();
            $this->http($this->rh, $this->a)->get($url)->assertOk();
            $this->http($this->admin, $this->a)->get($url)->assertOk();
            foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $intrus) {
                $this->http($intrus, $this->a)->get($url)->assertForbidden();
            }
        }
        $this->http($this->direction, $this->a)->get('/rh/salaries')->assertSee('Rasoa')->assertSee('Nouveau dossier');
        $this->http($this->direction, $this->a)->get('/rh/conges')->assertSee('Approuver')->assertSee('Refuser');
        $this->http($this->rh, $this->a)->get('/rh/conges')->assertDontSee('Approuver');
        $this->http($this->direction, $this->a)->get('/rh')->assertSee('Effectif actif')->assertSee('Contrats arrivant à échéance');
        $this->http($this->direction, $this->a)->get('/')->assertSee('Ressources humaines');
        $this->http($this->stock, $this->a)->get('/')->assertDontSee('Dossiers du personnel');
    }

    public function test_formulaires_http(): void
    {
        $donnees = ['matricule' => 'S-900', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdd', 'date_entree' => now()->toDateString(),
            'date_fin_contrat' => now()->addMonths(6)->toDateString(), 'conges_annuels_jours' => 30];
        $this->http($this->stock, $this->a)->post('/rh/salaries', $donnees)->assertForbidden();
        $this->http($this->rh, $this->a)->post('/rh/salaries', $donnees)->assertRedirect(route('rh.salaries'));
        $s = Salarie034::query()->where('matricule', 'S-900')->firstOrFail();
        $this->http($this->rh, $this->a)->post('/rh/salaries', ['matricule' => 'S-900'] + $donnees)->assertSessionHasErrors('matricule');
        $this->http($this->rh, $this->a)->put("/rh/salaries/{$s->id}", ['fonction' => 'Chauffeur-livreur'] + $donnees)->assertRedirect(route('rh.salaries'));
        self::assertSame('Chauffeur-livreur', Salarie034::query()->findOrFail($s->id)->fonction);

        $debut = $this->lundi->format('Y-m-d');
        $this->http($this->rh, $this->a)->post('/rh/conges', ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $debut, 'fin' => $this->lundi->addDays(2)->format('Y-m-d')])->assertRedirect(route('rh.conges'));
        $conge = Conge034::query()->firstOrFail();
        $this->http($this->rh, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'approuve'])->assertForbidden();
        $this->http($this->direction, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'refuse'])->assertSessionHasErrors('motif_decision');
        $this->http($this->direction, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'approuve'])->assertRedirect(route('rh.conges'));
        self::assertSame('approuve', Conge034::query()->findOrFail($conge->id)->statut);
        $this->http($this->rh, $this->a)->post("/rh/conges/{$conge->id}/annuler", ['motif_annulation' => 'Changement de planning'])->assertRedirect(route('rh.conges'));
        self::assertSame('annule', Conge034::query()->findOrFail($conge->id)->statut);
        $this->http($this->rh, $this->a)->post("/rh/salaries/{$s->id}/statut", ['statut' => 'suspendu'])->assertRedirect(route('rh.salaries'));
        self::assertSame('suspendu', Salarie034::query()->findOrFail($s->id)->statut);
    }
}
```

### FILE: phpunit.fortitude034.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 034 — Ressources humaines : dossiers du personnel et congés">
        <file>tests/Feature/RessourcesHumaines034FeatureTest.php</file>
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

### FILE: apply_nav_034.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 034 : ajoute au menu le groupe « Ressources humaines » (direction et RH de la société, direction groupe complète). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('rh.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "@can('viewAny', \\App\\Models\\TacheOperationnelle::class)";
if (substr_count($contenu, $ancre) < 1) { fwrite(STDERR, "Ancre du menu introuvable (groupe des tâches) : aucune modification.\n"); exit(1); }
$bloc = <<<'BLADE'
@if(\App\Support\AccesRh034::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('rh.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Ressources humaines</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('rh.index') }}" @if(request()->routeIs('rh.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau RH</span></a>
            <a href="{{ route('rh.salaries') }}" @if(request()->routeIs('rh.salaries*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Dossiers du personnel</span></a>
            <a href="{{ route('rh.conges') }}" @if(request()->routeIs('rh.conges*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Congés</span></a>
        </div>
    </details>
@endif

BLADE;
$position = strpos($contenu, $ancre);
$debutLigne = strrpos(substr($contenu, 0, $position), "\n");
$debutLigne = $debutLigne === false ? 0 : $debutLigne + 1;
$dir = __DIR__.'/.fortitude_backups/nav034_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, substr($contenu, 0, $debutLigne).$bloc.substr($contenu, $debutLigne));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```
