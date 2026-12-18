# Livraison 035 — Télésurveillance (Aegis) : abonnés, alarmes et levée de doute

Installation : voir GUIDE_035_TELESURVEILLANCE.md. Prérequis : livraisons 032, 033 et 034 appliquées.
1. `php apply_patch.php livraison_035_telesurveillance.md`
2. `php apply_nav_035.php`
3. `php artisan migrate`

### FILE: database/migrations/2026_11_28_035000_create_alarmes_035.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Télésurveillance (Aegis) — abonnés (sites surveillés), contacts d'urgence, alarmes et journal de traitement.
 * Le mot de passe verbal de levée de doute n'est jamais stocké en clair (colonne chiffrée). Le journal d'une alarme est
 * un historique : l'application n'y modifie ni ne supprime jamais de ligne.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('abonnes_alarme_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('site_client_id');
            $t->unsignedBigInteger('contrat_id')->nullable();
            $t->string('numero_abonne', 30);
            $t->enum('statut', ['actif', 'suspendu', 'resilie'])->default('actif');
            $t->string('transmetteur_reference', 80)->nullable();
            $t->string('consignes_operateur', 1000)->nullable();
            $t->text('mot_de_passe_chiffre')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique('site_client_id', 'uq_035_abonne_site');
            $t->unique(['societe_id', 'numero_abonne'], 'uq_035_abonne_numero');
            $t->foreign('societe_id', 'fk_035_abonne_societe')->references('id')->on('societes');
            $t->foreign('site_client_id', 'fk_035_abonne_site')->references('id')->on('sites_clients');
            $t->foreign('contrat_id', 'fk_035_abonne_contrat')->references('id')->on('contrats_clients');
            $t->foreign('created_by', 'fk_035_abonne_created_by')->references('id')->on('users');
        });

        Schema::create('contacts_urgence_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('abonne_id');
            $t->unsignedTinyInteger('ordre');
            $t->string('nom', 100);
            $t->enum('lien', ['responsable', 'proprietaire', 'gardien', 'voisin', 'famille', 'technicien', 'autre'])->default('responsable');
            $t->string('telephone', 40);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['abonne_id', 'ordre'], 'uq_035_contact_ordre');
            $t->foreign('societe_id', 'fk_035_contact_societe')->references('id')->on('societes');
            $t->foreign('abonne_id', 'fk_035_contact_abonne')->references('id')->on('abonnes_alarme_035');
            $t->foreign('created_by', 'fk_035_contact_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE contacts_urgence_035 ADD CONSTRAINT chk_035_contact CHECK (ordre BETWEEN 1 AND 10)');

        Schema::create('alarmes_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('abonne_id');
            $t->enum('type', ['intrusion', 'panique', 'incendie', 'autoprotection', 'technique', 'coupure', 'test']);
            $t->string('zone', 60)->nullable();
            $t->enum('source', ['manuelle', 'import'])->default('manuelle');
            $t->unsignedTinyInteger('priorite');
            $t->unsignedSmallInteger('delai_cible_secondes');
            $t->dateTime('recu_le');
            $t->enum('statut', ['nouvelle', 'en_traitement', 'levee_doute', 'intervention', 'cloturee'])->default('nouvelle');
            $t->unsignedInteger('operateur_id')->nullable();
            $t->dateTime('prise_en_charge_le')->nullable();
            $t->dateTime('intervention_demandee_le')->nullable();
            $t->enum('resultat', ['fausse_alarme', 'alarme_confirmee', 'test', 'technique', 'sans_suite'])->nullable();
            $t->string('commentaire_cloture', 500)->nullable();
            $t->dateTime('cloture_le')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'priorite', 'recu_le'], 'ix_035_alarme_file');
            $t->index(['abonne_id', 'recu_le'], 'ix_035_alarme_abonne');
            $t->foreign('societe_id', 'fk_035_alarme_societe')->references('id')->on('societes');
            $t->foreign('abonne_id', 'fk_035_alarme_abonne')->references('id')->on('abonnes_alarme_035');
            $t->foreign('operateur_id', 'fk_035_alarme_operateur')->references('id')->on('users');
            $t->foreign('created_by', 'fk_035_alarme_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE alarmes_035 ADD CONSTRAINT chk_035_alarme CHECK ("
            ."((statut = 'nouvelle' AND operateur_id IS NULL AND prise_en_charge_le IS NULL AND resultat IS NULL AND cloture_le IS NULL)"
            ." OR (statut IN ('en_traitement', 'levee_doute', 'intervention') AND operateur_id IS NOT NULL AND prise_en_charge_le IS NOT NULL AND resultat IS NULL AND cloture_le IS NULL)"
            ." OR (statut = 'cloturee' AND operateur_id IS NOT NULL AND prise_en_charge_le IS NOT NULL AND resultat IS NOT NULL AND cloture_le IS NOT NULL AND cloture_le >= prise_en_charge_le))"
            ." AND (prise_en_charge_le IS NULL OR prise_en_charge_le >= recu_le))");

        Schema::create('actions_alarme_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('alarme_id');
            $t->dateTime('horodatage');
            $t->enum('type', ['prise_en_charge', 'appel_contact', 'appel_site', 'forces_ordre', 'intervention', 'arrivee_site', 'note', 'cloture']);
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->enum('resultat', ['joint', 'injoignable', 'pas_de_reponse', 'mot_de_passe_correct', 'mot_de_passe_incorrect'])->nullable();
            $t->string('commentaire', 500)->nullable();
            $t->unsignedInteger('user_id');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['alarme_id', 'horodatage'], 'ix_035_action_alarme');
            $t->foreign('societe_id', 'fk_035_action_societe')->references('id')->on('societes');
            $t->foreign('alarme_id', 'fk_035_action_alarme')->references('id')->on('alarmes_035');
            $t->foreign('contact_id', 'fk_035_action_contact')->references('id')->on('contacts_urgence_035');
            $t->foreign('user_id', 'fk_035_action_user')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actions_alarme_035');
        Schema::dropIfExists('alarmes_035');
        Schema::dropIfExists('contacts_urgence_035');
        Schema::dropIfExists('abonnes_alarme_035');
    }
};
```

### FILE: app/Support/CatalogueAlarmes035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/** Types d'alarme, priorités et délais cibles de prise en charge (en secondes) de la télésurveillance. */
final class CatalogueAlarmes035
{
    public const TYPES = ['panique' => 'Panique / agression', 'incendie' => 'Incendie', 'intrusion' => 'Intrusion', 'autoprotection' => 'Autoprotection / sabotage',
        'technique' => 'Défaut technique', 'coupure' => 'Coupure secteur / batterie', 'test' => 'Test cyclique'];
    /** 1 = urgence vitale ou incendie, 4 = test. */
    public const PRIORITES = ['panique' => 1, 'incendie' => 1, 'intrusion' => 2, 'autoprotection' => 2, 'technique' => 3, 'coupure' => 3, 'test' => 4];
    public const DELAIS_CIBLES = [1 => 60, 2 => 120, 3 => 900, 4 => 3600];
    public const STATUTS = ['nouvelle' => 'Nouvelle', 'en_traitement' => 'En traitement', 'levee_doute' => 'Levée de doute', 'intervention' => 'Intervention demandée', 'cloturee' => 'Clôturée'];
    public const RESULTATS = ['fausse_alarme' => 'Fausse alarme', 'alarme_confirmee' => 'Alarme confirmée', 'test' => 'Test', 'technique' => 'Défaut technique', 'sans_suite' => 'Sans suite'];
    public const ACTIONS = ['prise_en_charge' => 'Prise en charge', 'appel_contact' => 'Appel d’un contact', 'appel_site' => 'Appel du site', 'forces_ordre' => 'Forces de l’ordre / secours alertés',
        'intervention' => 'Intervention demandée', 'arrivee_site' => 'Intervenant sur place', 'note' => 'Note', 'cloture' => 'Clôture'];
    public const ACTIONS_SAISIES = ['appel_contact', 'appel_site', 'forces_ordre', 'intervention', 'arrivee_site', 'note'];
    public const RESULTATS_APPEL = ['joint' => 'Joint', 'injoignable' => 'Injoignable', 'pas_de_reponse' => 'Pas de réponse', 'mot_de_passe_correct' => 'Joint, mot de passe correct',
        'mot_de_passe_incorrect' => 'Joint, mot de passe incorrect'];
    public const STATUTS_ABONNE = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'resilie' => 'Résilié'];
    public const LIENS = ['responsable' => 'Responsable', 'proprietaire' => 'Propriétaire', 'gardien' => 'Gardien', 'voisin' => 'Voisin', 'famille' => 'Famille', 'technicien' => 'Technicien', 'autre' => 'Autre'];
    public const FAUSSES_ALARMES_SEUIL = 3;
}
```

### FILE: app/Support/AccesAlarmes035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits de la télésurveillance. Consulter : direction, intervenant et lecteur (rôles locaux ou issus d'un mandat, par exemple
 * l'équipe d'intervention d'une autre société du groupe), accès groupe lecture ou complet. Traiter une alarme : direction et
 * intervenant. Tenir les abonnés et leurs contacts : direction. Le mot de passe verbal ne se définit et ne s'affiche que
 * pour les membres DIRECTS de la société (direction, et intervenant pour l'affichage) : jamais par mandat ni par accès groupe.
 */
final class AccesAlarmes035
{
    public static function voir(?User $user): bool
    {
        return self::autorise($user, ['direction', 'intervenant', 'lecteur'], true, true);
    }

    public static function traiter(?User $user): bool
    {
        return self::autorise($user, ['direction', 'intervenant'], false, true);
    }

    public static function gerer(?User $user): bool
    {
        return self::autorise($user, ['direction'], false, false);
    }

    public static function definirMotDePasse(?User $user): bool
    {
        return self::roleDirect($user, ['direction']);
    }

    public static function afficherMotDePasse(?User $user): bool
    {
        return self::roleDirect($user, ['direction', 'intervenant']);
    }

    /** @param list<string> $roles */
    private static function autorise(?User $user, array $roles, bool $groupeLecture, bool $mandats): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        if ($user->acces_groupe === 'lecture') {
            return $groupeLecture;
        }
        $societe = self::societe($user);
        if ($societe === null) {
            return false;
        }
        $q = DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)->whereIn('role', $roles);
        if (! $mandats) {
            $q->whereNull('mandat_id');
        }

        return $q->exists();
    }

    /** @param list<string> $roles */
    private static function roleDirect(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif || in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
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

### FILE: app/Models/AbonneAlarme035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Site surveillé par la télésurveillance. Le mot de passe verbal chiffré n'est jamais exposé (masqué à la sérialisation). */
final class AbonneAlarme035 extends Model
{
    use AppartientASociete;

    protected $table = 'abonnes_alarme_035';
    protected $fillable = ['site_client_id', 'contrat_id', 'numero_abonne', 'statut', 'transmetteur_reference', 'consignes_operateur', 'mot_de_passe_chiffre', 'created_by'];
    protected $hidden = ['mot_de_passe_chiffre'];
}
```

### FILE: app/Models/ContactUrgence035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class ContactUrgence035 extends Model
{
    use AppartientASociete;

    protected $table = 'contacts_urgence_035';
    protected $fillable = ['abonne_id', 'ordre', 'nom', 'lien', 'telephone', 'actif', 'created_by'];
}
```

### FILE: app/Models/Alarme035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Alarme035 extends Model
{
    use AppartientASociete;

    protected $table = 'alarmes_035';
    protected $fillable = ['abonne_id', 'type', 'zone', 'source', 'priorite', 'delai_cible_secondes', 'recu_le', 'statut', 'operateur_id', 'prise_en_charge_le',
        'intervention_demandee_le', 'resultat', 'commentaire_cloture', 'cloture_le', 'created_by'];
}
```

### FILE: app/Models/ActionAlarme035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Ligne du journal d'une alarme : historique non modifiable (aucune mise à jour, aucune suppression par l'application). */
final class ActionAlarme035 extends Model
{
    use AppartientASociete;

    public const UPDATED_AT = null;
    protected $table = 'actions_alarme_035';
    protected $fillable = ['alarme_id', 'horodatage', 'type', 'contact_id', 'resultat', 'commentaire', 'user_id'];
}
```

### FILE: app/Services/AbonnesAlarme035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AbonneAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\ContratClient;
use App\Models\SiteClient;
use App\Models\User;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use App\Support\SocieteActive;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Abonnés de la télésurveillance (un site client surveillé par abonné), contacts d'urgence ordonnés et mot de passe verbal.
 * Le mot de passe verbal est chiffré au repos, jamais écrit dans l'audit, les listes ou les exports ; chaque affichage est tracé.
 */
final class AbonnesAlarme035
{
    public const CONTACTS_MAX = 10;
    public const MOT_DE_PASSE_MIN = 4;
    public const MOT_DE_PASSE_MAX = 40;

    /** @param array{statut?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'abonnes_alarme_035';
        $q = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', $t.'.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->select($t.'.id', $t.'.numero_abonne', $t.'.statut', $t.'.transmetteur_reference', $t.'.consignes_operateur', $t.'.site_client_id', $t.'.contrat_id', 's.nom as site_nom', 's.adresse', 's.ville', 'c.nom as client_nom')
            ->selectRaw("($t.mot_de_passe_chiffre IS NOT NULL) AS mot_de_passe_defini")
            ->selectRaw("EXISTS(SELECT 1 FROM alarmes_035 al WHERE al.abonne_id = $t.id AND al.statut <> 'cloturee') AS alarme_ouverte");
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where($t.'.numero_abonne', 'like', $terme)->orWhere('s.nom', 'like', $terme)->orWhere('c.nom', 'like', $terme)->orWhere('s.ville', 'like', $terme));
        }

        return $q->orderByRaw("FIELD($t.statut, 'actif', 'suspendu', 'resilie')")->orderBy('c.nom')->orderBy('s.nom')->orderBy($t.'.id');
    }

    /** @param array<string, mixed> $d site_client_id, numero_abonne, contrat_id?, transmetteur_reference?, consignes_operateur? */
    public function creer(User $acteur, array $d): AbonneAlarme035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        $site = SiteClient::query()->whereKey((int) ($d['site_client_id'] ?? 0))->first();
        if ($site === null || ! (bool) $site->actif) {
            throw ValidationException::withMessages(['site_client_id' => 'Site client introuvable ou inactif dans cette société.']);
        }
        if (AbonneAlarme035::query()->where('site_client_id', $site->id)->exists()) {
            throw ValidationException::withMessages(['site_client_id' => 'Ce site est déjà un abonné de la télésurveillance.']);
        }
        $v = $this->normaliser($d, $societe, null, (int) $site->client_id);

        return DB::transaction(function () use ($acteur, $societe, $site, $v): AbonneAlarme035 {
            $a = AbonneAlarme035::query()->create($v + ['site_client_id' => $site->id, 'statut' => 'actif', 'created_by' => $acteur->id]);
            $a->refresh();
            $this->auditer($societe, (int) $a->id, 'create', null, $this->visible($a));

            return $a;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): AbonneAlarme035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): AbonneAlarme035 {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $clientId = (int) SiteClient::query()->whereKey($a->site_client_id)->value('client_id');
            $v = $this->normaliser($d, $societe, $a, $clientId);
            $avant = $this->visible($a);
            $a->fill($v);
            if ($a->isDirty()) {
                $a->save();
                $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
            }

            return $a;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut): void
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, CatalogueAlarmes035::STATUTS_ABONNE)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut): void {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($a->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’abonné est déjà dans cet état.']);
            }
            if ($statut !== 'actif' && Alarme035::query()->where('abonne_id', $a->id)->where('statut', '!=', 'cloturee')->exists()) {
                throw ValidationException::withMessages(['statut' => 'Clôturez d’abord les alarmes ouvertes de ce site.']);
            }
            $avant = $this->visible($a);
            $a->forceFill(['statut' => $statut])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
        });
    }

    public function definirMotDePasse(User $acteur, int $id, string $motDePasse): void
    {
        abort_unless(AccesAlarmes035::definirMotDePasse($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $motDePasse = trim($motDePasse);
        if (mb_strlen($motDePasse) < self::MOT_DE_PASSE_MIN || mb_strlen($motDePasse) > self::MOT_DE_PASSE_MAX) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Mot de passe verbal : '.self::MOT_DE_PASSE_MIN.' à '.self::MOT_DE_PASSE_MAX.' caractères.']);
        }
        DB::transaction(function () use ($acteur, $societe, $id, $motDePasse): void {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $avant = $this->visible($a);
            $a->forceFill(['mot_de_passe_chiffre' => Crypt::encryptString($motDePasse)])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
            $this->evenement($acteur, $societe, 'telesurveillance.mot_de_passe_defini', (int) $a->id, null);
        });
    }

    /**
     * Affiche le mot de passe verbal : direction à tout moment, intervenant uniquement pendant une alarme ouverte du site.
     * Chaque affichage est tracé dans le journal de sécurité.
     */
    public function revelerMotDePasse(User $acteur, int $id, ?int $alarmeId = null): string
    {
        abort_unless(AccesAlarmes035::afficherMotDePasse($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $a = AbonneAlarme035::query()->whereKey($id)->firstOrFail();
        $direction = DB::table('user_societes')->where('user_id', $acteur->id)->where('societe_id', $societe)->whereNull('mandat_id')->where('role', 'direction')->exists();
        if (! $direction && ! Alarme035::query()->where('abonne_id', $a->id)->where('statut', '!=', 'cloturee')->exists()) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Le mot de passe ne s’affiche que pendant le traitement d’une alarme de ce site.']);
        }
        if ($a->mot_de_passe_chiffre === null) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Aucun mot de passe verbal défini pour ce site.']);
        }
        try {
            $clair = Crypt::decryptString((string) $a->mot_de_passe_chiffre);
        } catch (DecryptException) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Mot de passe illisible : demandez à la direction de le redéfinir.']);
        }
        $this->evenement($acteur, $societe, 'telesurveillance.mot_de_passe_affiche', (int) $a->id, $alarmeId);

        return $clair;
    }

    /** @param array<string, mixed> $d nom, telephone, lien? */
    public function ajouterContact(User $acteur, int $abonneId, array $d): ContactUrgence035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 100) {
            throw ValidationException::withMessages(['nom' => 'Nom obligatoire (100 caractères maximum).']);
        }
        $telephone = trim((string) ($d['telephone'] ?? ''));
        if (! preg_match('/^[0-9+ ().-]{6,40}$/', $telephone)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide.']);
        }
        $lien = (string) ($d['lien'] ?? 'responsable');
        if (! array_key_exists($lien, CatalogueAlarmes035::LIENS)) {
            throw ValidationException::withMessages(['lien' => 'Lien inconnu.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $abonneId, $nom, $telephone, $lien): ContactUrgence035 {
            $a = AbonneAlarme035::query()->whereKey($abonneId)->lockForUpdate()->firstOrFail();
            $ordre = (int) ContactUrgence035::query()->where('abonne_id', $a->id)->max('ordre') + 1;
            if ($ordre > self::CONTACTS_MAX) {
                throw ValidationException::withMessages(['nom' => 'Dix contacts au maximum par site : désactivez-en un avant d’en ajouter.']);
            }
            $c = ContactUrgence035::query()->create(['abonne_id' => $a->id, 'ordre' => $ordre, 'nom' => $nom, 'lien' => $lien, 'telephone' => $telephone, 'actif' => true, 'created_by' => $acteur->id]);
            $c->refresh();
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'contacts_urgence_035', 'row_id' => $c->id, 'action' => 'create',
                'avant' => null, 'apres' => json_encode($c->getAttributes(), JSON_THROW_ON_ERROR)]);

            return $c;
        });
    }

    public function changerEtatContact(User $acteur, int $abonneId, int $contactId, bool $actif): void
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $abonneId, $contactId, $actif): void {
            $c = ContactUrgence035::query()->where('abonne_id', $abonneId)->whereKey($contactId)->lockForUpdate()->firstOrFail();
            if ((bool) $c->actif === $actif) {
                return;
            }
            $avant = $c->getAttributes();
            $c->forceFill(['actif' => $actif ? 1 : 0])->save();
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'contacts_urgence_035', 'row_id' => $c->id, 'action' => 'update',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($c->getAttributes(), JSON_THROW_ON_ERROR)]);
        });
    }

    private function exigerGestion(User $acteur): void
    {
        abort_unless(AccesAlarmes035::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?AbonneAlarme035 $existant, int $clientId): array
    {
        $numero = mb_strtoupper(trim((string) ($d['numero_abonne'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9 \/-]{0,28}[A-Z0-9]$|^[A-Z0-9]$/', $numero)) {
            throw ValidationException::withMessages(['numero_abonne' => 'Numéro d’abonné obligatoire : 30 caractères maximum (lettres, chiffres, espace, tiret, barre oblique).']);
        }
        $doublon = AbonneAlarme035::query()->where('numero_abonne', $numero);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['numero_abonne' => 'Ce numéro d’abonné existe déjà.']);
        }
        $contrat = trim((string) ($d['contrat_id'] ?? ''));
        $contratId = null;
        if ($contrat !== '') {
            $contratId = (int) $contrat;
            if (! ContratClient::query()->whereKey($contratId)->where('client_id', $clientId)->exists()) {
                throw ValidationException::withMessages(['contrat_id' => 'Contrat introuvable pour le client de ce site.']);
            }
        }
        $transmetteur = trim((string) ($d['transmetteur_reference'] ?? ''));
        if (mb_strlen($transmetteur) > 80) {
            throw ValidationException::withMessages(['transmetteur_reference' => 'Référence du transmetteur : 80 caractères maximum.']);
        }
        $consignes = trim((string) ($d['consignes_operateur'] ?? ''));
        if (mb_strlen($consignes) > 1000) {
            throw ValidationException::withMessages(['consignes_operateur' => 'Consignes : 1000 caractères maximum.']);
        }

        return ['numero_abonne' => $numero, 'contrat_id' => $contratId, 'transmetteur_reference' => $transmetteur === '' ? null : $transmetteur,
            'consignes_operateur' => $consignes === '' ? null : $consignes];
    }

    /** @return array<string, mixed> attributs sans le secret (jamais dans l'audit) */
    private function visible(AbonneAlarme035 $a): array
    {
        $x = $a->getAttributes();
        $x['mot_de_passe_defini'] = $a->mot_de_passe_chiffre !== null ? 1 : 0;
        unset($x['mot_de_passe_chiffre']);

        return $x;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'abonnes_alarme_035', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }

    private function evenement(User $acteur, int $societe, string $type, int $abonneId, ?int $alarmeId): void
    {
        DB::table('security_events')->insert(['user_id' => $acteur->id, 'societe_id' => $societe, 'event_type' => $type, 'outcome' => 'ok', 'ip_fingerprint' => null,
            'metadata' => json_encode(['abonne_id' => $abonneId, 'alarme_id' => $alarmeId], JSON_THROW_ON_ERROR), 'happened_at' => now()]);
    }
}
```

### FILE: app/Services/Alarmes035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AbonneAlarme035;
use App\Models\ActionAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\User;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Traitement des alarmes : réception, prise en charge, levée de doute (appels), intervention, clôture.
 * Chaque étape est inscrite au journal de l'alarme (historique non modifiable). Une fausse alarme ne se clôture qu'après une
 * vérification établie (contact ou site joint) ; une alarme confirmée exige une intervention demandée.
 */
final class Alarmes035
{
    public const DOUBLON_MINUTES = 10;
    public const SAISIE_MAX_HEURES = 48;

    /** @param array{statut?: ?string, type?: ?string, resultat?: ?string, abonne_id?: mixed, du?: ?string, au?: ?string, ouvertes?: mixed} $f */
    public function liste(array $f): Builder
    {
        $t = 'alarmes_035';
        $q = Alarme035::query()->join('abonnes_alarme_035 as a', 'a.id', '=', $t.'.abonne_id')->join('sites_clients as s', 's.id', '=', 'a.site_client_id')
            ->join('clients as c', 'c.id', '=', 's.client_id')->leftJoin('users as u', 'u.id', '=', $t.'.operateur_id')
            ->select($t.'.*', 'a.numero_abonne', 's.nom as site_nom', 's.ville', 'c.nom as client_nom', 'u.nom as operateur_nom');
        foreach (['statut', 'type', 'resultat'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($t.'.'.$champ, $f[$champ]);
            }
        }
        if (! empty($f['abonne_id'])) {
            $q->where($t.'.abonne_id', (int) $f['abonne_id']);
        }
        if (! empty($f['ouvertes'])) {
            $q->where($t.'.statut', '!=', 'cloturee');
        }
        if (! empty($f['du'])) {
            $q->where($t.'.recu_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.recu_le', '<=', $f['au'].' 23:59:59');
        }

        return $q->orderByDesc($t.'.recu_le')->orderByDesc($t.'.id');
    }

    /** File de traitement : alarmes ouvertes, les plus urgentes puis les plus anciennes d'abord. */
    public function file(): Builder
    {
        return $this->liste(['ouvertes' => 1])->reorder()->orderBy('alarmes_035.priorite')->orderBy('alarmes_035.recu_le')->orderBy('alarmes_035.id');
    }

    /** @return array{alarme: object, journal: \Illuminate\Support\Collection, contacts: \Illuminate\Support\Collection} */
    public function detail(int $id): array
    {
        $alarme = $this->liste([])->where('alarmes_035.id', $id)->addSelect('a.consignes_operateur', 'a.transmetteur_reference', 's.adresse', 'a.id as abonne_ref')->first();
        abort_if($alarme === null, 404);
        $journal = ActionAlarme035::query()->leftJoin('users as u', 'u.id', '=', 'actions_alarme_035.user_id')->leftJoin('contacts_urgence_035 as ct', 'ct.id', '=', 'actions_alarme_035.contact_id')
            ->where('alarme_id', $id)->orderBy('horodatage')->orderBy('actions_alarme_035.id')
            ->get(['actions_alarme_035.*', 'u.nom as user_nom', 'ct.nom as contact_nom', 'ct.telephone as contact_telephone']);
        $contacts = ContactUrgence035::query()->where('abonne_id', $alarme->abonne_id)->where('actif', 1)->orderBy('ordre')->get();

        return ['alarme' => $alarme, 'journal' => $journal, 'contacts' => $contacts];
    }

    /** @param array<string, mixed> $d abonne_id, type, zone?, recu_le? */
    public function recevoir(User $acteur, array $d): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): Alarme035 {
            $a = AbonneAlarme035::query()->whereKey((int) ($d['abonne_id'] ?? 0))->lockForUpdate()->first();
            if ($a === null) {
                throw ValidationException::withMessages(['abonne_id' => 'Abonné introuvable dans cette société.']);
            }
            if ($a->statut !== 'actif') {
                throw ValidationException::withMessages(['abonne_id' => 'Abonnement '.mb_strtolower(CatalogueAlarmes035::STATUTS_ABONNE[$a->statut]).' : alarme non acceptée.']);
            }
            $type = (string) ($d['type'] ?? '');
            if (! array_key_exists($type, CatalogueAlarmes035::TYPES)) {
                throw ValidationException::withMessages(['type' => 'Type d’alarme inconnu.']);
            }
            $zone = trim((string) ($d['zone'] ?? ''));
            if (mb_strlen($zone) > 60) {
                throw ValidationException::withMessages(['zone' => 'Zone : 60 caractères maximum.']);
            }
            $maintenant = CarbonImmutable::now();
            $recu = $this->dateHeure($d['recu_le'] ?? null, 'recu_le') ?? $maintenant;
            if ($recu > $maintenant->addMinutes(5)) {
                throw ValidationException::withMessages(['recu_le' => 'La réception ne peut pas être dans le futur.']);
            }
            if ($recu < $maintenant->subHours(self::SAISIE_MAX_HEURES)) {
                throw ValidationException::withMessages(['recu_le' => 'Une alarme reçue il y a plus de '.self::SAISIE_MAX_HEURES.' heures ne se saisit plus.']);
            }
            $ouverte = Alarme035::query()->where('abonne_id', $a->id)->where('type', $type)->where('statut', '!=', 'cloturee')
                ->where('recu_le', '>=', $recu->subMinutes(self::DOUBLON_MINUTES)->format('Y-m-d H:i:s'))->value('id');
            if ($ouverte !== null) {
                throw ValidationException::withMessages(['type' => 'Une alarme du même type est déjà ouverte pour ce site (n° '.$ouverte.').']);
            }
            $priorite = CatalogueAlarmes035::PRIORITES[$type];
            $al = Alarme035::query()->create(['abonne_id' => $a->id, 'type' => $type, 'zone' => $zone === '' ? null : $zone, 'source' => 'manuelle', 'priorite' => $priorite,
                'delai_cible_secondes' => CatalogueAlarmes035::DELAIS_CIBLES[$priorite], 'recu_le' => $recu->format('Y-m-d H:i:s'), 'statut' => 'nouvelle', 'created_by' => $acteur->id]);
            $al->refresh();
            $this->auditer($societe, (int) $al->id, 'create', null, $al->getAttributes());

            return $al;
        });
    }

    public function prendreEnCharge(User $acteur, int $id): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $id): Alarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut !== 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est déjà prise en charge.']);
            }
            $maintenant = CarbonImmutable::now();
            $priseLe = $maintenant < CarbonImmutable::parse((string) $al->recu_le) ? CarbonImmutable::parse((string) $al->recu_le) : $maintenant;
            $avant = $al->getAttributes();
            $al->forceFill(['statut' => 'en_traitement', 'operateur_id' => $acteur->id, 'prise_en_charge_le' => $priseLe->format('Y-m-d H:i:s')])->save();
            $this->journal($societe, (int) $al->id, 'prise_en_charge', $acteur, null, null, null, $priseLe);
            $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());

            return $al;
        });
    }

    /** @param array<string, mixed> $d type, contact_id?, resultat?, commentaire? */
    public function journaliser(User $acteur, int $id, array $d): ActionAlarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $type = (string) ($d['type'] ?? '');
        if (! in_array($type, CatalogueAlarmes035::ACTIONS_SAISIES, true)) {
            throw ValidationException::withMessages(['type' => 'Action inconnue.']);
        }
        $commentaire = trim((string) ($d['commentaire'] ?? ''));
        if (mb_strlen($commentaire) > 500) {
            throw ValidationException::withMessages(['commentaire' => 'Commentaire : 500 caractères maximum.']);
        }
        $resultat = trim((string) ($d['resultat'] ?? ''));

        return DB::transaction(function () use ($acteur, $societe, $id, $type, $commentaire, $resultat, $d): ActionAlarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut === 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Prenez d’abord l’alarme en charge.']);
            }
            if ($al->statut === 'cloturee') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est clôturée.']);
            }
            $contactId = null;
            if (in_array($type, ['appel_contact', 'appel_site'], true)) {
                if (! array_key_exists($resultat, CatalogueAlarmes035::RESULTATS_APPEL)) {
                    throw ValidationException::withMessages(['resultat' => 'Résultat de l’appel obligatoire.']);
                }
                if ($type === 'appel_contact') {
                    $contactId = (int) ($d['contact_id'] ?? 0);
                    if (! ContactUrgence035::query()->whereKey($contactId)->where('abonne_id', $al->abonne_id)->where('actif', 1)->exists()) {
                        throw ValidationException::withMessages(['contact_id' => 'Contact actif introuvable pour ce site.']);
                    }
                }
            } else {
                $resultat = '';
                if ($commentaire === '' || mb_strlen($commentaire) < 3) {
                    throw ValidationException::withMessages(['commentaire' => 'Commentaire obligatoire pour cette action.']);
                }
            }
            $avant = $al->getAttributes();
            $maj = [];
            if ($type === 'intervention') {
                $maj = ['statut' => 'intervention', 'intervention_demandee_le' => $al->intervention_demandee_le ?? now()];
            } elseif (in_array($type, ['appel_contact', 'appel_site'], true) && $al->statut === 'en_traitement') {
                $maj = ['statut' => 'levee_doute'];
            }
            $action = $this->journal($societe, (int) $al->id, $type, $acteur, $contactId, $resultat === '' ? null : $resultat, $commentaire === '' ? null : $commentaire);
            if ($maj !== []) {
                $al->forceFill($maj)->save();
                $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());
            }

            return $action;
        });
    }

    public function cloturer(User $acteur, int $id, string $resultat, ?string $commentaire): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($resultat, CatalogueAlarmes035::RESULTATS)) {
            throw ValidationException::withMessages(['resultat' => 'Résultat de clôture inconnu.']);
        }
        $commentaire = trim((string) $commentaire);
        if (mb_strlen($commentaire) < 3 || mb_strlen($commentaire) > 500) {
            throw ValidationException::withMessages(['commentaire_cloture' => 'Commentaire de clôture obligatoire (3 à 500 caractères).']);
        }

        return DB::transaction(function () use ($acteur, $societe, $id, $resultat, $commentaire): Alarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut === 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Prenez d’abord l’alarme en charge.']);
            }
            if ($al->statut === 'cloturee') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est déjà clôturée.']);
            }
            $actions = ActionAlarme035::query()->where('alarme_id', $al->id);
            if ($resultat === 'fausse_alarme' && ! (clone $actions)->whereIn('type', ['appel_contact', 'appel_site'])->whereIn('resultat', ['joint', 'mot_de_passe_correct'])->exists()) {
                throw ValidationException::withMessages(['resultat' => 'Une fausse alarme exige une vérification : un appel ayant joint le site ou un contact.']);
            }
            if ($resultat === 'alarme_confirmee' && ! (clone $actions)->where('type', 'intervention')->exists()) {
                throw ValidationException::withMessages(['resultat' => 'Une alarme confirmée exige une intervention demandée.']);
            }
            $maintenant = CarbonImmutable::now();
            $clotureLe = $maintenant < CarbonImmutable::parse((string) $al->prise_en_charge_le) ? CarbonImmutable::parse((string) $al->prise_en_charge_le) : $maintenant;
            $avant = $al->getAttributes();
            $al->forceFill(['statut' => 'cloturee', 'resultat' => $resultat, 'commentaire_cloture' => $commentaire, 'cloture_le' => $clotureLe->format('Y-m-d H:i:s')])->save();
            $this->journal($societe, (int) $al->id, 'cloture', $acteur, null, null, CatalogueAlarmes035::RESULTATS[$resultat].' — '.$commentaire, $clotureLe);
            $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());

            return $al;
        });
    }

    private function journal(int $societe, int $alarmeId, string $type, User $acteur, ?int $contactId, ?string $resultat, ?string $commentaire, ?CarbonImmutable $le = null): ActionAlarme035
    {
        return ActionAlarme035::query()->create(['alarme_id' => $alarmeId, 'horodatage' => ($le ?? CarbonImmutable::now())->format('Y-m-d H:i:s'), 'type' => $type,
            'contact_id' => $contactId, 'resultat' => $resultat, 'commentaire' => $commentaire === null ? null : mb_substr($commentaire, 0, 500), 'user_id' => $acteur->id]);
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesAlarmes035::traiter($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function dateHeure(mixed $v, string $champ): ?CarbonImmutable
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            try {
                $d = CarbonImmutable::createFromFormat('!'.$format, $s);
            } catch (\Throwable) {
                continue;
            }
            if ($d instanceof CarbonImmutable && $d->format($format) === $s) {
                return $d;
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'alarmes_035', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/IndicateursAlarmes035.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Alarme035;
use App\Support\CatalogueAlarmes035;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Tableau de bord de la télésurveillance : file en cours, délais de prise en charge, fausses alarmes (30 jours). Lecture seule. */
final class IndicateursAlarmes035
{
    /** @return array{ouvertes:int, nouvelles:int, hors_delai:int, aujourdhui:int, total_30j:int, fausses_30j:int, taux_fausses:?float, delai_moyen:?int, respect_delai:?float, sites_fausses: list<array{abonne_id:int, numero_abonne:string, site:string, client:string, n:int, a_traiter:bool}>} */
    public function lire(): array
    {
        $maintenant = CarbonImmutable::now();
        $debutJour = $maintenant->startOfDay()->format('Y-m-d H:i:s');
        $depuis = $maintenant->subDays(30)->format('Y-m-d H:i:s');
        $nouvelles = Alarme035::query()->where('statut', 'nouvelle');
        $horsDelai = (clone $nouvelles)->whereRaw('TIMESTAMPDIFF(SECOND, recu_le, ?) > delai_cible_secondes', [$maintenant->format('Y-m-d H:i:s')])->count();
        $periode = Alarme035::query()->where('recu_le', '>=', $depuis);
        $prises = (clone $periode)->whereNotNull('prise_en_charge_le');
        $delaiMoyen = (clone $prises)->selectRaw('AVG(TIMESTAMPDIFF(SECOND, recu_le, prise_en_charge_le)) AS d')->value('d');
        $nbPrises = (clone $prises)->count();
        $dansLesDelais = (clone $prises)->whereRaw('TIMESTAMPDIFF(SECOND, recu_le, prise_en_charge_le) <= delai_cible_secondes')->count();
        $fausses = (clone $periode)->where('resultat', 'fausse_alarme')->count();
        $clotureesHorsTest = (clone $periode)->where('statut', 'cloturee')->where('resultat', '!=', 'test')->count();
        $sites = Alarme035::query()->join('abonnes_alarme_035 as a', 'a.id', '=', 'alarmes_035.abonne_id')->join('sites_clients as s', 's.id', '=', 'a.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->where('alarmes_035.recu_le', '>=', $depuis)->where('alarmes_035.resultat', 'fausse_alarme')
            ->groupBy('a.id', 'a.numero_abonne', 's.nom', 'c.nom')->orderByRaw('COUNT(*) DESC')->orderBy('a.numero_abonne')->limit(5)
            ->get(['a.id as abonne_id', 'a.numero_abonne', 's.nom as site', 'c.nom as client', DB::raw('COUNT(*) as n')]);

        return [
            'ouvertes' => Alarme035::query()->where('statut', '!=', 'cloturee')->count(),
            'nouvelles' => (clone $nouvelles)->count(),
            'hors_delai' => $horsDelai,
            'aujourdhui' => Alarme035::query()->where('recu_le', '>=', $debutJour)->count(),
            'total_30j' => (clone $periode)->count(),
            'fausses_30j' => $fausses,
            'taux_fausses' => $clotureesHorsTest > 0 ? round($fausses * 100 / $clotureesHorsTest, 1) : null,
            'delai_moyen' => $delaiMoyen === null ? null : (int) round((float) $delaiMoyen),
            'respect_delai' => $nbPrises > 0 ? round($dansLesDelais * 100 / $nbPrises, 1) : null,
            'sites_fausses' => $sites->map(static fn ($r): array => ['abonne_id' => (int) $r->abonne_id, 'numero_abonne' => (string) $r->numero_abonne, 'site' => (string) $r->site,
                'client' => (string) $r->client, 'n' => (int) $r->n, 'a_traiter' => (int) $r->n >= CatalogueAlarmes035::FAUSSES_ALARMES_SEUIL])->all(),
        ];
    }
}
```

### FILE: app/Http/Controllers/TableauAlarmes035Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Alarmes035;
use App\Services\IndicateursAlarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TableauAlarmes035Controller extends Controller
{
    public function index(Request $request, IndicateursAlarmes035 $indicateurs, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);

        return view('alarmes035.tableau', ['t' => $indicateurs->lire(), 'file' => $alarmes->file()->limit(50)->get(), 'maintenant' => now(), 'types' => CatalogueAlarmes035::TYPES,
            'statuts' => CatalogueAlarmes035::STATUTS, 'peutTraiter' => AccesAlarmes035::traiter($request->user()), 'peutGerer' => AccesAlarmes035::gerer($request->user())]);
    }
}
```

### FILE: app/Http/Controllers/Alarmes035Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AbonneAlarme035;
use App\Services\Alarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class Alarmes035Controller extends Controller
{
    public function historique(Request $request, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::TYPES))],
            'resultat' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::RESULTATS))], 'abonne_id' => ['nullable', 'integer'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);

        return view('alarmes035.historique', ['alarmes' => $alarmes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS,
            'resultats' => CatalogueAlarmes035::RESULTATS, 'abonnes' => $this->abonnes(), 'peutTraiter' => AccesAlarmes035::traiter($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesAlarmes035::traiter($request->user()), 403);

        return view('alarmes035.alarme_formulaire', ['abonnes' => $this->abonnes('actif'), 'types' => CatalogueAlarmes035::TYPES, 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(Request $request, Alarmes035 $alarmes): RedirectResponse
    {
        $al = $alarmes->recevoir($request->user(), $request->only(['abonne_id', 'type', 'zone', 'recu_le']));

        return redirect()->route('operations.alarmes.show', $al->id)->with('succes', 'Alarme n° '.$al->id.' enregistrée : prenez-la en charge.');
    }

    public function show(Request $request, int $alarme, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $d = $alarmes->detail($alarme);

        return view('alarmes035.alarme_detail', $d + ['types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS, 'resultats' => CatalogueAlarmes035::RESULTATS,
            'actions' => CatalogueAlarmes035::ACTIONS, 'actionsSaisies' => CatalogueAlarmes035::ACTIONS_SAISIES, 'resultatsAppel' => CatalogueAlarmes035::RESULTATS_APPEL,
            'peutTraiter' => AccesAlarmes035::traiter($request->user()), 'peutMotDePasse' => AccesAlarmes035::afficherMotDePasse($request->user()), 'maintenant' => now()]);
    }

    public function prendre(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->prendreEnCharge($request->user(), $alarme);

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Alarme prise en charge.');
    }

    public function action(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->journaliser($request->user(), $alarme, $request->only(['type', 'contact_id', 'resultat', 'commentaire']));

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Action enregistrée au journal.');
    }

    public function cloture(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->cloturer($request->user(), $alarme, (string) $request->input('resultat'), $request->input('commentaire_cloture'));

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Alarme clôturée.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function abonnes(?string $statut = null)
    {
        $q = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', 'abonnes_alarme_035.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->orderBy('abonnes_alarme_035.numero_abonne');
        if ($statut !== null) {
            $q->where('abonnes_alarme_035.statut', $statut);
        }

        return $q->get(['abonnes_alarme_035.id', 'abonnes_alarme_035.numero_abonne', 's.nom as site_nom', 'c.nom as client_nom']);
    }
}
```

### FILE: app/Http/Controllers/AbonnesAlarme035Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AbonneAlarme035;
use App\Models\ContactUrgence035;
use App\Models\ContratClient;
use App\Models\SiteClient;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AbonnesAlarme035Controller extends Controller
{
    private const CHAMPS = ['numero_abonne', 'contrat_id', 'transmetteur_reference', 'consignes_operateur'];

    public function index(Request $request, AbonnesAlarme035 $abonnes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::STATUTS_ABONNE))], 'q' => ['nullable', 'string', 'max:60']]);

        return view('alarmes035.abonnes', ['abonnes' => $abonnes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'statuts' => CatalogueAlarmes035::STATUTS_ABONNE,
            'peutGerer' => AccesAlarmes035::gerer($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesAlarmes035::gerer($request->user()), 403);
        $pris = AbonneAlarme035::query()->pluck('site_client_id')->all();
        $sites = SiteClient::query()->join('clients as c', 'c.id', '=', 'sites_clients.client_id')->where('sites_clients.actif', 1)->whereNotIn('sites_clients.id', $pris)
            ->orderBy('c.nom')->orderBy('sites_clients.nom')->get(['sites_clients.id', 'sites_clients.nom', 'sites_clients.ville', 'c.nom as client_nom', 'sites_clients.client_id']);

        return view('alarmes035.abonne_formulaire', ['sites' => $sites, 'contrats' => ContratClient::query()->orderBy('reference')->get(['id', 'reference', 'client_id'])]);
    }

    public function store(Request $request, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $a = $abonnes->creer($request->user(), $request->only(array_merge(['site_client_id'], self::CHAMPS)));

        return redirect()->route('operations.alarmes.abonnes.show', $a->id)->with('succes', 'Abonné '.$a->numero_abonne.' enregistré. Ajoutez ses contacts d’urgence et son mot de passe verbal.');
    }

    public function show(Request $request, int $abonne, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $a = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', 'abonnes_alarme_035.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->where('abonnes_alarme_035.id', $abonne)
            ->selectRaw('abonnes_alarme_035.id, abonnes_alarme_035.numero_abonne, abonnes_alarme_035.statut, abonnes_alarme_035.transmetteur_reference, abonnes_alarme_035.consignes_operateur, abonnes_alarme_035.contrat_id, (abonnes_alarme_035.mot_de_passe_chiffre IS NOT NULL) AS mot_de_passe_defini, s.nom AS site_nom, s.adresse, s.ville, c.nom AS client_nom, c.id AS client_id')
            ->first();
        abort_if($a === null, 404);
        $depuis = now()->subDays(30)->format('Y-m-d H:i:s');
        $stats = DB::table('alarmes_035')->where('abonne_id', $abonne)->where('recu_le', '>=', $depuis)
            ->selectRaw("COUNT(*) AS total, SUM(resultat = 'fausse_alarme') AS fausses")->first();

        return view('alarmes035.abonne_fiche', ['a' => $a, 'contacts' => ContactUrgence035::query()->where('abonne_id', $abonne)->orderBy('ordre')->get(),
            'alarmes' => $alarmes->liste(['abonne_id' => $abonne])->limit(30)->get(), 'total30' => (int) ($stats->total ?? 0), 'fausses30' => (int) ($stats->fausses ?? 0),
            'contrats' => ContratClient::query()->where('client_id', $a->client_id)->orderBy('reference')->get(['id', 'reference']), 'types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS,
            'resultats' => CatalogueAlarmes035::RESULTATS, 'statutsAbonne' => CatalogueAlarmes035::STATUTS_ABONNE, 'liens' => CatalogueAlarmes035::LIENS,
            'seuil' => CatalogueAlarmes035::FAUSSES_ALARMES_SEUIL, 'peutGerer' => AccesAlarmes035::gerer($request->user()),
            'peutDefinir' => AccesAlarmes035::definirMotDePasse($request->user()), 'peutAfficher' => AccesAlarmes035::afficherMotDePasse($request->user())]);
    }

    public function update(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->modifier($request->user(), $abonne, $request->only(self::CHAMPS));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Fiche abonné mise à jour.');
    }

    public function statut(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->changerStatut($request->user(), $abonne, (string) $request->input('statut'));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'État de l’abonnement enregistré.');
    }

    public function definirMotDePasse(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->definirMotDePasse($request->user(), $abonne, (string) $request->input('mot_de_passe_verbal'));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Mot de passe verbal enregistré (chiffré).');
    }

    public function afficherMotDePasse(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $alarme = $request->filled('alarme') ? (int) $request->input('alarme') : null;
        $clair = $abonnes->revelerMotDePasse($request->user(), $abonne, $alarme);
        $retour = $alarme !== null ? route('operations.alarmes.show', $alarme) : route('operations.alarmes.abonnes.show', $abonne);

        return redirect($retour)->with('mot_de_passe_verbal', $clair)->header('Cache-Control', 'no-store');
    }

    public function ajouterContact(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->ajouterContact($request->user(), $abonne, $request->only(['nom', 'telephone', 'lien']));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Contact ajouté en dernier dans l’ordre d’appel.');
    }

    public function etatContact(Request $request, int $abonne, int $contact, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $data = $request->validate(['actif' => ['required', 'boolean']]);
        $abonnes->changerEtatContact($request->user(), $abonne, $contact, (bool) $data['actif']);

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Contact mis à jour.');
    }
}
```

### FILE: routes/alarmes035.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\AbonnesAlarme035Controller as Abonnes;
use App\Http\Controllers\Alarmes035Controller as Alarmes;
use App\Http\Controllers\TableauAlarmes035Controller as Tableau;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Alarmes035ServiceProvider avec le groupe « web ». Préfixe de nom « operations. » : module « Service et opérations » (022).
// Droits fins : AccesAlarmes035.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:120,1'])
    ->prefix('operations/alarmes')->name('operations.alarmes.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');
        Route::get('/historique', [Alarmes::class, 'historique'])->name('historique');
        Route::get('/nouvelle', [Alarmes::class, 'create'])->name('create');
        Route::post('/', [Alarmes::class, 'store'])->name('store');

        Route::get('/abonnes', [Abonnes::class, 'index'])->name('abonnes');
        Route::get('/abonnes/nouveau', [Abonnes::class, 'create'])->name('abonnes.create');
        Route::post('/abonnes', [Abonnes::class, 'store'])->name('abonnes.store');
        Route::get('/abonnes/{abonne}', [Abonnes::class, 'show'])->whereNumber('abonne')->name('abonnes.show');
        Route::put('/abonnes/{abonne}', [Abonnes::class, 'update'])->whereNumber('abonne')->name('abonnes.update');
        Route::post('/abonnes/{abonne}/statut', [Abonnes::class, 'statut'])->whereNumber('abonne')->name('abonnes.statut');
        Route::post('/abonnes/{abonne}/mot-de-passe', [Abonnes::class, 'definirMotDePasse'])->whereNumber('abonne')->middleware('throttle:10,1')->name('abonnes.mot-de-passe');
        Route::post('/abonnes/{abonne}/mot-de-passe/afficher', [Abonnes::class, 'afficherMotDePasse'])->whereNumber('abonne')->middleware('throttle:20,1')->name('abonnes.mot-de-passe.afficher');
        Route::post('/abonnes/{abonne}/contacts', [Abonnes::class, 'ajouterContact'])->whereNumber('abonne')->name('abonnes.contacts.store');
        Route::post('/abonnes/{abonne}/contacts/{contact}/etat', [Abonnes::class, 'etatContact'])->whereNumber(['abonne', 'contact'])->name('abonnes.contacts.etat');

        Route::get('/{alarme}', [Alarmes::class, 'show'])->whereNumber('alarme')->name('show');
        Route::post('/{alarme}/prise-en-charge', [Alarmes::class, 'prendre'])->whereNumber('alarme')->name('prise-en-charge');
        Route::post('/{alarme}/actions', [Alarmes::class, 'action'])->whereNumber('alarme')->name('actions');
        Route::post('/{alarme}/cloture', [Alarmes::class, 'cloture'])->whereNumber('alarme')->name('cloture');
    });
```

### FILE: app/Providers/Alarmes035ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Télésurveillance (035) : enregistre les routes du module. */
final class Alarmes035ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/alarmes035.php'))) {
            Route::middleware('web')->group(base_path('routes/alarmes035.php'));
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
    \App\Providers\Alarmes035ServiceProvider::class,
];
```

### FILE: resources/views/alarmes035/tableau.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Télésurveillance')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $duree = static function (int $s): string { $s = max(0, $s); return $s < 60 ? $s.' s' : ($s < 3600 ? intdiv($s, 60).' min '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).' s' : intdiv($s, 3600).' h '.str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT).' min'); };
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Télésurveillance</h1>
        <p class="x28-actions">@if($peutTraiter)<a class="x28-bouton" href="{{ route('operations.alarmes.create') }}">Enregistrer une alarme</a>@endif
            <a class="x28-bouton" href="{{ route('operations.alarmes.historique') }}">Historique</a> <a class="x28-bouton" href="{{ route('operations.alarmes.abonnes') }}">Abonnés</a>
            <a class="x28-bouton" href="{{ route('operations.index') }}">Service et opérations</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <h2>En cours</h2>
        <div class="x28-kpis">
            <div><span>Alarmes ouvertes</span><strong class="{{ $t['ouvertes'] > 0 ? 'x30-note-alerte' : '' }}">{{ $t['ouvertes'] }}</strong></div>
            <div><span>Nouvelles, à prendre en charge</span><strong class="{{ $t['nouvelles'] > 0 ? 'x30-alerte' : '' }}">{{ $t['nouvelles'] }}</strong></div>
            <div><span>Hors délai de prise en charge</span><strong class="{{ $t['hors_delai'] > 0 ? 'x30-alerte' : '' }}">{{ $t['hors_delai'] }}</strong></div>
            <div><span>Reçues aujourd’hui</span><strong>{{ $t['aujourdhui'] }}</strong></div>
        </div>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Priorité</th><th>Type</th><th>Site</th><th>Reçue</th><th>Attente</th><th>État</th><th>Opérateur</th></tr></thead>
            <tbody>
            @forelse($file as $a)
                @php $attente = $a->statut === 'nouvelle' ? ($maintenant->timestamp - \Illuminate\Support\Carbon::parse($a->recu_le)->timestamp) : null; @endphp
                <tr>
                    <td><a href="{{ route('operations.alarmes.show', $a->id) }}">{{ $a->id }}</a></td>
                    <td class="{{ $a->priorite === 1 ? 'x30-alerte' : '' }}">{{ $a->priorite }}</td>
                    <td>{{ $types[$a->type] ?? $a->type }}@if($a->zone)<br><small>{{ $a->zone }}</small>@endif</td>
                    <td>{{ $a->client_nom }} — {{ $a->site_nom }}<br><small>{{ $a->numero_abonne }} · {{ $a->ville }}</small></td>
                    <td>{{ \Illuminate\Support\Carbon::parse($a->recu_le)->format('d/m H:i:s') }}</td>
                    <td class="{{ $attente !== null && $attente > $a->delai_cible_secondes ? 'x30-alerte' : '' }}">@if($attente !== null){{ $duree($attente) }} (cible {{ $duree((int) $a->delai_cible_secondes) }})@else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span></td><td>{{ $a->operateur_nom ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8">Aucune alarme ouverte.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    <section class="x28-panel">
        <h2>30 derniers jours</h2>
        <div class="x28-kpis">
            <div><span>Alarmes reçues</span><strong>{{ $t['total_30j'] }}</strong></div>
            <div><span>Fausses alarmes</span><strong>{{ $t['fausses_30j'] }}</strong>@if($t['taux_fausses'] !== null)<small>{{ str_replace('.', ',', (string) $t['taux_fausses']) }} % des alarmes clôturées (hors tests)</small>@endif</div>
            <div><span>Délai moyen de prise en charge</span><strong>{{ $t['delai_moyen'] !== null ? $duree($t['delai_moyen']) : '—' }}</strong></div>
            <div><span>Prises en charge dans le délai cible</span><strong>{{ $t['respect_delai'] !== null ? str_replace('.', ',', (string) $t['respect_delai']).' %' : '—' }}</strong></div>
        </div>
        <h3>Sites générant le plus de fausses alarmes</h3>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Abonné</th><th>Site</th><th>Fausses alarmes</th><th>Suite à donner</th></tr></thead>
            <tbody>
            @forelse($t['sites_fausses'] as $s)
                <tr><td><a href="{{ route('operations.alarmes.abonnes.show', $s['abonne_id']) }}">{{ $s['numero_abonne'] }}</a></td><td>{{ $s['client'] }} — {{ $s['site'] }}</td><td>{{ $s['n'] }}</td>
                    <td>@if($s['a_traiter'])<span class="x30-note-alerte">Visite technique ou formation du client à prévoir</span>@else — @endif</td></tr>
            @empty
                <tr><td colspan="4">Aucune fausse alarme sur la période.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: resources/views/alarmes035/historique.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Historique des alarmes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Historique des alarmes</h1>
        <p class="x28-actions">@if($peutTraiter)<a class="x28-bouton" href="{{ route('operations.alarmes.create') }}">Enregistrer une alarme</a>@endif <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.alarmes.historique') }}" class="x28-filtres">
            <label>Abonné<select name="abonne_id"><option value="">Tous</option>@foreach($abonnes as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['abonne_id'] ?? 0) === (int) $a->id)>{{ $a->numero_abonne }} — {{ $a->client_nom }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Résultat<select name="resultat"><option value="">Tous</option>@foreach($resultats as $k => $l)<option value="{{ $k }}" @selected(($filtres['resultat'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Reçue</th><th>Type</th><th>Site</th><th>Prise en charge</th><th>État</th><th>Résultat</th></tr></thead>
            <tbody>
            @forelse($alarmes as $a)
                <tr>
                    <td><a href="{{ route('operations.alarmes.show', $a->id) }}">{{ $a->id }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($a->recu_le)->format('d/m/Y H:i:s') }}</td>
                    <td>{{ $types[$a->type] ?? $a->type }}@if($a->zone)<br><small>{{ $a->zone }}</small>@endif</td><td>{{ $a->client_nom }} — {{ $a->site_nom }}<br><small>{{ $a->numero_abonne }}</small></td>
                    <td>@if($a->prise_en_charge_le){{ \Illuminate\Support\Carbon::parse($a->prise_en_charge_le)->timestamp - \Illuminate\Support\Carbon::parse($a->recu_le)->timestamp }} s<br><small>{{ $a->operateur_nom }}</small>@else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span></td><td>{{ $a->resultat ? $resultats[$a->resultat] : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7">Aucune alarme.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $alarmes->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/alarmes035/alarme_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Enregistrer une alarme')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Enregistrer une alarme</h1>
    <p class="x28-note">Saisie manuelle d’un signal reçu. Priorité et délai cible de prise en charge sont déterminés par le type d’alarme.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.alarmes.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Abonné (site)<select name="abonne_id" required><option value="">—</option>@foreach($abonnes as $a)<option value="{{ $a->id }}" @selected((int) old('abonne_id') === (int) $a->id)>{{ $a->numero_abonne }} — {{ $a->client_nom }} — {{ $a->site_nom }}</option>@endforeach</select></label>
            <label>Type d’alarme<select name="type" required>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type', 'intrusion') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Zone (facultatif)<input type="text" name="zone" maxlength="60" value="{{ old('zone') }}"></label>
            <label>Reçue le<input type="datetime-local" name="recu_le" max="{{ $maintenant }}" value="{{ old('recu_le', $maintenant) }}" required></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer l’alarme</button> <a href="{{ route('operations.alarmes.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/alarmes035/alarme_detail.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Alarme n° '.$alarme->id)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $ouverte = $alarme->statut !== 'cloturee'; $fmt = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y H:i:s') : '—'; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Alarme n° {{ $alarme->id }} — {{ $types[$alarme->type] ?? $alarme->type }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a> <a class="x28-bouton" href="{{ route('operations.alarmes.abonnes.show', $alarme->abonne_id) }}">Fiche du site</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(session('mot_de_passe_verbal'))
    <section class="x28-panel" role="status"><h2>Mot de passe verbal</h2><p><code style="font-size:1.3em;user-select:all">{{ session('mot_de_passe_verbal') }}</code></p>
        <p class="x28-note">Affiché une seule fois et tracé au journal de sécurité. Ne le notez nulle part.</p></section>
    @endif
    <section class="x28-panel">
        <p><strong>{{ $alarme->client_nom }} — {{ $alarme->site_nom }}</strong> · abonné {{ $alarme->numero_abonne }}<br>{{ $alarme->adresse }} {{ $alarme->ville }}</p>
        <p>Reçue le {{ $fmt($alarme->recu_le) }}@if($alarme->zone) · zone {{ $alarme->zone }}@endif · priorité {{ $alarme->priorite }} (cible {{ $alarme->delai_cible_secondes }} s) — <span class="x28-statut">{{ $statuts[$alarme->statut] }}</span>
            @if($alarme->prise_en_charge_le)<br>Prise en charge le {{ $fmt($alarme->prise_en_charge_le) }} par {{ $alarme->operateur_nom }} ({{ \Illuminate\Support\Carbon::parse($alarme->prise_en_charge_le)->timestamp - \Illuminate\Support\Carbon::parse($alarme->recu_le)->timestamp }} s après la réception)@endif
            @if($alarme->resultat)<br>Résultat : <strong>{{ $resultats[$alarme->resultat] }}</strong> — {{ $alarme->commentaire_cloture }}@endif</p>
        @if($alarme->consignes_operateur)<p><strong>Consignes de l’opérateur :</strong> {{ $alarme->consignes_operateur }}</p>@endif
        @if($alarme->transmetteur_reference)<p class="x28-note">Transmetteur : {{ $alarme->transmetteur_reference }}</p>@endif
    </section>

    @if($ouverte && $peutTraiter)
    <section class="x28-panel">
        @if($alarme->statut === 'nouvelle')
            <form method="POST" action="{{ route('operations.alarmes.prise-en-charge', $alarme->id) }}">@csrf<button type="submit" class="x28-bouton">Prendre en charge</button></form>
        @else
            @if($peutMotDePasse)
            <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe.afficher', $alarme->abonne_id) }}" class="x28-inline">@csrf<input type="hidden" name="alarme" value="{{ $alarme->id }}"><button type="submit">Afficher le mot de passe verbal</button></form>
            @endif
            <h2>Contacts à appeler (ordre d’appel)</h2>
            <ol>@forelse($contacts as $c)<li>{{ $c->nom }} ({{ \App\Support\CatalogueAlarmes035::LIENS[$c->lien] ?? $c->lien }}) — <strong>{{ $c->telephone }}</strong></li>@empty<li>Aucun contact d’urgence enregistré pour ce site.</li>@endforelse</ol>
            <form method="POST" action="{{ route('operations.alarmes.actions', $alarme->id) }}" class="x28-bloc">@csrf
                <label>Action<select name="type">@foreach($actionsSaisies as $k)<option value="{{ $k }}">{{ $actions[$k] }}</option>@endforeach</select></label>
                <label>Contact (pour « Appel d’un contact »)<select name="contact_id"><option value="">—</option>@foreach($contacts as $c)<option value="{{ $c->id }}">{{ $c->ordre }}. {{ $c->nom }}</option>@endforeach</select></label>
                <label>Résultat de l’appel<select name="resultat"><option value="">—</option>@foreach($resultatsAppel as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="x28-large">Commentaire (obligatoire hors appels)<input type="text" name="commentaire" maxlength="500"></label>
                <p><button type="submit" class="x28-bouton">Ajouter au journal</button></p>
            </form>
            <form method="POST" action="{{ route('operations.alarmes.cloture', $alarme->id) }}" class="x28-bloc">@csrf
                <h2>Clôturer l’alarme</h2>
                <label>Résultat<select name="resultat">@foreach($resultats as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="x28-large">Commentaire de clôture<input type="text" name="commentaire_cloture" minlength="3" maxlength="500" required></label>
                <p class="x28-note">Fausse alarme : exige un appel ayant joint le site ou un contact. Alarme confirmée : exige une intervention demandée.</p>
                <p><button type="submit" class="x28-bouton">Clôturer</button></p>
            </form>
        @endif
    </section>
    @endif

    <section class="x28-panel">
        <h2>Journal</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Heure</th><th>Action</th><th>Contact</th><th>Résultat</th><th>Détail</th><th>Par</th></tr></thead>
            <tbody>
            @forelse($journal as $j)
                <tr><td>{{ $fmt($j->horodatage) }}</td><td>{{ $actions[$j->type] ?? $j->type }}</td><td>{{ $j->contact_nom ?? '—' }}</td><td>{{ $j->resultat ? ($resultatsAppel[$j->resultat] ?? $j->resultat) : '—' }}</td><td>{{ $j->commentaire ?? '—' }}</td><td>{{ $j->user_nom }}</td></tr>
            @empty
                <tr><td colspan="6">Aucune action enregistrée.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: resources/views/alarmes035/abonnes.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Abonnés de la télésurveillance')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Abonnés de la télésurveillance</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.alarmes.abonnes.create') }}">Nouvel abonné</a>@endif <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.alarmes.abonnes') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="N° abonné, client, site, ville"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N° abonné</th><th>Client et site</th><th>Ville</th><th>Mot de passe verbal</th><th>État</th></tr></thead>
            <tbody>
            @forelse($abonnes as $a)
                <tr><td><a href="{{ route('operations.alarmes.abonnes.show', $a->id) }}">{{ $a->numero_abonne }}</a></td><td>{{ $a->client_nom }} — {{ $a->site_nom }}</td><td>{{ $a->ville }}</td>
                    <td class="{{ $a->mot_de_passe_defini ? '' : 'x30-note-alerte' }}">{{ $a->mot_de_passe_defini ? 'Défini' : 'À définir' }}</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span>@if($a->alarme_ouverte) <strong class="x30-alerte">· alarme ouverte</strong>@endif</td></tr>
            @empty
                <tr><td colspan="5">Aucun abonné.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $abonnes->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/alarmes035/abonne_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Nouvel abonné')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Nouvel abonné de la télésurveillance</h1>
    <p class="x28-note">Un abonné est un site client déjà enregistré. Le mot de passe verbal et les contacts d’urgence se renseignent sur la fiche, après la création.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.alarmes.abonnes.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Site client<select name="site_client_id" required><option value="">—</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_client_id') === (int) $s->id)>{{ $s->client_nom }} — {{ $s->nom }} ({{ $s->ville }})</option>@endforeach</select></label>
            <label>Numéro d’abonné<input type="text" name="numero_abonne" maxlength="30" value="{{ old('numero_abonne') }}" required></label>
            <label>Contrat (facultatif)<select name="contrat_id"><option value="">—</option>@foreach($contrats as $c)<option value="{{ $c->id }}" @selected((int) old('contrat_id') === (int) $c->id)>{{ $c->reference }}</option>@endforeach</select></label>
            <label>Référence du transmetteur<input type="text" name="transmetteur_reference" maxlength="80" value="{{ old('transmetteur_reference') }}"></label>
            <label class="x28-large">Consignes pour l’opérateur (non sensibles)<input type="text" name="consignes_operateur" maxlength="1000" value="{{ old('consignes_operateur') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Créer l’abonné</button> <a href="{{ route('operations.alarmes.abonnes') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/alarmes035/abonne_fiche.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Abonné '.$a->numero_abonne)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Abonné {{ $a->numero_abonne }} — {{ $a->client_nom }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.alarmes.abonnes') }}">Abonnés</a> <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(session('mot_de_passe_verbal'))
    <section class="x28-panel" role="status"><h2>Mot de passe verbal</h2><p><code style="font-size:1.3em;user-select:all">{{ session('mot_de_passe_verbal') }}</code></p>
        <p class="x28-note">Affiché une seule fois et tracé au journal de sécurité.</p></section>
    @endif
    <section class="x28-panel">
        <p><strong>{{ $a->site_nom }}</strong> — {{ $a->adresse }} {{ $a->ville }} · <span class="x28-statut">{{ $statutsAbonne[$a->statut] }}</span></p>
        <p>30 derniers jours : {{ $total30 }} alarme(s), dont <strong class="{{ $fausses30 >= $seuil ? 'x30-alerte' : '' }}">{{ $fausses30 }} fausse(s)</strong>@if($fausses30 >= $seuil) — visite technique ou formation du client à prévoir @endif</p>
        @if($peutGerer)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.update', $a->id) }}" class="x28-bloc">@csrf @method('PUT')
            <label>Numéro d’abonné<input type="text" name="numero_abonne" maxlength="30" value="{{ old('numero_abonne', $a->numero_abonne) }}" required></label>
            <label>Contrat<select name="contrat_id"><option value="">—</option>@foreach($contrats as $c)<option value="{{ $c->id }}" @selected((int) old('contrat_id', $a->contrat_id) === (int) $c->id)>{{ $c->reference }}</option>@endforeach</select></label>
            <label>Transmetteur<input type="text" name="transmetteur_reference" maxlength="80" value="{{ old('transmetteur_reference', $a->transmetteur_reference) }}"></label>
            <label class="x28-large">Consignes pour l’opérateur<input type="text" name="consignes_operateur" maxlength="1000" value="{{ old('consignes_operateur', $a->consignes_operateur) }}"></label>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
        <form method="POST" action="{{ route('operations.alarmes.abonnes.statut', $a->id) }}" class="x28-inline">@csrf
            <select name="statut" aria-label="Nouvel état">@foreach($statutsAbonne as $k => $l)@if($k !== $a->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select><button type="submit">Changer l’état</button></form>
        @else
        <p>@if($a->consignes_operateur)<strong>Consignes :</strong> {{ $a->consignes_operateur }}@endif</p>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Mot de passe verbal (levée de doute)</h2>
        <p>{{ $a->mot_de_passe_defini ? 'Un mot de passe est défini (chiffré, jamais affiché dans les listes ni les exports).' : 'Aucun mot de passe défini.' }}</p>
        @if($peutDefinir)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe', $a->id) }}" class="x28-inline">@csrf
            <input type="password" name="mot_de_passe_verbal" minlength="4" maxlength="40" autocomplete="off" placeholder="nouveau mot de passe verbal" aria-label="Nouveau mot de passe verbal" required>
            <button type="submit">{{ $a->mot_de_passe_defini ? 'Remplacer' : 'Définir' }}</button></form>
        @endif
        @if($peutAfficher && $a->mot_de_passe_defini)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe.afficher', $a->id) }}" class="x28-inline">@csrf<button type="submit">Afficher</button></form>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Contacts d’urgence (ordre d’appel)</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ordre</th><th>Nom</th><th>Lien</th><th>Téléphone</th><th>État</th>@if($peutGerer)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($contacts as $c)
                <tr><td>{{ $c->ordre }}</td><td>{{ $c->nom }}</td><td>{{ $liens[$c->lien] ?? $c->lien }}</td><td>{{ $c->telephone }}</td><td>{{ $c->actif ? 'Actif' : 'Désactivé' }}</td>
                    @if($peutGerer)<td><form method="POST" action="{{ route('operations.alarmes.abonnes.contacts.etat', [$a->id, $c->id]) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $c->actif ? 0 : 1 }}"><button type="submit">{{ $c->actif ? 'Désactiver' : 'Réactiver' }}</button></form></td>@endif</tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 6 : 5 }}">Aucun contact : ajoutez au moins un contact avant d’activer la surveillance.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if($peutGerer)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.contacts.store', $a->id) }}" class="x28-bloc">@csrf
            <label>Nom<input type="text" name="nom" maxlength="100" required></label>
            <label>Lien<select name="lien">@foreach($liens as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
            <label>Téléphone<input type="text" name="telephone" maxlength="40" required></label>
            <p><button type="submit" class="x28-bouton">Ajouter (en dernier dans l’ordre d’appel)</button></p>
        </form>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Dernières alarmes</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Reçue</th><th>Type</th><th>État</th><th>Résultat</th></tr></thead>
            <tbody>
            @forelse($alarmes as $al)
                <tr><td><a href="{{ route('operations.alarmes.show', $al->id) }}">{{ $al->id }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($al->recu_le)->format('d/m/Y H:i') }}</td><td>{{ $types[$al->type] ?? $al->type }}</td>
                    <td>{{ $statuts[$al->statut] }}</td><td>{{ $al->resultat ? $resultats[$al->resultat] : '—' }}</td></tr>
            @empty
                <tr><td colspan="5">Aucune alarme.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: tests/Feature/Telesurveillance035FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AbonneAlarme035;
use App\Models\ActionAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\User;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Services\IndicateursAlarmes035;
use App\Services\MandatsService024;
use App\Support\AccesAlarmes035;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class Telesurveillance035FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private AbonnesAlarme035 $abonnes;
    private Alarmes035 $alarmes;
    private User $operateur;
    private int $clientA;
    private int $siteA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('035');
        $this->abonnes = app(AbonnesAlarme035::class);
        $this->alarmes = app(Alarmes035::class);
        $this->operateur = $this->membre('intervenant', $this->a);
        $this->clientA = $this->nouveauClient($this->a);
        $this->siteA = $this->nouveauSite($this->a, $this->clientA, 'Boutique Analakely');
        $this->connecter($this->direction, $this->a);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function abonne(array $sur = [], ?int $site = null): AbonneAlarme035
    {
        $this->connecter($this->direction, $this->a);

        return $this->abonnes->creer($this->direction, $sur + ['site_client_id' => $site ?? $this->siteA, 'numero_abonne' => 'AB-001']);
    }

    private function contact(AbonneAlarme035 $a, string $nom = 'M. Rakoto'): ContactUrgence035
    {
        $this->connecter($this->direction, $this->a);

        return $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => $nom, 'telephone' => '+261 34 11 111 11', 'lien' => 'responsable']);
    }

    private function alarme(AbonneAlarme035 $a, string $type = 'intrusion', array $sur = []): Alarme035
    {
        $this->connecter($this->operateur, $this->a);

        return $this->alarmes->recevoir($this->operateur, $sur + ['abonne_id' => $a->id, 'type' => $type, 'recu_le' => now()->subMinutes(5)->format('Y-m-d H:i:s')]);
    }

    private function prise(Alarme035 $al): Alarme035
    {
        $this->connecter($this->operateur, $this->a);

        return $this->alarmes->prendreEnCharge($this->operateur, $al->id);
    }

    private function appel(Alarme035 $al, ContactUrgence035 $c, string $resultat): void
    {
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'appel_contact', 'contact_id' => $c->id, 'resultat' => $resultat]);
    }

    // ---------------------------------------------------------------- droits

    public function test_matrice_des_droits(): void
    {
        $prestataire = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataire->id)->where('societe_id', $this->a)->where('role', 'intervenant')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé');
        $lecteur = $this->membre('lecteur', $this->a);
        // voir, traiter, gerer, definir mot de passe, afficher mot de passe
        $attendu = ['direction' => [$this->direction, true, true, true, true, true], 'intervenant direct' => [$this->operateur, true, true, false, false, true],
            'lecteur' => [$lecteur, true, false, false, false, false], 'stock' => [$this->stock, false, false, false, false, false], 'comptable' => [$this->comptable, false, false, false, false, false],
            'groupe lecture' => [$this->lecteurGroupe, true, false, false, false, false], 'groupe complet' => [$this->admin, true, true, true, false, false],
            'intervenant par mandat' => [$prestataire, true, true, false, false, false]];
        foreach ($attendu as $nom => [$u, $v, $t, $g, $d, $r]) {
            $this->connecter($u, $this->a);
            self::assertSame([$v, $t, $g, $d, $r], [AccesAlarmes035::voir($u), AccesAlarmes035::traiter($u), AccesAlarmes035::gerer($u), AccesAlarmes035::definirMotDePasse($u), AccesAlarmes035::afficherMotDePasse($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesAlarmes035::voir($this->directionB), 'direction d’une autre société');
        self::assertFalse(AccesAlarmes035::voir(null));
    }

    // ---------------------------------------------------------------- abonnés et contacts

    public function test_creation_de_l_abonne_audit_et_validations(): void
    {
        $a = $this->abonne(['numero_abonne' => ' ab-001 ', 'transmetteur_reference' => 'GSM-4411']);
        self::assertSame(['AB-001', 'actif', $this->a], [$a->numero_abonne, $a->statut, (int) $a->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'abonnes_alarme_035')->where('row_id', $a->id)->where('action', 'create')->count());
        $site2 = $this->nouveauSite($this->a, $this->clientA, 'Entrepôt');
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $contratAutre = $this->nouveauContrat($this->a, $autreClient);
        $c = fn (array $sur, ?int $site = null) => fn () => $this->abonnes->creer($this->direction, $sur + ['site_client_id' => $site ?? $site2, 'numero_abonne' => 'AB-002']);
        $this->refus($c([], $this->siteA), 'site_client_id', 'site déjà abonné');
        $this->refus($c(['site_client_id' => 999999999]), 'site_client_id', 'site inconnu');
        $this->refus($c(['numero_abonne' => 'ab-001']), 'numero_abonne', 'numéro en doublon');
        $this->refus($c(['numero_abonne' => '#!']), 'numero_abonne', 'numéro invalide');
        $this->refus($c(['contrat_id' => $contratAutre]), 'contrat_id', 'contrat d’un autre client');
        $this->refus($c(['consignes_operateur' => str_repeat('a', 1001)]), 'consignes_operateur', 'consignes trop longues');
        $this->refus($c(['transmetteur_reference' => str_repeat('a', 81)]), 'transmetteur_reference', 'transmetteur trop long');
        $ok = $this->abonnes->creer($this->direction, ['site_client_id' => $site2, 'numero_abonne' => 'AB-002', 'contrat_id' => $this->nouveauContrat($this->a, $this->clientA)]);
        self::assertNotNull($ok->contrat_id);
    }

    public function test_seule_la_direction_gere_les_abonnes_et_isolation(): void
    {
        $a = $this->abonne();
        foreach ([$this->operateur, $this->stock, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->abonnes->creer($intrus, ['site_client_id' => $this->siteA, 'numero_abonne' => 'X']), fn () => $this->abonnes->modifier($intrus, $a->id, ['numero_abonne' => 'Y']),
                fn () => $this->abonnes->ajouterContact($intrus, $a->id, ['nom' => 'N', 'telephone' => '123456'])] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, AbonneAlarme035::query()->count());
        $siteB = $this->nouveauSite($this->b, $this->nouveauClient($this->b));
        $b = $this->abonnes->creer($this->directionB, ['site_client_id' => $siteB, 'numero_abonne' => 'AB-001']);
        self::assertSame($this->b, (int) $b->societe_id);
        $this->refus(fn () => $this->abonnes->creer($this->directionB, ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-777']), 'site_client_id', 'site d’une autre société');
    }

    public function test_contacts_d_urgence(): void
    {
        $a = $this->abonne();
        $c1 = $this->contact($a, 'Premier');
        $c2 = $this->contact($a, 'Deuxième');
        self::assertSame([1, 2], [(int) $c1->ordre, (int) $c2->ordre]);
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => '', 'telephone' => '0341111111']), 'nom', 'nom vide');
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'X', 'telephone' => 'abc']), 'telephone', 'téléphone invalide');
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'X', 'telephone' => '0341111111', 'lien' => 'ami']), 'lien', 'lien inconnu');
        for ($i = 3; $i <= 10; $i++) {
            $this->contact($a, 'Contact '.$i);
        }
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'Onzième', 'telephone' => '0341111111']), 'nom', 'dix contacts maximum');
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c1->id, false);
        self::assertSame(0, (int) ContactUrgence035::query()->findOrFail($c1->id)->actif);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'contacts_urgence_035')->whereIn('row_id', [$c1->id])->count());
    }

    // ---------------------------------------------------------------- mot de passe verbal

    public function test_mot_de_passe_verbal_chiffre_et_jamais_journalise(): void
    {
        $a = $this->abonne();
        $this->refus(fn () => $this->abonnes->definirMotDePasse($this->direction, $a->id, 'abc'), 'mot_de_passe_verbal', 'trop court');
        $this->abonnes->definirMotDePasse($this->direction, $a->id, 'Tamatave-Soleil-77');
        $brut = (string) DB::table('abonnes_alarme_035')->where('id', $a->id)->value('mot_de_passe_chiffre');
        self::assertNotSame('', $brut);
        self::assertStringNotContainsString('Tamatave', $brut);
        self::assertSame('Tamatave-Soleil-77', Crypt::decryptString($brut));
        foreach (DB::table('audit_log')->where('table_name', 'abonnes_alarme_035')->get() as $ligne) {
            self::assertStringNotContainsString('Tamatave', (string) $ligne->apres.(string) $ligne->avant);
            self::assertStringNotContainsString($brut, (string) $ligne->apres.(string) $ligne->avant);
            self::assertStringNotContainsString('mot_de_passe_chiffre', (string) $ligne->apres.(string) $ligne->avant);
        }
        foreach (DB::table('security_events')->get() as $e) {
            self::assertStringNotContainsString('Tamatave', (string) $e->metadata);
        }
        self::assertTrue(DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_defini')->exists());
        self::assertArrayNotHasKey('mot_de_passe_chiffre', AbonneAlarme035::query()->findOrFail($a->id)->toArray());
        $liste = $this->abonnes->liste([])->first();
        self::assertSame(1, (int) $liste->mot_de_passe_defini);
        self::assertArrayNotHasKey('mot_de_passe_chiffre', (array) $liste->getAttributes());
    }

    public function test_affichage_du_mot_de_passe_regles_et_trace(): void
    {
        $a = $this->abonne();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->direction, $a->id), 'mot_de_passe_verbal', 'aucun mot de passe défini');
        $this->abonnes->definirMotDePasse($this->direction, $a->id, 'Code-Sentinelle-9');
        self::assertSame('Code-Sentinelle-9', $this->abonnes->revelerMotDePasse($this->direction, $a->id));
        self::assertSame(1, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->where('user_id', $this->direction->id)->count());

        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->operateur, $a->id), 'mot_de_passe_verbal', 'intervenant sans alarme ouverte');
        $al = $this->alarme($a);
        self::assertSame('Code-Sentinelle-9', $this->abonnes->revelerMotDePasse($this->operateur, $a->id, $al->id));
        self::assertSame(2, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->count());

        $lecteur = $this->membre('lecteur', $this->a);
        $prestataire = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$lecteur, $this->stock, $this->admin, $this->lecteurGroupe, $prestataire] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->abonnes->revelerMotDePasse($intrus, $a->id);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->operateur, $this->a);
        try {
            $this->abonnes->definirMotDePasse($this->operateur, $a->id, 'Nouveau-Code-12');
            self::fail('403 attendu : seule la direction définit');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        DB::table('abonnes_alarme_035')->where('id', $a->id)->update(['mot_de_passe_chiffre' => 'illisible']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->direction, $a->id), 'mot_de_passe_verbal', 'secret illisible');
    }

    // ---------------------------------------------------------------- réception et traitement

    public function test_reception_priorite_et_validations(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a, 'panique');
        self::assertSame([1, 60, 'nouvelle'], [(int) $al->priorite, (int) $al->delai_cible_secondes, $al->statut]);
        self::assertSame([2, 120], [(int) $this->alarme($a, 'intrusion')->priorite, 120]);
        self::assertSame(4, (int) $this->alarme($a, 'test')->priorite);
        $c = fn (array $sur) => fn () => $this->alarmes->recevoir($this->operateur, $sur + ['abonne_id' => $a->id, 'type' => 'technique']);
        $this->connecter($this->operateur, $this->a);
        $this->refus($c(['type' => 'ovni']), 'type', 'type inconnu');
        $this->refus($c(['abonne_id' => 999999999]), 'abonne_id', 'abonné inconnu');
        $this->refus($c(['zone' => str_repeat('z', 61)]), 'zone', 'zone trop longue');
        $this->refus($c(['recu_le' => now()->addHour()->format('Y-m-d H:i:s')]), 'recu_le', 'réception future');
        $this->refus($c(['recu_le' => now()->subHours(49)->format('Y-m-d H:i:s')]), 'recu_le', 'réception trop ancienne');
        $this->refus($c(['recu_le' => 'hier soir']), 'recu_le', 'date invalide');
        $this->refus($this->alarmeDoublon($a), 'type', 'doublon récent');
    }

    private function alarmeDoublon(AbonneAlarme035 $a): callable
    {
        return fn () => $this->alarmes->recevoir($this->operateur, ['abonne_id' => $a->id, 'type' => 'intrusion', 'recu_le' => now()->subMinutes(4)->format('Y-m-d H:i:s')]);
    }

    public function test_abonnement_non_actif_et_droits_de_reception(): void
    {
        $a = $this->abonne();
        $this->abonnes->changerStatut($this->direction, $a->id, 'suspendu');
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->recevoir($this->operateur, ['abonne_id' => $a->id, 'type' => 'intrusion']), 'abonne_id', 'abonnement suspendu');
        $lecteur = $this->membre('lecteur', $this->a);
        foreach ([$lecteur, $this->stock, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->alarmes->recevoir($intrus, ['abonne_id' => $a->id, 'type' => 'intrusion']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_prise_en_charge_et_levee_de_doute(): void
    {
        $a = $this->abonne();
        $c = $this->contact($a);
        $al = $this->alarme($a);
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'note', 'commentaire' => 'test']), 'statut', 'action avant prise en charge');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $al->id, 'sans_suite', 'Rien à signaler'), 'statut', 'clôture avant prise en charge');
        $p = $this->prise($al);
        self::assertSame(['en_traitement', $this->operateur->id], [$p->statut, (int) $p->operateur_id]);
        self::assertNotNull($p->prise_en_charge_le);
        $this->refus(fn () => $this->alarmes->prendreEnCharge($this->operateur, $al->id), 'statut', 'déjà prise en charge');

        $j = fn (array $d) => fn () => $this->alarmes->journaliser($this->operateur, $al->id, $d);
        $this->refus($j(['type' => 'danse']), 'type', 'action inconnue');
        $this->refus($j(['type' => 'appel_contact', 'resultat' => 'joint']), 'contact_id', 'contact obligatoire');
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => 999999999, 'resultat' => 'joint']), 'contact_id', 'contact inconnu');
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => $c->id]), 'resultat', 'résultat obligatoire');
        $this->refus($j(['type' => 'appel_site', 'resultat' => 'peut-etre']), 'resultat', 'résultat inconnu');
        $this->refus($j(['type' => 'forces_ordre']), 'commentaire', 'commentaire obligatoire');
        $this->refus($j(['type' => 'note', 'commentaire' => str_repeat('a', 501)]), 'commentaire', 'commentaire trop long');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c->id, false);
        $this->connecter($this->operateur, $this->a);
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => $c->id, 'resultat' => 'joint']), 'contact_id', 'contact désactivé');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c->id, true);

        $this->appel($al, $c, 'injoignable');
        self::assertSame('levee_doute', Alarme035::query()->findOrFail($al->id)->statut);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'intervention', 'commentaire' => 'Patrouille Sentinel envoyée']);
        $apres = Alarme035::query()->findOrFail($al->id);
        self::assertSame('intervention', $apres->statut);
        self::assertNotNull($apres->intervention_demandee_le);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'arrivee_site', 'commentaire' => 'Équipe sur place']);
        self::assertSame('intervention', Alarme035::query()->findOrFail($al->id)->statut);
        self::assertSame(['prise_en_charge', 'appel_contact', 'intervention', 'arrivee_site'], ActionAlarme035::query()->where('alarme_id', $al->id)->orderBy('id')->pluck('type')->all());
        self::assertFalse(Schema::hasColumn('actions_alarme_035', 'updated_at'), 'le journal est un historique non modifiable');
    }

    public function test_regles_de_cloture(): void
    {
        $a = $this->abonne();
        $c = $this->contact($a);
        $fausse = $this->alarme($a, 'intrusion');
        $this->prise($fausse);
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Déclenchement intempestif'), 'resultat', 'fausse alarme sans vérification');
        $this->appel($fausse, $c, 'injoignable');
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Déclenchement intempestif'), 'resultat', 'contact injoignable ne vérifie rien');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'alarme_confirmee', 'Intrusion avérée'), 'resultat', 'confirmée sans intervention');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'bizarre', 'Commentaire valide'), 'resultat', 'résultat inconnu');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'sans_suite', ' '), 'commentaire_cloture', 'commentaire obligatoire');
        $this->appel($fausse, $c, 'mot_de_passe_correct');
        $this->connecter($this->operateur, $this->a);
        $f = $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Erreur de manipulation du client');
        self::assertSame(['cloturee', 'fausse_alarme'], [$f->statut, $f->resultat]);
        self::assertNotNull($f->cloture_le);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'sans_suite', 'Encore une fois'), 'statut', 'déjà clôturée');
        $this->refus(fn () => $this->alarmes->journaliser($this->operateur, $fausse->id, ['type' => 'note', 'commentaire' => 'Trop tard']), 'statut', 'journal fermé');
        self::assertSame('cloture', ActionAlarme035::query()->where('alarme_id', $fausse->id)->orderByDesc('id')->value('type'));

        $vraie = $this->alarme($a, 'panique', ['recu_le' => now()->subMinutes(2)->format('Y-m-d H:i:s')]);
        $this->prise($vraie);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $vraie->id, ['type' => 'intervention', 'commentaire' => 'Équipe d’intervention envoyée']);
        self::assertSame('alarme_confirmee', $this->alarmes->cloturer($this->operateur, $vraie->id, 'alarme_confirmee', 'Agression maîtrisée par l’équipe')->resultat);
        self::assertGreaterThanOrEqual(2, DB::table('audit_log')->where('table_name', 'alarmes_035')->where('row_id', $vraie->id)->count());
    }

    public function test_changement_d_etat_de_l_abonne_refuse_avec_alarme_ouverte(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->changerStatut($this->direction, $a->id, 'resilie'), 'statut', 'alarme ouverte');
        $this->prise($al);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->cloturer($this->operateur, $al->id, 'sans_suite', 'Contrôle sans objet');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerStatut($this->direction, $a->id, 'suspendu');
        self::assertSame('suspendu', AbonneAlarme035::query()->findOrFail($a->id)->statut);
        $this->abonnes->changerStatut($this->direction, $a->id, 'actif');
        $nouvelle = $this->alarme($a, 'intrusion');
        self::assertSame('nouvelle', $nouvelle->statut, 'une nouvelle alarme est possible après la clôture');
    }

    public function test_la_base_garde_la_coherence_des_alarmes(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a);
        foreach ([['statut' => 'cloturee'], ['statut' => 'en_traitement'], ['statut' => 'nouvelle', 'resultat' => 'test']] as $incoherent) {
            try {
                DB::table('alarmes_035')->where('id', $al->id)->update($incoherent);
                self::fail('contrainte attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- indicateurs

    public function test_indicateurs(): void
    {
        $a = $this->abonne();
        $site2 = $this->nouveauSite($this->a, $this->clientA, 'Entrepôt');
        $b = $this->abonne(['numero_abonne' => 'AB-002'], $site2);
        $c = $this->contact($a);
        $this->alarme($a, 'intrusion', ['recu_le' => now()->subMinutes(10)->format('Y-m-d H:i:s')]);
        $this->alarme($b, 'test', ['recu_le' => now()->subMinutes(10)->format('Y-m-d H:i:s')]);
        for ($i = 0; $i < 3; $i++) {
            $al = $this->alarme($a, 'technique', ['recu_le' => now()->subHours(2 + $i)->format('Y-m-d H:i:s')]);
            $this->prise($al);
            $this->appel($al, $c, 'joint');
            $this->connecter($this->operateur, $this->a);
            $this->alarmes->cloturer($this->operateur, $al->id, 'fausse_alarme', 'Faux déclenchement');
            DB::table('alarmes_035')->where('id', $al->id)->update(['prise_en_charge_le' => now()->subHours(2 + $i)->addSeconds(30)->format('Y-m-d H:i:s'), 'cloture_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        }
        $this->connecter($this->operateur, $this->a);
        $i = app(IndicateursAlarmes035::class)->lire();
        self::assertSame([2, 2, 1], [$i['ouvertes'], $i['nouvelles'], $i['hors_delai']], 'seule l’intrusion de plus de 10 minutes dépasse sa cible de 2 minutes');
        self::assertSame([5, 3], [$i['total_30j'], $i['fausses_30j']]);
        self::assertSame(100.0, $i['taux_fausses']);
        self::assertSame(30, $i['delai_moyen']);
        self::assertSame(100.0, $i['respect_delai']);
        self::assertSame([['abonne_id' => $a->id, 'numero_abonne' => 'AB-001', 'site' => 'Boutique Analakely', 'client' => 'Hôtel Soleil', 'n' => 3, 'a_traiter' => true]], $i['sites_fausses']);
    }

    // ---------------------------------------------------------------- écrans

    public function test_ecrans_et_droits_http(): void
    {
        $a = $this->abonne();
        $this->contact($a);
        $al = $this->alarme($a);
        $lecteur = $this->membre('lecteur', $this->a);
        foreach (['/operations/alarmes', '/operations/alarmes/historique', '/operations/alarmes/abonnes', "/operations/alarmes/abonnes/{$a->id}", "/operations/alarmes/{$al->id}"] as $url) {
            foreach ([$this->direction, $this->operateur, $lecteur, $this->admin, $this->lecteurGroupe] as $u) {
                $this->http($u, $this->a)->get($url)->assertOk();
            }
            foreach ([$this->stock, $this->comptable] as $intrus) {
                $this->http($intrus, $this->a)->get($url)->assertForbidden();
            }
        }
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/nouvelle')->assertOk();
        $this->http($lecteur, $this->a)->get('/operations/alarmes/nouvelle')->assertForbidden();
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/abonnes/nouveau')->assertForbidden();
        $this->http($this->direction, $this->a)->get('/operations/alarmes/abonnes/nouveau')->assertOk();
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertSee('Enregistrer une alarme')->assertSee('Boutique Analakely');
        $this->http($this->direction, $this->a)->get('/')->assertSee('Télésurveillance (Aegis)');
        $this->http($this->stock, $this->a)->get('/')->assertDontSee('Télésurveillance (Aegis)');
        $this->http($this->directionB, $this->a)->get('/operations/alarmes')->assertForbidden();
    }

    public function test_le_module_operations_desactive_ferme_la_telesurveillance(): void
    {
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertOk();
        DB::table('modules_societes_022')->updateOrInsert(['societe_id' => $this->a, 'module' => 'operations'], ['actif' => 0, 'updated_by' => $this->admin->id]);
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertForbidden();
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/historique')->assertForbidden();
    }

    public function test_parcours_complet_par_formulaires(): void
    {
        $this->http($this->operateur, $this->a)->post('/operations/alarmes/abonnes', ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-100'])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/alarmes/abonnes', ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-100', 'consignes_operateur' => 'Boutique ouverte 8h-18h'])->assertRedirect();
        $a = AbonneAlarme035::query()->where('numero_abonne', 'AB-100')->firstOrFail();
        $this->http($this->direction, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/contacts", ['nom' => 'Mme Rasoa', 'telephone' => '+261 32 22 222 22', 'lien' => 'proprietaire'])->assertRedirect();
        $contact = ContactUrgence035::query()->where('abonne_id', $a->id)->firstOrFail();
        $this->http($this->direction, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/mot-de-passe", ['mot_de_passe_verbal' => 'Hibiscus-Bleu-31'])->assertRedirect();
        $page = $this->http($this->direction, $this->a)->get("/operations/alarmes/abonnes/{$a->id}")->assertOk();
        $page->assertDontSee('Hibiscus-Bleu-31')->assertSee('Un mot de passe est défini');

        $this->http($this->operateur, $this->a)->post('/operations/alarmes', ['abonne_id' => $a->id, 'type' => 'intrusion', 'zone' => 'Porte arrière'])->assertRedirect();
        $al = Alarme035::query()->firstOrFail();
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/prise-en-charge")->assertRedirect(route('operations.alarmes.show', $al->id));
        $reveal = $this->followingRedirects()->http($this->operateur, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/mot-de-passe/afficher", ['alarme' => $al->id]);
        $reveal->assertOk()->assertSee('Hibiscus-Bleu-31');
        $this->http($this->operateur, $this->a)->get("/operations/alarmes/{$al->id}")->assertOk()->assertDontSee('Hibiscus-Bleu-31');
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/actions", ['type' => 'appel_contact', 'contact_id' => $contact->id, 'resultat' => 'mot_de_passe_correct'])->assertRedirect();
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/cloture", ['resultat' => 'fausse_alarme'])->assertSessionHasErrors('commentaire_cloture');
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/cloture", ['resultat' => 'fausse_alarme', 'commentaire_cloture' => 'Le client a déclenché par erreur'])->assertRedirect();
        self::assertSame(['cloturee', 'fausse_alarme'], [Alarme035::query()->findOrFail($al->id)->statut, Alarme035::query()->findOrFail($al->id)->resultat]);
        $this->http($this->operateur, $this->a)->get("/operations/alarmes/{$al->id}")->assertSee('Journal')->assertSee('Mme Rasoa');
        self::assertSame(1, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->count());
    }
}
```

### FILE: phpunit.fortitude035.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 035 — Télésurveillance (Aegis) : abonnés, alarmes et levée de doute">
        <file>tests/Feature/Telesurveillance035FeatureTest.php</file>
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

### FILE: apply_nav_035.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 035 : ajoute au menu « Service et opérations » le lien « Télésurveillance (Aegis) ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('operations.alarmes.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('operations.garde.index')") && str_contains($ligne, '<a ')) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations') && \\App\\Support\\AccesAlarmes035::voir(auth()->user())) <a href=\"{{ route('operations.alarmes.index') }}\" @if(request()->routeIs('operations.alarmes.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Télésurveillance (Aegis)</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (lien Gardiennage, livraison 030) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav035_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```
