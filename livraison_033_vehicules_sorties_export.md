# Livraison 033 — Gardiennage (Sentinel) : véhicules, sorties et export de la main courante

Installation : voir GUIDE_033_VEHICULES_SORTIES_EXPORT.md.
1. `php apply_patch.php livraison_033_vehicules_sorties_export.md`
2. `php apply_edits_033.php`
3. `php artisan migrate`

### FILE: database/migrations/2026_11_22_033000_create_vehicules_garde_033.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage et intervention (Sentinel) — flotte de véhicules et journal des sorties : patrouilles, interventions rapides,
 * transport sécurisé, assistance et remorquage. Un véhicule et un conducteur n'ont jamais deux sorties ouvertes en même temps
 * (colonne « ouverte » = 1 tant que la sortie est en cours, NULL ensuite, avec contrainte d'unicité).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('vehicules_033', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('immatriculation', 20);
            $t->string('libelle', 100);
            $t->enum('type', ['patrouille', 'intervention', 'transport', 'remorquage', 'liaison', 'autre'])->default('patrouille');
            $t->enum('statut', ['actif', 'maintenance', 'retire'])->default('actif');
            $t->unsignedInteger('kilometrage')->default(0);
            $t->date('assurance_jusqu_au')->nullable();
            $t->date('visite_technique_jusqu_au')->nullable();
            $t->date('entretien_prevu_le')->nullable();
            $t->unsignedInteger('entretien_prevu_km')->nullable();
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'immatriculation'], 'uq_033_immatriculation');
            $t->index(['societe_id', 'statut'], 'ix_033_veh_statut');
            $t->foreign('societe_id', 'fk_033_veh_societe')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_033_veh_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE vehicules_033 ADD CONSTRAINT chk_033_vehicule CHECK (kilometrage <= 2000000)');

        Schema::create('sorties_vehicule_033', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('vehicule_id');
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('poste_id')->nullable();
            $t->unsignedBigInteger('incident_id')->nullable();
            $t->enum('motif', ['patrouille', 'intervention', 'transport', 'remorquage', 'liaison', 'autre']);
            $t->string('objet', 200);
            $t->dateTime('depart_le');
            $t->dateTime('retour_le')->nullable();
            $t->unsignedInteger('km_depart');
            $t->unsignedInteger('km_retour')->nullable();
            $t->enum('statut', ['en_cours', 'terminee', 'annulee'])->default('en_cours');
            $t->unsignedTinyInteger('ouverte')->nullable();
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['vehicule_id', 'ouverte'], 'uq_033_sortie_vehicule_ouverte');
            $t->unique(['agent_id', 'ouverte'], 'uq_033_sortie_agent_ouverte');
            $t->index(['societe_id', 'depart_le'], 'ix_033_sortie_periode');
            $t->index(['vehicule_id', 'depart_le'], 'ix_033_sortie_vehicule');
            $t->foreign('societe_id', 'fk_033_sortie_societe')->references('id')->on('societes');
            $t->foreign('vehicule_id', 'fk_033_sortie_vehicule')->references('id')->on('vehicules_033');
            $t->foreign('agent_id', 'fk_033_sortie_agent')->references('id')->on('agents_030');
            $t->foreign('poste_id', 'fk_033_sortie_poste')->references('id')->on('postes_garde_030');
            $t->foreign('incident_id', 'fk_033_sortie_incident')->references('id')->on('incidents_031');
            $t->foreign('created_by', 'fk_033_sortie_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE sorties_vehicule_033 ADD CONSTRAINT chk_033_sortie CHECK ("
            ."(statut = 'en_cours' AND ouverte = 1 AND retour_le IS NULL AND km_retour IS NULL)"
            ." OR (statut = 'terminee' AND ouverte IS NULL AND retour_le IS NOT NULL AND km_retour IS NOT NULL AND retour_le >= depart_le AND km_retour >= km_depart)"
            ." OR (statut = 'annulee' AND ouverte IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('sorties_vehicule_033');
        Schema::dropIfExists('vehicules_033');
    }
};
```

### FILE: app/Models/Vehicule033.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Véhicule d'une société (patrouille, intervention, transport, remorquage). Isolé par société (scope global). */
final class Vehicule033 extends Model
{
    use AppartientASociete;

    protected $table = 'vehicules_033';
    protected $fillable = ['immatriculation', 'libelle', 'type', 'statut', 'kilometrage', 'assurance_jusqu_au', 'visite_technique_jusqu_au',
        'entretien_prevu_le', 'entretien_prevu_km', 'observations', 'created_by'];
}
```

### FILE: app/Models/SortieVehicule033.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Sortie d'un véhicule (journal de bord). Isolée par société (scope global). */
final class SortieVehicule033 extends Model
{
    use AppartientASociete;

    protected $table = 'sorties_vehicule_033';
    protected $fillable = ['vehicule_id', 'agent_id', 'poste_id', 'incident_id', 'motif', 'objet', 'depart_le', 'retour_le', 'km_depart', 'km_retour',
        'statut', 'ouverte', 'observations', 'created_by'];
}
```

### FILE: app/Services/VehiculesGarde033.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\SortieVehicule033;
use App\Models\User;
use App\Models\Vehicule033;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Flotte de véhicules d'une société : fiche, kilométrage, échéances (assurance, visite technique, entretien), état.
 * Gérée par la direction ; un véhicule retiré ou en maintenance ne peut pas sortir.
 */
final class VehiculesGarde033
{
    public const TYPES = ['patrouille' => 'Patrouille et rondes', 'intervention' => 'Intervention rapide', 'transport' => 'Transport sécurisé',
        'remorquage' => 'Assistance et remorquage', 'liaison' => 'Liaison et service', 'autre' => 'Autre'];
    public const STATUTS = ['actif' => 'Actif', 'maintenance' => 'En maintenance', 'retire' => 'Retiré'];
    public const ECHEANCE_PROCHE_JOURS = 30;
    public const ENTRETIEN_PROCHE_KM = 1000;
    public const KM_MAX = 2000000;

    /** @param array{statut?: ?string, type?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Vehicule033::query()->select('vehicules_033.*')
            ->selectRaw("EXISTS(SELECT 1 FROM sorties_vehicule_033 s WHERE s.vehicule_id = vehicules_033.id AND s.statut = 'en_cours') AS en_mission");
        foreach (['statut', 'type'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($champ, $f[$champ]);
            }
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('immatriculation', 'like', $terme)->orWhere('libelle', 'like', $terme));
        }

        return $q->orderByRaw("FIELD(statut, 'actif', 'maintenance', 'retire')")->orderBy('libelle')->orderBy('id');
    }

    /** @return list<array{code:string, libelle:string, niveau:string, detail:string}> alertes d'échéance d'un véhicule non retiré */
    public function alertes(Vehicule033 $v, ?CarbonImmutable $ref = null): array
    {
        if ($v->statut === 'retire') {
            return [];
        }
        $aujourdhui = ($ref ?? CarbonImmutable::now())->startOfDay();
        $limite = $aujourdhui->addDays(self::ECHEANCE_PROCHE_JOURS);
        $sortie = [];
        foreach (['assurance_jusqu_au' => ['assurance', 'Assurance'], 'visite_technique_jusqu_au' => ['visite', 'Visite technique'], 'entretien_prevu_le' => ['entretien', 'Entretien']] as $champ => [$code, $libelle]) {
            $date = $v->{$champ};
            if ($date === null) {
                continue;
            }
            $d = CarbonImmutable::parse((string) $date)->startOfDay();
            if ($d < $aujourdhui) {
                $sortie[] = ['code' => $code, 'libelle' => $libelle, 'niveau' => 'expiree', 'detail' => 'échue depuis le '.$d->format('d/m/Y')];
            } elseif ($d <= $limite) {
                $sortie[] = ['code' => $code, 'libelle' => $libelle, 'niveau' => 'proche', 'detail' => 'échéance le '.$d->format('d/m/Y')];
            }
        }
        if ($v->entretien_prevu_km !== null) {
            $reste = (int) $v->entretien_prevu_km - (int) $v->kilometrage;
            if ($reste <= 0) {
                $sortie[] = ['code' => 'entretien_km', 'libelle' => 'Entretien (kilométrage)', 'niveau' => 'expiree', 'detail' => 'seuil de '.number_format((int) $v->entretien_prevu_km, 0, ',', ' ').' km dépassé'];
            } elseif ($reste <= self::ENTRETIEN_PROCHE_KM) {
                $sortie[] = ['code' => 'entretien_km', 'libelle' => 'Entretien (kilométrage)', 'niveau' => 'proche', 'detail' => 'dans '.number_format($reste, 0, ',', ' ').' km'];
            }
        }

        return $sortie;
    }

    /** @return list<array{vehicule: Vehicule033, alertes: list<array{code:string, libelle:string, niveau:string, detail:string}>}> */
    public function vehiculesAvecAlertes(): array
    {
        $sortie = [];
        foreach (Vehicule033::query()->where('statut', '!=', 'retire')->orderBy('libelle')->get() as $v) {
            $alertes = $this->alertes($v);
            if ($alertes !== []) {
                $sortie[] = ['vehicule' => $v, 'alertes' => $alertes];
            }
        }

        return $sortie;
    }

    /** @return array{total:int, actifs:int, en_mission:int, maintenance:int, alertes:int, km_mois:int} */
    public function indicateurs(): array
    {
        $debutMois = CarbonImmutable::now()->startOfMonth()->format('Y-m-d H:i:s');
        $km = SortieVehicule033::query()->where('statut', 'terminee')->where('retour_le', '>=', $debutMois)
            ->selectRaw('COALESCE(SUM(km_retour - km_depart), 0) AS km')->value('km');

        return [
            'total' => Vehicule033::query()->where('statut', '!=', 'retire')->count(),
            'actifs' => Vehicule033::query()->where('statut', 'actif')->count(),
            'en_mission' => SortieVehicule033::query()->where('statut', 'en_cours')->count(),
            'maintenance' => Vehicule033::query()->where('statut', 'maintenance')->count(),
            'alertes' => count($this->vehiculesAvecAlertes()),
            'km_mois' => (int) $km,
        ];
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Vehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, null);

        return DB::transaction(function () use ($acteur, $societe, $v): Vehicule033 {
            $veh = Vehicule033::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $veh->refresh();
            $this->auditer($societe, (int) $veh->id, 'create', null, $veh->getAttributes());

            return $veh;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Vehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): Vehicule033 {
            $veh = Vehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $veh);
            if ((int) $v['kilometrage'] !== (int) $veh->kilometrage && $this->sortieEnCours((int) $veh->id)) {
                throw ValidationException::withMessages(['kilometrage' => 'Une sortie est en cours : le kilométrage se corrige après son retour.']);
            }
            $avant = $veh->getAttributes();
            $veh->fill($v);
            if ($veh->isDirty()) {
                $veh->save();
                $this->auditer($societe, (int) $veh->id, 'update', $avant, $veh->getAttributes());
            }

            return $veh;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut): void {
            $veh = Vehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($veh->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'Le véhicule est déjà dans cet état.']);
            }
            if ($statut !== 'actif' && $this->sortieEnCours((int) $veh->id)) {
                throw ValidationException::withMessages(['statut' => 'Terminez ou annulez d’abord la sortie en cours de ce véhicule.']);
            }
            $avant = $veh->getAttributes();
            $veh->forceFill(['statut' => $statut])->save();
            $this->auditer($societe, (int) $veh->id, 'update', $avant, $veh->getAttributes());
        });
    }

    private function sortieEnCours(int $vehiculeId): bool
    {
        return SortieVehicule033::query()->where('vehicule_id', $vehiculeId)->where('statut', 'en_cours')->exists();
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, ?Vehicule033 $existant): array
    {
        $immat = mb_strtoupper(trim((string) ($d['immatriculation'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9 -]{1,18}[A-Z0-9]$/', $immat)) {
            throw ValidationException::withMessages(['immatriculation' => 'Immatriculation obligatoire : 3 à 20 caractères (lettres, chiffres, espace ou tiret).']);
        }
        $doublon = Vehicule033::query()->where('immatriculation', $immat);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['immatriculation' => 'Cette immatriculation existe déjà dans la société.']);
        }
        $libelle = trim((string) ($d['libelle'] ?? ''));
        if ($libelle === '' || mb_strlen($libelle) > 100) {
            throw ValidationException::withMessages(['libelle' => 'Libellé obligatoire (100 caractères maximum).']);
        }
        $type = (string) ($d['type'] ?? '');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type de véhicule inconnu.']);
        }
        $km = $this->entier($d['kilometrage'] ?? ($existant?->kilometrage ?? 0), 'kilometrage', true);
        $kmEntretien = $this->entier($d['entretien_prevu_km'] ?? null, 'entretien_prevu_km', false);
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($observations) > 500) {
            throw ValidationException::withMessages(['observations' => 'Observations : 500 caractères maximum.']);
        }

        return ['immatriculation' => $immat, 'libelle' => $libelle, 'type' => $type, 'kilometrage' => $km,
            'assurance_jusqu_au' => $this->date($d['assurance_jusqu_au'] ?? null, 'assurance_jusqu_au'),
            'visite_technique_jusqu_au' => $this->date($d['visite_technique_jusqu_au'] ?? null, 'visite_technique_jusqu_au'),
            'entretien_prevu_le' => $this->date($d['entretien_prevu_le'] ?? null, 'entretien_prevu_le'),
            'entretien_prevu_km' => $kmEntretien, 'observations' => $observations === '' ? null : $observations];
    }

    private function entier(mixed $valeur, string $champ, bool $obligatoire): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            if ($obligatoire) {
                throw ValidationException::withMessages([$champ => 'Valeur obligatoire.']);
            }

            return null;
        }
        if (! preg_match('/^\d{1,7}$/', $s) || (int) $s > self::KM_MAX) {
            throw ValidationException::withMessages([$champ => 'Nombre entier de kilomètres attendu (0 à '.number_format(self::KM_MAX, 0, ',', ' ').').']);
        }

        return (int) $s;
    }

    private function date(mixed $valeur, string $champ): ?string
    {
        $s = trim((string) $valeur);
        if ($s === '') {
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

        return $s;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'vehicules_033', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/SortiesVehicules033.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\SortieVehicule033;
use App\Models\User;
use App\Models\Vehicule033;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Journal des sorties de véhicules. Démarrer, terminer, annuler : direction et stock (comme le planning).
 * Règles : véhicule actif, assurance et visite technique en cours de validité, conducteur actif, une seule sortie ouverte
 * par véhicule et par conducteur, kilométrage cohérent (jamais en dessous du dernier relevé).
 */
final class SortiesVehicules033
{
    public const MOTIFS = VehiculesGarde033::TYPES;
    public const STATUTS = ['en_cours' => 'En cours', 'terminee' => 'Terminée', 'annulee' => 'Annulée'];
    public const DEPART_MAX_HEURES = 48;
    public const KM_SORTIE_MAX = 3000;

    /** @param array{statut?: ?string, vehicule_id?: mixed, du?: ?string, au?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'sorties_vehicule_033';
        $q = SortieVehicule033::query()->join('vehicules_033 as v', 'v.id', '=', $t.'.vehicule_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')->leftJoin('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')
            ->select($t.'.*', 'v.immatriculation', 'v.libelle as vehicule_libelle', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'p.nom as poste_nom');
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['vehicule_id'])) {
            $q->where($t.'.vehicule_id', (int) $f['vehicule_id']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.depart_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.depart_le', '<=', $f['au'].' 23:59:59');
        }

        return $q->orderByRaw("($t.statut = 'en_cours') DESC")->orderByDesc($t.'.depart_le')->orderByDesc($t.'.id');
    }

    /** @param array<string, mixed> $d vehicule_id, agent_id, motif, objet, depart_le?, km_depart?, poste_id?, incident_id? */
    public function demarrer(User $acteur, array $d): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): SortieVehicule033 {
            $v = Vehicule033::query()->whereKey((int) ($d['vehicule_id'] ?? 0))->lockForUpdate()->first();
            if ($v === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Véhicule introuvable dans cette société.']);
            }
            if ($v->statut !== 'actif') {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule est '.($v->statut === 'maintenance' ? 'en maintenance' : 'retiré').' : sortie impossible.']);
            }
            $aujourdhui = now()->toDateString();
            foreach (['assurance_jusqu_au' => 'Assurance', 'visite_technique_jusqu_au' => 'Visite technique'] as $champ => $libelle) {
                if ($v->{$champ} !== null && (string) $v->{$champ} < $aujourdhui) {
                    throw ValidationException::withMessages(['vehicule_id' => $libelle.' échue depuis le '.CarbonImmutable::parse((string) $v->{$champ})->format('d/m/Y').' : sortie refusée.']);
                }
            }
            if (SortieVehicule033::query()->where('vehicule_id', $v->id)->where('statut', 'en_cours')->exists()) {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule a déjà une sortie en cours.']);
            }
            $agent = Agent030::query()->whereKey((int) ($d['agent_id'] ?? 0))->lockForUpdate()->first();
            if ($agent === null) {
                throw ValidationException::withMessages(['agent_id' => 'Conducteur obligatoire (agent de cette société).']);
            }
            if ($agent->statut !== 'actif') {
                throw ValidationException::withMessages(['agent_id' => 'Ce conducteur n’est pas actif.']);
            }
            if (SortieVehicule033::query()->where('agent_id', $agent->id)->where('statut', 'en_cours')->exists()) {
                throw ValidationException::withMessages(['agent_id' => 'Ce conducteur a déjà une sortie en cours.']);
            }
            $motif = (string) ($d['motif'] ?? '');
            if (! array_key_exists($motif, self::MOTIFS)) {
                throw ValidationException::withMessages(['motif' => 'Motif inconnu.']);
            }
            $objet = trim((string) ($d['objet'] ?? ''));
            if (mb_strlen($objet) < 3 || mb_strlen($objet) > 200) {
                throw ValidationException::withMessages(['objet' => 'Objet de la sortie obligatoire (3 à 200 caractères).']);
            }
            $posteId = $this->identifiant($d['poste_id'] ?? null);
            if ($posteId !== null && ! PosteGarde030::query()->whereKey($posteId)->exists()) {
                throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
            }
            $incidentId = $this->identifiant($d['incident_id'] ?? null);
            if ($incidentId !== null && ! Incident031::query()->whereKey($incidentId)->exists()) {
                throw ValidationException::withMessages(['incident_id' => 'Incident introuvable dans cette société.']);
            }
            $depart = $this->dateHeure($d['depart_le'] ?? null, 'depart_le') ?? CarbonImmutable::now()->format('Y-m-d H:i:s');
            if ($depart > CarbonImmutable::now()->addMinutes(5)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['depart_le' => 'Le départ ne peut pas être dans le futur.']);
            }
            if ($depart < CarbonImmutable::now()->subHours(self::DEPART_MAX_HEURES)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['depart_le' => 'Un départ de plus de '.self::DEPART_MAX_HEURES.' heures ne se saisit plus.']);
            }
            $kmDepart = $this->entier($d['km_depart'] ?? null, 'km_depart') ?? (int) $v->kilometrage;
            if ($kmDepart < (int) $v->kilometrage) {
                throw ValidationException::withMessages(['km_depart' => 'Le kilométrage de départ ne peut pas être inférieur au dernier relevé ('.number_format((int) $v->kilometrage, 0, ',', ' ').' km).']);
            }
            if ($kmDepart > VehiculesGarde033::KM_MAX) {
                throw ValidationException::withMessages(['km_depart' => 'Kilométrage hors limites.']);
            }
            try {
                $s = SortieVehicule033::query()->create(['vehicule_id' => $v->id, 'agent_id' => $agent->id, 'poste_id' => $posteId, 'incident_id' => $incidentId,
                    'motif' => $motif, 'objet' => $objet, 'depart_le' => $depart, 'km_depart' => $kmDepart, 'statut' => 'en_cours', 'ouverte' => 1, 'created_by' => $acteur->id]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['vehicule_id' => 'Une sortie est déjà en cours pour ce véhicule ou ce conducteur.']);
            }
            $s->refresh();
            $this->auditer($societe, (int) $s->id, 'create', null, $s->getAttributes());

            return $s;
        });
    }

    /** @param array<string, mixed> $d km_retour (obligatoire), retour_le?, observations? */
    public function terminer(User $acteur, int $id, array $d): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): SortieVehicule033 {
            $s = SortieVehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut !== 'en_cours') {
                throw ValidationException::withMessages(['statut' => 'Cette sortie n’est plus en cours.']);
            }
            $v = Vehicule033::query()->whereKey($s->vehicule_id)->lockForUpdate()->firstOrFail();
            $retour = $this->dateHeure($d['retour_le'] ?? null, 'retour_le') ?? CarbonImmutable::now()->format('Y-m-d H:i:s');
            if ($retour < (string) $s->depart_le) {
                throw ValidationException::withMessages(['retour_le' => 'Le retour ne peut pas précéder le départ.']);
            }
            if ($retour > CarbonImmutable::now()->addMinutes(5)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['retour_le' => 'Le retour ne peut pas être dans le futur.']);
            }
            $kmRetour = $this->entier($d['km_retour'] ?? null, 'km_retour');
            if ($kmRetour === null) {
                throw ValidationException::withMessages(['km_retour' => 'Kilométrage de retour obligatoire.']);
            }
            if ($kmRetour < (int) $s->km_depart) {
                throw ValidationException::withMessages(['km_retour' => 'Le kilométrage de retour ne peut pas être inférieur au départ ('.number_format((int) $s->km_depart, 0, ',', ' ').' km).']);
            }
            if ($kmRetour - (int) $s->km_depart > self::KM_SORTIE_MAX || $kmRetour > VehiculesGarde033::KM_MAX) {
                throw ValidationException::withMessages(['km_retour' => 'Distance incohérente (plus de '.number_format(self::KM_SORTIE_MAX, 0, ',', ' ').' km pour une sortie) : vérifiez la saisie.']);
            }
            $obs = trim((string) ($d['observations'] ?? ''));
            if (mb_strlen($obs) > 300) {
                throw ValidationException::withMessages(['observations' => 'Observations : 300 caractères maximum.']);
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => 'terminee', 'ouverte' => null, 'retour_le' => $retour, 'km_retour' => $kmRetour, 'observations' => $obs === '' ? $s->observations : $obs])->save();
            $v->forceFill(['kilometrage' => max((int) $v->kilometrage, $kmRetour)])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());

            return $s;
        });
    }

    public function annuler(User $acteur, int $id, ?string $motif): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_annulation' => 'Motif d’annulation obligatoire (3 à 300 caractères).']);
        }

        return DB::transaction(function () use ($societe, $id, $motif): SortieVehicule033 {
            $s = SortieVehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut !== 'en_cours') {
                throw ValidationException::withMessages(['statut' => 'Seule une sortie en cours peut être annulée.']);
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => 'annulee', 'ouverte' => null, 'observations' => 'Annulée : '.$motif])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());

            return $s;
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function identifiant(mixed $v): ?int
    {
        $s = trim((string) $v);

        return $s === '' ? null : (int) $s;
    }

    private function entier(mixed $v, string $champ): ?int
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^\d{1,7}$/', $s)) {
            throw ValidationException::withMessages([$champ => 'Nombre entier de kilomètres attendu.']);
        }

        return (int) $s;
    }

    private function dateHeure(mixed $v, string $champ): ?string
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
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'sorties_vehicule_033', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/ExportMainCourante033.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\DB;

/**
 * Export CSV de la main courante (incidents de gardiennage) avec les mêmes filtres que l'écran. Chaque export est tracé
 * dans le journal de sécurité (qui, quand, combien de lignes, quels filtres). Texte protégé contre l'injection de formules.
 */
final class ExportMainCourante033
{
    public const LIGNES_MAX = 10000;

    /** @param array<string, mixed> $filtres @return array{contenu: string, lignes: int, tronque: bool} */
    public function csv(User $acteur, array $filtres): array
    {
        $societe = SocieteActive::id($acteur);
        $filtres = array_filter($filtres, static fn ($v) => $v !== null && $v !== '');
        $lignes = app(IncidentsGarde031::class)->liste($filtres)->limit(self::LIGNES_MAX + 1)->get();
        $tronque = $lignes->count() > self::LIGNES_MAX;
        if ($tronque) {
            $lignes = $lignes->take(self::LIGNES_MAX);
        }
        $texte = static function (?string $s): string {
            $s = preg_replace('/\s*[\r\n]+\s*/', ' / ', (string) $s) ?? '';
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $s = "'".$s;
            }

            return '"'.str_replace('"', '""', $s).'"';
        };
        $date = static fn (?string $s): string => $s === null || $s === '' ? '' : date('d/m/Y H:i', strtotime($s));
        $contenu = "\xEF\xBB\xBF".implode(';', ['N°', 'Survenu le', 'Poste', 'Client', 'Type', 'Gravité', 'Statut', 'Agent', 'Description', 'Mesures prises', 'Clos le', 'Ticket'])."\r\n";
        foreach ($lignes as $i) {
            $contenu .= implode(';', [
                (int) $i->id, $date((string) $i->survenu_le), $texte($i->poste_nom), $texte($i->client_nom),
                $texte(IncidentsGarde031::TYPES[$i->type] ?? $i->type), $texte(IncidentsGarde031::GRAVITES[$i->gravite] ?? $i->gravite),
                $texte(IncidentsGarde031::STATUTS[$i->statut] ?? $i->statut), $texte(trim(((string) $i->agent_prenom).' '.((string) $i->agent_nom))),
                $texte($i->description), $texte($i->mesures_prises), $date($i->clos_le === null ? null : (string) $i->clos_le), $texte($i->ticket_reference),
            ])."\r\n";
        }
        DB::table('security_events')->insert([
            'user_id' => $acteur->id, 'societe_id' => $societe, 'event_type' => 'export.main_courante', 'outcome' => 'ok', 'ip_fingerprint' => null,
            'metadata' => json_encode(['lignes' => $lignes->count(), 'tronque' => $tronque, 'filtres' => $filtres], JSON_THROW_ON_ERROR), 'happened_at' => now(),
        ]);

        return ['contenu' => $contenu, 'lignes' => $lignes->count(), 'tronque' => $tronque];
    }
}
```

### FILE: app/Http/Controllers/VehiculesGarde033Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\Vehicule033;
use App\Services\VehiculesGarde033;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class VehiculesGarde033Controller extends Controller
{
    private const CHAMPS = ['immatriculation', 'libelle', 'type', 'kilometrage', 'assurance_jusqu_au', 'visite_technique_jusqu_au', 'entretien_prevu_le',
        'entretien_prevu_km', 'observations'];

    public function index(Request $request, VehiculesGarde033 $vehicules): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(VehiculesGarde033::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(VehiculesGarde033::TYPES))],
            'q' => ['nullable', 'string', 'max:60']]);
        $liste = $vehicules->liste($f)->paginate(30)->withQueryString();
        $alertes = [];
        foreach ($liste as $v) {
            $alertes[$v->id] = $vehicules->alertes($v);
        }

        return view('gardiennage033.vehicules', ['vehicules' => $liste, 'alertes' => $alertes, 'filtres' => $f, 'types' => VehiculesGarde033::TYPES, 'statuts' => VehiculesGarde033::STATUTS,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);

        return view('gardiennage033.vehicule_formulaire', ['vehicule' => null, 'valeurs' => ['type' => 'patrouille', 'kilometrage' => 0], 'types' => VehiculesGarde033::TYPES]);
    }

    public function store(GestionGarde030Request $request, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $v = $vehicules->creer($request->user(), $request->only(self::CHAMPS));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'Véhicule '.$v->immatriculation.' enregistré.');
    }

    public function edit(Request $request, int $vehicule): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $v = Vehicule033::query()->findOrFail($vehicule);

        return view('gardiennage033.vehicule_formulaire', ['vehicule' => $v, 'valeurs' => $v->getAttributes(), 'types' => VehiculesGarde033::TYPES]);
    }

    public function update(GestionGarde030Request $request, int $vehicule, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $vehicules->modifier($request->user(), $vehicule, $request->only(self::CHAMPS));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'Fiche véhicule mise à jour.');
    }

    public function statut(GestionGarde030Request $request, int $vehicule, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $vehicules->changerStatut($request->user(), $vehicule, (string) $request->input('statut'));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'État du véhicule enregistré.');
    }
}
```

### FILE: app/Http/Controllers/SortiesVehicules033Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\Vehicule033;
use App\Services\SortiesVehicules033;
use App\Services\VehiculesGarde033;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class SortiesVehicules033Controller extends Controller
{
    public function index(Request $request, SortiesVehicules033 $sorties): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(SortiesVehicules033::STATUTS))], 'vehicule_id' => ['nullable', 'integer'],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);

        return view('gardiennage033.sorties', ['sorties' => $sorties->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'vehicules' => Vehicule033::query()->where('statut', 'actif')->orderBy('libelle')->get(['id', 'immatriculation', 'libelle', 'kilometrage']),
            'tousVehicules' => Vehicule033::query()->orderBy('libelle')->get(['id', 'immatriculation', 'libelle']),
            'agents' => Agent030::query()->where('statut', 'actif')->orderBy('nom')->get(['id', 'nom', 'prenom']),
            'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom']),
            'incidents' => Incident031::query()->where('statut', '!=', 'clos')->orderByDesc('survenu_le')->limit(50)->get(['id', 'type', 'survenu_le']),
            'motifs' => SortiesVehicules033::MOTIFS, 'statuts' => SortiesVehicules033::STATUTS, 'types' => VehiculesGarde033::TYPES,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(PlanificationGarde030Request $request, SortiesVehicules033 $sorties): RedirectResponse
    {
        $s = $sorties->demarrer($request->user(), $request->only(['vehicule_id', 'agent_id', 'motif', 'objet', 'depart_le', 'km_depart', 'poste_id', 'incident_id']));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Sortie n° '.$s->id.' enregistrée.');
    }

    public function terminer(PlanificationGarde030Request $request, int $sortie, SortiesVehicules033 $sorties): RedirectResponse
    {
        $sorties->terminer($request->user(), $sortie, $request->only(['km_retour', 'retour_le', 'observations']));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Retour enregistré.');
    }

    public function annuler(PlanificationGarde030Request $request, int $sortie, SortiesVehicules033 $sorties): RedirectResponse
    {
        $sorties->annuler($request->user(), $sortie, $request->input('motif_annulation'));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Sortie annulée.');
    }
}
```

### FILE: app/Http/Controllers/ExportMainCourante033Controller.php | MODE: create
```php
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
```

### FILE: routes/gardiennage033.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\ExportMainCourante033Controller as Export;
use App\Http\Controllers\SortiesVehicules033Controller as Sorties;
use App\Http\Controllers\VehiculesGarde033Controller as Vehicules;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Mêmes protections et mêmes droits fins (AccesGardiennage030) que 030 et 031.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/vehicules', [Vehicules::class, 'index'])->name('vehicules');
        Route::get('/vehicules/nouveau', [Vehicules::class, 'create'])->name('vehicules.create');
        Route::post('/vehicules', [Vehicules::class, 'store'])->name('vehicules.store');
        Route::get('/vehicules/{vehicule}/modifier', [Vehicules::class, 'edit'])->whereNumber('vehicule')->name('vehicules.edit');
        Route::put('/vehicules/{vehicule}', [Vehicules::class, 'update'])->whereNumber('vehicule')->name('vehicules.update');
        Route::post('/vehicules/{vehicule}/statut', [Vehicules::class, 'statut'])->whereNumber('vehicule')->name('vehicules.statut');

        Route::get('/sorties', [Sorties::class, 'index'])->name('sorties');
        Route::post('/sorties', [Sorties::class, 'store'])->name('sorties.store');
        Route::post('/sorties/{sortie}/terminer', [Sorties::class, 'terminer'])->whereNumber('sortie')->name('sorties.terminer');
        Route::post('/sorties/{sortie}/annuler', [Sorties::class, 'annuler'])->whereNumber('sortie')->name('sorties.annuler');

        Route::get('/incidents-export', Export::class)->middleware('throttle:10,1')->name('incidents.export');
    });
```

### FILE: app/Providers/Gardiennage030ServiceProvider.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Gardiennage (030, 031 et 033) : enregistre les routes du module sans toucher au bootstrap de l'application. */
final class Gardiennage030ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            foreach (['gardiennage030.php', 'gardiennage031.php', 'gardiennage033.php'] as $fichier) {
                if (is_file(base_path('routes/'.$fichier))) {
                    Route::middleware('web')->group(base_path('routes/'.$fichier));
                }
            }
        }
    }
}
```

### FILE: resources/views/gardiennage033/vehicules.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Véhicules')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Véhicules</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.vehicules.create') }}">Nouveau véhicule</a>@endif
            <a class="x28-bouton" href="{{ route('operations.garde.sorties') }}">Sorties</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.vehicules') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Immatriculation ou libellé"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Immatriculation</th><th>Véhicule</th><th>Type</th><th>Kilométrage</th><th>Échéances</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($vehicules as $v)
                <tr>
                    <td>{{ $v->immatriculation }}</td><td>{{ $v->libelle }}</td><td>{{ $types[$v->type] ?? $v->type }}</td>
                    <td>{{ number_format((int) $v->kilometrage, 0, ',', ' ') }} km</td>
                    <td>@forelse($alertes[$v->id] ?? [] as $a)<span class="{{ $a['niveau'] === 'expiree' ? 'x30-alerte' : 'x30-note-alerte' }}">{{ $a['libelle'] }} : {{ $a['detail'] }}</span><br>@empty — @endforelse</td>
                    <td><span class="x28-statut">{{ $statuts[$v->statut] }}</span>@if($v->en_mission) <strong>· en sortie</strong>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.vehicules.edit', $v->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.vehicules.statut', $v->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $v->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun véhicule.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $vehicules->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage033/vehicule_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $vehicule === null ? 'Nouveau véhicule' : 'Modifier le véhicule')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $vehicule === null ? 'Nouveau véhicule' : 'Modifier le véhicule' }}</h1>
    <p class="x28-note">Renseignez les échéances : un véhicule dont l’assurance ou la visite technique est échue ne peut plus sortir.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $vehicule === null ? route('operations.garde.vehicules.store') : route('operations.garde.vehicules.update', $vehicule->id) }}" class="x28-form">@csrf
        @if($vehicule !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Immatriculation<input type="text" name="immatriculation" maxlength="20" value="{{ $v('immatriculation') }}" required></label>
            <label>Libellé (ex. Pick-up patrouille 1)<input type="text" name="libelle" maxlength="100" value="{{ $v('libelle') }}" required></label>
            <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Kilométrage actuel<input type="number" name="kilometrage" min="0" max="2000000" value="{{ $v('kilometrage', 0) }}" required></label>
            <label>Assurance valable jusqu’au<input type="date" name="assurance_jusqu_au" value="{{ $v('assurance_jusqu_au') }}"></label>
            <label>Visite technique valable jusqu’au<input type="date" name="visite_technique_jusqu_au" value="{{ $v('visite_technique_jusqu_au') }}"></label>
            <label>Prochain entretien le<input type="date" name="entretien_prevu_le" value="{{ $v('entretien_prevu_le') }}"></label>
            <label>Prochain entretien à (km)<input type="number" name="entretien_prevu_km" min="0" max="2000000" value="{{ $v('entretien_prevu_km') }}"></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.vehicules') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/gardiennage033/sorties.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Sorties de véhicules')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Sorties de véhicules</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.vehicules') }}">Véhicules</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutPlanifier)
    <section class="x28-panel">
        <details @if($errors->any()) open @endif><summary><strong>Enregistrer une sortie</strong></summary>
            <form method="POST" action="{{ route('operations.garde.sorties.store') }}" class="x28-bloc">@csrf
                <label>Véhicule<select name="vehicule_id" required><option value="">—</option>@foreach($vehicules as $v)<option value="{{ $v->id }}" @selected((int) old('vehicule_id') === (int) $v->id)>{{ $v->immatriculation }} — {{ $v->libelle }} ({{ number_format((int) $v->kilometrage, 0, ',', ' ') }} km)</option>@endforeach</select></label>
                <label>Conducteur<select name="agent_id" required><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <label>Motif<select name="motif">@foreach($motifs as $k => $l)<option value="{{ $k }}" @selected(old('motif', 'patrouille') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Départ<input type="datetime-local" name="depart_le" max="{{ $maintenant }}" value="{{ old('depart_le', $maintenant) }}" required></label>
                <label>Kilométrage de départ (vide = dernier relevé)<input type="number" name="km_depart" min="0" max="2000000" value="{{ old('km_depart') }}"></label>
                <label>Poste concerné (facultatif)<select name="poste_id"><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) old('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
                <label>Incident lié (facultatif)<select name="incident_id"><option value="">—</option>@foreach($incidents as $i)<option value="{{ $i->id }}" @selected((int) old('incident_id') === (int) $i->id)>n° {{ $i->id }} — {{ \App\Services\IncidentsGarde031::TYPES[$i->type] ?? $i->type }} ({{ \Illuminate\Support\Carbon::parse($i->survenu_le)->format('d/m H:i') }})</option>@endforeach</select></label>
                <label class="x28-large">Objet de la sortie<input type="text" name="objet" minlength="3" maxlength="200" value="{{ old('objet') }}" required></label>
                <p><button type="submit" class="x28-bouton">Enregistrer la sortie</button></p>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.sorties') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Véhicule<select name="vehicule_id"><option value="">Tous</option>@foreach($tousVehicules as $v)<option value="{{ $v->id }}" @selected((int) ($filtres['vehicule_id'] ?? 0) === (int) $v->id)>{{ $v->immatriculation }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Véhicule</th><th>Conducteur</th><th>Motif et objet</th><th>Départ</th><th>Retour</th><th>Distance</th><th>État</th>@if($peutPlanifier)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($sorties as $s)
                <tr>
                    <td>{{ $s->id }}</td><td>{{ $s->immatriculation }}<br><small>{{ $s->vehicule_libelle }}</small></td><td>{{ trim(($s->agent_prenom ?? '').' '.($s->agent_nom ?? '')) ?: '—' }}</td>
                    <td>{{ $motifs[$s->motif] ?? $s->motif }}<br><small>{{ $s->objet }}@if($s->poste_nom) · {{ $s->poste_nom }}@endif</small></td>
                    <td>{{ \Illuminate\Support\Carbon::parse($s->depart_le)->format('d/m/Y H:i') }}<br><small>{{ number_format((int) $s->km_depart, 0, ',', ' ') }} km</small></td>
                    <td>@if($s->retour_le){{ \Illuminate\Support\Carbon::parse($s->retour_le)->format('d/m/Y H:i') }}<br><small>{{ number_format((int) $s->km_retour, 0, ',', ' ') }} km</small>@else — @endif</td>
                    <td>@if($s->km_retour !== null){{ number_format((int) $s->km_retour - (int) $s->km_depart, 0, ',', ' ') }} km @else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$s->statut] }}</span>@if($s->statut === 'annulee' && $s->observations)<br><small>{{ $s->observations }}</small>@endif</td>
                    @if($peutPlanifier)
                    <td class="x28-actions">
                        @if($s->statut === 'en_cours')
                        <form method="POST" action="{{ route('operations.garde.sorties.terminer', $s->id) }}" class="x28-inline">@csrf
                            <input type="number" name="km_retour" min="{{ (int) $s->km_depart }}" max="2000000" placeholder="km retour" aria-label="Kilométrage de retour" required>
                            <button type="submit">Retour</button></form>
                        <form method="POST" action="{{ route('operations.garde.sorties.annuler', $s->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_annulation" minlength="3" maxlength="300" placeholder="motif" aria-label="Motif d’annulation" required>
                            <button type="submit">Annuler</button></form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutPlanifier ? 9 : 8 }}">Aucune sortie.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $sorties->links() }}
    </section>
</main>
@endsection
```

### FILE: tests/Feature/VehiculesGarde033FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\SortieVehicule033;
use App\Models\Vehicule033;
use App\Services\AgentsGarde030;
use App\Services\ExportMainCourante033;
use App\Services\IncidentsGarde031;
use App\Services\PostesGarde030;
use App\Services\SortiesVehicules033;
use App\Services\VehiculesGarde033;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class VehiculesGarde033FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private VehiculesGarde033 $flotte;
    private SortiesVehicules033 $sorties;
    private Agent030 $agent1;
    private Agent030 $agent2;
    private PosteGarde030 $poste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('033');
        $this->flotte = app(VehiculesGarde033::class);
        $this->sorties = app(SortiesVehicules033::class);
        $this->connecter($this->direction, $this->a);
        $this->poste = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste test 033', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $agents = app(AgentsGarde030::class);
        $this->agent1 = $agents->creer($this->direction, ['matricule' => 'AG-33-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $this->agent2 = $agents->creer($this->direction, ['matricule' => 'AG-33-2', 'nom' => 'Rabe', 'prenom' => 'Paul', 'date_entree' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function vehicule(array $sur = []): Vehicule033
    {
        $this->connecter($this->direction, $this->a);

        return $this->flotte->creer($this->direction, $sur + ['immatriculation' => '1234 TAB', 'libelle' => 'Pick-up patrouille 1', 'type' => 'patrouille', 'kilometrage' => 1000,
            'assurance_jusqu_au' => now()->addMonths(6)->toDateString(), 'visite_technique_jusqu_au' => now()->addMonths(6)->toDateString()]);
    }

    private function sortie(Vehicule033 $v, ?Agent030 $agent = null, array $sur = [], $acteur = null): SortieVehicule033
    {
        $acteur ??= $this->stock;
        $this->connecter($acteur, $this->a);

        return $this->sorties->demarrer($acteur, $sur + ['vehicule_id' => $v->id, 'agent_id' => ($agent ?? $this->agent1)->id, 'motif' => 'patrouille', 'objet' => 'Ronde de nuit secteur nord']);
    }

    // ---------------------------------------------------------------- flotte

    public function test_creation_normalise_l_immatriculation_et_audite(): void
    {
        $v = $this->vehicule(['immatriculation' => ' 1234 tab ']);
        self::assertSame('1234 TAB', $v->immatriculation);
        self::assertSame('actif', $v->statut);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'vehicules_033')->where('row_id', $v->id)->where('action', 'create')->count());
    }

    public function test_validations_de_la_fiche_vehicule(): void
    {
        $this->vehicule();
        $c = fn (array $sur) => fn () => $this->flotte->creer($this->direction, $sur + ['immatriculation' => '9999 ZZ', 'libelle' => 'Test', 'type' => 'patrouille', 'kilometrage' => 0]);
        $this->refus($c(['immatriculation' => '1234 tab']), 'immatriculation', 'doublon insensible à la casse');
        $this->refus($c(['immatriculation' => '*']), 'immatriculation', 'immatriculation invalide');
        $this->refus($c(['libelle' => '']), 'libelle', 'libellé vide');
        $this->refus($c(['type' => 'tank']), 'type', 'type inconnu');
        $this->refus($c(['kilometrage' => '-5']), 'kilometrage', 'kilométrage négatif');
        $this->refus($c(['kilometrage' => '3000000']), 'kilometrage', 'kilométrage hors limites');
        $this->refus($c(['assurance_jusqu_au' => '31/12/2027']), 'assurance_jusqu_au', 'date mal formée');
        $this->refus($c(['entretien_prevu_le' => '2027-02-30']), 'entretien_prevu_le', 'date inexistante');
    }

    public function test_la_meme_immatriculation_est_possible_dans_deux_societes(): void
    {
        $this->vehicule();
        $this->connecter($this->directionB, $this->b);
        $vB = $this->flotte->creer($this->directionB, ['immatriculation' => '1234 TAB', 'libelle' => 'Autre société', 'type' => 'autre', 'kilometrage' => 0]);
        self::assertSame($this->b, (int) $vB->societe_id);
        $this->connecter($this->direction, $this->a);
        self::assertSame(1, Vehicule033::query()->count());
    }

    public function test_seule_la_direction_gere_la_flotte(): void
    {
        foreach ([$this->stock, $this->comptable] as $acteur) {
            $this->connecter($acteur, $this->a);
            try {
                $this->flotte->creer($acteur, ['immatriculation' => '5555 XX', 'libelle' => 'Intrus', 'type' => 'autre', 'kilometrage' => 0]);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame(0, DB::table('vehicules_033')->where('immatriculation', '5555 XX')->count());
    }

    public function test_alertes_d_echeance_et_d_entretien(): void
    {
        $v = $this->vehicule(['assurance_jusqu_au' => now()->subDay()->toDateString(), 'visite_technique_jusqu_au' => now()->addDays(10)->toDateString(),
            'entretien_prevu_le' => now()->addDays(90)->toDateString(), 'entretien_prevu_km' => 1500, 'kilometrage' => 1000]);
        $a = collect($this->flotte->alertes($v))->keyBy('code');
        self::assertSame('expiree', $a['assurance']['niveau']);
        self::assertSame('proche', $a['visite']['niveau']);
        self::assertArrayNotHasKey('entretien', $a->all());
        self::assertSame('proche', $a['entretien_km']['niveau']);
        $v->forceFill(['kilometrage' => 1600])->save();
        self::assertSame('expiree', collect($this->flotte->alertes($v->fresh()))->keyBy('code')['entretien_km']['niveau']);
        $v->forceFill(['statut' => 'retire'])->save();
        self::assertSame([], $this->flotte->alertes($v->fresh()));
    }

    // ---------------------------------------------------------------- sorties

    public function test_sortie_demarrage_et_droits(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v, null, ['poste_id' => $this->poste->id, 'km_depart' => 1050]);
        self::assertSame(['en_cours', 1, 1050, $this->a], [$s->statut, (int) $s->ouverte, (int) $s->km_depart, (int) $s->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'sorties_vehicule_033')->where('row_id', $s->id)->where('action', 'create')->count());
        self::assertSame(1, (int) $this->flotte->liste([])->first()->en_mission);

        $v2 = $this->vehicule(['immatriculation' => '2222 TAB', 'libelle' => 'Second']);
        foreach ([$this->comptable] as $acteur) {
            $this->connecter($acteur, $this->a);
            try {
                $this->sorties->demarrer($acteur, ['vehicule_id' => $v2->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Tentative']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_regles_de_depart(): void
    {
        $v = $this->vehicule();
        $this->sortie($v);
        $c = fn (array $sur, ?Vehicule033 $veh = null) => fn () => $this->sorties->demarrer($this->stock, $sur + ['vehicule_id' => ($veh ?? $v)->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test']);
        $this->refus($c([]), 'vehicule_id', 'véhicule déjà en sortie');

        $libre = $this->vehicule(['immatriculation' => '3333 TAB', 'libelle' => 'Libre']);
        $this->connecter($this->stock, $this->a);
        $this->refus($c(['agent_id' => $this->agent1->id], $libre), 'agent_id', 'conducteur déjà en sortie');
        $this->refus($c(['agent_id' => ''], $libre), 'agent_id', 'conducteur obligatoire');
        $this->refus($c(['agent_id' => 999999999], $libre), 'agent_id', 'conducteur inconnu');
        $this->refus($c(['motif' => 'course'], $libre), 'motif', 'motif inconnu');
        $this->refus($c(['objet' => 'ab'], $libre), 'objet', 'objet trop court');
        $this->refus($c(['km_depart' => 500], $libre), 'km_depart', 'km inférieur au relevé');
        $this->refus($c(['km_depart' => 'abc'], $libre), 'km_depart', 'km invalide');
        $this->refus($c(['depart_le' => now()->addHours(3)->format('Y-m-d H:i:s')], $libre), 'depart_le', 'départ futur');
        $this->refus($c(['depart_le' => now()->subHours(49)->format('Y-m-d H:i:s')], $libre), 'depart_le', 'départ trop ancien');
        $this->refus($c(['depart_le' => 'hier'], $libre), 'depart_le', 'date invalide');
        $this->refus($c(['poste_id' => 999999999], $libre), 'poste_id', 'poste inconnu');
        $this->refus($c(['incident_id' => 999999999], $libre), 'incident_id', 'incident inconnu');

        $agents = app(AgentsGarde030::class);
        $this->connecter($this->direction, $this->a);
        $agents->changerStatut($this->direction, $this->agent2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus($c([], $libre), 'agent_id', 'conducteur suspendu');
    }

    public function test_vehicule_inutilisable_ne_sort_pas(): void
    {
        $assureExpire = $this->vehicule(['immatriculation' => '4444 TAB', 'libelle' => 'Assurance échue', 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $visiteExpiree = $this->vehicule(['immatriculation' => '5555 TAB', 'libelle' => 'Visite échue', 'visite_technique_jusqu_au' => now()->subDays(3)->toDateString()]);
        $maintenance = $this->vehicule(['immatriculation' => '6666 TAB', 'libelle' => 'Au garage']);
        $this->flotte->changerStatut($this->direction, $maintenance->id, 'maintenance');
        $c = fn (Vehicule033 $veh) => fn () => $this->sorties->demarrer($this->stock, ['vehicule_id' => $veh->id, 'agent_id' => $this->agent1->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test']);
        $this->connecter($this->stock, $this->a);
        $this->refus($c($assureExpire), 'vehicule_id', 'assurance échue');
        $this->refus($c($visiteExpiree), 'vehicule_id', 'visite technique échue');
        $this->refus($c($maintenance), 'vehicule_id', 'en maintenance');
        self::assertSame(0, SortieVehicule033::query()->count());
    }

    public function test_la_base_interdit_deux_sorties_ouvertes(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v);
        $this->expectException(QueryException::class);
        DB::table('sorties_vehicule_033')->insert(['societe_id' => $this->a, 'vehicule_id' => $v->id, 'agent_id' => $this->agent2->id, 'motif' => 'autre', 'objet' => 'Doublon',
            'depart_le' => now()->format('Y-m-d H:i:s'), 'km_depart' => (int) $s->km_depart, 'statut' => 'en_cours', 'ouverte' => 1]);
    }

    public function test_retour_met_a_jour_le_kilometrage(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v, null, ['km_depart' => 1000, 'depart_le' => now()->subHours(3)->format('Y-m-d H:i:s')]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 900]), 'km_retour', 'retour sous le départ');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 5000]), 'km_retour', 'distance incohérente');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, []), 'km_retour', 'km obligatoire');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1100, 'retour_le' => now()->subHours(5)->format('Y-m-d H:i:s')]), 'retour_le', 'retour avant départ');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1100, 'retour_le' => now()->addHours(2)->format('Y-m-d H:i:s')]), 'retour_le', 'retour futur');

        $fin = $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1120, 'observations' => 'RAS']);
        self::assertSame(['terminee', 1120], [$fin->statut, (int) $fin->km_retour]);
        self::assertNull($fin->ouverte);
        self::assertSame(1120, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1130]), 'statut', 'déjà terminée');

        $suivante = $this->sortie($v, null, ['km_depart' => 1120]);
        self::assertSame('en_cours', $suivante->statut);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->demarrer($this->stock, ['vehicule_id' => $v->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test', 'km_depart' => 1000]), 'vehicule_id', 'déjà en sortie');
    }

    public function test_annulation_exige_un_motif_et_garde_le_kilometrage(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->annuler($this->stock, $s->id, ' '), 'motif_annulation', 'motif obligatoire');
        $a = $this->sorties->annuler($this->stock, $s->id, 'Sortie reportée');
        self::assertSame('annulee', $a->statut);
        self::assertNull($a->ouverte);
        self::assertStringContainsString('Sortie reportée', (string) $a->observations);
        self::assertSame(1000, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
        $this->refus(fn () => $this->sorties->annuler($this->stock, $s->id, 'encore'), 'statut', 'déjà annulée');
    }

    public function test_changement_d_etat_refuse_pendant_une_sortie(): void
    {
        $v = $this->vehicule();
        $this->sortie($v);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->flotte->changerStatut($this->direction, $v->id, 'maintenance'), 'statut', 'sortie en cours');
        $this->refus(fn () => $this->flotte->modifier($this->direction, $v->id, ['immatriculation' => '1234 TAB', 'libelle' => 'Pick-up patrouille 1', 'type' => 'patrouille', 'kilometrage' => 2000]), 'kilometrage', 'km pendant sortie');
    }

    public function test_isolation_entre_societes(): void
    {
        $v = $this->vehicule();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Vehicule033::query()->count());
        $agentB = app(AgentsGarde030::class)->creer($this->directionB, ['matricule' => 'AG-B', 'nom' => 'Autre', 'prenom' => 'Soc', 'date_entree' => '2025-01-01']);
        $this->refus(fn () => $this->sorties->demarrer($this->directionB, ['vehicule_id' => $v->id, 'agent_id' => $agentB->id, 'motif' => 'autre', 'objet' => 'Véhicule voisin']), 'vehicule_id', 'véhicule d’une autre société');
    }

    public function test_indicateurs_de_la_flotte(): void
    {
        $v1 = $this->vehicule();
        $this->vehicule(['immatriculation' => '7777 TAB', 'libelle' => 'Échue', 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $s = $this->sortie($v1, null, ['km_depart' => 1000, 'depart_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        $this->connecter($this->stock, $this->a);
        $i = $this->flotte->indicateurs();
        self::assertSame([2, 2, 1, 0, 1, 0], [$i['total'], $i['actifs'], $i['en_mission'], $i['maintenance'], $i['alertes'], $i['km_mois']]);
        $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1042]);
        $i = $this->flotte->indicateurs();
        self::assertSame([0, 42], [$i['en_mission'], $i['km_mois']]);
    }

    // ---------------------------------------------------------------- export de la main courante

    private function incident(array $sur = []): void
    {
        $this->connecter($this->stock, $this->a);
        app(IncidentsGarde031::class)->declarer($this->stock, $sur + ['poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'intrusion',
            'gravite' => 'mineure', 'description' => 'Portail forcé pendant la ronde.']);
    }

    public function test_export_csv_filtre_protege_les_formules_et_journalise(): void
    {
        $this->incident(['description' => '=HYPERLINK("http://exemple.invalid")'."\n".'deuxième ligne']);
        $this->incident(['type' => 'vol', 'gravite' => 'critique', 'description' => 'Vol de matériel au dépôt.', 'mesures_prises' => 'Plainte déposée.']);
        $r = $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export');
        $r->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        self::assertStringContainsString('attachment; filename="main-courante-', (string) $r->headers->get('Content-Disposition'));
        $csv = $r->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBFN°;Survenu le;Poste;Client;Type;Gravité;Statut;Agent;Description;Mesures prises;Clos le;Ticket", $csv);
        self::assertStringContainsString('"\'=HYPERLINK(""http://exemple.invalid"") / deuxième ligne"', $csv);
        self::assertStringContainsString('"Poste test 033"', $csv);
        self::assertCount(3, array_filter(explode("\r\n", $csv), static fn ($l) => $l !== ''));

        $filtre = $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?type=vol')->getContent();
        self::assertStringContainsString('Vol de matériel', $filtre);
        self::assertStringNotContainsString('HYPERLINK', $filtre);
        $evenement = DB::table('security_events')->where('event_type', 'export.main_courante')->orderByDesc('id')->first();
        self::assertSame($this->a, (int) $evenement->societe_id);
        self::assertSame($this->stock->id, (int) $evenement->user_id);
        self::assertSame(1, json_decode((string) $evenement->metadata, true)['lignes']);
    }

    public function test_export_limite_a_la_societe_active_et_refuse_les_filtres_invalides(): void
    {
        $this->incident();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents-export')->assertOk();
        $csvB = $this->http($this->directionB, $this->b)->get('/operations/garde/incidents-export')->getContent();
        self::assertStringNotContainsString('Portail forcé', $csvB);
        $this->http($this->directionB, $this->a)->get('/operations/garde/incidents-export')->assertForbidden();
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?type=ovni')->assertSessionHasErrors('type');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?du=hier')->assertSessionHasErrors('du');
    }

    public function test_export_service_borne_le_nombre_de_lignes(): void
    {
        self::assertSame(10000, ExportMainCourante033::LIGNES_MAX);
    }

    // ---------------------------------------------------------------- écrans

    public function test_ecrans_vehicules_sorties_tableau_et_main_courante(): void
    {
        $v = $this->vehicule(['assurance_jusqu_au' => now()->addDays(5)->toDateString()]);
        $this->sortie($v);
        $this->http($this->direction, $this->a)->get('/operations/garde/vehicules')->assertOk()->assertSee('1234 TAB')->assertSee('Assurance')->assertSee('Nouveau véhicule');
        $this->http($this->direction, $this->a)->get('/operations/garde/vehicules/nouveau')->assertOk();
        $this->http($this->direction, $this->a)->get("/operations/garde/vehicules/{$v->id}/modifier")->assertOk()->assertSee('1234 TAB');
        $this->http($this->stock, $this->a)->get('/operations/garde/sorties')->assertOk()->assertSee('Ronde de nuit secteur nord')->assertSee('Enregistrer une sortie');
        $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk()->assertSee('Échéances à traiter')->assertSee('Véhicules');
        $this->http($this->direction, $this->a)->get('/operations/garde/incidents')->assertOk()->assertSee('Exporter (CSV)');

        $lecteur = $this->membre('lecteur', $this->a);
        $this->http($lecteur, $this->a)->get('/operations/garde/vehicules')->assertOk()->assertDontSee('Nouveau véhicule');
        $this->http($lecteur, $this->a)->get('/operations/garde/sorties')->assertOk()->assertDontSee('Enregistrer une sortie');
        $this->http($lecteur, $this->a)->get('/operations/garde/vehicules/nouveau')->assertForbidden();
    }

    public function test_formulaires_http(): void
    {
        $this->http($this->stock, $this->a)->post('/operations/garde/vehicules', ['immatriculation' => '8888 TAB', 'libelle' => 'Intrus', 'type' => 'autre', 'kilometrage' => 0])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/garde/vehicules', ['immatriculation' => '8888 tab', 'libelle' => 'Camion', 'type' => 'remorquage', 'kilometrage' => 10])
            ->assertRedirect(route('operations.garde.vehicules'));
        $v = Vehicule033::query()->where('immatriculation', '8888 TAB')->firstOrFail();
        $this->http($this->stock, $this->a)->post('/operations/garde/sorties', ['vehicule_id' => $v->id, 'agent_id' => $this->agent1->id, 'motif' => 'remorquage', 'objet' => 'Dépannage client'])
            ->assertRedirect(route('operations.garde.sorties'));
        $s = SortieVehicule033::query()->firstOrFail();
        $this->http($this->stock, $this->a)->post("/operations/garde/sorties/{$s->id}/terminer", ['km_retour' => 5])->assertSessionHasErrors('km_retour');
        $this->http($this->stock, $this->a)->post("/operations/garde/sorties/{$s->id}/terminer", ['km_retour' => 25])->assertRedirect(route('operations.garde.sorties'));
        self::assertSame(25, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
    }
}
```

### FILE: phpunit.fortitude033.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 033 — Gardiennage : véhicules, sorties et export de la main courante">
        <file>tests/Feature/VehiculesGarde033FeatureTest.php</file>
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

### FILE: apply_edits_033.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 033 : ajoute au tableau Sentinel les boutons « Véhicules » et « Sorties » ainsi que le bloc « Véhicules »,
// et ajoute le lien « Exporter (CSV) » à la main courante. Idempotent, avec sauvegarde dans .fortitude_backups.
$tableau = __DIR__.'/resources/views/gardiennage030/tableau.blade.php';
$incidents = __DIR__.'/resources/views/gardiennage031/incidents.blade.php';
foreach ([$tableau, $incidents] as $f) {
    if (! is_file($f)) { fwrite(STDERR, "Fichier introuvable : $f (livraisons 030 et 031 requises)\n"); exit(1); }
}
$dir = __DIR__.'/.fortitude_backups/edits033_'.date('Ymd_His');
$sauve = static function () use ($dir, $tableau, $incidents): void {
    static $fait = false;
    if ($fait) { return; }
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
    copy($tableau, $dir.'/tableau.blade.php');
    copy($incidents, $dir.'/incidents.blade.php');
    $fait = true;
};
$modifie = 0;

$contenu = (string) file_get_contents($tableau);
if (! str_contains($contenu, 'operations.garde.vehicules')) {
    $ancreBouton = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.rapport') }}\">Heures prestées</a>";
    if (substr_count($contenu, $ancreBouton) !== 1) { fwrite(STDERR, "Ancre des boutons introuvable ou ambiguë : tableau non modifié.\n"); exit(1); }
    $contenu = str_replace($ancreBouton, $ancreBouton."\n            <a class=\"x28-bouton\" href=\"{{ route('operations.garde.vehicules') }}\">Véhicules</a>\n            <a class=\"x28-bouton\" href=\"{{ route('operations.garde.sorties') }}\">Sorties</a>", $contenu);
    $lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sortie = []; $insere = false;
    for ($i = 0; $i < count($lignes); $i += 2) {
        $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
        if (! $insere && str_contains($ligne, '<h2>Incidents</h2>') && $sortie !== [] && str_contains((string) end($sortie), '<section class="x28-panel">')) {
            $section = array_pop($sortie);
            $fin = $sep !== '' ? $sep : "\n";
            $sortie[] = "    @php \$f33 = app(\\App\\Services\\VehiculesGarde033::class)->indicateurs(); @endphp".$fin
                ."    <section class=\"x28-panel\">".$fin
                ."        <h2>Véhicules</h2>".$fin
                ."        <div class=\"x28-kpis\">".$fin
                ."            <div><span>Véhicules (hors retirés)</span><strong>{{ \$f33['total'] }}</strong></div>".$fin
                ."            <div><span>En sortie</span><strong>{{ \$f33['en_mission'] }}</strong></div>".$fin
                ."            <div><span>En maintenance</span><strong class=\"{{ \$f33['maintenance'] > 0 ? 'x30-note-alerte' : '' }}\">{{ \$f33['maintenance'] }}</strong></div>".$fin
                ."            <div><span>Échéances à traiter</span><strong class=\"{{ \$f33['alertes'] > 0 ? 'x30-alerte' : '' }}\">{{ \$f33['alertes'] }}</strong><small><a href=\"{{ route('operations.garde.vehicules') }}\">assurance, visite technique, entretien</a></small></div>".$fin
                ."            <div><span>Kilomètres ce mois</span><strong>{{ number_format(\$f33['km_mois'], 0, ',', ' ') }} km</strong></div>".$fin
                ."        </div>".$fin
                ."    </section>".$fin;
            $sortie[] = $section;
            $insere = true;
        }
        $sortie[] = $ligne.$sep;
    }
    if (! $insere) { fwrite(STDERR, "Ancre du bloc Incidents introuvable : tableau non modifié.\n"); exit(1); }
    $sauve();
    file_put_contents($tableau, implode('', $sortie));
    $modifie++;
}

$contenu = (string) file_get_contents($incidents);
if (! str_contains($contenu, 'operations.garde.incidents.export')) {
    $ancre = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.index') }}\">Gardiennage</a></p></div>";
    if (substr_count($contenu, $ancre) !== 1) { fwrite(STDERR, "Ancre de la main courante introuvable ou ambiguë : fichier non modifié.\n"); exit(1); }
    $lien = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.incidents.export', request()->except('page')) }}\">Exporter (CSV)</a> ";
    $sauve();
    file_put_contents($incidents, str_replace($ancre, $lien.$ancre, $contenu));
    $modifie++;
}
echo $modifie === 0 ? "Écrans déjà à jour.\n" : "Écrans mis à jour ($modifie fichier(s)). Sauvegarde : $dir\n";
```
