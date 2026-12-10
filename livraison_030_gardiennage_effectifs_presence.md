# Livraison 030 — Gardiennage (Sentinel) : effectifs et présence

Installation : voir GUIDE_030_GARDIENNAGE_EFFECTIFS_PRESENCE.md.
1. `php apply_patch.php livraison_030_gardiennage_effectifs_presence.md`
2. `php artisan migrate`
3. `php apply_edits_030.php`
4. `php apply_nav_030.php`

### FILE: database/migrations/2026_11_15_030000_create_gardiennage_030.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage (Sentinel) — effectifs et présence : agents, postes de garde chez les clients, vacations (planning),
 * pointage d'arrivée et de départ. Données minimales sur les agents (aucune pièce d'identité, aucun salaire).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('agents_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('matricule', 30);
            $t->string('nom', 100);
            $t->string('prenom', 100);
            $t->string('telephone', 40)->nullable();
            $t->unsignedInteger('user_id')->nullable();
            $t->string('qualification', 200)->nullable();
            $t->date('habilitation_jusqu_au')->nullable();
            $t->enum('statut', ['actif', 'suspendu', 'sorti'])->default('actif');
            $t->date('date_entree');
            $t->date('date_sortie')->nullable();
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'matricule'], 'uq_030_matricule');
            $t->unique(['societe_id', 'user_id'], 'uq_030_agent_user');
            $t->index(['societe_id', 'statut'], 'ix_030_agent_statut');
            $t->foreign('societe_id', 'fk_030_agent_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_030_agent_user')->references('id')->on('users');
            $t->foreign('created_by', 'fk_030_agent_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE agents_030 ADD CONSTRAINT chk_030_agent CHECK ((date_sortie IS NULL OR date_sortie >= date_entree) AND (statut <> 'sorti' OR date_sortie IS NOT NULL))");

        Schema::create('postes_garde_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('client_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->unsignedBigInteger('contrat_id')->nullable();
            $t->string('nom', 150);
            $t->enum('type', ['gardiennage', 'accueil', 'incendie', 'ronde', 'autre'])->default('gardiennage');
            $t->text('consignes')->nullable();
            $t->unsignedTinyInteger('effectif_requis')->default(1);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'client_id', 'nom'], 'uq_030_poste_nom');
            $t->index(['societe_id', 'actif'], 'ix_030_poste_actif');
            $t->foreign('societe_id', 'fk_030_poste_societe')->references('id')->on('societes');
            $t->foreign('client_id', 'fk_030_poste_client')->references('id')->on('clients');
            $t->foreign('site_client_id', 'fk_030_poste_site')->references('id')->on('sites_clients');
            $t->foreign('contrat_id', 'fk_030_poste_contrat')->references('id')->on('contrats_clients');
            $t->foreign('created_by', 'fk_030_poste_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE postes_garde_030 ADD CONSTRAINT chk_030_poste CHECK (effectif_requis BETWEEN 1 AND 50)');

        Schema::create('vacations_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->dateTime('debut');
            $t->dateTime('fin');
            $t->enum('statut', ['planifiee', 'en_cours', 'terminee', 'absente', 'annulee'])->default('planifiee');
            $t->dateTime('arrivee_le')->nullable();
            $t->dateTime('depart_le')->nullable();
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'debut'], 'ix_030_vac_periode');
            $t->index(['agent_id', 'statut', 'debut'], 'ix_030_vac_agent');
            $t->index(['poste_id', 'debut'], 'ix_030_vac_poste');
            $t->foreign('societe_id', 'fk_030_vac_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_030_vac_poste')->references('id')->on('postes_garde_030');
            $t->foreign('agent_id', 'fk_030_vac_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_030_vac_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE vacations_030 ADD CONSTRAINT chk_030_vacation CHECK (fin > debut AND TIMESTAMPDIFF(MINUTE, debut, fin) <= 1440 AND (depart_le IS NULL OR arrivee_le IS NOT NULL) AND (arrivee_le IS NULL OR depart_le IS NULL OR depart_le >= arrivee_le))');
    }

    public function down(): void
    {
        Schema::dropIfExists('vacations_030');
        Schema::dropIfExists('postes_garde_030');
        Schema::dropIfExists('agents_030');
    }
};
```

### FILE: app/Models/Agent030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Agent de sécurité d'une société. Isolé par société (scope global). */
final class Agent030 extends Model
{
    use AppartientASociete;

    protected $table = 'agents_030';
    protected $fillable = ['matricule', 'nom', 'prenom', 'telephone', 'user_id', 'qualification', 'habilitation_jusqu_au',
        'statut', 'date_entree', 'date_sortie', 'observations', 'created_by'];
}
```

### FILE: app/Models/PosteGarde030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Poste de garde chez un client (site, contrat, consignes, effectif requis). Isolé par société. */
final class PosteGarde030 extends Model
{
    use AppartientASociete;

    protected $table = 'postes_garde_030';
    protected $fillable = ['client_id', 'site_client_id', 'contrat_id', 'nom', 'type', 'consignes', 'effectif_requis', 'actif', 'created_by'];
}
```

### FILE: app/Models/Vacation030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Vacation (plage de présence d'un agent sur un poste). Isolée par société. */
final class Vacation030 extends Model
{
    use AppartientASociete;

    protected $table = 'vacations_030';
    protected $fillable = ['poste_id', 'agent_id', 'debut', 'fin', 'statut', 'arrivee_le', 'depart_le', 'observations', 'created_by'];
}
```

### FILE: app/Support/AccesGardiennage030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits du gardiennage. Les données des agents sont personnelles : seuls les membres DIRECTS de la société y accèdent
 * (jamais un accès dérivé d'un mandat de service). Gérer agents et postes : direction ; planifier et pointer : direction et stock.
 */
final class AccesGardiennage030
{
    public static function voir(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return self::roleDirect($user, ['direction', 'stock', 'comptable', 'commercial', 'recouvrement', 'lecteur', 'juridique']);
    }

    public static function gerer(?User $user): bool
    {
        return $user !== null && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction']));
    }

    public static function planifier(?User $user): bool
    {
        return $user !== null && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction', 'stock']));
    }

    /** @param list<string> $roles */
    private static function roleDirect(User $user, array $roles): bool
    {
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return false; // société active non autorisée pour cet utilisateur : aucun droit, sans lever d'exception (ex. affichage du menu)
        }
        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)
            ->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }
}
```

### FILE: app/Support/CalculVacations030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/** Calculs purs du gardiennage (aucun accès base) : fenêtres de vacation, heures, retards, repos, charge hebdomadaire. */
final class CalculVacations030
{
    public const TOLERANCE_RETARD_MIN = 15;
    public const REPOS_MIN_HEURES = 11;
    public const HEURES_HEBDO_ALERTE = 48.0;
    public const POINTAGE_AVANCE_HEURES = 2;

    /** Fenêtre d'une vacation : si l'heure de fin n'est pas postérieure à l'heure de début, la vacation finit le lendemain (nuit). */
    public static function fenetre(string $jour, string $heureDebut, string $heureFin): array
    {
        $debut = CarbonImmutable::parse($jour.' '.$heureDebut);
        $fin = CarbonImmutable::parse($jour.' '.$heureFin);
        if ($fin <= $debut) {
            $fin = $fin->addDay();
        }
        return ['debut' => $debut->format('Y-m-d H:i:s'), 'fin' => $fin->format('Y-m-d H:i:s')];
    }

    public static function minutes(string $debut, string $fin): int
    {
        return (int) round((CarbonImmutable::parse($fin)->getTimestamp() - CarbonImmutable::parse($debut)->getTimestamp()) / 60);
    }

    public static function heures(string $debut, string $fin): float
    {
        return round(self::minutes($debut, $fin) / 60, 2);
    }

    /** Minutes de retard à l'arrivée (0 si à l'heure ou en avance, ou si l'arrivée n'est pas encore pointée). */
    public static function retardMinutes(string $debutPrevu, ?string $arrivee): int
    {
        return $arrivee === null ? 0 : max(0, self::minutes($debutPrevu, $arrivee));
    }

    /** Retard au-delà de la tolérance : à l'arrivée pointée, ou — si l'agent n'a pas pointé — à l'instant donné. */
    public static function enRetard(string $debutPrevu, ?string $arrivee, ?string $maintenant = null): bool
    {
        if ($arrivee !== null) {
            return self::retardMinutes($debutPrevu, $arrivee) > self::TOLERANCE_RETARD_MIN;
        }
        return $maintenant !== null && self::minutes($debutPrevu, $maintenant) > self::TOLERANCE_RETARD_MIN;
    }

    /** Repos entre deux vacations d'un même agent inférieur à 11 heures (un chevauchement l'est a fortiori). */
    public static function reposInsuffisant(string $finPrecedente, string $debutSuivante): bool
    {
        return self::minutes($finPrecedente, $debutSuivante) < self::REPOS_MIN_HEURES * 60;
    }

    /** Clé de semaine ISO (lundi → dimanche) d'une date. */
    public static function semaineIso(string $date): string
    {
        return CarbonImmutable::parse($date)->format('o-\WW');
    }

    /**
     * Heures par semaine ISO ; chaque vacation compte dans la semaine de son début.
     *
     * @param list<array{debut: string, fin: string}> $vacations
     * @return array<string, float>
     */
    public static function heuresParSemaine(array $vacations): array
    {
        $total = [];
        foreach ($vacations as $v) {
            $cle = self::semaineIso($v['debut']);
            $total[$cle] = round(($total[$cle] ?? 0.0) + self::heures($v['debut'], $v['fin']), 2);
        }
        ksort($total);
        return $total;
    }
}
```

### FILE: app/Services/AgentsGarde030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\User;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Agents de sécurité d'une société : fiche, validité de l'habilitation, état (actif, suspendu, sorti). Gérés par la direction. */
final class AgentsGarde030
{
    public const STATUTS = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'sorti' => 'Sorti'];
    public const HABILITATION_PROCHE_JOURS = 30;

    /** @param array{statut?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Agent030::query();
        if (! empty($f['statut'])) {
            $q->where('statut', $f['statut']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)->orWhere('matricule', 'like', $terme));
        }
        return $q->orderBy('nom')->orderBy('prenom')->orderBy('id');
    }

    /** Agents actifs dont l'habilitation expire sous 30 jours ou est déjà expirée. */
    public function habilitationsProches(): Builder
    {
        return Agent030::query()->where('statut', 'actif')->whereNotNull('habilitation_jusqu_au')
            ->where('habilitation_jusqu_au', '<=', now()->addDays(self::HABILITATION_PROCHE_JOURS)->toDateString())
            ->orderBy('habilitation_jusqu_au');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Agent030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);
        return DB::transaction(function () use ($acteur, $societe, $v): Agent030 {
            $a = Agent030::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $a->refresh();
            $this->auditer($societe, (int) $a->id, 'create', null, $a->getAttributes());
            return $a;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Agent030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): Agent030 {
            $a = Agent030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $societe, $a);
            $avant = $a->getAttributes();
            $a->fill($v);
            if ($a->isDirty()) {
                $a->save();
                $this->auditer($societe, (int) $a->id, 'update', $avant, $a->getAttributes());
            }
            return $a;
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
            $a = Agent030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($a->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’agent est déjà dans cet état.']);
            }
            if ($statut !== 'actif') {
                $futures = DB::table('vacations_030')->where('societe_id', $societe)->where('agent_id', $a->id)->whereIn('statut', ['planifiee', 'en_cours'])
                    ->where('fin', '>', now()->format('Y-m-d H:i:s'))->count();
                if ($futures > 0) {
                    throw ValidationException::withMessages(['statut' => 'Réaffectez d’abord les '.$futures.' vacation(s) à venir ou en cours de cet agent.']);
                }
            }
            $sortie = null;
            if ($statut === 'sorti') {
                $sortie = $dateSortie === null || $dateSortie === '' ? now()->toDateString() : $this->date($dateSortie, 'date_sortie');
                if ($sortie < (string) $a->date_entree) {
                    throw ValidationException::withMessages(['date_sortie' => 'La sortie ne peut pas précéder l’entrée.']);
                }
            }
            $avant = $a->getAttributes();
            $a->forceFill(['statut' => $statut, 'date_sortie' => $sortie])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $a->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?Agent030 $existant): array
    {
        $matricule = trim((string) ($d['matricule'] ?? ''));
        if ($matricule === '' || mb_strlen($matricule) > 30) {
            throw ValidationException::withMessages(['matricule' => 'Matricule obligatoire (30 caractères maximum).']);
        }
        $doublon = Agent030::query()->where('matricule', $matricule);
        if ($existant !== null) {
            $doublon->whereKeyNot($existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['matricule' => 'Ce matricule existe déjà dans cette société.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        $prenom = trim((string) ($d['prenom'] ?? ''));
        foreach (['nom' => $nom, 'prenom' => $prenom] as $champ => $valeur) {
            if ($valeur === '' || mb_strlen($valeur) > 100) {
                throw ValidationException::withMessages([$champ => ucfirst($champ === 'prenom' ? 'prénom' : 'nom').' obligatoire (100 caractères maximum).']);
            }
        }
        $tel = trim((string) ($d['telephone'] ?? ''));
        if ($tel !== '' && ! preg_match('/^[0-9 +().\-]{5,40}$/', $tel)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide (chiffres, espaces, + ( ) . -).']);
        }
        $userId = ($d['user_id'] ?? null) === null || $d['user_id'] === '' ? null : (int) $d['user_id'];
        if ($userId !== null) {
            if (! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $userId)->exists() || ! DB::table('users')->where('id', $userId)->where('actif', 1)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Compte utilisateur introuvable dans cette société.']);
            }
            $autre = Agent030::query()->where('user_id', $userId);
            if ($existant !== null) {
                $autre->whereKeyNot($existant->id);
            }
            if ($autre->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà lié à un autre agent.']);
            }
        }
        $qualification = trim((string) ($d['qualification'] ?? ''));
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($qualification) > 200 || mb_strlen($observations) > 500) {
            throw ValidationException::withMessages([mb_strlen($qualification) > 200 ? 'qualification' : 'observations' => 'Texte trop long.']);
        }
        $entree = $this->date((string) ($d['date_entree'] ?? ''), 'date_entree');
        $habilitation = ($d['habilitation_jusqu_au'] ?? null) === null || $d['habilitation_jusqu_au'] === '' ? null : $this->date((string) $d['habilitation_jusqu_au'], 'habilitation_jusqu_au');
        return ['matricule' => $matricule, 'nom' => $nom, 'prenom' => $prenom, 'telephone' => $tel === '' ? null : $tel, 'user_id' => $userId,
            'qualification' => $qualification === '' ? null : $qualification, 'habilitation_jusqu_au' => $habilitation, 'date_entree' => $entree,
            'observations' => $observations === '' ? null : $observations];
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'agents_030', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/PostesGarde030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\PosteGarde030;
use App\Models\User;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Postes de garde chez les clients : site, contrat, consignes, effectif requis. Gérés par la direction. */
final class PostesGarde030
{
    public const TYPES = ['gardiennage' => 'Gardiennage', 'accueil' => 'Accueil / contrôle d’accès', 'incendie' => 'Sécurité incendie', 'ronde' => 'Rondes', 'autre' => 'Autre'];

    /** @param array{actif?: mixed, client_id?: mixed, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'postes_garde_030';
        $q = PosteGarde030::query()
            ->join('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('sites_clients as s', static fn ($j) => $j->on('s.id', '=', $t.'.site_client_id')->on('s.societe_id', '=', $t.'.societe_id'))
            ->select($t.'.*', 'c.nom as client_nom', 's.nom as site_nom',
                DB::raw("(SELECT COUNT(*) FROM vacations_030 v WHERE v.poste_id = $t.id AND v.statut = 'planifiee' AND v.debut >= '".now()->format('Y-m-d H:i:s')."') AS vacations_a_venir"));
        if (($f['actif'] ?? '') !== '' && ($f['actif'] ?? null) !== null) {
            $q->where($t.'.actif', (int) $f['actif']);
        }
        if (! empty($f['client_id'])) {
            $q->where($t.'.client_id', (int) $f['client_id']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where($t.'.nom', 'like', $terme)->orWhere('c.nom', 'like', $terme));
        }
        return $q->orderBy('c.nom')->orderBy($t.'.nom');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): PosteGarde030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);
        return DB::transaction(function () use ($acteur, $societe, $v): PosteGarde030 {
            $p = PosteGarde030::query()->create($v + ['actif' => 1, 'created_by' => $acteur->id]);
            $p->refresh();
            $this->auditer($societe, (int) $p->id, 'create', null, $p->getAttributes());
            return $p;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): PosteGarde030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): PosteGarde030 {
            $p = PosteGarde030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (($d['client_id'] ?? $p->client_id) !== null && (int) ($d['client_id'] ?? $p->client_id) !== (int) $p->client_id) {
                throw ValidationException::withMessages(['client_id' => 'Le client d’un poste ne se modifie pas : créez un autre poste.']);
            }
            $v = $this->normaliser($d + ['client_id' => $p->client_id], $societe, $p);
            $avant = $p->getAttributes();
            $p->fill($v);
            if ($p->isDirty()) {
                $p->save();
                $this->auditer($societe, (int) $p->id, 'update', $avant, $p->getAttributes());
            }
            return $p;
        });
    }

    public function basculer(User $acteur, int $id, bool $actif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id, $actif): void {
            $p = PosteGarde030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $p->actif === $actif) {
                return;
            }
            if (! $actif) {
                $n = DB::table('vacations_030')->where('societe_id', $societe)->where('poste_id', $p->id)->where('statut', 'planifiee')->where('debut', '>=', now()->format('Y-m-d H:i:s'))->count();
                if ($n > 0) {
                    throw ValidationException::withMessages(['poste' => 'Annulez d’abord les '.$n.' vacation(s) planifiée(s) à venir de ce poste.']);
                }
            }
            $avant = $p->getAttributes();
            $p->forceFill(['actif' => $actif ? 1 : 0])->save();
            $this->auditer($societe, (int) $p->id, 'update', $avant, $p->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?PosteGarde030 $existant): array
    {
        $client = ($d['client_id'] ?? null) === null || $d['client_id'] === '' ? null : (int) $d['client_id'];
        if ($client === null || ! DB::table('clients')->where('societe_id', $societe)->where('id', $client)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Client obligatoire et appartenant à cette société.']);
        }
        $site = ($d['site_client_id'] ?? null) === null || $d['site_client_id'] === '' ? null : (int) $d['site_client_id'];
        if ($site !== null && ! DB::table('sites_clients')->where('societe_id', $societe)->where('client_id', $client)->where('id', $site)->exists()) {
            throw ValidationException::withMessages(['site_client_id' => 'Le site ne correspond pas au client.']);
        }
        $contrat = ($d['contrat_id'] ?? null) === null || $d['contrat_id'] === '' ? null : (int) $d['contrat_id'];
        if ($contrat !== null && ! DB::table('contrats_clients')->where('societe_id', $societe)->where('client_id', $client)->where('id', $contrat)->exists()) {
            throw ValidationException::withMessages(['contrat_id' => 'Le contrat ne correspond pas au client.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 150) {
            throw ValidationException::withMessages(['nom' => 'Nom du poste obligatoire (150 caractères maximum).']);
        }
        $doublon = PosteGarde030::query()->where('client_id', $client)->where('nom', $nom);
        if ($existant !== null) {
            $doublon->whereKeyNot($existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['nom' => 'Ce client a déjà un poste portant ce nom.']);
        }
        $type = (string) ($d['type'] ?? 'gardiennage');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type de poste inconnu.']);
        }
        $effectif = (int) ($d['effectif_requis'] ?? 1);
        if ($effectif < 1 || $effectif > 50) {
            throw ValidationException::withMessages(['effectif_requis' => 'Effectif requis entre 1 et 50.']);
        }
        $consignes = trim((string) ($d['consignes'] ?? ''));
        if (mb_strlen($consignes) > 5000) {
            throw ValidationException::withMessages(['consignes' => '5000 caractères maximum.']);
        }
        return ['client_id' => $client, 'site_client_id' => $site, 'contrat_id' => $contrat, 'nom' => $nom, 'type' => $type,
            'consignes' => $consignes === '' ? null : $consignes, 'effectif_requis' => $effectif];
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'postes_garde_030', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/VacationsGarde030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\CalculPlanning029;
use App\Support\CalculVacations030 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning des vacations, affectation des agents et pointage.
 * Règles bloquantes : un agent ne peut avoir deux vacations (planifiées ou en cours) qui se chevauchent ; il doit être actif, présent dans la
 * société à la date de la vacation et titulaire d'une habilitation valide pour TOUTE la vacation. Règles d'alerte (affichées, non bloquantes) :
 * repos de moins de 11 h entre deux vacations, plus de 48 h dans la semaine, agent en retard ou non pointé.
 */
final class VacationsGarde030
{
    public const STATUTS = ['planifiee' => 'Planifiée', 'en_cours' => 'En cours', 'terminee' => 'Terminée', 'absente' => 'Absence', 'annulee' => 'Annulée'];
    public const MAX_JOURS_GENERATION = 62;
    public const MAX_VACATIONS_GENERATION = 500;

    // ------------------------------------------------------------------ lecture

    /** @return array<string, mixed> */
    public function semaine(string $date, ?int $posteId = null, ?int $agentId = null): array
    {
        $semaine = CalculPlanning029::semaine($date);
        $maintenant = now()->format('Y-m-d H:i:s');
        $q = Vacation030::query()->join('postes_garde_030 as p', 'p.id', '=', 'vacations_030.poste_id')
            ->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')
            ->whereBetween('vacations_030.debut', [$semaine['debut'].' 00:00:00', $semaine['fin'].' 23:59:59'])
            ->where('vacations_030.statut', '!=', 'annulee')
            ->select('vacations_030.*', 'p.nom as poste_nom', 'p.effectif_requis', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'a.matricule')
            ->orderBy('vacations_030.debut')->orderBy('vacations_030.id');
        if ($posteId !== null) {
            $q->where('vacations_030.poste_id', $posteId);
        }
        if ($agentId !== null) {
            $q->where('vacations_030.agent_id', $agentId);
        }
        $lignes = $q->get();
        $repos = $this->reposInsuffisants($lignes->pluck('agent_id')->filter()->unique()->all(), $semaine['debut']);
        $heures = [];
        $parPoste = [];
        $totaux = ['vacations' => 0, 'a_pourvoir' => 0, 'non_pointees' => 0, 'repos' => 0, 'absences' => 0];
        foreach ($lignes as $v) {
            $retard = $v->arrivee_le === null ? 0 : Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le);
            $nonPointee = $v->statut === 'planifiee' && $v->agent_id !== null && Calcul::enRetard((string) $v->debut, null, $maintenant) && (string) $v->fin > $maintenant;
            $aPourvoir = $v->statut === 'planifiee' && $v->agent_id === null;
            $reposKo = isset($repos[(int) $v->id]);
            $cellule = ['id' => (int) $v->id, 'agent_id' => $v->agent_id === null ? null : (int) $v->agent_id,
                'agent' => $v->agent_id === null ? null : $v->agent_prenom.' '.$v->agent_nom, 'matricule' => $v->matricule,
                'debut' => (string) $v->debut, 'fin' => (string) $v->fin, 'heure_debut' => substr((string) $v->debut, 11, 5), 'heure_fin' => substr((string) $v->fin, 11, 5),
                'heures' => Calcul::heures((string) $v->debut, (string) $v->fin), 'statut' => $v->statut, 'retard_min' => $retard,
                'en_retard' => Calcul::enRetard((string) $v->debut, $v->arrivee_le === null ? null : (string) $v->arrivee_le), 'non_pointee' => $nonPointee,
                'a_pourvoir' => $aPourvoir, 'repos_insuffisant' => $reposKo, 'observations' => $v->observations,
                'arrivee_le' => $v->arrivee_le === null ? null : (string) $v->arrivee_le, 'depart_le' => $v->depart_le === null ? null : (string) $v->depart_le];
            $pid = (int) $v->poste_id;
            $parPoste[$pid] ??= ['poste_id' => $pid, 'nom' => $v->poste_nom, 'client' => $v->client_nom, 'effectif_requis' => (int) $v->effectif_requis,
                'jours' => array_fill_keys($semaine['jours'], []), 'a_pourvoir' => 0];
            $parPoste[$pid]['jours'][substr((string) $v->debut, 0, 10)][] = $cellule;
            $parPoste[$pid]['a_pourvoir'] += $aPourvoir ? 1 : 0;
            $totaux['vacations']++;
            $totaux['a_pourvoir'] += $aPourvoir ? 1 : 0;
            $totaux['non_pointees'] += $nonPointee ? 1 : 0;
            $totaux['repos'] += $reposKo ? 1 : 0;
            $totaux['absences'] += $v->statut === 'absente' ? 1 : 0;
            if ($v->agent_id !== null && $v->statut !== 'absente') {
                $heures[(int) $v->agent_id]['nom'] = $v->agent_prenom.' '.$v->agent_nom;
                $heures[(int) $v->agent_id]['heures'] = round(($heures[(int) $v->agent_id]['heures'] ?? 0.0) + $cellule['heures'], 2);
            }
        }
        $surcharge = array_values(array_filter($heures, static fn (array $h): bool => $h['heures'] > Calcul::HEURES_HEBDO_ALERTE));
        usort($surcharge, static fn (array $a, array $b): int => $b['heures'] <=> $a['heures']);
        return ['semaine' => $semaine, 'postes' => array_values($parPoste), 'surcharge' => $surcharge, 'totaux' => $totaux];
    }

    /** @return \Illuminate\Support\Collection<int, object> agents actifs pouvant être affectés */
    public function agentsActifs()
    {
        return Agent030::query()->where('statut', 'actif')->orderBy('nom')->orderBy('prenom')->get(['id', 'matricule', 'nom', 'prenom', 'habilitation_jusqu_au']);
    }

    public function conflitAgent(int $agentId, string $debut, string $fin, ?int $exclure = null): ?object
    {
        $q = DB::table('vacations_030')->where('agent_id', $agentId)->whereIn('statut', ['planifiee', 'en_cours'])
            ->where('debut', '<', $fin)->where('fin', '>', $debut);
        if ($exclure !== null) {
            $q->where('id', '!=', $exclure);
        }
        return $q->orderBy('debut')->first(['id', 'debut', 'fin']);
    }

    // ------------------------------------------------------------------ planification

    /** @param array<string, mixed> $d poste_id, agent_id?, jour, heure_debut, heure_fin, observations? */
    public function creer(User $acteur, array $d): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = $this->poste((int) ($d['poste_id'] ?? 0));
        $jour = $this->jour((string) ($d['jour'] ?? ''));
        $f = $this->fenetre($jour, (string) ($d['heure_debut'] ?? ''), (string) ($d['heure_fin'] ?? ''));
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];
        $obs = $this->texte($d['observations'] ?? null, 300, 'observations');
        return DB::transaction(function () use ($acteur, $societe, $poste, $f, $agentId, $obs): Vacation030 {
            if ($agentId !== null) {
                $this->verifierAffectation($societe, $agentId, $f['debut'], $f['fin'], null);
            }
            $v = Vacation030::query()->create(['poste_id' => $poste->id, 'agent_id' => $agentId, 'debut' => $f['debut'], 'fin' => $f['fin'],
                'statut' => 'planifiee', 'observations' => $obs, 'created_by' => $acteur->id]);
            $v->refresh();
            $this->auditer($societe, (int) $v->id, 'create', null, $v->getAttributes());
            return $v;
        });
    }

    /**
     * Génère des vacations ouvertes (« à pourvoir ») pour un poste : tous les jours de la période correspondant aux jours de semaine choisis.
     * Rejouable : on ne crée que le manque pour atteindre le nombre demandé par créneau.
     *
     * @param array<string, mixed> $d poste_id, du, au, jours (1 = lundi … 7 = dimanche), heure_debut, heure_fin, nombre?
     * @return array{creees: int, existantes: int}
     */
    public function generer(User $acteur, array $d): array
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = $this->poste((int) ($d['poste_id'] ?? 0));
        $du = $this->jour((string) ($d['du'] ?? ''), false);
        $au = $this->jour((string) ($d['au'] ?? ''), false);
        if ($au < $du || CarbonImmutable::parse($du)->diffInDays(CarbonImmutable::parse($au)) >= self::MAX_JOURS_GENERATION) {
            throw ValidationException::withMessages(['au' => 'La période va de 1 à '.self::MAX_JOURS_GENERATION.' jours.']);
        }
        $jours = array_values(array_unique(array_map('intval', (array) ($d['jours'] ?? []))));
        if ($jours === [] || array_diff($jours, [1, 2, 3, 4, 5, 6, 7]) !== []) {
            throw ValidationException::withMessages(['jours' => 'Choisissez au moins un jour de la semaine.']);
        }
        $nombre = (int) ($d['nombre'] ?? $poste->effectif_requis);
        if ($nombre < 1 || $nombre > 20) {
            throw ValidationException::withMessages(['nombre' => 'Nombre d’agents par créneau entre 1 et 20.']);
        }
        $this->fenetre($du, (string) ($d['heure_debut'] ?? ''), (string) ($d['heure_fin'] ?? ''));
        return DB::transaction(function () use ($acteur, $societe, $poste, $du, $au, $jours, $nombre, $d): array {
            $creees = 0;
            $existantes = 0;
            for ($j = CarbonImmutable::parse($du); $j->toDateString() <= $au; $j = $j->addDay()) {
                if (! in_array((int) $j->isoWeekday(), $jours, true)) {
                    continue;
                }
                $f = Calcul::fenetre($j->toDateString(), (string) $d['heure_debut'].':00', (string) $d['heure_fin'].':00');
                $deja = DB::table('vacations_030')->where('societe_id', $societe)->where('poste_id', $poste->id)->where('debut', $f['debut'])->where('fin', $f['fin'])
                    ->where('statut', '!=', 'annulee')->count();
                $existantes += min($deja, $nombre);
                for ($k = $deja; $k < $nombre; $k++) {
                    if ($creees >= self::MAX_VACATIONS_GENERATION) {
                        throw ValidationException::withMessages(['au' => 'Plus de '.self::MAX_VACATIONS_GENERATION.' vacations demandées : réduisez la période.']);
                    }
                    Vacation030::query()->create(['poste_id' => $poste->id, 'agent_id' => null, 'debut' => $f['debut'], 'fin' => $f['fin'], 'statut' => 'planifiee', 'created_by' => $acteur->id]);
                    $creees++;
                }
            }
            $this->auditer($societe, (int) $poste->id, 'create', null, ['generation' => true, 'poste' => $poste->nom, 'du' => $du, 'au' => $au,
                'jours' => $jours, 'creees' => $creees, 'existantes' => $existantes], 'postes_garde_030');
            return ['creees' => $creees, 'existantes' => $existantes];
        });
    }

    public function affecter(User $acteur, int $id, ?int $agentId): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $agentId): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée peut changer d’agent.']);
            }
            if ($agentId !== null) {
                $this->verifierAffectation($societe, $agentId, (string) $v->debut, (string) $v->fin, (int) $v->id);
            }
            if (($v->agent_id === null ? null : (int) $v->agent_id) === $agentId) {
                return $v;
            }
            $avant = $v->getAttributes();
            $v->forceFill(['agent_id' => $agentId])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    // ------------------------------------------------------------------ pointage

    public function pointerArrivee(User $acteur, int $id, ?string $instant = null): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $instant = $this->instant($instant);
        return DB::transaction(function () use ($societe, $id, $instant): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee' || $v->agent_id === null) {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée avec un agent affecté peut être pointée.']);
            }
            if ($instant < CarbonImmutable::parse((string) $v->debut)->subHours(Calcul::POINTAGE_AVANCE_HEURES)->format('Y-m-d H:i:s') || $instant > (string) $v->fin) {
                throw ValidationException::withMessages(['instant' => 'L’arrivée doit se situer entre '.Calcul::POINTAGE_AVANCE_HEURES.' h avant le début et la fin de la vacation.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['arrivee_le' => $instant, 'statut' => 'en_cours'])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    public function pointerDepart(User $acteur, int $id, ?string $instant = null): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $instant = $this->instant($instant);
        return DB::transaction(function () use ($societe, $id, $instant): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'en_cours') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation en cours (arrivée pointée) peut recevoir un départ.']);
            }
            if ($instant < (string) $v->arrivee_le) {
                throw ValidationException::withMessages(['instant' => 'Le départ ne peut pas précéder l’arrivée.']);
            }
            if ($instant > CarbonImmutable::parse((string) $v->fin)->addHours(12)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['instant' => 'Le départ dépasse de plus de 12 h la fin prévue.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['depart_le' => $instant, 'statut' => 'terminee'])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    /** Absence d'un agent ; avec un remplaçant, une nouvelle vacation identique lui est affectée dans la même transaction. */
    public function marquerAbsent(User $acteur, int $id, string $motif, ?int $remplacantId = null): ?Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        return DB::transaction(function () use ($acteur, $societe, $id, $motif, $remplacantId): ?Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee' || $v->agent_id === null) {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée avec un agent affecté peut être déclarée en absence.']);
            }
            if ($remplacantId !== null && $remplacantId === (int) $v->agent_id) {
                throw ValidationException::withMessages(['agent_id' => 'Le remplaçant doit être un autre agent.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['statut' => 'absente', 'observations' => $motif])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            if ($remplacantId === null) {
                return null;
            }
            $this->verifierAffectation($societe, $remplacantId, (string) $v->debut, (string) $v->fin, null);
            $nouvelle = Vacation030::query()->create(['poste_id' => $v->poste_id, 'agent_id' => $remplacantId, 'debut' => $v->debut, 'fin' => $v->fin,
                'statut' => 'planifiee', 'observations' => 'Remplacement (vacation n°'.$v->id.')', 'created_by' => $acteur->id]);
            $nouvelle->refresh();
            $this->auditer($societe, (int) $nouvelle->id, 'create', null, $nouvelle->getAttributes());
            return $nouvelle;
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif): void {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée (non commencée) peut être annulée.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['statut' => 'annulee', 'observations' => $motif])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
        });
    }

    // ------------------------------------------------------------------ interne

    /** Agent affectable à [début, fin) : actif, présent à la date, habilitation valide pendant toute la vacation, sans chevauchement. */
    private function verifierAffectation(int $societe, int $agentId, string $debut, string $fin, ?int $exclure): void
    {
        $agent = Agent030::query()->whereKey($agentId)->lockForUpdate()->first();
        if ($agent === null) {
            throw ValidationException::withMessages(['agent_id' => 'Agent introuvable dans cette société.']);
        }
        if ($agent->statut !== 'actif') {
            throw ValidationException::withMessages(['agent_id' => 'L’agent est '.($agent->statut === 'suspendu' ? 'suspendu' : 'sorti').' : affectation impossible.']);
        }
        $jourDebut = substr($debut, 0, 10);
        if ((string) $agent->date_entree > $jourDebut || ($agent->date_sortie !== null && (string) $agent->date_sortie < substr($fin, 0, 10))) {
            throw ValidationException::withMessages(['agent_id' => 'L’agent n’est pas présent dans la société à la date de cette vacation.']);
        }
        if ($agent->habilitation_jusqu_au !== null && (string) $agent->habilitation_jusqu_au < substr($fin, 0, 10)) {
            throw ValidationException::withMessages(['agent_id' => 'L’habilitation de l’agent expire le '.$agent->habilitation_jusqu_au.' : affectation impossible sur cette vacation.']);
        }
        $c = $this->conflitAgent($agentId, $debut, $fin, $exclure);
        if ($c !== null) {
            throw ValidationException::withMessages(['agent_id' => 'L’agent est déjà affecté du '.CarbonImmutable::parse((string) $c->debut)->format('d/m/Y H:i').' au '.CarbonImmutable::parse((string) $c->fin)->format('d/m/Y H:i').'.']);
        }
    }

    /** @param list<int|string> $agents @return array<int, true> identifiants de vacations précédées d'un repos insuffisant */
    private function reposInsuffisants(array $agents, string $debutSemaine): array
    {
        if ($agents === []) {
            return [];
        }
        $depuis = CarbonImmutable::parse($debutSemaine)->subDay()->format('Y-m-d H:i:s');
        $rows = Vacation030::query()->whereIn('agent_id', $agents)->whereIn('statut', ['planifiee', 'en_cours', 'terminee'])->where('debut', '>=', $depuis)
            ->orderBy('agent_id')->orderBy('debut')->get(['id', 'agent_id', 'debut', 'fin']);
        $ko = [];
        $precedent = null;
        foreach ($rows as $r) {
            if ($precedent !== null && (int) $precedent->agent_id === (int) $r->agent_id && Calcul::reposInsuffisant((string) $precedent->fin, (string) $r->debut)) {
                $ko[(int) $r->id] = true;
            }
            $precedent = $r;
        }
        return $ko;
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function poste(int $id): PosteGarde030
    {
        $p = PosteGarde030::query()->find($id);
        if ($p === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        if (! $p->actif) {
            throw ValidationException::withMessages(['poste_id' => 'Ce poste est désactivé.']);
        }
        return $p;
    }

    private function jour(string $jour, bool $passeAutorise = true): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $jour);
        if ($d === false || $d->format('Y-m-d') !== $jour) {
            throw ValidationException::withMessages([$passeAutorise ? 'jour' : 'du' => 'Date invalide (AAAA-MM-JJ).']);
        }
        if ($jour < now()->subDays(31)->toDateString() || $jour > now()->addDays(366)->toDateString()) {
            throw ValidationException::withMessages([$passeAutorise ? 'jour' : 'du' => 'La date doit se situer entre 31 jours dans le passé et un an dans le futur.']);
        }
        return $jour;
    }

    /** @return array{debut: string, fin: string} */
    private function fenetre(string $jour, string $heureDebut, string $heureFin): array
    {
        foreach (['heure_debut' => $heureDebut, 'heure_fin' => $heureFin] as $champ => $h) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) {
                throw ValidationException::withMessages([$champ => 'Heure invalide (HH:MM).']);
            }
        }
        if ($heureDebut === $heureFin) {
            throw ValidationException::withMessages(['heure_fin' => 'La fin doit différer du début (une vacation de nuit se termine le lendemain).']);
        }
        return Calcul::fenetre($jour, $heureDebut.':00', $heureFin.':00');
    }

    private function instant(?string $instant): string
    {
        $maintenant = now()->format('Y-m-d H:i:s');
        if ($instant === null || trim($instant) === '') {
            return $maintenant;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($instant));
            if ($d !== false && $d->format($format) === trim($instant)) {
                $valeur = $d->format('Y-m-d H:i:s');
                if ($valeur > CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s')) {
                    throw ValidationException::withMessages(['instant' => 'Le pointage ne peut pas être dans le futur.']);
                }
                return $valeur;
            }
        }
        throw ValidationException::withMessages(['instant' => 'Date et heure invalides.']);
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif' => 'Motif obligatoire (3 à 300 caractères).']);
        }
        return $motif;
    }

    private function texte(mixed $v, int $max, string $champ): ?string
    {
        $t = trim((string) ($v ?? ''));
        if (mb_strlen($t) > $max) {
            throw ValidationException::withMessages([$champ => $max.' caractères maximum.']);
        }
        return $t === '' ? null : $t;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres, string $table = 'vacations_030'): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/RapportGarde030.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Vacation030;
use App\Support\CalculVacations030 as Calcul;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Heures prévues et prestées par poste et par agent sur un mois (base de contrôle et de facturation), et indicateurs du moment. */
final class RapportGarde030
{
    /**
     * @return array{mois: string, lignes: list<array<string, mixed>>, postes: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function heures(string $mois, ?int $posteId = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages(['mois' => 'Mois invalide (AAAA-MM).']);
        }
        $debut = CarbonImmutable::parse($mois.'-01')->startOfMonth();
        $q = Vacation030::query()->join('postes_garde_030 as p', 'p.id', '=', 'vacations_030.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')
            ->whereBetween('vacations_030.debut', [$debut->format('Y-m-d H:i:s'), $debut->endOfMonth()->format('Y-m-d H:i:s')])
            ->where('vacations_030.statut', '!=', 'annulee')
            ->select('vacations_030.*', 'p.nom as poste_nom', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'a.matricule')
            ->orderBy('p.nom')->orderBy('a.nom')->orderBy('vacations_030.debut');
        if ($posteId !== null) {
            $q->where('vacations_030.poste_id', $posteId);
        }
        $vide = static fn (): array => ['vacations' => 0, 'prevues_h' => 0.0, 'prestees_h' => 0.0, 'absences' => 0, 'retards' => 0, 'retard_min' => 0, 'a_pourvoir' => 0];
        $ajouter = static function (array &$cible, array $delta): void {
            foreach ($delta as $k => $x) {
                $cible[$k] = in_array($k, ['prevues_h', 'prestees_h'], true) ? round($cible[$k] + $x, 2) : $cible[$k] + $x;
            }
        };
        $lignes = [];
        $postes = [];
        $total = $vide();
        foreach ($q->get() as $v) {
            $cle = $v->poste_id.'|'.($v->agent_id ?? 0);
            $lignes[$cle] ??= ['poste' => $v->poste_nom, 'client' => $v->client_nom, 'agent' => $v->agent_id === null ? 'À pourvoir' : $v->agent_prenom.' '.$v->agent_nom,
                'matricule' => $v->matricule] + $vide();
            $postes[$v->poste_id] ??= ['poste' => $v->poste_nom, 'client' => $v->client_nom] + $vide();
            $delta = ['vacations' => 1, 'prevues_h' => Calcul::heures((string) $v->debut, (string) $v->fin)];
            if ($v->statut === 'terminee') {
                $delta['prestees_h'] = Calcul::heures((string) $v->arrivee_le, (string) $v->depart_le);
            }
            if ($v->statut === 'absente') {
                $delta['absences'] = 1;
            }
            if ($v->agent_id === null) {
                $delta['a_pourvoir'] = 1;
            }
            if ($v->arrivee_le !== null && Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le) > Calcul::TOLERANCE_RETARD_MIN) {
                $delta['retards'] = 1;
                $delta['retard_min'] = Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le);
            }
            $ajouter($lignes[$cle], $delta);
            $ajouter($postes[$v->poste_id], $delta);
            $ajouter($total, $delta);
        }
        return ['mois' => $mois, 'lignes' => array_values($lignes), 'postes' => array_values($postes), 'total' => $total];
    }

    /** CSV pour tableur français : séparateur « ; », encodage UTF-8 avec BOM, décimales à la virgule. */
    public function csv(array $rapport): string
    {
        $f = static fn (float $h): string => number_format($h, 2, ',', '');
        $texte = static fn (?string $s): string => '"'.str_replace('"', '""', ltrim((string) $s, "=+-@\t\r")).'"';
        $sortie = "\xEF\xBB\xBF".implode(';', ['Mois', 'Poste', 'Client', 'Agent', 'Matricule', 'Vacations', 'Heures prévues', 'Heures prestées', 'Absences', 'Retards', 'Minutes de retard'])."\r\n";
        foreach ($rapport['lignes'] as $l) {
            $sortie .= implode(';', [$rapport['mois'], $texte($l['poste']), $texte($l['client']), $texte($l['agent']), $texte($l['matricule']), $l['vacations'],
                $f($l['prevues_h']), $f($l['prestees_h']), $l['absences'], $l['retards'], $l['retard_min']])."\r\n";
        }
        $t = $rapport['total'];
        return $sortie.implode(';', [$rapport['mois'], '"TOTAL"', '""', '""', '""', $t['vacations'], $f($t['prevues_h']), $f($t['prestees_h']), $t['absences'], $t['retards'], $t['retard_min']])."\r\n";
    }

    /** @return array<string, int|float> */
    public function indicateurs(): array
    {
        $maintenant = CarbonImmutable::now();
        $v = static fn () => Vacation030::query();
        $mois = $maintenant->startOfMonth();
        $prestees = $v()->where('statut', 'terminee')->whereBetween('debut', [$mois->format('Y-m-d H:i:s'), $mois->endOfMonth()->format('Y-m-d H:i:s')])
            ->selectRaw('COALESCE(SUM(TIMESTAMPDIFF(MINUTE, arrivee_le, depart_le)), 0) AS m')->value('m');
        return [
            'en_service' => $v()->where('statut', 'en_cours')->count(),
            'aujourdhui' => $v()->where('statut', '!=', 'annulee')->whereBetween('debut', [$maintenant->toDateString().' 00:00:00', $maintenant->toDateString().' 23:59:59'])->count(),
            'a_pourvoir_7j' => $v()->where('statut', 'planifiee')->whereNull('agent_id')->whereBetween('debut', [$maintenant->format('Y-m-d H:i:s'), $maintenant->addDays(7)->format('Y-m-d H:i:s')])->count(),
            'non_pointees' => $v()->where('statut', 'planifiee')->whereNotNull('agent_id')->where('debut', '<', $maintenant->subMinutes(Calcul::TOLERANCE_RETARD_MIN)->format('Y-m-d H:i:s'))
                ->where('fin', '>', $maintenant->format('Y-m-d H:i:s'))->count(),
            'habilitations_proches' => app(AgentsGarde030::class)->habilitationsProches()->count(),
            'heures_mois' => round(((int) $prestees) / 60, 2),
        ];
    }
}
```

### FILE: app/Http/Requests/GestionGarde030Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesGardiennage030;
use Illuminate\Foundation\Http\FormRequest;

/** Agents et postes de garde : réservé à la direction. Le contrôle de fond (champs, appartenance, unicité) est fait par les services. */
final class GestionGarde030Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesGardiennage030::gerer($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
```

### FILE: app/Http/Requests/PlanificationGarde030Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesGardiennage030;
use Illuminate\Foundation\Http\FormRequest;

/** Planning et pointage : direction et stock. Le contrôle de fond (dates, habilitation, chevauchements) est fait par le service. */
final class PlanificationGarde030Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesGardiennage030::planifier($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
```

### FILE: app/Http/Controllers/AgentsGarde030Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\Agent030;
use App\Services\AgentsGarde030;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AgentsGarde030Controller extends Controller
{
    private const CHAMPS = ['matricule', 'nom', 'prenom', 'telephone', 'user_id', 'qualification', 'habilitation_jusqu_au', 'date_entree', 'observations'];

    public function index(Request $request, AgentsGarde030 $agents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(AgentsGarde030::STATUTS))], 'q' => ['nullable', 'string', 'max:60']]);
        return view('gardiennage030.agents', ['agents' => $agents->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'statuts' => AgentsGarde030::STATUTS, 'aujourdhui' => now()->toDateString(),
            'proche' => now()->addDays(AgentsGarde030::HABILITATION_PROCHE_JOURS)->toDateString()]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage030.agent_formulaire', ['agent' => null, 'valeurs' => ['date_entree' => now()->toDateString()], 'utilisateurs' => $this->utilisateurs($request)]);
    }

    public function store(GestionGarde030Request $request, AgentsGarde030 $agents): RedirectResponse
    {
        $a = $agents->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.agents')->with('succes', 'Agent '.$a->prenom.' '.$a->nom.' enregistré.');
    }

    public function edit(Request $request, int $agent): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $a = Agent030::query()->findOrFail($agent);
        return view('gardiennage030.agent_formulaire', ['agent' => $a, 'valeurs' => $a->getAttributes(), 'utilisateurs' => $this->utilisateurs($request)]);
    }

    public function update(GestionGarde030Request $request, int $agent, AgentsGarde030 $agents): RedirectResponse
    {
        $agents->modifier($request->user(), $agent, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.agents')->with('succes', 'Fiche agent mise à jour.');
    }

    public function statut(GestionGarde030Request $request, int $agent, AgentsGarde030 $agents): RedirectResponse
    {
        $agents->changerStatut($request->user(), $agent, (string) $request->input('statut'), $request->input('date_sortie'));
        return redirect()->route('operations.garde.agents')->with('succes', 'Statut de l’agent enregistré.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function utilisateurs(Request $request)
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id($request->user()))
            ->whereNull('us.mandat_id')->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }
}
```

### FILE: app/Http/Controllers/PostesGarde030Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\PosteGarde030;
use App\Services\PostesGarde030;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PostesGarde030Controller extends Controller
{
    private const CHAMPS = ['client_id', 'site_client_id', 'contrat_id', 'nom', 'type', 'consignes', 'effectif_requis'];

    public function index(Request $request, PostesGarde030 $postes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['actif' => ['nullable', 'in:0,1'], 'client_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:60']]);
        return view('gardiennage030.postes', ['postes' => $postes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'types' => PostesGarde030::TYPES, 'clients' => $this->listes($request)['clients']]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage030.poste_formulaire', $this->listes($request) + ['poste' => null, 'valeurs' => ['type' => 'gardiennage', 'effectif_requis' => 1], 'types' => PostesGarde030::TYPES]);
    }

    public function store(GestionGarde030Request $request, PostesGarde030 $postes): RedirectResponse
    {
        $p = $postes->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.postes')->with('succes', 'Poste « '.$p->nom.' » enregistré.');
    }

    public function edit(Request $request, int $poste): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $p = PosteGarde030::query()->findOrFail($poste);
        return view('gardiennage030.poste_formulaire', $this->listes($request) + ['poste' => $p, 'valeurs' => $p->getAttributes(), 'types' => PostesGarde030::TYPES]);
    }

    public function update(GestionGarde030Request $request, int $poste, PostesGarde030 $postes): RedirectResponse
    {
        $postes->modifier($request->user(), $poste, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.postes')->with('succes', 'Poste mis à jour.');
    }

    public function basculer(GestionGarde030Request $request, int $poste, PostesGarde030 $postes): RedirectResponse
    {
        $postes->basculer($request->user(), $poste, $request->boolean('actif'));
        return redirect()->route('operations.garde.postes')->with('succes', $request->boolean('actif') ? 'Poste réactivé.' : 'Poste désactivé.');
    }

    /** @return array<string, mixed> */
    private function listes(Request $request): array
    {
        $s = SocieteActive::id($request->user());
        return [
            'clients' => DB::table('clients')->where('societe_id', $s)->orderBy('nom')->limit(500)->get(['id', 'nom']),
            'sites' => DB::table('sites_clients as si')->join('clients as c', 'c.id', '=', 'si.client_id')->where('si.societe_id', $s)->orderBy('c.nom')->orderBy('si.nom')->limit(1000)->get(['si.id', 'si.nom', 'c.nom as client_nom']),
            'contrats' => DB::table('contrats_clients')->where('societe_id', $s)->orderBy('reference')->limit(1000)->get(['id', 'reference', 'objet']),
        ];
    }
}
```

### FILE: app/Http/Controllers/VacationsGarde030Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\PosteGarde030;
use App\Services\VacationsGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class VacationsGarde030Controller extends Controller
{
    public function planning(Request $request, VacationsGarde030 $vacations): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'poste_id' => ['nullable', 'integer'], 'agent_id' => ['nullable', 'integer']]);
        $date = $f['date'] ?? now()->toDateString();
        return view('gardiennage030.planning', [
            'planning' => $vacations->semaine($date, isset($f['poste_id']) ? (int) $f['poste_id'] : null, isset($f['agent_id']) ? (int) $f['agent_id'] : null),
            'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom']), 'agents' => $vacations->agentsActifs(),
            'filtres' => $f, 'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'aujourdhui' => now()->toDateString(), 'statuts' => VacationsGarde030::STATUTS,
        ]);
    }

    public function creer(PlanificationGarde030Request $request, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->creer($request->user(), $request->all());
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Vacation créée.');
    }

    public function generer(PlanificationGarde030Request $request, VacationsGarde030 $vacations): RedirectResponse
    {
        $r = $vacations->generer($request->user(), $request->all());
        return $this->retour($request, (string) $request->input('du'), $r['creees'].' vacation(s) à pourvoir créée(s) ('.$r['existantes'].' déjà existante(s)).');
    }

    public function affecter(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $agent = $request->input('agent_id');
        $v = $vacations->affecter($request->user(), $vacation, $agent === null || $agent === '' ? null : (int) $agent);
        return $this->retour($request, substr((string) $v->debut, 0, 10), $v->agent_id === null ? 'Vacation remise à pourvoir.' : 'Agent affecté.');
    }

    public function arrivee(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->pointerArrivee($request->user(), $vacation, $request->input('instant'));
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Arrivée pointée.');
    }

    public function depart(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->pointerDepart($request->user(), $vacation, $request->input('instant'));
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Départ pointé.');
    }

    public function absent(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $rempl = $request->input('remplacant_id');
        $nouvelle = $vacations->marquerAbsent($request->user(), $vacation, (string) $request->input('motif'), $rempl === null || $rempl === '' ? null : (int) $rempl);
        return $this->retour($request, (string) $request->input('date', now()->toDateString()), $nouvelle === null ? 'Absence enregistrée.' : 'Absence enregistrée et remplaçant affecté.');
    }

    public function annuler(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $vacations->annuler($request->user(), $vacation, (string) $request->input('motif'));
        return $this->retour($request, (string) $request->input('date', now()->toDateString()), 'Vacation annulée.');
    }

    private function retour(Request $request, string $date, string $message): RedirectResponse
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : now()->toDateString();
        return redirect()->route('operations.garde.planning', array_filter(['date' => $request->input('date', $date), 'poste_id' => $request->input('poste_filtre')]))->with('succes', $message);
    }
}
```

### FILE: app/Http/Controllers/TableauGarde030Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AgentsGarde030;
use App\Services\RapportGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class TableauGarde030Controller extends Controller
{
    public function index(Request $request, RapportGarde030 $rapport, AgentsGarde030 $agents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        return view('gardiennage030.tableau', ['i' => $rapport->indicateurs(), 'habilitations' => $agents->habilitationsProches()->limit(15)->get(), 'aujourdhui' => now()->toDateString(),
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function rapport(Request $request, RapportGarde030 $rapport): View|Response
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'poste_id' => ['nullable', 'integer'], 'format' => ['nullable', 'in:csv']]);
        $r = $rapport->heures($f['mois'] ?? now()->format('Y-m'), isset($f['poste_id']) ? (int) $f['poste_id'] : null);
        if (($f['format'] ?? null) === 'csv') {
            return response($rapport->csv($r), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="heures-gardiennage-'.$r['mois'].'.csv"']);
        }
        return view('gardiennage030.rapport', ['r' => $r, 'filtres' => $f, 'postes' => \App\Models\PosteGarde030::query()->orderBy('nom')->get(['id', 'nom'])]);
    }
}
```

### FILE: app/Providers/Gardiennage030ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Gardiennage (030) : enregistre les routes du module sans toucher au bootstrap de l'application. */
final class Gardiennage030ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/gardiennage030.php'))) {
            Route::middleware('web')->group(base_path('routes/gardiennage030.php'));
        }
    }
}
```

### FILE: routes/gardiennage030.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\AgentsGarde030Controller as Agents;
use App\Http\Controllers\PostesGarde030Controller as Postes;
use App\Http\Controllers\TableauGarde030Controller as Tableau;
use App\Http\Controllers\VacationsGarde030Controller as Vacations;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Les noms « operations.garde.* » rattachent ces routes au module
// « operations » du commutateur 022 ; mêmes protections que le reste de l'application (les droits fins sont dans AccesGardiennage030).
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');
        Route::get('/rapport', [Tableau::class, 'rapport'])->name('rapport');

        Route::get('/agents', [Agents::class, 'index'])->name('agents');
        Route::get('/agents/nouveau', [Agents::class, 'create'])->name('agents.create');
        Route::post('/agents', [Agents::class, 'store'])->name('agents.store');
        Route::get('/agents/{agent}/modifier', [Agents::class, 'edit'])->whereNumber('agent')->name('agents.edit');
        Route::put('/agents/{agent}', [Agents::class, 'update'])->whereNumber('agent')->name('agents.update');
        Route::post('/agents/{agent}/statut', [Agents::class, 'statut'])->whereNumber('agent')->name('agents.statut');

        Route::get('/postes', [Postes::class, 'index'])->name('postes');
        Route::get('/postes/nouveau', [Postes::class, 'create'])->name('postes.create');
        Route::post('/postes', [Postes::class, 'store'])->name('postes.store');
        Route::get('/postes/{poste}/modifier', [Postes::class, 'edit'])->whereNumber('poste')->name('postes.edit');
        Route::put('/postes/{poste}', [Postes::class, 'update'])->whereNumber('poste')->name('postes.update');
        Route::post('/postes/{poste}/bascule', [Postes::class, 'basculer'])->whereNumber('poste')->name('postes.bascule');

        Route::get('/planning', [Vacations::class, 'planning'])->name('planning');
        Route::post('/vacations', [Vacations::class, 'creer'])->name('vacations.creer');
        Route::post('/vacations/generer', [Vacations::class, 'generer'])->name('vacations.generer');
        Route::post('/vacations/{vacation}/affecter', [Vacations::class, 'affecter'])->whereNumber('vacation')->name('vacations.affecter');
        Route::post('/vacations/{vacation}/arrivee', [Vacations::class, 'arrivee'])->whereNumber('vacation')->name('vacations.arrivee');
        Route::post('/vacations/{vacation}/depart', [Vacations::class, 'depart'])->whereNumber('vacation')->name('vacations.depart');
        Route::post('/vacations/{vacation}/absent', [Vacations::class, 'absent'])->whereNumber('vacation')->name('vacations.absent');
        Route::post('/vacations/{vacation}/annuler', [Vacations::class, 'annuler'])->whereNumber('vacation')->name('vacations.annuler');
    });
```

### FILE: resources/views/gardiennage030/tableau.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Gardiennage')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete">
        <h1>Gardiennage — effectifs et présence</h1>
        <p class="x28-actions">
            <a class="x28-bouton" href="{{ route('operations.garde.planning') }}">Planning des vacations</a>
            <a class="x28-bouton" href="{{ route('operations.garde.agents') }}">Agents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.postes') }}">Postes de garde</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a>
        </p>
    </div>
    <section class="x28-panel">
        <div class="x28-kpis">
            <div><span>Agents en service</span><strong>{{ $i['en_service'] }}</strong></div>
            <div><span>Vacations aujourd’hui</span><strong>{{ $i['aujourdhui'] }}</strong></div>
            <div><span>À pourvoir (7 jours)</span><strong class="{{ $i['a_pourvoir_7j'] > 0 ? 'x30-note-alerte' : '' }}">{{ $i['a_pourvoir_7j'] }}</strong></div>
            <div><span>Non pointées</span><strong class="{{ $i['non_pointees'] > 0 ? 'x30-alerte' : '' }}">{{ $i['non_pointees'] }}</strong><small>agent affecté, pas arrivé après 15 min</small></div>
            <div><span>Habilitations à renouveler</span><strong class="{{ $i['habilitations_proches'] > 0 ? 'x30-note-alerte' : '' }}">{{ $i['habilitations_proches'] }}</strong><small>expirées ou sous 30 jours</small></div>
            <div><span>Heures prestées ce mois</span><strong>{{ number_format((float) $i['heures_mois'], 1, ',', ' ') }} h</strong></div>
        </div>
    </section>
    @if(count($habilitations) > 0)
    <section class="x28-panel">
        <h2>Habilitations à renouveler</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Agent</th><th>Matricule</th><th>Qualification</th><th>Expire le</th></tr></thead>
            <tbody>
            @foreach($habilitations as $a)
                <tr><td>{{ $a->prenom }} {{ $a->nom }}</td><td>{{ $a->matricule }}</td><td>{{ $a->qualification ?? '—' }}</td>
                    <td class="{{ $a->habilitation_jusqu_au < $aujourdhui ? 'x30-alerte' : 'x30-note-alerte' }}">{{ $a->habilitation_jusqu_au }}@if($a->habilitation_jusqu_au < $aujourdhui) (expirée : plus d’affectation possible)@endif</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @endif
    <p class="x28-note">Un agent dont l’habilitation expire avant la fin d’une vacation ne peut pas y être affecté. Les données des agents sont réservées aux membres de la société (jamais aux prestataires en mandat).</p>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/agents.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Agents de sécurité')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Agents de sécurité</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.agents.create') }}">Nouvel agent</a>@endif <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.agents') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Nom, prénom, matricule"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Agent</th><th>Téléphone</th><th>Qualification</th><th>Habilitation</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($agents as $a)
                <tr>
                    <td>{{ $a->matricule }}</td><td>{{ $a->prenom }} {{ $a->nom }}</td><td>{{ $a->telephone ?? '—' }}</td><td>{{ $a->qualification ?? '—' }}</td>
                    <td class="{{ $a->habilitation_jusqu_au !== null && $a->habilitation_jusqu_au < $aujourdhui ? 'x30-alerte' : ($a->habilitation_jusqu_au !== null && $a->habilitation_jusqu_au <= $proche ? 'x30-note-alerte' : '') }}">{{ $a->habilitation_jusqu_au ?? '—' }}</td>
                    <td><span class="x28-statut x30-statut-{{ $a->statut }}">{{ $statuts[$a->statut] }}</span>@if($a->date_sortie) <small>({{ $a->date_sortie }})</small>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.agents.edit', $a->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.agents.statut', $a->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $a->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun agent.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $agents->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/agent_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $agent === null ? 'Nouvel agent' : 'Modifier l’agent')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $agent === null ? 'Nouvel agent' : 'Modifier l’agent' }}</h1>
    <p class="x28-note">Données minimales : aucune pièce d’identité ni information de paie n’est enregistrée ici.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $agent === null ? route('operations.garde.agents.store') : route('operations.garde.agents.update', $agent->id) }}" class="x28-form">@csrf
        @if($agent !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Matricule<input type="text" name="matricule" maxlength="30" value="{{ $v('matricule') }}" required></label>
            <label>Nom<input type="text" name="nom" maxlength="100" value="{{ $v('nom') }}" required></label>
            <label>Prénom<input type="text" name="prenom" maxlength="100" value="{{ $v('prenom') }}" required></label>
            <label>Téléphone<input type="text" name="telephone" maxlength="40" value="{{ $v('telephone') }}"></label>
            <label>Compte utilisateur (facultatif)<select name="user_id"><option value="">—</option>@foreach($utilisateurs as $u)<option value="{{ $u->id }}" @selected((int) $v('user_id') === (int) $u->id)>{{ $u->nom }}</option>@endforeach</select></label>
            <label>Qualification (ex. SSIAP 1, SST)<input type="text" name="qualification" maxlength="200" value="{{ $v('qualification') }}"></label>
            <label>Habilitation valable jusqu’au<input type="date" name="habilitation_jusqu_au" value="{{ $v('habilitation_jusqu_au') }}"></label>
            <label>Date d’entrée<input type="date" name="date_entree" value="{{ $v('date_entree') }}" required></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.agents') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/postes.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Postes de garde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Postes de garde</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.postes.create') }}">Nouveau poste</a>@endif <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.postes') }}" class="x28-filtres">
            <label>Client<select name="client_id"><option value="">Tous</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) ($filtres['client_id'] ?? 0) === (int) $c->id)>{{ $c->nom }}</option>@endforeach</select></label>
            <label>État<select name="actif"><option value="">Tous</option><option value="1" @selected(($filtres['actif'] ?? '') === '1')>Actifs</option><option value="0" @selected(($filtres['actif'] ?? '') === '0')>Désactivés</option></select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Poste</th><th>Client · site</th><th>Type</th><th>Effectif</th><th>Vacations à venir</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($postes as $p)
                <tr>
                    <td>{{ $p->nom }}@if($p->consignes)<br><small>{{ \Illuminate\Support\Str::limit($p->consignes, 90) }}</small>@endif</td>
                    <td>{{ $p->client_nom }}@if($p->site_nom) · {{ $p->site_nom }}@endif</td><td>{{ $types[$p->type] }}</td><td>{{ $p->effectif_requis }}</td><td>{{ $p->vacations_a_venir }}</td>
                    <td>{{ $p->actif ? 'Actif' : 'Désactivé' }}</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.postes.edit', $p->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.postes.bascule', $p->id) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $p->actif ? 0 : 1 }}"><button type="submit">{{ $p->actif ? 'Désactiver' : 'Réactiver' }}</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun poste de garde.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $postes->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/poste_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $poste === null ? 'Nouveau poste de garde' : 'Modifier le poste')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $poste === null ? 'Nouveau poste de garde' : 'Modifier le poste' }}</h1>
    <p class="x28-note">Ne saisissez aucun mot de passe ni code d’accès dans les consignes.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $poste === null ? route('operations.garde.postes.store') : route('operations.garde.postes.update', $poste->id) }}" class="x28-form">@csrf
        @if($poste !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            @if($poste === null)
                <label>Client<select name="client_id" required><option value="">—</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) $v('client_id') === (int) $c->id)>{{ $c->nom }}</option>@endforeach</select></label>
            @else
                <input type="hidden" name="client_id" value="{{ $poste->client_id }}">
                <p class="x28-large">Client : <strong>{{ $clients->firstWhere('id', $poste->client_id)?->nom }}</strong> (ne se modifie pas)</p>
            @endif
            <label>Site<select name="site_client_id"><option value="">—</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) $v('site_client_id') === (int) $s->id)>{{ $s->client_nom }} · {{ $s->nom }}</option>@endforeach</select></label>
            <label>Contrat<select name="contrat_id"><option value="">—</option>@foreach($contrats as $k)<option value="{{ $k->id }}" @selected((int) $v('contrat_id') === (int) $k->id)>{{ $k->reference }} — {{ $k->objet }}</option>@endforeach</select></label>
            <label>Nom du poste<input type="text" name="nom" maxlength="150" value="{{ $v('nom') }}" required></label>
            <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type', 'gardiennage') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Effectif requis<input type="number" name="effectif_requis" min="1" max="50" value="{{ $v('effectif_requis', 1) }}" required></label>
            <label class="x28-large">Consignes<textarea name="consignes" rows="4" maxlength="5000">{{ $v('consignes') }}</textarea></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.postes') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/planning.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Planning des vacations')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude029.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $s = $planning['semaine'];
    $noms = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
    $query = fn (string $d) => array_filter(['date' => $d, 'poste_id' => $filtres['poste_id'] ?? null, 'agent_id' => $filtres['agent_id'] ?? null]);
    $t = $planning['totaux'];
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Planning des vacations</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a> <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="x28-panel">
        <div class="x28-nav-semaine">
            <a class="x28-bouton" href="{{ route('operations.garde.planning', $query($s['precedente'])) }}">← Semaine précédente</a>
            <strong>Du {{ \Carbon\Carbon::parse($s['debut'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($s['fin'])->format('d/m/Y') }}</strong>
            <a class="x28-bouton" href="{{ route('operations.garde.planning', $query($s['suivante'])) }}">Semaine suivante →</a>
            <form method="GET" action="{{ route('operations.garde.planning') }}" class="x28-inline">
                <input type="hidden" name="date" value="{{ $s['debut'] }}">
                <select name="poste_id" aria-label="Poste"><option value="">Tous les postes</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select>
                <select name="agent_id" aria-label="Agent"><option value="">Tous les agents</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['agent_id'] ?? 0) === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select>
                <button type="submit">Filtrer</button>
            </form>
        </div>
        <p>{{ $t['vacations'] }} vacation(s)
            @if($t['a_pourvoir'] > 0) — <strong class="x30-note-alerte">{{ $t['a_pourvoir'] }} à pourvoir</strong>@endif
            @if($t['non_pointees'] > 0) — <strong class="x30-alerte">{{ $t['non_pointees'] }} non pointée(s)</strong>@endif
            @if($t['repos'] > 0) — <strong class="x30-note-alerte">{{ $t['repos'] }} avec repos de moins de 11 h</strong>@endif
            @if($t['absences'] > 0) — {{ $t['absences'] }} absence(s)@endif</p>
        @if(count($planning['surcharge']) > 0)
        <p class="x30-note-alerte">Plus de 48 h cette semaine : @foreach($planning['surcharge'] as $x){{ $x['nom'] }} ({{ number_format($x['heures'], 1, ',', ' ') }} h)@if(! $loop->last), @endif @endforeach</p>
        @endif
    </section>

    @if($peutPlanifier)
    <section class="x28-panel">
        <details><summary><strong>Créer une vacation</strong></summary>
            <form method="POST" action="{{ route('operations.garde.vacations.creer') }}" class="x28-bloc">@csrf
                <input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}">{{ $p->nom }}</option>@endforeach</select></label>
                <label>Jour<input type="date" name="jour" value="{{ $aujourdhui }}" required></label>
                <label>De<input type="time" name="heure_debut" value="18:00" required></label>
                <label>À (le lendemain si plus tôt)<input type="time" name="heure_fin" value="06:00" required></label>
                <label>Agent (facultatif)<select name="agent_id"><option value="">À pourvoir</option>@foreach($agents as $a)<option value="{{ $a->id }}">{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <button type="submit">Créer</button>
            </form>
        </details>
        <details><summary><strong>Générer des vacations en série</strong></summary>
            <form method="POST" action="{{ route('operations.garde.vacations.generer') }}" class="x28-bloc">@csrf
                <input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}">{{ $p->nom }}</option>@endforeach</select></label>
                <label>Du<input type="date" name="du" value="{{ $s['debut'] }}" required></label>
                <label>Au<input type="date" name="au" value="{{ $s['fin'] }}" required></label>
                <label>De<input type="time" name="heure_debut" value="18:00" required></label>
                <label>À<input type="time" name="heure_fin" value="06:00" required></label>
                <label>Agents par créneau<input type="number" name="nombre" min="1" max="20" value="1"></label>
                <fieldset><legend>Jours</legend>@foreach([1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'] as $n => $l)<label class="x28-case"><input type="checkbox" name="jours[]" value="{{ $n }}" @checked($n <= 5)> {{ $l }}</label>@endforeach</fieldset>
                <button type="submit">Générer</button>
            </form>
            <p class="x28-note">Les vacations créées sont « à pourvoir » ; l’opération peut être rejouée sans créer de doublons.</p>
        </details>
    </section>
    @endif

    @forelse($planning['postes'] as $poste)
    <section class="x28-panel">
        <h2>{{ $poste['nom'] }} <small>— {{ $poste['client'] }} · effectif requis {{ $poste['effectif_requis'] }}@if($poste['a_pourvoir'] > 0) · <span class="x30-note-alerte">{{ $poste['a_pourvoir'] }} à pourvoir</span>@endif</small></h2>
        <div class="x28-scroll"><table class="x28-planning">
            <thead><tr>@foreach($s['jours'] as $i => $j)<th>{{ $noms[$i] }} {{ \Carbon\Carbon::parse($j)->format('d/m') }}</th>@endforeach</tr></thead>
            <tbody><tr>
                @foreach($s['jours'] as $j)
                <td class="{{ $j === $aujourdhui ? 'x28-aujourdhui' : '' }}">
                    @foreach($poste['jours'][$j] as $c)
                    <div class="x30-carte x30-carte-{{ $c['statut'] }}">
                        <strong>{{ $c['heure_debut'] }}–{{ $c['heure_fin'] }}</strong> <small>{{ number_format($c['heures'], 1, ',', ' ') }} h · {{ $statuts[$c['statut']] }}</small>
                        @if($c['a_pourvoir'])<span class="x30-pourvoir">À POURVOIR</span>
                        @elseif($c['agent'])<span>{{ $c['agent'] }}</span>@endif
                        @if($c['arrivee_le'])<small>Arrivée {{ substr($c['arrivee_le'], 11, 5) }}@if($c['depart_le']) · départ {{ substr($c['depart_le'], 11, 5) }}@endif</small>@endif
                        @if($c['en_retard'])<small class="x30-alerte">Retard : {{ $c['retard_min'] }} min</small>@endif
                        @if($c['non_pointee'])<small class="x30-alerte">Non pointée</small>@endif
                        @if($c['repos_insuffisant'])<small class="x30-note-alerte">Repos de moins de 11 h</small>@endif
                        @if($c['observations'])<small>{{ $c['observations'] }}</small>@endif
                        @if($peutPlanifier && $c['statut'] === 'planifiee')
                        <details><summary>Actions</summary>
                            <form method="POST" action="{{ route('operations.garde.vacations.affecter', $c['id']) }}">@csrf
                                <input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <select name="agent_id" aria-label="Agent"><option value="">À pourvoir</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) $c['agent_id'] === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select>
                                <button type="submit">Affecter</button></form>
                            @if($c['agent_id'])
                            <form method="POST" action="{{ route('operations.garde.vacations.arrivee', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="datetime-local" name="instant" aria-label="Heure d’arrivée (maintenant si vide)"><button type="submit">Pointer l’arrivée</button></form>
                            <form method="POST" action="{{ route('operations.garde.vacations.absent', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="text" name="motif" placeholder="Motif de l’absence" minlength="3" maxlength="300" required aria-label="Motif de l’absence">
                                <select name="remplacant_id" aria-label="Remplaçant"><option value="">Sans remplaçant</option>@foreach($agents as $a)@if((int) $a->id !== (int) $c['agent_id'])<option value="{{ $a->id }}">{{ $a->prenom }} {{ $a->nom }}</option>@endif @endforeach</select>
                                <button type="submit">Déclarer l’absence</button></form>
                            @endif
                            <form method="POST" action="{{ route('operations.garde.vacations.annuler', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="text" name="motif" placeholder="Motif de l’annulation" minlength="3" maxlength="300" required aria-label="Motif de l’annulation"><button type="submit">Annuler la vacation</button></form>
                        </details>
                        @elseif($peutPlanifier && $c['statut'] === 'en_cours')
                        <details><summary>Actions</summary>
                            <form method="POST" action="{{ route('operations.garde.vacations.depart', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="datetime-local" name="instant" aria-label="Heure de départ (maintenant si vide)"><button type="submit">Pointer le départ</button></form>
                        </details>
                        @endif
                    </div>
                    @endforeach
                </td>
                @endforeach
            </tr></tbody>
        </table></div>
    </section>
    @empty
    <section class="x28-panel"><p>Aucune vacation cette semaine. @if($peutPlanifier) Créez-en une ou générez-en en série ci-dessus. @endif</p></section>
    @endforelse
</main>
@endsection
```

### FILE: resources/views/gardiennage030/rapport.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Heures prestées')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $h = fn ($v) => number_format((float) $v, 2, ',', ' '); $csv = array_filter(['mois' => $r['mois'], 'poste_id' => $filtres['poste_id'] ?? null, 'format' => 'csv']); @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Heures prestées — {{ $r['mois'] }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.rapport', $csv) }}">Exporter en CSV</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    <p class="x28-note">Heures prévues d’après le planning ; heures prestées d’après les pointages d’arrivée et de départ des vacations terminées. Un retard est compté au-delà de 15 minutes de tolérance.</p>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.rapport') }}" class="x28-filtres">
            <label>Mois<input type="month" name="mois" value="{{ $r['mois'] }}"></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Poste</th><th>Agent</th><th>Vacations</th><th>Heures prévues</th><th>Heures prestées</th><th>Absences</th><th>Retards</th><th>Minutes de retard</th></tr></thead>
            <tbody>
            @forelse($r['lignes'] as $l)
                <tr><td>{{ $l['poste'] }}<br><small>{{ $l['client'] }}</small></td><td>{{ $l['agent'] }}@if($l['matricule']) <small>({{ $l['matricule'] }})</small>@endif</td>
                    <td>{{ $l['vacations'] }}</td><td>{{ $h($l['prevues_h']) }}</td><td>{{ $h($l['prestees_h']) }}</td><td>{{ $l['absences'] }}</td><td>{{ $l['retards'] }}</td><td>{{ $l['retard_min'] }}</td></tr>
            @empty
                <tr><td colspan="8">Aucune vacation ce mois-ci.</td></tr>
            @endforelse
            </tbody>
            @if(count($r['lignes']) > 0)
            <tfoot><tr><th colspan="2">Total</th><th>{{ $r['total']['vacations'] }}</th><th>{{ $h($r['total']['prevues_h']) }}</th><th>{{ $h($r['total']['prestees_h']) }}</th><th>{{ $r['total']['absences'] }}</th><th>{{ $r['total']['retards'] }}</th><th>{{ $r['total']['retard_min'] }}</th></tr></tfoot>
            @endif
        </table></div>
    </section>
</main>
@endsection
```

### FILE: public/css/fortitude030.css | MODE: create
```css
/* Gardiennage (Sentinel) — complète fortitude028.css et fortitude029.css. */
.x30-statut-planifiee{background:#eef3fb;border-color:#c3d3ee}.x30-statut-en_cours{background:#e8f5ec;border-color:#b9dcc4}
.x30-statut-terminee{background:#eef0f2;border-color:#c5ccd3;color:#59687b}.x30-statut-absente{background:#fdecec;border-color:#f0bcbc}
.x30-statut-actif{background:#e8f5ec;border-color:#b9dcc4}.x30-statut-suspendu{background:#fff4e0;border-color:#f1d49a}.x30-statut-sorti{background:#eef0f2;border-color:#c5ccd3}
.x30-pourvoir{background:#fff4e0;border:1px dashed #d9a441;border-radius:6px;padding:4px 6px;font-weight:600}
.x30-alerte{color:#a32a2a;font-weight:600}.x30-note-alerte{color:#9a6200;font-weight:600}
.x30-carte{border:1px solid #cfd7df;border-left:4px solid #3b6ea5;border-radius:6px;padding:5px 6px;margin-bottom:6px;background:#fff;font-size:.8rem}
.x30-carte-en_cours{border-left-color:#2f8a4f}.x30-carte-terminee{opacity:.7;border-left-color:#6b8f71}.x30-carte-absente{border-left-color:#c0392b;background:#fff5f4}
.x30-carte small{display:block;color:#59687b}.x30-carte details{margin-top:4px}.x30-carte form{display:grid;gap:4px;margin-top:4px}
```

### FILE: apply_edits_030.php | MODE: create
```php
<?php
declare(strict_types=1);
/**
 * Modification ciblée d'un fichier existant pour la livraison 030 (gardiennage) : enregistrement du fournisseur de routes dans bootstrap/providers.php.
 * - Validation de l'ancre avant toute écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées. Sauvegarde dans .fortitude_backups/edits030_<horodatage>/.
 * À lancer après « php artisan migrate ».
 */
$ancreFournisseur = <<<'TXT'
    AppServiceProvider::class,
TXT;
$fournisseur = <<<'TXT'
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
TXT;

$edits = [
    ['bootstrap/providers.php', 'Gardiennage030ServiceProvider', $ancreFournisseur, $fournisseur],
];

$racine = __DIR__;
$plan = [];
$erreurs = [];
foreach (array_map(static fn (array $e): array => $e + [4 => false], $edits) as [$rel, $marqueur, $cherche, $remplace, $optionnel]) {
    $chemin = $racine.'/'.$rel;
    if (! is_file($chemin)) {
        if ($optionnel) { echo "Ignoré (fichier absent) : $rel\n"; continue; }
        $erreurs[] = "Fichier introuvable : $rel"; continue;
    }
    $contenu = $plan[$rel]['contenu'] ?? (string) file_get_contents($chemin);
    $plan[$rel]['origine'] ??= (string) file_get_contents($chemin);
    if (str_contains($contenu, $marqueur)) {
        echo "Déjà appliqué : $rel (".substr($marqueur, 0, 40).")\n";
        $plan[$rel]['contenu'] = $contenu;
        continue;
    }
    // Ancre tolérante aux fins de ligne mélangées (LF et CRLF dans un même fichier).
    $motif = '/'.implode('\r?\n', array_map(static fn (string $l): string => preg_quote($l, '/'), explode("\n", $cherche))).'/';
    $nb = preg_match_all($motif, $contenu, $trouve, PREG_OFFSET_CAPTURE);
    if ($nb !== 1) { $erreurs[] = "Ancre introuvable ou ambiguë ($nb occurrence(s)) dans $rel : ".substr($cherche, 0, 60); continue; }
    [$texte, $debut] = $trouve[0][0];
    $fin = $debut + strlen($texte);
    $eol = (str_contains($texte, "\r\n") || substr($contenu, $fin, 2) === "\r\n") ? "\r\n" : "\n";
    $nouveau = str_replace("\n", $eol, str_replace("\r\n", "\n", $remplace));
    $plan[$rel]['contenu'] = substr($contenu, 0, $debut).$nouveau.substr($contenu, $fin);
    echo "À modifier : $rel\n";
}
if ($erreurs !== []) {
    fwrite(STDERR, "ABANDON, aucun fichier modifié :\n- ".implode("\n- ", $erreurs)."\n");
    exit(1);
}
$dir = $racine.'/.fortitude_backups/edits030_'.date('Ymd_His');
$ecrits = 0;
foreach ($plan as $rel => $p) {
    if (($p['contenu'] ?? $p['origine']) === $p['origine']) { continue; }
    $dest = $dir.'/'.$rel;
    if (! is_dir(dirname($dest)) && ! mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) { fwrite(STDERR, "Sauvegarde impossible : $rel\n"); exit(1); }
    copy($racine.'/'.$rel, $dest);
    file_put_contents($racine.'/'.$rel, $p['contenu']);
    $ecrits++;
}
echo $ecrits === 0 ? "Rien à faire : toutes les modifications sont déjà en place.\n" : "$ecrits fichier(s) modifié(s). Sauvegarde : $dir\n";
```

### FILE: apply_nav_030.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute au menu Exploitation le lien « Gardiennage (Sentinel) ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'operations.garde.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('operations.tableau.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations') && \\App\\Support\\AccesGardiennage030::voir(auth()->user())) <a href=\"{{ route('operations.garde.index') }}\" @if(request()->routeIs('operations.garde.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Gardiennage (Sentinel)</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (livraison 029 requise) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav030_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Unit/CalculVacations030UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CalculVacations030 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class CalculVacations030UnitTest extends TestCase
{
    public function test_fenetre_de_jour_et_de_nuit(): void
    {
        self::assertSame(['debut' => '2026-11-10 08:00:00', 'fin' => '2026-11-10 16:00:00'], C::fenetre('2026-11-10', '08:00:00', '16:00:00'));
        self::assertSame(['debut' => '2026-11-10 18:00:00', 'fin' => '2026-11-11 06:00:00'], C::fenetre('2026-11-10', '18:00:00', '06:00:00'), 'une fin plus tôt que le début : le lendemain');
        self::assertSame(['debut' => '2026-12-31 22:00:00', 'fin' => '2027-01-01 06:00:00'], C::fenetre('2026-12-31', '22:00:00', '06:00:00'), 'passage d’année');
        self::assertSame('2026-11-11 00:00:00', C::fenetre('2026-11-10', '12:00:00', '00:00:00')['fin'], 'minuit = fin de journée');
        self::assertSame(12.0, C::heures(...array_values(C::fenetre('2026-11-10', '18:00:00', '06:00:00'))));
    }

    public function test_minutes_heures_et_retards(): void
    {
        self::assertSame(90, C::minutes('2026-11-10 08:00:00', '2026-11-10 09:30:00'));
        self::assertSame(1.5, C::heures('2026-11-10 08:00:00', '2026-11-10 09:30:00'));
        self::assertSame(8.33, C::heures('2026-11-10 08:00:00', '2026-11-10 16:20:00'));
        self::assertSame(0, C::retardMinutes('2026-11-10 08:00:00', '2026-11-10 07:50:00'), 'en avance : pas de retard');
        self::assertSame(0, C::retardMinutes('2026-11-10 08:00:00', null), 'pas encore pointé');
        self::assertSame(20, C::retardMinutes('2026-11-10 08:00:00', '2026-11-10 08:20:00'));
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', '2026-11-10 08:15:00'), 'à la tolérance exacte : pas en retard');
        self::assertTrue(C::enRetard('2026-11-10 08:00:00', '2026-11-10 08:16:00'));
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', null, '2026-11-10 08:10:00'), 'non pointé mais dans la tolérance');
        self::assertTrue(C::enRetard('2026-11-10 08:00:00', null, '2026-11-10 08:16:00'), 'non pointé après la tolérance');
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', null, null), 'sans horloge : aucun jugement');
    }

    public function test_repos_minimal_entre_deux_vacations(): void
    {
        self::assertTrue(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 16:59:00'), '10 h 59 de repos');
        self::assertFalse(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 17:00:00'), '11 h exactement : suffisant');
        self::assertFalse(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-11 06:00:00'));
        self::assertTrue(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 05:00:00'), 'un chevauchement est un repos insuffisant');
    }

    public function test_charge_hebdomadaire_par_semaine_iso(): void
    {
        self::assertSame('2026-W46', C::semaineIso('2026-11-10'));
        self::assertSame('2026-W46', C::semaineIso('2026-11-15'), 'dimanche : même semaine');
        self::assertSame('2026-W47', C::semaineIso('2026-11-16'));
        self::assertSame('2026-W53', C::semaineIso('2027-01-01'), '1er janvier 2027 : semaine 53 de 2026');
        $h = C::heuresParSemaine([
            ['debut' => '2026-11-09 08:00:00', 'fin' => '2026-11-09 20:00:00'],
            ['debut' => '2026-11-15 22:00:00', 'fin' => '2026-11-16 06:00:00'],   // dimanche soir : compte dans la semaine de son début
            ['debut' => '2026-11-16 08:00:00', 'fin' => '2026-11-16 16:00:00'],
        ]);
        self::assertSame(['2026-W46' => 20.0, '2026-W47' => 8.0], $h);
        self::assertSame([], C::heuresParSemaine([]));
        self::assertSame([15, 11, 48.0, 2], [C::TOLERANCE_RETARD_MIN, C::REPOS_MIN_HEURES, C::HEURES_HEBDO_ALERTE, C::POINTAGE_AVANCE_HEURES]);
    }

    public function test_vues_scripts_et_fournisseur_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $fichiers = glob($racine.'/resources/views/gardiennage030/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
            self::assertSame(0, preg_match('/[A-Za-z0-9_]@(?:if|foreach|forelse|else|endif|endforeach)\b/', $source), basename($f).' : directive Blade collée à un mot');
        }
        self::assertStringContainsString('Gardiennage030ServiceProvider', (string) file_get_contents($racine.'/bootstrap/providers.php'));
        self::assertStringContainsString('routesAreCached', (string) file_get_contents($racine.'/app/Providers/Gardiennage030ServiceProvider.php'));
        self::assertStringContainsString("str_contains(\$contenu, 'operations.garde.index')", (string) file_get_contents($racine.'/apply_nav_030.php'));
        $edits = (string) file_get_contents($racine.'/apply_edits_030.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('edits030_', $edits);
    }
}
```

### FILE: tests/Feature/AgentsPostesGarde030FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\VacationsGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class AgentsPostesGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private AgentsGarde030 $agents;
    private PostesGarde030 $postes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        foreach (['agents_030', 'postes_garde_030', 'vacations_030'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        $this->agents = app(AgentsGarde030::class);
        $this->postes = app(PostesGarde030::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function donneesAgent(array $sur = []): array
    {
        return $sur + ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => 'Rakoto', 'prenom' => 'Jean', 'telephone' => '034 12 345 67', 'qualification' => 'SSIAP 1',
            'habilitation_jusqu_au' => now()->addYear()->toDateString(), 'date_entree' => now()->subYear()->toDateString()];
    }

    private function donneesPoste(array $sur = []): array
    {
        return $sur + ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2, 'consignes' => 'Contrôler les badges.'];
    }

    private function vacationFuture(int $posteId, ?int $agentId): Vacation030
    {
        return Vacation030::query()->create(['poste_id' => $posteId, 'agent_id' => $agentId, 'debut' => now()->addDays(2)->setTime(8, 0)->format('Y-m-d H:i:s'),
            'fin' => now()->addDays(2)->setTime(16, 0)->format('Y-m-d H:i:s'), 'statut' => 'planifiee']);
    }

    // ---------------------------------------------------------------- agents

    public function test_creation_audit_et_modification_dun_agent(): void
    {
        $this->connecter($this->direction, $this->a);
        $a = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-001']));
        self::assertSame(['actif', 'AG-001', $this->a], [$a->statut, $a->matricule, (int) $a->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'create')->count());
        $m = $this->agents->modifier($this->direction, (int) $a->id, $this->donneesAgent(['matricule' => 'AG-001', 'qualification' => 'SSIAP 2', 'date_entree' => (string) $a->date_entree, 'habilitation_jusqu_au' => (string) $a->habilitation_jusqu_au]));
        self::assertSame('SSIAP 2', $m->qualification);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'update')->count());
        $this->agents->modifier($this->direction, (int) $a->id, $this->donneesAgent(['matricule' => 'AG-001', 'qualification' => 'SSIAP 2', 'date_entree' => (string) $a->date_entree, 'habilitation_jusqu_au' => (string) $a->habilitation_jusqu_au]));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'update')->count(), 'sans changement : pas d’audit');
    }

    public function test_validations_de_la_fiche_agent(): void
    {
        $this->connecter($this->direction, $this->a);
        $ex = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-DUP']));
        $lie = $this->membre('stock', $this->a);
        $this->agents->creer($this->direction, $this->donneesAgent(['user_id' => $lie->id]));
        $autreSociete = $this->membre('stock', $this->b);
        $inactif = $this->membre('stock', $this->a);
        DB::table('users')->where('id', $inactif->id)->update(['actif' => 0]);
        $c = fn (array $sur) => fn () => $this->agents->creer($this->direction, $this->donneesAgent($sur));
        $this->refus($c(['matricule' => '']), 'matricule', 'matricule vide');
        $this->refus($c(['matricule' => str_repeat('A', 31)]), 'matricule', 'matricule long');
        $this->refus($c(['matricule' => 'AG-DUP']), 'matricule', 'matricule en double');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['prenom' => str_repeat('x', 101)]), 'prenom', 'prénom long');
        $this->refus($c(['telephone' => 'appelez-moi']), 'telephone', 'téléphone');
        $this->refus($c(['user_id' => $autreSociete->id]), 'user_id', 'compte d’une autre société');
        $this->refus($c(['user_id' => $inactif->id]), 'user_id', 'compte inactif');
        $this->refus($c(['user_id' => $lie->id]), 'user_id', 'compte déjà lié');
        $this->refus($c(['qualification' => str_repeat('q', 201)]), 'qualification', 'qualification longue');
        $this->refus($c(['observations' => str_repeat('o', 501)]), 'observations', 'observations longues');
        $this->refus($c(['date_entree' => '2026-02-31']), 'date_entree', 'date invalide');
        $this->refus($c(['habilitation_jusqu_au' => 'demain']), 'habilitation_jusqu_au', 'habilitation invalide');
        $this->refus(fn () => $this->agents->modifier($this->direction, (int) $ex->id, $this->donneesAgent(['matricule' => 'AG-DUP', 'user_id' => $lie->id])), 'user_id', 'modification vers un compte déjà lié');
        self::assertSame(2, Agent030::query()->count());
    }

    public function test_changements_de_statut_et_vacations_a_reaffecter(): void
    {
        $this->connecter($this->direction, $this->a);
        $poste = $this->postes->creer($this->direction, $this->donneesPoste());
        $a = $this->agents->creer($this->direction, $this->donneesAgent());
        $v = $this->vacationFuture((int) $poste->id, (int) $a->id);
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'suspendu'), 'statut', 'vacation à venir');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti'), 'statut', 'sortie avec vacation');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'actif'), 'statut', 'déjà actif');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'inconnu'), 'statut', 'statut inconnu');
        $v->forceFill(['agent_id' => null])->save();
        $this->agents->changerStatut($this->direction, (int) $a->id, 'suspendu');
        self::assertSame('suspendu', $a->fresh()->statut);
        $this->agents->changerStatut($this->direction, (int) $a->id, 'actif');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti', now()->subYears(5)->toDateString()), 'date_sortie', 'sortie avant l’entrée');
        $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti');
        $x = $a->fresh();
        self::assertSame(['sorti', now()->toDateString()], [$x->statut, (string) $x->date_sortie], 'date de sortie par défaut : aujourd’hui');
        $this->agents->changerStatut($this->direction, (int) $a->id, 'actif');
        self::assertNull($a->fresh()->date_sortie, 'la reprise efface la date de sortie');
    }

    public function test_habilitations_a_renouveler_liste_et_filtres(): void
    {
        $this->connecter($this->direction, $this->a);
        $expiree = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Expirée', 'habilitation_jusqu_au' => now()->subDays(3)->toDateString()]));
        $proche = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Proche', 'habilitation_jusqu_au' => now()->addDays(30)->toDateString()]));
        $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Lointaine', 'habilitation_jusqu_au' => now()->addDays(31)->toDateString()]));
        $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Sans', 'habilitation_jusqu_au' => null]));
        $sorti = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Sortie', 'habilitation_jusqu_au' => now()->subDays(10)->toDateString()]));
        $this->agents->changerStatut($this->direction, (int) $sorti->id, 'sorti');
        self::assertSame(['Expirée', 'Proche'], $this->agents->habilitationsProches()->pluck('nom')->all(), 'agents actifs, expirée d’abord, 30 jours inclus');
        self::assertSame(['Sortie'], $this->agents->liste(['statut' => 'sorti'])->pluck('nom')->all());
        self::assertSame(['Expirée'], $this->agents->liste(['q' => 'xpir'])->pluck('nom')->all());
        self::assertSame([], $this->agents->liste(['q' => '%'])->pluck('nom')->all(), 'jokers de recherche neutralisés');
        self::assertNotNull($expiree);
        self::assertNotNull($proche);
    }

    // ---------------------------------------------------------------- postes

    public function test_creation_et_validations_dun_poste(): void
    {
        $this->connecter($this->direction, $this->a);
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $siteAutre = $this->nouveauSite($this->a, $autreClient);
        $contratAutre = $this->nouveauContrat($this->a, $autreClient);
        $clientB = $this->nouveauClient($this->b);
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        self::assertSame(['Poste principal', 1, 2], [$p->nom, (int) $p->actif, (int) $p->effectif_requis]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'postes_garde_030')->where('row_id', $p->id)->where('action', 'create')->count());
        $c = fn (array $sur) => fn () => $this->postes->creer($this->direction, $this->donneesPoste($sur));
        $this->refus($c(['client_id' => $clientB]), 'client_id', 'client d’une autre société');
        $this->refus($c(['client_id' => null]), 'client_id', 'client manquant');
        $this->refus($c(['nom' => 'Autre', 'site_client_id' => $siteAutre]), 'site_client_id', 'site d’un autre client');
        $this->refus($c(['nom' => 'Autre', 'contrat_id' => $contratAutre]), 'contrat_id', 'contrat d’un autre client');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['nom' => str_repeat('n', 151)]), 'nom', 'nom long');
        $this->refus($c([]), 'nom', 'doublon pour le même client');
        $this->refus($c(['nom' => 'Autre', 'type' => 'magie']), 'type', 'type inconnu');
        $this->refus($c(['nom' => 'Autre', 'effectif_requis' => 0]), 'effectif_requis', 'effectif 0');
        $this->refus($c(['nom' => 'Autre', 'effectif_requis' => 51]), 'effectif_requis', 'effectif 51');
        $this->refus($c(['nom' => 'Autre', 'consignes' => str_repeat('c', 5001)]), 'consignes', 'consignes longues');
        $this->postes->creer($this->direction, $this->donneesPoste(['client_id' => $autreClient, 'site_client_id' => $siteAutre, 'contrat_id' => $contratAutre]));
        self::assertSame(2, PosteGarde030::query()->count(), 'le même nom est admis pour un autre client');
    }

    public function test_modification_client_immuable_et_desactivation_protegee(): void
    {
        $this->connecter($this->direction, $this->a);
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        $this->refus(fn () => $this->postes->modifier($this->direction, (int) $p->id, $this->donneesPoste(['client_id' => $autreClient])), 'client_id', 'changement de client');
        $m = $this->postes->modifier($this->direction, (int) $p->id, $this->donneesPoste(['effectif_requis' => 4]));
        self::assertSame(4, (int) $m->effectif_requis);
        $v = $this->vacationFuture((int) $p->id, null);
        $this->refus(fn () => $this->postes->basculer($this->direction, (int) $p->id, false), 'poste', 'désactivation avec vacation planifiée');
        $v->forceFill(['statut' => 'annulee'])->save();
        $this->postes->basculer($this->direction, (int) $p->id, false);
        self::assertSame(0, (int) $p->fresh()->actif);
        $this->postes->basculer($this->direction, (int) $p->id, false);
        $this->postes->basculer($this->direction, (int) $p->id, true);
        self::assertSame(1, (int) $p->fresh()->actif);
        $liste = $this->postes->liste([]);
        self::assertSame(['Poste principal'], $liste->pluck('nom')->all());
        $this->vacationFuture((int) $p->id, null);
        self::assertSame(1, (int) $this->postes->liste([])->first()->vacations_a_venir);
        self::assertSame([], $this->postes->liste(['actif' => '0'])->pluck('nom')->all());
        self::assertSame(['Poste principal'], $this->postes->liste(['actif' => '1', 'q' => 'hôtel'])->pluck('nom')->all());
    }

    public function test_contraintes_sql(): void
    {
        $this->connecter($this->direction, $this->a);
        $base = ['societe_id' => $this->a, 'client_id' => $this->client, 'nom' => 'P', 'effectif_requis' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('postes_garde_030')->insert($base);
        $cas = ['doublon de nom' => fn () => DB::table('postes_garde_030')->insert($base),
            'effectif nul' => fn () => DB::table('postes_garde_030')->insert(['nom' => 'Q', 'effectif_requis' => 0] + $base),
            'agent : sortie avant entrée' => fn () => DB::table('agents_030')->insert(['societe_id' => $this->a, 'matricule' => 'X', 'nom' => 'n', 'prenom' => 'p', 'date_entree' => '2026-05-01', 'date_sortie' => '2026-04-01', 'statut' => 'sorti', 'created_at' => now(), 'updated_at' => now()]),
            'agent sorti sans date' => fn () => DB::table('agents_030')->insert(['societe_id' => $this->a, 'matricule' => 'Y', 'nom' => 'n', 'prenom' => 'p', 'date_entree' => '2026-05-01', 'statut' => 'sorti', 'created_at' => now(), 'updated_at' => now()]),
            'vacation : fin avant début' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 10:00:00', 'fin' => '2026-05-01 09:00:00', 'created_at' => now(), 'updated_at' => now()]),
            'vacation de plus de 24 h' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 10:00:00', 'fin' => '2026-05-02 10:01:00', 'created_at' => now(), 'updated_at' => now()]),
            'départ sans arrivée' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 08:00:00', 'fin' => '2026-05-01 16:00:00', 'depart_le' => '2026-05-01 16:00:00', 'created_at' => now(), 'updated_at' => now()]),
            'départ avant arrivée' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 08:00:00', 'fin' => '2026-05-01 16:00:00', 'arrivee_le' => '2026-05-01 09:00:00', 'depart_le' => '2026-05-01 08:00:00', 'created_at' => now(), 'updated_at' => now()])];
        foreach ($cas as $nom => $action) {
            try {
                $action();
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- droits et isolation

    public function test_matrice_des_droits(): void
    {
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $lecteur = $this->membre('lecteur', $this->a);
        // Un prestataire en mandat COMPTABLE reçoit dans cette société des lignes de rôle « comptable » : sans le filtre sur les accès
        // dérivés, il verrait les données personnelles des agents.
        $prestataireCompta = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataireCompta->id)->where('societe_id', $this->a)->where('role', 'comptable')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé créé');
        $attendu = ['direction' => [$this->direction, true, true, true], 'stock' => [$this->stock, true, false, true], 'comptable' => [$this->comptable, true, false, false],
            'lecteur direct' => [$lecteur, true, false, false], 'accès groupe lecture' => [$this->lecteurGroupe, true, false, false], 'accès groupe complet' => [$this->admin, true, true, true],
            'prestataire en mandat intervention' => [$intervenant, false, false, false], 'prestataire en mandat comptabilité' => [$prestataireCompta, false, false, false]];
        foreach ($attendu as $nom => [$u, $voir, $gerer, $planifier]) {
            $this->connecter($u, $this->a);
            self::assertSame([$voir, $gerer, $planifier], [AccesGardiennage030::voir($u), AccesGardiennage030::gerer($u), AccesGardiennage030::planifier($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertSame([false, false, false], [AccesGardiennage030::voir($this->directionB), AccesGardiennage030::gerer($this->directionB), AccesGardiennage030::planifier($this->directionB)], 'direction d’une autre société');
        self::assertFalse(AccesGardiennage030::voir(null));
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe, $intervenant, $prestataireCompta] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->agents->creer($interdit, $this->donneesAgent()), fn () => $this->postes->creer($interdit, $this->donneesPoste()),
                fn () => $this->agents->changerStatut($interdit, 1, 'sorti')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        self::assertSame(0, Agent030::query()->count());
    }

    public function test_isolation_entre_societes(): void
    {
        $this->connecter($this->direction, $this->a);
        $a = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-A']));
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        $this->connecter($this->directionB, $this->b);
        self::assertSame([0, 0], [Agent030::query()->count(), PosteGarde030::query()->count()]);
        $b = $this->agents->creer($this->directionB, $this->donneesAgent(['matricule' => 'AG-A']));
        self::assertSame($this->b, (int) $b->societe_id, 'même matricule admis dans une autre société');
        foreach ([fn () => $this->agents->changerStatut($this->directionB, (int) $a->id, 'sorti'), fn () => $this->postes->basculer($this->directionB, (int) $p->id, false),
            fn () => $this->agents->modifier($this->directionB, (int) $a->id, $this->donneesAgent())] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertNotNull(app(VacationsGarde030::class));
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_agents_et_postes(): void
    {
        $corps = $this->donneesAgent(['matricule' => 'AG-HTTP', 'nom' => '<script>alert(1)</script>']);
        $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk()->assertSee('Gardiennage — effectifs et présence');
        $this->http($this->direction, $this->a)->get('/operations/garde/agents/nouveau')->assertOk()->assertSee('Nouvel agent');
        $this->http($this->direction, $this->a)->post('/operations/garde/agents', ['matricule' => ''] + $corps)->assertSessionHasErrors('matricule');
        $this->http($this->direction, $this->a)->post('/operations/garde/agents', $corps)->assertRedirect('/operations/garde/agents');
        $a = Agent030::query()->where('matricule', 'AG-HTTP')->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/agents')->assertOk()->assertSee('AG-HTTP')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->direction, $this->a)->get('/operations/garde/agents/'.$a->id.'/modifier')->assertOk();
        $this->http($this->direction, $this->a)->put('/operations/garde/agents/'.$a->id, ['qualification' => 'SST'] + $corps)->assertRedirect('/operations/garde/agents');
        self::assertSame('SST', $a->fresh()->qualification);
        $this->http($this->direction, $this->a)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'suspendu'])->assertRedirect('/operations/garde/agents');
        self::assertSame('suspendu', $a->fresh()->statut);
        $this->http($this->direction, $this->a)->post('/operations/garde/postes', $this->donneesPoste(['nom' => '']))->assertSessionHasErrors('nom');
        $this->http($this->direction, $this->a)->post('/operations/garde/postes', $this->donneesPoste())->assertRedirect('/operations/garde/postes');
        $p = PosteGarde030::query()->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/postes')->assertOk()->assertSee('Poste principal');
        $this->http($this->direction, $this->a)->get('/operations/garde/postes/'.$p->id.'/modifier')->assertOk();
        $this->http($this->direction, $this->a)->post('/operations/garde/postes/'.$p->id.'/bascule', ['actif' => 0])->assertRedirect('/operations/garde/postes');
        self::assertSame(0, (int) $p->fresh()->actif);

        $this->http($this->stock, $this->a)->get('/operations/garde/agents')->assertOk()->assertDontSee('Nouvel agent');
        $this->http($this->stock, $this->a)->post('/operations/garde/agents', $this->donneesAgent())->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/garde/postes', $this->donneesPoste(['nom' => 'X']))->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'actif'])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $prestataireCompta = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        foreach (['/operations/garde', '/operations/garde/agents', '/operations/garde/postes', '/operations/garde/planning', '/operations/garde/rapport', '/operations/garde/rapport?format=csv'] as $url) {
            $this->http($intervenant, $this->a)->get($url)->assertForbidden();
            $this->http($prestataireCompta, $this->a)->get($url)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/garde/agents/'.$a->id.'/modifier')->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'actif'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/agents')->assertOk()->assertDontSee('AG-HTTP');
    }
}
```

### FILE: tests/Feature/VacationsGarde030FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\VacationsGarde030;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class VacationsGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private VacationsGarde030 $vac;
    private PosteGarde030 $poste;
    private Agent030 $a1;
    private Agent030 $a2;
    private string $jour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        $this->vac = app(VacationsGarde030::class);
        $this->jour = now()->addDays(3)->toDateString();
        $this->connecter($this->direction, $this->a);
        $this->poste = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->a1 = $this->agent('Rakoto', 'Jean');
        $this->a2 = $this->agent('Rabe', 'Marie');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function agent(string $nom, string $prenom, array $sur = []): Agent030
    {
        $this->connecter($this->direction, $this->a);
        return app(AgentsGarde030::class)->creer($this->direction, $sur + ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => $nom, 'prenom' => $prenom,
            'habilitation_jusqu_au' => now()->addYear()->toDateString(), 'date_entree' => now()->subYear()->toDateString()]);
    }

    private function creer(?int $agent, string $debut = '08:00', string $fin = '16:00', ?string $jour = null, array $sur = []): Vacation030
    {
        $this->connecter($this->stock, $this->a);
        return $this->vac->creer($this->stock, $sur + ['poste_id' => $this->poste->id, 'agent_id' => $agent, 'jour' => $jour ?? $this->jour, 'heure_debut' => $debut, 'heure_fin' => $fin]);
    }

    /** Vacation insérée directement (dates libres, y compris le passé proche) sans passer par les règles de planification. */
    private function brute(?int $agent, string $debut, string $fin, string $statut = 'planifiee', array $sur = []): Vacation030
    {
        return Vacation030::query()->create($sur + ['poste_id' => $this->poste->id, 'agent_id' => $agent, 'debut' => $debut, 'fin' => $fin, 'statut' => $statut]);
    }

    private function jours(int $n): string
    {
        return now()->addDays($n)->toDateString();
    }

    // ---------------------------------------------------------------- création

    public function test_creation_de_jour_de_nuit_et_a_pourvoir_avec_audit(): void
    {
        $jour = $this->creer((int) $this->a1->id);
        self::assertSame([$this->jour.' 08:00:00', $this->jour.' 16:00:00', 'planifiee'], [(string) $jour->debut, (string) $jour->fin, $jour->statut]);
        $nuit = $this->creer((int) $this->a2->id, '18:00', '06:00');
        self::assertSame([$this->jour.' 18:00:00', now()->addDays(4)->toDateString().' 06:00:00'], [(string) $nuit->debut, (string) $nuit->fin], 'la vacation de nuit finit le lendemain');
        $ouverte = $this->creer(null, '08:00', '16:00');
        self::assertNull($ouverte->agent_id);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $jour->id)->where('action', 'create')->count());
    }

    public function test_validations_de_creation(): void
    {
        $inactif = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste fermé', 'type' => 'accueil', 'effectif_requis' => 1]);
        app(PostesGarde030::class)->basculer($this->direction, (int) $inactif->id, false);
        $posteB = null;
        $this->connecter($this->directionB, $this->b);
        $clientB = $this->nouveauClient($this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $clientB, 'nom' => 'Poste B', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $agentB = app(AgentsGarde030::class)->creer($this->directionB, ['matricule' => 'B1', 'nom' => 'Autre', 'prenom' => 'Société', 'date_entree' => '2025-01-01']);
        $this->connecter($this->stock, $this->a);
        $c = fn (array $sur) => fn () => $this->vac->creer($this->stock, $sur + ['poste_id' => $this->poste->id, 'agent_id' => null, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '16:00']);
        $this->refus($c(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id]), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['poste_id' => $inactif->id]), 'poste_id', 'poste désactivé');
        $this->refus($c(['jour' => '2026-02-31']), 'jour', 'date invalide');
        $this->refus($c(['jour' => now()->subDays(32)->toDateString()]), 'jour', 'trop ancienne');
        $this->refus($c(['jour' => now()->addDays(367)->toDateString()]), 'jour', 'trop lointaine');
        $this->refus($c(['heure_debut' => '25:00']), 'heure_debut', 'heure invalide');
        $this->refus($c(['heure_fin' => '8h']), 'heure_fin', 'heure mal écrite');
        $this->refus($c(['heure_fin' => '08:00']), 'heure_fin', 'début = fin');
        $this->refus($c(['observations' => str_repeat('o', 301)]), 'observations', 'observations longues');
        $this->refus($c(['agent_id' => $agentB->id]), 'agent_id', 'agent d’une autre société');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        self::assertSame(0, Vacation030::query()->count(), 'aucune vacation après les refus');
    }

    // ---------------------------------------------------------------- règles d'affectation

    public function test_un_agent_inapte_ne_peut_pas_etre_affecte(): void
    {
        $c = fn (Agent030 $a, string $debut = '08:00', string $fin = '16:00', ?string $jour = null) => fn () => $this->creer((int) $a->id, $debut, $fin, $jour);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->refus($c($this->a2), 'agent_id', 'agent suspendu');
        $nouveau = $this->agent('Nouveau', 'Agent', ['date_entree' => now()->addDays(10)->toDateString()]);
        $this->refus($c($nouveau), 'agent_id', 'pas encore entré');
        $parti = $this->agent('Parti', 'Agent', ['date_entree' => now()->subYear()->toDateString()]);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $parti->id, 'sorti');
        $this->refus($c($parti), 'agent_id', 'agent sorti');
        $expire = $this->agent('Expire', 'Bientôt', ['habilitation_jusqu_au' => $this->jours(2)]);
        $this->refus($c($expire), 'agent_id', 'habilitation expirée avant la vacation');
        $this->refus($c($expire, '22:00', '06:00', $this->jours(2)), 'agent_id', 'la nuit finit après l’expiration');
        $ok = $this->creer((int) $expire->id, '08:00', '16:00', $this->jours(2));
        self::assertSame((int) $expire->id, (int) $ok->agent_id, 'habilitation valable jusqu’au jour même de la fin : accepté');
        $e = $this->vac->conflitAgent((int) $expire->id, $this->jours(2).' 10:00:00', $this->jours(2).' 11:00:00');
        self::assertNotNull($e);
        self::assertSame(1, Vacation030::query()->where('agent_id', $expire->id)->count());
    }

    public function test_chevauchements_et_statuts_qui_liberent_lagent(): void
    {
        $premiere = $this->creer((int) $this->a1->id, '08:00', '16:00');
        $this->refus(fn () => $this->creer((int) $this->a1->id, '12:00', '20:00'), 'agent_id', 'chevauchement');
        $this->creer((int) $this->a1->id, '16:00', '20:00');              // plages qui se touchent : admis
        $this->creer((int) $this->a2->id, '12:00', '20:00');              // autre agent : admis
        $this->creer((int) $this->a1->id, '06:00', '08:00');              // juste avant : admis
        $this->refus(fn () => $this->creer((int) $this->a1->id, '07:00', '09:00'), 'agent_id', 'chevauche le début');
        $premiere->forceFill(['statut' => 'en_cours', 'arrivee_le' => $this->jour.' 08:00:00'])->save();
        $this->refus(fn () => $this->creer((int) $this->a1->id, '09:00', '10:00'), 'agent_id', 'vacation en cours');
        foreach (['terminee' => ['arrivee_le' => $this->jour.' 08:00:00', 'depart_le' => $this->jour.' 16:00:00'], 'absente' => [], 'annulee' => []] as $statut => $sup) {
            $premiere->forceFill(['statut' => $statut] + $sup)->save();
            $x = $this->creer((int) $this->a1->id, '09:00', '10:00');
            self::assertSame((int) $this->a1->id, (int) $x->agent_id, $statut.' ne bloque pas');
            $x->forceFill(['statut' => 'annulee'])->save();
        }
    }

    // ---------------------------------------------------------------- génération en série

    public function test_generation_en_serie_et_idempotence(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->next(\Carbon\CarbonImmutable::MONDAY)->toDateString();
        $dimanche = \Carbon\CarbonImmutable::parse($lundi)->addDays(6)->toDateString();
        $this->connecter($this->stock, $this->a);
        $d = ['poste_id' => $this->poste->id, 'du' => $lundi, 'au' => $dimanche, 'jours' => [1, 2, 3, 4, 5], 'heure_debut' => '18:00', 'heure_fin' => '06:00'];
        self::assertSame(['creees' => 10, 'existantes' => 0], $this->vac->generer($this->stock, $d), '5 jours × effectif requis de 2');
        $v = Vacation030::query()->orderBy('debut')->get();
        self::assertSame([10, 0], [$v->count(), $v->whereNotNull('agent_id')->count()]);
        self::assertSame(\Carbon\CarbonImmutable::parse($lundi)->addDay()->toDateString().' 06:00:00', (string) $v->first()->fin, 'vacation de nuit');
        self::assertSame(['creees' => 0, 'existantes' => 10], $this->vac->generer($this->stock, $d), 'rejouable sans doublon');
        self::assertSame(['creees' => 5, 'existantes' => 10], $this->vac->generer($this->stock, $d + ['nombre' => 3]), 'seul le manque est créé');
        $v->first()->forceFill(['statut' => 'annulee'])->save();
        self::assertSame(['creees' => 1, 'existantes' => 14], $this->vac->generer($this->stock, $d + ['nombre' => 3]), 'une vacation annulée ne compte plus');
        self::assertSame(4, DB::table('audit_log')->where('table_name', 'postes_garde_030')->where('row_id', $this->poste->id)->where('apres', 'like', '%generation%')->count());
    }

    public function test_generation_refusee_sans_effet_partiel(): void
    {
        $this->connecter($this->stock, $this->a);
        $ok = ['poste_id' => $this->poste->id, 'du' => $this->jour, 'au' => $this->jours(10), 'jours' => [1, 2, 3, 4, 5, 6, 7], 'heure_debut' => '08:00', 'heure_fin' => '16:00', 'nombre' => 1];
        $g = fn (array $sur) => fn () => $this->vac->generer($this->stock, $sur + $ok);
        $this->refus($g(['au' => now()->addDays(2)->toDateString()]), 'au', 'fin avant le début');
        $this->refus($g(['au' => $this->jours(3 + 62)]), 'au', 'plus de 62 jours');
        $this->refus($g(['jours' => []]), 'jours', 'aucun jour');
        $this->refus($g(['jours' => [8]]), 'jours', 'jour invalide');
        $this->refus($g(['nombre' => 0]), 'nombre', 'nombre nul');
        $this->refus($g(['nombre' => 21]), 'nombre', 'nombre trop grand');
        $this->refus($g(['heure_debut' => 'matin']), 'heure_debut', 'heure invalide');
        $this->refus($g(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($g(['du' => 'bientôt']), 'du', 'date invalide');
        $this->refus($g(['du' => $this->jour, 'au' => $this->jours(3 + 61), 'nombre' => 20]), 'au', 'plus de 500 vacations');
        self::assertSame(0, Vacation030::query()->count(), 'transaction annulée : aucune vacation créée');
        self::assertSame(['creees' => 8, 'existantes' => 0], $this->vac->generer($this->stock, ['au' => $this->jours(10), 'du' => $this->jour, 'jours' => [1, 2, 3, 4, 5, 6, 7], 'nombre' => 1] + $ok));
    }

    // ---------------------------------------------------------------- affectation

    public function test_affectation_remplacement_et_desaffectation(): void
    {
        $v = $this->creer(null);
        $this->connecter($this->stock, $this->a);
        self::assertSame((int) $this->a1->id, (int) $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id)->agent_id);
        $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $v->id)->count(), 'création + une seule affectation : le geste sans changement n’est pas audité');
        self::assertSame((int) $this->a2->id, (int) $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a2->id)->agent_id, 'remplacement');
        self::assertNull($this->vac->affecter($this->stock, (int) $v->id, null)->agent_id, 'remise à pourvoir');
        $autre = $this->creer((int) $this->a1->id, '10:00', '12:00');
        $this->refus(fn () => $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id), 'agent_id', 'chevauchement avec une autre vacation');
        $this->vac->affecter($this->stock, (int) $autre->id, (int) $this->a1->id); // se compare à lui-même : sans conflit
        $v->forceFill(['statut' => 'terminee', 'agent_id' => $this->a2->id, 'arrivee_le' => $this->jour.' 08:00:00', 'depart_le' => $this->jour.' 16:00:00'])->save();
        $this->refus(fn () => $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id), 'vacation', 'vacation terminée');
        try {
            $this->vac->affecter($this->stock, 999999999, null);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- pointage

    public function test_pointage_arrivee_et_depart(): void
    {
        $debut = now()->subHour()->format('Y-m-d H:i:s');
        $v = $this->brute((int) $this->a1->id, $debut, now()->addHours(7)->format('Y-m-d H:i:s'));
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id), 'vacation', 'départ sans arrivée');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->addHours(2)->format('Y-m-d H:i')), 'instant', 'arrivée dans le futur');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->subHours(4)->format('Y-m-d H:i')), 'instant', 'plus de 2 h avant le début');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, 'hier soir'), 'instant', 'format invalide');
        $a = $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->subMinutes(50)->format('Y-m-d H:i'));
        self::assertSame(['en_cours', now()->subMinutes(50)->format('Y-m-d H:i:00')], [$a->statut, (string) $a->arrivee_le]);
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id), 'vacation', 'déjà pointée');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id, now()->subHours(3)->format('Y-m-d H:i')), 'instant', 'départ avant l’arrivée');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id, now()->addHours(3)->format('Y-m-d H:i')), 'instant', 'départ dans le futur');
        $d = $this->vac->pointerDepart($this->stock, (int) $v->id);
        self::assertSame('terminee', $d->statut);
        self::assertNotNull($d->depart_le);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $v->id)->count(), 'arrivée et départ audités');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id), 'vacation', 'départ déjà pointé');
        $sans = $this->brute(null, now()->subHour()->format('Y-m-d H:i:s'), now()->addHours(2)->format('Y-m-d H:i:s'));
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $sans->id), 'vacation', 'pointage sans agent');
        $tard = $this->brute((int) $this->a2->id, now()->subHours(22)->format('Y-m-d H:i:s'), now()->subHours(14)->format('Y-m-d H:i:s'));
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $tard->id), 'instant', 'arrivée après la fin');
        $this->vac->pointerArrivee($this->stock, (int) $tard->id, now()->subHours(15)->format('Y-m-d H:i'));
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $tard->id, now()->subMinutes(10)->format('Y-m-d H:i')), 'instant', 'départ plus de 12 h après la fin prévue');
    }

    // ---------------------------------------------------------------- absence, remplacement, annulation

    public function test_absence_avec_remplacant_dans_une_seule_transaction(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'ok'), 'motif', 'motif trop court');
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a1->id), 'agent_id', 'remplaçant = absent');
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a2->id), 'agent_id', 'remplaçant suspendu');
        self::assertSame('planifiee', $v->fresh()->statut, 'remplaçant refusé : l’absence n’est pas enregistrée non plus');
        self::assertSame(1, Vacation030::query()->count());
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'actif');
        $this->connecter($this->stock, $this->a);
        $nouvelle = $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a2->id);
        self::assertSame(['absente', 'Malade'], [$v->fresh()->statut, $v->fresh()->observations]);
        self::assertSame([(int) $this->a2->id, (string) $v->debut, (string) $v->fin, 'planifiee'], [(int) $nouvelle->agent_id, (string) $nouvelle->debut, (string) $nouvelle->fin, $nouvelle->statut]);
        self::assertStringContainsString('Remplacement', (string) $nouvelle->observations);
        $b = $this->creer((int) $this->a1->id, '17:00', '19:00');
        self::assertNull($this->vac->marquerAbsent($this->stock, (int) $b->id, 'Congé exceptionnel'));
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $b->id, 'Déjà absent'), 'vacation', 'déjà absente');
        $ouverte = $this->creer(null, '05:00', '07:00');
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $ouverte->id, 'Sans agent'), 'vacation', 'vacation sans agent');
    }

    public function test_annulation(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $v->id, ''), 'motif', 'motif manquant');
        $this->vac->annuler($this->stock, (int) $v->id, 'Client : prestation suspendue');
        self::assertSame(['annulee', 'Client : prestation suspendue'], [$v->fresh()->statut, $v->fresh()->observations]);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $v->id, 'Encore'), 'vacation', 'déjà annulée');
        $this->creer((int) $this->a1->id);
        $en = $this->brute((int) $this->a2->id, now()->subHour()->format('Y-m-d H:i:s'), now()->addHour()->format('Y-m-d H:i:s'), 'en_cours', ['arrivee_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $en->id, 'Trop tard'), 'vacation', 'vacation commencée');
    }

    // ---------------------------------------------------------------- vue hebdomadaire

    public function test_semaine_signale_a_pourvoir_non_pointee_retard_repos_et_surcharge(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->next(\Carbon\CarbonImmutable::MONDAY);
        $d = fn (int $n, string $h) => $lundi->addDays($n)->toDateString().' '.$h;
        $this->brute(null, $d(0, '08:00:00'), $d(0, '16:00:00'));                                           // à pourvoir
        $this->brute((int) $this->a1->id, $d(0, '18:00:00'), $d(1, '06:00:00'));                          // nuit
        $this->brute((int) $this->a1->id, $d(1, '12:00:00'), $d(1, '20:00:00'));                          // 6 h de repos : insuffisant
        $this->brute((int) $this->a1->id, $d(2, '12:00:00'), $d(2, '20:00:00'));                          // 16 h de repos : suffisant
        $this->brute((int) $this->a2->id, $d(0, '08:00:00'), $d(0, '16:00:00'), 'terminee', ['arrivee_le' => $d(0, '08:25:00'), 'depart_le' => $d(0, '16:00:00')]); // retard 25 min
        $this->brute((int) $this->a2->id, $d(3, '08:00:00'), $d(3, '16:00:00'), 'absente');                // l'absence ne compte pas dans les heures
        $this->brute((int) $this->a2->id, $d(4, '08:00:00'), $d(4, '16:00:00'), 'annulee');                // masquée
        foreach ([1, 2, 4, 5] as $n) {                                                                       // surcharge : 8 h + 4 × 12 h = 56 h
            $this->brute((int) $this->a2->id, $d($n, '08:00:00'), $d($n, '20:00:00'));
        }
        $this->connecter($this->direction, $this->a);
        $s = $this->vac->semaine($lundi->toDateString());
        $cellules = [];
        foreach ($s['postes'] as $p) {
            foreach ($p['jours'] as $jour) {
                array_push($cellules, ...$jour);
            }
        }
        $ouverte = array_values(array_filter($cellules, static fn ($c) => $c['a_pourvoir']));
        self::assertCount(1, $ouverte);
        $retard = array_values(array_filter($cellules, static fn ($c) => $c['en_retard']));
        self::assertSame([25], array_column($retard, 'retard_min'));
        $repos = array_values(array_filter($cellules, static fn ($c) => $c['repos_insuffisant']));
        self::assertSame([$d(1, '12:00:00')], array_column($repos, 'debut'), 'seule la vacation précédée de moins de 11 h de repos est signalée');
        self::assertSame(1, $s['totaux']['repos']);
        self::assertSame(1, $s['totaux']['absences']);
        self::assertSame(1, $s['totaux']['a_pourvoir']);
        self::assertSame(10, $s['totaux']['vacations'], 'les vacations annulées sont masquées');
        $surcharge = array_column($s['surcharge'], 'heures', 'nom');
        self::assertCount(1, $surcharge, 'seul l’agent qui dépasse 48 h est signalé');
        self::assertArrayHasKey('Marie Rabe', $surcharge);
        self::assertSame(56.0, $surcharge['Marie Rabe']);
        $filtre = $this->vac->semaine($lundi->toDateString(), null, (int) $this->a1->id);
        self::assertSame(3, $filtre['totaux']['vacations']);
        self::assertSame(0, $this->vac->semaine($lundi->addWeeks(3)->toDateString())['totaux']['vacations']);
    }

    public function test_vacation_non_pointee_apres_la_tolerance(): void
    {
        $this->brute((int) $this->a1->id, now()->subMinutes(30)->format('Y-m-d H:i:s'), now()->addHours(4)->format('Y-m-d H:i:s'));
        $this->brute((int) $this->a2->id, now()->subMinutes(5)->format('Y-m-d H:i:s'), now()->addHours(4)->format('Y-m-d H:i:s'));
        $this->brute((int) $this->a2->id, now()->subHours(10)->format('Y-m-d H:i:s'), now()->subHours(2)->format('Y-m-d H:i:s'));
        $this->connecter($this->direction, $this->a);
        $s = $this->vac->semaine(now()->subMinutes(30)->toDateString());
        self::assertSame(1, $s['totaux']['non_pointees'], 'en retard de plus de 15 min et vacation encore en cours ; la plus ancienne est déjà finie');
    }

    public function test_isolation_et_droits(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->vac->semaine($this->jour)['totaux']['vacations']);
        foreach ([fn () => $this->vac->annuler($this->directionB, (int) $v->id, 'Intrusion'), fn () => $this->vac->pointerArrivee($this->directionB, (int) $v->id)] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->vac->creer($interdit, ['poste_id' => $this->poste->id, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '09:00']),
                fn () => $this->vac->annuler($interdit, (int) $v->id, 'Sans droit'), fn () => $this->vac->affecter($interdit, (int) $v->id, null)] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        self::assertSame(1, Vacation030::query()->count());
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_du_planning(): void
    {
        $url = '/operations/garde/planning?date='.$this->jour;
        $corps = ['poste_id' => $this->poste->id, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '16:00', 'agent_id' => $this->a1->id, 'observations' => '<b>gras</b>'];
        $this->http($this->stock, $this->a)->get($url)->assertOk()->assertSee('Planning des vacations')->assertSee('Créer une vacation');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', ['heure_fin' => '08:00'] + $corps)->assertSessionHasErrors('heure_fin');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', $corps)->assertRedirect()->assertSessionHas('succes');
        $v = Vacation030::query()->firstOrFail();
        $page = $this->http($this->stock, $this->a)->get($url)->assertOk();
        $page->assertSee('Jean Rakoto')->assertSee('08:00–16:00')->assertSee('&lt;b&gt;gras&lt;/b&gt;', false)->assertDontSee('<b>gras</b>', false);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', $corps)->assertSessionHasErrors('agent_id');
        $r = $this->http($this->stock, $this->a)->post('/operations/garde/vacations/generer', ['poste_id' => $this->poste->id, 'du' => $this->jour, 'au' => $this->jours(5), 'jours' => [1, 2, 3, 4, 5, 6, 7], 'heure_debut' => '20:00', 'heure_fin' => '06:00', 'nombre' => 1]);
        $r->assertRedirect()->assertSessionHas('succes');
        self::assertSame(1 + 3, Vacation030::query()->count());
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/affecter', ['agent_id' => $this->a2->id, 'date' => $this->jour])->assertRedirect();
        self::assertSame((int) $this->a2->id, (int) $v->fresh()->agent_id);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/absent', ['motif' => 'x'])->assertSessionHasErrors('motif');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/absent', ['motif' => 'Malade', 'remplacant_id' => $this->a1->id, 'date' => $this->jour])->assertRedirect();
        self::assertSame('absente', $v->fresh()->statut);
        $encours = $this->brute((int) $this->a1->id, now()->subHour()->format('Y-m-d H:i:s'), now()->addHours(7)->format('Y-m-d H:i:s'));
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/arrivee', ['instant' => now()->addHours(2)->format('Y-m-d\TH:i')])->assertSessionHasErrors('instant');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/arrivee', [])->assertRedirect()->assertSessionHas('succes');
        self::assertSame('en_cours', $encours->fresh()->statut);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/depart', [])->assertRedirect()->assertSessionHas('succes');
        self::assertSame('terminee', $encours->fresh()->statut);
        $annulable = Vacation030::query()->where('statut', 'planifiee')->whereNull('agent_id')->firstOrFail();
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$annulable->id.'/annuler', ['motif' => 'Suspension du contrat'])->assertRedirect();
        self::assertSame('annulee', $annulable->fresh()->statut);

        $this->http($this->comptable, $this->a)->get($url)->assertOk()->assertDontSee('Créer une vacation');
        $this->http($this->comptable, $this->a)->post('/operations/garde/vacations', $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/vacations/generer', ['poste_id' => $this->poste->id])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->post('/operations/garde/vacations/'.$v->id.'/annuler', ['motif' => 'Sans droit'])->assertForbidden();
        $this->http($this->directionB, $this->b)->post('/operations/garde/vacations/'.$v->id.'/annuler', ['motif' => 'Autre société'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get($url)->assertOk()->assertDontSee('Jean Rakoto');
    }
}
```

### FILE: tests/Feature/RapportGarde030FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RapportGarde030;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RapportGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private RapportGarde030 $rapport;
    private PosteGarde030 $p1;
    private PosteGarde030 $p2;
    private Agent030 $a1;
    private Agent030 $a2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        $this->rapport = app(RapportGarde030::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->p1 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->p2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
        $this->a1 = $this->agent('Rakoto', 'Jean');
        $this->a2 = $this->agent('Rabe', 'Marie');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function agent(string $nom, string $prenom): Agent030
    {
        $this->connecter($this->direction, $this->a);
        return app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => $nom, 'prenom' => $prenom, 'date_entree' => '2025-01-01']);
    }

    private function vac(PosteGarde030 $p, ?Agent030 $a, string $debut, string $fin, string $statut = 'terminee', ?string $arrivee = null, ?string $depart = null): Vacation030
    {
        return Vacation030::query()->create(['poste_id' => $p->id, 'agent_id' => $a?->id, 'debut' => $debut, 'fin' => $fin, 'statut' => $statut, 'arrivee_le' => $arrivee, 'depart_le' => $depart]);
    }

    /** Mars 2026 : jeu de données dont tous les résultats sont calculés à la main (voir les assertions). */
    private function marsComplet(): void
    {
        $this->vac($this->p1, $this->a1, '2026-03-02 08:00:00', '2026-03-02 16:00:00', 'terminee', '2026-03-02 08:00:00', '2026-03-02 16:00:00');   // 8 h prestées
        $this->vac($this->p1, $this->a1, '2026-03-03 08:00:00', '2026-03-03 16:00:00', 'terminee', '2026-03-03 08:30:00', '2026-03-03 16:30:00');   // 8 h, retard 30 min
        $this->vac($this->p1, $this->a1, '2026-03-04 08:00:00', '2026-03-04 16:00:00', 'absente');
        $this->vac($this->p1, $this->a2, '2026-03-05 18:00:00', '2026-03-06 06:00:00', 'terminee', '2026-03-05 17:55:00', '2026-03-06 06:10:00');   // nuit : 12 h 15
        $this->vac($this->p1, null, '2026-03-07 08:00:00', '2026-03-07 16:00:00', 'planifiee');                                                      // à pourvoir
        $this->vac($this->p1, $this->a1, '2026-03-08 08:00:00', '2026-03-08 16:00:00', 'annulee');                                                   // exclue
        $this->vac($this->p1, $this->a2, '2026-03-09 08:00:00', '2026-03-09 16:00:00', 'planifiee');                                                 // ni pointée ni terminée
        $this->vac($this->p2, $this->a1, '2026-03-10 08:00:00', '2026-03-10 12:00:00', 'terminee', '2026-03-10 08:10:00', '2026-03-10 12:00:00');   // retard de 10 min : sous la tolérance
        $this->vac($this->p1, $this->a1, '2026-04-01 08:00:00', '2026-04-01 16:00:00', 'terminee', '2026-04-01 08:00:00', '2026-04-01 16:00:00');   // autre mois
    }

    private function ligne(array $r, string $poste, string $agent): array
    {
        foreach ($r['lignes'] as $l) {
            if ($l['poste'] === $poste && $l['agent'] === $agent) {
                return $l;
            }
        }
        self::fail('Ligne absente : '.$poste.' / '.$agent);
    }

    // ---------------------------------------------------------------- heures

    public function test_heures_prevues_et_prestees_par_poste_et_par_agent(): void
    {
        $this->marsComplet();
        $this->connecter($this->direction, $this->a);
        $r = $this->rapport->heures('2026-03');
        $l = $this->ligne($r, 'Poste principal', 'Jean Rakoto');
        self::assertSame([3, 24.0, 16.0, 1, 1, 30], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['absences'], $l['retards'], $l['retard_min']]);
        $l = $this->ligne($r, 'Poste principal', 'Marie Rabe');
        self::assertSame([2, 20.0, 12.25, 0, 0, 0], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['absences'], $l['retards'], $l['retard_min']], 'arrivée en avance : pas de retard ; vacation non pointée : 0 h prestée');
        $l = $this->ligne($r, 'Poste principal', 'À pourvoir');
        self::assertSame([1, 8.0, 0.0, 1], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['a_pourvoir']]);
        $l = $this->ligne($r, 'Poste B', 'Jean Rakoto');
        self::assertSame([1, 4.0, 3.83, 0], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['retards']], '10 minutes de retard : sous la tolérance de 15');
        self::assertCount(4, $r['lignes']);
        $t = $r['total'];
        self::assertSame([7, 56.0, 32.08, 1, 1, 30, 1], [$t['vacations'], $t['prevues_h'], $t['prestees_h'], $t['absences'], $t['retards'], $t['retard_min'], $t['a_pourvoir']]);
        $postes = array_column($r['postes'], null, 'poste');
        self::assertSame([6, 52.0, 28.25], [$postes['Poste principal']['vacations'], $postes['Poste principal']['prevues_h'], $postes['Poste principal']['prestees_h']]);
        self::assertSame([1, 4.0, 3.83], [$postes['Poste B']['vacations'], $postes['Poste B']['prevues_h'], $postes['Poste B']['prestees_h']]);
        $seul = $this->rapport->heures('2026-03', (int) $this->p2->id);
        self::assertSame([1, 4.0], [$seul['total']['vacations'], $seul['total']['prevues_h']]);
        self::assertSame([], $this->rapport->heures('2026-02')['lignes'], 'aucune vacation en février');
        self::assertSame(8.0, $this->rapport->heures('2026-04')['total']['prestees_h']);
        foreach (['2026-13', '2026-00', 'mars', '2026-3', ''] as $mauvais) {
            try {
                $this->rapport->heures($mauvais);
                self::fail('Refus attendu : '.$mauvais);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('mois', $e->errors());
            }
        }
    }

    public function test_les_heures_ne_traversent_pas_les_societes(): void
    {
        $this->marsComplet();
        $this->connecter($this->directionB, $this->b);
        $r = $this->rapport->heures('2026-03');
        self::assertSame([[], 0], [$r['lignes'], $r['total']['vacations']]);
    }

    // ---------------------------------------------------------------- CSV

    public function test_export_csv_pour_tableur_francais(): void
    {
        $this->marsComplet();
        $this->connecter($this->direction, $this->a);
        $csv = $this->rapport->csv($this->rapport->heures('2026-03'));
        self::assertStringStartsWith("\xEF\xBB\xBFMois;Poste;Client;Agent;Matricule;Vacations;Heures prévues;Heures prestées;Absences;Retards;Minutes de retard\r\n", $csv);
        $lignes = explode("\r\n", rtrim($csv, "\r\n"));
        self::assertCount(1 + 4 + 1, $lignes, 'en-tête, quatre lignes, total');
        self::assertContains('2026-03;"Poste principal";"Hôtel Soleil";"Jean Rakoto";"'.$this->a1->matricule.'";3;24,00;16,00;1;1;30', $lignes);
        self::assertSame('2026-03;"TOTAL";"";"";"";7;56,00;32,08;1;1;30', end($lignes));
        self::assertStringContainsString(';3;24,00;16,00;1;1;30', $csv, 'décimales à la virgule');
    }

    public function test_les_formules_de_tableur_sont_neutralisees_dans_lexport(): void
    {
        $dangereux = $this->agent('Piege', '=HYPERLINK("http://exemple.invalide")');
        $this->vac($this->p1, $dangereux, '2026-03-02 08:00:00', '2026-03-02 09:00:00', 'terminee', '2026-03-02 08:00:00', '2026-03-02 09:00:00');
        $this->connecter($this->direction, $this->a);
        $csv = $this->rapport->csv($this->rapport->heures('2026-03'));
        self::assertStringNotContainsString(';"=HYPERLINK', $csv);
        self::assertStringContainsString('"HYPERLINK(""http://exemple.invalide"") Piege"', $csv, 'le « = » initial est retiré et les guillemets sont doublés');
    }

    // ---------------------------------------------------------------- indicateurs du moment

    public function test_indicateurs_du_moment(): void
    {
        $fmt = static fn (\DateTimeInterface $d): string => $d->format('Y-m-d H:i:s');
        $this->vac($this->p1, $this->a1, $fmt(now()->subHour()), $fmt(now()->addHours(7)), 'en_cours', $fmt(now()->subHour()));
        $this->vac($this->p1, $this->a2, $fmt(now()->subHour()), $fmt(now()->addHours(7)), 'en_cours', $fmt(now()->subHour()));
        $this->vac($this->p2, $this->a1, $fmt(now()->subHours(30)), $fmt(now()->subHours(22)), 'terminee', $fmt(now()->subHours(30)), $fmt(now()->subHours(22)));
        $this->vac($this->p1, null, $fmt(now()->addDay()), $fmt(now()->addDay()->addHours(8)), 'planifiee');                       // à pourvoir sous 7 jours
        $this->vac($this->p1, null, $fmt(now()->addDays(6)), $fmt(now()->addDays(6)->addHours(8)), 'planifiee');                   // à pourvoir sous 7 jours
        $this->vac($this->p1, null, $fmt(now()->addDays(8)), $fmt(now()->addDays(8)->addHours(8)), 'planifiee');                   // au-delà de 7 jours
        $this->vac($this->p1, null, $fmt(now()->subDays(2)), $fmt(now()->subDays(2)->addHours(8)), 'planifiee');                   // passée
        $this->vac($this->p2, $this->a2, $fmt(now()->subMinutes(30)), $fmt(now()->addHours(2)), 'planifiee');                       // non pointée (30 min)
        $this->vac($this->p2, $this->a1, $fmt(now()->subMinutes(5)), $fmt(now()->addHours(2)), 'planifiee');                        // dans la tolérance
        $this->vac($this->p2, $this->a1, $fmt(now()->subHours(6)), $fmt(now()->subHours(1)), 'planifiee');                          // finie : plus « non pointée »
        $this->vac($this->p1, $this->a2, $fmt(now()->startOfDay()->addMinute()), $fmt(now()->startOfDay()->addHour()), 'annulee');
        $habil = $this->agent('Habilitation', 'Proche');
        DB::table('agents_030')->where('id', $habil->id)->update(['habilitation_jusqu_au' => now()->addDays(10)->toDateString()]);
        $this->connecter($this->direction, $this->a);
        $i = $this->rapport->indicateurs();
        self::assertSame(2, $i['en_service']);
        self::assertSame(2, $i['a_pourvoir_7j']);
        self::assertSame(1, $i['non_pointees']);
        self::assertSame(1, $i['habilitations_proches']);
        self::assertGreaterThanOrEqual(2, $i['aujourdhui'], 'au moins les deux vacations en cours (ou davantage si elles débutent aujourd’hui)');
        self::assertIsFloat($i['heures_mois']);
    }

    public function test_heures_du_mois_en_cours(): void
    {
        $f = static fn (\DateTimeInterface $d): string => $d->format('Y-m-d H:i:s');
        $debut = \Carbon\CarbonImmutable::now()->startOfMonth()->addHours(8);
        $this->vac($this->p1, $this->a1, $f($debut), $f($debut->addHours(8)), 'terminee', $f($debut), $f($debut->addHours(8)));
        $avant = $debut->subMonth();
        $this->vac($this->p1, $this->a1, $f($avant), $f($avant->addHours(8)), 'terminee', $f($avant), $f($avant->addHours(8)));
        $this->connecter($this->direction, $this->a);
        self::assertSame(8.0, $this->rapport->indicateurs()['heures_mois'], 'seul le mois en cours est compté');
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0.0, $this->rapport->indicateurs()['heures_mois']);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_pages_et_telechargement(): void
    {
        $this->marsComplet();
        $page = $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03')->assertOk();
        $page->assertSee('Heures prestées — 2026-03')->assertSee('32,08')->assertSee('Jean Rakoto')->assertSee('À pourvoir')->assertSee('Exporter en CSV');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&poste_id='.$this->p2->id)->assertOk()->assertDontSee('Marie Rabe');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-13')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=mars')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=xml')->assertSessionHasErrors('format');
        $csv = $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertOk();
        $csv->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Content-Disposition', 'attachment; filename="heures-gardiennage-2026-03.csv"');
        self::assertStringStartsWith("\xEF\xBB\xBFMois;Poste", $csv->getContent());
        $this->http($this->comptable, $this->a)->get('/operations/garde/rapport?mois=2026-03')->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertOk();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rapport?mois=2026-03')->assertOk()->assertSee('Aucune vacation ce mois-ci.')->assertDontSee('Jean Rakoto');
        $tab = $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk();
        $tab->assertSee('Agents en service')->assertSee('Heures prestées ce mois')->assertSee('Habilitations à renouveler');
    }
}
```

### FILE: phpunit.fortitude030.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 030 — Gardiennage : effectifs et présence">
        <file>tests/Unit/CalculVacations030UnitTest.php</file>
        <file>tests/Feature/AgentsPostesGarde030FeatureTest.php</file>
        <file>tests/Feature/VacationsGarde030FeatureTest.php</file>
        <file>tests/Feature/RapportGarde030FeatureTest.php</file>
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

### FILE: GUIDE_030_GARDIENNAGE_EFFECTIFS_PRESENCE.md | MODE: create
````markdown
# Livraison 030 — Gardiennage (Sentinel) : effectifs et présence

Première partie du module Sentinel : agents, postes de garde chez les clients, planning des vacations, pointage et heures prestées.
La suite (rondes, incidents, tableau de bord Sentinel) fera l'objet de la livraison 031. Prérequis : livraison 029.
Cette livraison **ne remplace aucun fichier** : elle ajoute des fichiers et modifie deux fichiers existants par script (`bootstrap/providers.php` et le menu).

## 1. Agents de sécurité
- Fiche minimale : matricule (unique par société), nom, prénom, téléphone, compte utilisateur éventuel, qualification (ex. SSIAP 1, SST),
  **date de fin de validité de l'habilitation**, dates d'entrée et de sortie, état (actif, suspendu, sorti). Aucune pièce d'identité, aucune donnée de paie.
- Un agent suspendu ou sorti ne peut plus être affecté ; on ne peut pas suspendre ni faire sortir un agent qui a encore des vacations à venir ou en cours
  (il faut d'abord les réaffecter). La reprise efface la date de sortie.
- Le tableau de bord signale les **habilitations expirées ou à renouveler sous 30 jours**.

## 2. Postes de garde
- Un poste = un client, un site et un contrat éventuels, un type (gardiennage, accueil, sécurité incendie, rondes, autre), des consignes,
  un effectif requis (1 à 50). Un même client ne peut pas avoir deux postes de même nom ; le client d'un poste ne se modifie pas.
- On ne peut pas désactiver un poste qui a des vacations planifiées à venir.

## 3. Planning des vacations
- Vue **semaine** (lundi → dimanche) par poste ; création d'une vacation, **génération en série** de vacations « à pourvoir » (période de 62 jours maximum,
  jours de la semaine au choix, nombre d'agents par créneau, 500 vacations au plus par opération) — rejouable sans doublon : seul le manque est créé.
  Une fin plus tôt que le début signifie une vacation de nuit qui finit le lendemain.
- **Règles bloquantes** : un agent ne peut pas avoir deux vacations (planifiées ou en cours) qui se chevauchent ; il doit être actif, présent dans la société
  à la date de la vacation et titulaire d'une **habilitation valide jusqu'à la fin de la vacation**. Des vacations qui se touchent sont admises.
- **Alertes affichées (non bloquantes)** : vacation à pourvoir, agent affecté **non pointé** après 15 minutes, **retard** à l'arrivée, **repos de moins de 11 h** avant
  une vacation, agent à **plus de 48 h** dans la semaine.
- Affectation, remplacement et remise « à pourvoir » d'une vacation planifiée ; **absence avec remplaçant** (l'absence et l'affectation du remplaçant se font
  en une seule opération : si le remplaçant est refusé, rien n'est enregistré) ; annulation motivée d'une vacation non commencée.

## 4. Pointage et heures prestées
- Pointage de l'**arrivée** (de 2 h avant le début jusqu'à la fin de la vacation) puis du **départ** ; jamais dans le futur ; heure saisie ou heure courante.
- Page **Heures prestées** par mois, poste et agent : vacations, heures prévues (planning), **heures prestées (pointage)**, absences, retards (au-delà de 15 minutes) ;
  **export CSV** pour tableur français (séparateur « ; », UTF-8 avec BOM, décimales à la virgule, formules de tableur neutralisées) — base de contrôle et de facturation.

## Droits et protection des données
- Consultation : membres **directs** de la société. Gestion des agents et des postes : direction (et accès groupe complet). Planning et pointage : direction et stock.
- Les données des agents étant personnelles, **un prestataire en mandat (024) n'y a jamais accès**, quel que soit son profil de mandat.
- Chaque société ne voit que ses agents, ses postes et ses vacations ; toutes les modifications sont inscrites au journal d'audit.

## Installation
```cmd
php apply_patch.php livraison_030_gardiennage_effectifs_presence.md
php artisan migrate
php apply_edits_030.php
php apply_nav_030.php
php artisan optimize:clear
```
`apply_edits_030.php` enregistre le fournisseur de routes du module dans `bootstrap/providers.php` ; `apply_nav_030.php` ajoute le lien « Gardiennage (Sentinel) »
au menu. Les deux scripts sont sans danger si vous les relancez et sauvegardent le fichier modifié dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (**supprime agents, postes et vacations**).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude030.xml
```

## Recette manuelle
1. Gardiennage > Agents > Nouvel agent (avec une habilitation valable plusieurs mois) ; Postes de garde > Nouveau poste pour un client.
2. Planning : « Générer des vacations en série » (poste, semaine, 18:00 → 06:00, du lundi au vendredi) : des vacations « À POURVOIR » apparaissent.
3. Affecter un agent ; essayer de l'affecter à une vacation qui chevauche : refus avec les horaires en conflit.
4. Mettre une habilitation expirant demain, essayer une vacation après-demain : refus ; le tableau de bord signale l'habilitation.
5. Pointer l'arrivée puis le départ ; ouvrir « Heures prestées » : heures prévues et prestées du mois, retards éventuels ; exporter le CSV et l'ouvrir dans le tableur.
6. Déclarer une absence avec un remplaçant : la vacation passe en « Absence » et une vacation de remplacement apparaît.
7. Se connecter avec un compte comptable ou un prestataire en mandat : le planning est consultable pour le comptable direct, interdit au prestataire.

## Limites connues (suite : livraison 031)
- Pas de **rondes** (parcours, points de contrôle), de **main courante / incidents** ni de **véhicules** : livraison 031.
- Le pointage est saisi par la direction ou le stock ; il n'y a pas encore de pointage par l'agent lui-même (application mobile) ni de géolocalisation.
- Pas de calcul de paie, de majorations (nuit, dimanche, jours fériés) ni de génération automatique des factures de gardiennage ; le CSV d'heures prestées sert de base.
- Le repos de 11 h et le plafond de 48 h hebdomadaires sont des **alertes** : adaptez-les à votre convention collective et à la législation locale.
- Les vacations plus anciennes de 31 jours ou plus lointaines d'un an ne se créent pas depuis le formulaire.
````
