# Livraison 031 — Gardiennage (Sentinel) : rondes, incidents et tableau de bord

Installation : voir GUIDE_031_GARDIENNAGE_RONDES_INCIDENTS.md.
1. `php apply_patch.php livraison_031_gardiennage_rondes_incidents.md`
2. `php artisan migrate`

### FILE: database/migrations/2026_11_18_031000_create_rondes_incidents_031.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage (Sentinel) — rondes et incidents : rondes à points de contrôle (fréquence attendue), exécutions saisies avec leurs contrôles,
 * main courante des incidents (avec lien éventuel vers un ticket d'intervention).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('rondes_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->string('nom', 150);
            $t->text('consignes')->nullable();
            $t->unsignedSmallInteger('frequence_min')->nullable();
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'poste_id', 'nom'], 'uq_031_ronde_nom');
            $t->index(['societe_id', 'actif'], 'ix_031_ronde_actif');
            $t->foreign('societe_id', 'fk_031_ronde_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_031_ronde_poste')->references('id')->on('postes_garde_030');
            $t->foreign('created_by', 'fk_031_ronde_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE rondes_031 ADD CONSTRAINT chk_031_ronde CHECK (frequence_min IS NULL OR frequence_min BETWEEN 15 AND 720)');

        Schema::create('points_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('ronde_id');
            $t->unsignedSmallInteger('ordre');
            $t->string('libelle', 150);
            $t->string('repere', 80)->nullable();
            $t->boolean('actif')->default(true);
            $t->timestamps();
            $t->unique(['ronde_id', 'libelle'], 'uq_031_point_libelle');
            $t->unique(['ronde_id', 'repere'], 'uq_031_point_repere');
            $t->index(['ronde_id', 'ordre'], 'ix_031_point_ordre');
            $t->foreign('societe_id', 'fk_031_point_societe')->references('id')->on('societes');
            $t->foreign('ronde_id', 'fk_031_point_ronde')->references('id')->on('rondes_031');
        });

        Schema::create('executions_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('ronde_id');
            $t->unsignedBigInteger('vacation_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->dateTime('debut');
            $t->dateTime('fin');
            $t->enum('statut', ['complete', 'incomplete']);
            $t->unsignedSmallInteger('nb_points');
            $t->unsignedSmallInteger('nb_ok');
            $t->unsignedSmallInteger('nb_anomalies');
            $t->unsignedSmallInteger('nb_non_visites');
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'debut'], 'ix_031_exec_periode');
            $t->index(['ronde_id', 'debut'], 'ix_031_exec_ronde');
            $t->index('vacation_id', 'ix_031_exec_vacation');
            $t->foreign('societe_id', 'fk_031_exec_societe')->references('id')->on('societes');
            $t->foreign('ronde_id', 'fk_031_exec_ronde')->references('id')->on('rondes_031');
            $t->foreign('vacation_id', 'fk_031_exec_vacation')->references('id')->on('vacations_030');
            $t->foreign('agent_id', 'fk_031_exec_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_031_exec_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE executions_ronde_031 ADD CONSTRAINT chk_031_exec CHECK (fin >= debut AND TIMESTAMPDIFF(MINUTE, debut, fin) <= 480 AND nb_ok + nb_anomalies + nb_non_visites = nb_points)');

        Schema::create('controles_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('execution_id');
            $t->unsignedBigInteger('point_id');
            $t->dateTime('heure')->nullable();
            $t->enum('resultat', ['ok', 'anomalie', 'non_visite']);
            $t->string('note', 300)->nullable();
            $t->unique(['execution_id', 'point_id'], 'uq_031_controle');
            $t->foreign('societe_id', 'fk_031_ctl_societe')->references('id')->on('societes');
            $t->foreign('execution_id', 'fk_031_ctl_exec')->references('id')->on('executions_ronde_031');
            $t->foreign('point_id', 'fk_031_ctl_point')->references('id')->on('points_ronde_031');
        });

        Schema::create('incidents_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->unsignedBigInteger('vacation_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('execution_id')->nullable();
            $t->dateTime('survenu_le');
            $t->enum('type', ['intrusion', 'alarme', 'incendie', 'agression', 'degradation', 'vol', 'malaise', 'autre']);
            $t->enum('gravite', ['mineure', 'majeure', 'critique']);
            $t->text('description');
            $t->text('mesures_prises')->nullable();
            $t->enum('statut', ['ouvert', 'suivi', 'clos'])->default('ouvert');
            $t->dateTime('clos_le')->nullable();
            $t->unsignedBigInteger('ticket_id')->nullable();
            $t->unsignedInteger('declare_par')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'survenu_le'], 'ix_031_inc_statut');
            $t->index(['poste_id', 'survenu_le'], 'ix_031_inc_poste');
            $t->unique('ticket_id', 'uq_031_inc_ticket');
            $t->foreign('societe_id', 'fk_031_inc_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_031_inc_poste')->references('id')->on('postes_garde_030');
            $t->foreign('vacation_id', 'fk_031_inc_vacation')->references('id')->on('vacations_030');
            $t->foreign('agent_id', 'fk_031_inc_agent')->references('id')->on('agents_030');
            $t->foreign('execution_id', 'fk_031_inc_exec')->references('id')->on('executions_ronde_031');
            $t->foreign('ticket_id', 'fk_031_inc_ticket')->references('id')->on('tickets_services');
            $t->foreign('declare_par', 'fk_031_inc_declare_par')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE incidents_031 ADD CONSTRAINT chk_031_incident CHECK ((statut = 'clos' AND clos_le IS NOT NULL) OR (statut <> 'clos' AND clos_le IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents_031');
        Schema::dropIfExists('controles_ronde_031');
        Schema::dropIfExists('executions_ronde_031');
        Schema::dropIfExists('points_ronde_031');
        Schema::dropIfExists('rondes_031');
    }
};
```

### FILE: app/Models/Ronde031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Ronde (parcours à points de contrôle) d'un poste de garde. Isolé par société (scope global). */
final class Ronde031 extends Model
{
    use AppartientASociete;

    protected $table = 'rondes_031';
    protected $fillable = ['poste_id', 'nom', 'consignes', 'frequence_min', 'actif', 'created_by'];
}
```

### FILE: app/Models/PointRonde031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Point de contrôle d'une ronde. Isolé par société (scope global). */
final class PointRonde031 extends Model
{
    use AppartientASociete;

    protected $table = 'points_ronde_031';
    protected $fillable = ['ronde_id', 'ordre', 'libelle', 'repere', 'actif'];
}
```

### FILE: app/Models/ExecutionRonde031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Exécution d'une ronde avec ses compteurs. Isolé par société (scope global). */
final class ExecutionRonde031 extends Model
{
    use AppartientASociete;

    protected $table = 'executions_ronde_031';
    protected $fillable = ['ronde_id', 'vacation_id', 'agent_id', 'debut', 'fin', 'statut', 'nb_points', 'nb_ok', 'nb_anomalies', 'nb_non_visites', 'observations', 'created_by'];
}
```

### FILE: app/Models/Incident031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Incident de la main courante. Isolé par société (scope global). */
final class Incident031 extends Model
{
    use AppartientASociete;

    protected $table = 'incidents_031';
    protected $fillable = ['poste_id', 'vacation_id', 'agent_id', 'execution_id', 'survenu_le', 'type', 'gravite', 'description', 'mesures_prises', 'statut', 'clos_le', 'ticket_id', 'declare_par'];
}
```

### FILE: app/Support/CalculRondes031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/** Calculs purs des rondes et des incidents (aucun accès base). */
final class CalculRondes031
{
    /** Nombre de rondes attendues pendant une présence : une par période complète de la fréquence (aucune si la ronde est ponctuelle). */
    public static function attendues(int $minutesPresence, ?int $frequenceMin): int
    {
        return $frequenceMin === null || $frequenceMin <= 0 || $minutesPresence <= 0 ? 0 : intdiv($minutesPresence, $frequenceMin);
    }

    /** Taux de réalisation en % (plafonné à 100), ou null quand rien n'était attendu. */
    public static function taux(int $realisees, int $attendues): ?float
    {
        return $attendues <= 0 ? null : min(100.0, round($realisees * 100 / $attendues, 1));
    }

    /** « complete » si tous les points ont été contrôlés (conformes ou en anomalie), « incomplete » dès qu'un point n'a pas été visité. */
    public static function statutExecution(int $nbPoints, int $nbNonVisites): string
    {
        return $nbPoints > 0 && $nbNonVisites === 0 ? 'complete' : 'incomplete';
    }

    /** Priorité du ticket de suivi d'un incident. */
    public static function prioriteTicket(string $gravite): string
    {
        return ['critique' => 'urgente', 'majeure' => 'haute'][$gravite] ?? 'normale';
    }
}
```

### FILE: app/Services/RondesGarde031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\CalculRondes031 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rondes : parcours à points de contrôle, fréquence attendue, exécutions saisies avec leurs contrôles, taux de réalisation.
 * Gérer les rondes : direction. Saisir une ronde réalisée : direction et stock. Une ronde saisie doit se situer pendant la présence
 * pointée de l'agent (vacation en cours ou terminée du même poste) : on ne peut pas déclarer une ronde faite par un agent absent.
 */
final class RondesGarde031
{
    public const RESULTATS = ['ok' => 'Conforme', 'anomalie' => 'Anomalie', 'non_visite' => 'Non visité'];
    public const MAX_POINTS = 50;
    public const DUREE_MAX_MIN = 480;
    public const ANCIENNETE_MAX_JOURS = 45;

    // ------------------------------------------------------------------ lecture

    /** @param array{poste_id?: mixed, actif?: mixed} $f */
    public function liste(array $f): Builder
    {
        $t = 'rondes_031';
        $q = Ronde031::query()->join('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->select($t.'.*', 'p.nom as poste_nom', 'c.nom as client_nom',
                DB::raw("(SELECT COUNT(*) FROM points_ronde_031 x WHERE x.ronde_id = $t.id AND x.actif = 1) AS nb_points"),
                DB::raw("(SELECT MAX(e.debut) FROM executions_ronde_031 e WHERE e.ronde_id = $t.id) AS derniere_execution"));
        if (! empty($f['poste_id'])) {
            $q->where($t.'.poste_id', (int) $f['poste_id']);
        }
        if (($f['actif'] ?? '') !== '' && ($f['actif'] ?? null) !== null) {
            $q->where($t.'.actif', (int) $f['actif']);
        }
        return $q->orderBy('p.nom')->orderBy($t.'.nom');
    }

    /** @return list<object> */
    public function points(int $rondeId, bool $actifsSeulement = true): array
    {
        $q = DB::table('points_ronde_031')->where('societe_id', SocieteActive::id(Auth::user()))->where('ronde_id', $rondeId)->orderBy('ordre')->orderBy('id');
        if ($actifsSeulement) {
            $q->where('actif', 1);
        }
        return $q->get(['id', 'ordre', 'libelle', 'repere', 'actif'])->all();
    }

    /** Points actifs d'une ronde, une ligne « libellé | repère » par point (zone de saisie du formulaire). */
    public function pointsTexte(int $rondeId): string
    {
        return implode("\n", array_map(static fn ($p): string => $p->libelle.($p->repere !== null ? ' | '.$p->repere : ''), $this->points($rondeId)));
    }

    // ------------------------------------------------------------------ gestion des rondes

    /** @param array<string, mixed> $d poste_id, nom, consignes?, frequence_min?, points (une ligne « libellé | repère » par point) */
    public function creer(User $acteur, array $d): Ronde031
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, null);
        $points = $this->parserPoints((string) ($d['points'] ?? ''));
        return DB::transaction(function () use ($acteur, $societe, $v, $points): Ronde031 {
            $r = Ronde031::query()->create($v + ['actif' => 1, 'created_by' => $acteur->id]);
            $r->refresh();
            $this->synchroniserPoints($societe, (int) $r->id, $points);
            $this->auditer($societe, 'rondes_031', (int) $r->id, 'create', null, $r->getAttributes() + ['points' => count($points)]);
            return $r;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Ronde031
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): Ronde031 {
            $r = Ronde031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (($d['poste_id'] ?? $r->poste_id) !== null && (int) ($d['poste_id'] ?? $r->poste_id) !== (int) $r->poste_id) {
                throw ValidationException::withMessages(['poste_id' => 'Le poste d’une ronde ne se modifie pas : créez une autre ronde.']);
            }
            $v = $this->normaliser($d + ['poste_id' => $r->poste_id], $r);
            $points = $this->parserPoints((string) ($d['points'] ?? ''));
            $avant = $r->getAttributes();
            $r->fill($v);
            if ($r->isDirty()) {
                $r->save();
            }
            $changePoints = $this->synchroniserPoints($societe, (int) $r->id, $points);
            if ($r->wasChanged() || $changePoints) {
                $this->auditer($societe, 'rondes_031', (int) $r->id, 'update', $avant, $r->getAttributes() + ['points' => count($points)]);
            }
            return $r;
        });
    }

    public function basculer(User $acteur, int $id, bool $actif): void
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id, $actif): void {
            $r = Ronde031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $r->actif === $actif) {
                return;
            }
            $avant = $r->getAttributes();
            $r->forceFill(['actif' => $actif ? 1 : 0])->save();
            $this->auditer($societe, 'rondes_031', (int) $r->id, 'update', $avant, $r->getAttributes());
        });
    }

    // ------------------------------------------------------------------ saisie d'une ronde réalisée

    /**
     * @param array<string, mixed> $d vacation_id?, agent_id?, debut, fin, observations?, controles : [point_id => {resultat, note?, heure?}]
     */
    public function saisir(User $acteur, int $rondeId, array $d): ExecutionRonde031
    {
        $this->exiger($acteur, 'planifier');
        $societe = SocieteActive::id($acteur);
        Ronde031::query()->findOrFail($rondeId); // 404 d'abord : une ronde d'une autre société n'existe pas
        $debut = $this->dateHeure((string) ($d['debut'] ?? ''), 'debut');
        $fin = $this->dateHeure((string) ($d['fin'] ?? ''), 'fin');
        $maintenant = CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s');
        if ($fin < $debut) {
            throw ValidationException::withMessages(['fin' => 'La fin ne peut pas précéder le début.']);
        }
        if ($fin > $maintenant) {
            throw ValidationException::withMessages(['fin' => 'Une ronde ne peut pas se terminer dans le futur.']);
        }
        if ($debut < CarbonImmutable::now()->subDays(self::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['debut' => 'Une ronde de plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se saisit plus.']);
        }
        if ((int) round((CarbonImmutable::parse($fin)->getTimestamp() - CarbonImmutable::parse($debut)->getTimestamp()) / 60) > self::DUREE_MAX_MIN) {
            throw ValidationException::withMessages(['fin' => 'Une ronde dure au plus '.(self::DUREE_MAX_MIN / 60).' heures.']);
        }
        $observations = $this->texte($d['observations'] ?? null, 300, 'observations');
        $vacationId = ($d['vacation_id'] ?? null) === null || $d['vacation_id'] === '' ? null : (int) $d['vacation_id'];
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];

        return DB::transaction(function () use ($acteur, $societe, $rondeId, $debut, $fin, $maintenant, $observations, $vacationId, $agentId, $d): ExecutionRonde031 {
            $ronde = Ronde031::query()->whereKey($rondeId)->lockForUpdate()->firstOrFail();
            if (! $ronde->actif) {
                throw ValidationException::withMessages(['ronde' => 'Cette ronde est désactivée.']);
            }
            if ($vacationId !== null) {
                $v = Vacation030::query()->whereKey($vacationId)->lockForUpdate()->first();
                if ($v === null) {
                    throw ValidationException::withMessages(['vacation_id' => 'Vacation introuvable dans cette société.']);
                }
                if ((int) $v->poste_id !== (int) $ronde->poste_id) {
                    throw ValidationException::withMessages(['vacation_id' => 'Cette vacation concerne un autre poste que celui de la ronde.']);
                }
                if (! in_array($v->statut, ['en_cours', 'terminee'], true) || $v->arrivee_le === null) {
                    throw ValidationException::withMessages(['vacation_id' => 'La vacation doit être en cours ou terminée (arrivée de l’agent pointée).']);
                }
                $finPresence = $v->depart_le === null ? $maintenant : (string) $v->depart_le;
                if ($debut < (string) $v->arrivee_le || $fin > $finPresence) {
                    throw ValidationException::withMessages(['debut' => 'La ronde doit se situer pendant la présence de l’agent (arrivée '.substr((string) $v->arrivee_le, 0, 16).($v->depart_le === null ? ', encore en poste' : ', départ '.substr((string) $v->depart_le, 0, 16)).').']);
                }
                $agentId = $v->agent_id === null ? null : (int) $v->agent_id;
            } elseif ($agentId !== null) {
                $a = Agent030::query()->find($agentId);
                if ($a === null || $a->statut !== 'actif') {
                    throw ValidationException::withMessages(['agent_id' => 'Agent introuvable ou inactif.']);
                }
            }
            $doublon = DB::table('executions_ronde_031')->where('societe_id', $societe)->where('ronde_id', $ronde->id)
                ->where('debut', '<', $fin)->where('fin', '>', $debut);
            $vacationId === null ? $doublon->whereNull('vacation_id') : $doublon->where('vacation_id', $vacationId);
            $agentId === null ? $doublon->whereNull('agent_id') : $doublon->where('agent_id', $agentId);
            if ($doublon->exists()) {
                throw ValidationException::withMessages(['debut' => 'Une exécution de cette ronde est déjà enregistrée sur cette plage.']);
            }

            $points = $this->points((int) $ronde->id);
            if ($points === []) {
                throw ValidationException::withMessages(['ronde' => 'Cette ronde n’a aucun point de contrôle actif.']);
            }
            $soumis = (array) ($d['controles'] ?? []);
            $actifs = array_map(static fn ($p): int => (int) $p->id, $points);
            foreach (array_keys($soumis) as $cle) {
                if (! in_array((int) $cle, $actifs, true)) {
                    throw ValidationException::withMessages(['controles.'.$cle => 'Ce point n’appartient pas à cette ronde.']);
                }
            }
            $compte = ['ok' => 0, 'anomalie' => 0, 'non_visite' => 0];
            $lignes = [];
            foreach ($points as $p) {
                $l = (array) ($soumis[$p->id] ?? []);
                $resultat = (string) ($l['resultat'] ?? '') === '' ? 'non_visite' : (string) $l['resultat'];
                if (! array_key_exists($resultat, self::RESULTATS)) {
                    throw ValidationException::withMessages(['controles.'.$p->id.'.resultat' => 'Résultat inconnu.']);
                }
                $note = $this->texte($l['note'] ?? null, 300, 'controles.'.$p->id.'.note');
                if ($resultat === 'anomalie' && ($note === null || mb_strlen($note) < 3)) {
                    throw ValidationException::withMessages(['controles.'.$p->id.'.note' => 'Décrivez l’anomalie constatée (3 caractères au moins).']);
                }
                $heure = null;
                if (($l['heure'] ?? '') !== '') {
                    $heure = $this->dateHeure((string) $l['heure'], 'controles.'.$p->id.'.heure');
                    if ($heure < $debut || $heure > $fin) {
                        throw ValidationException::withMessages(['controles.'.$p->id.'.heure' => 'L’heure du contrôle doit se situer pendant la ronde.']);
                    }
                }
                $compte[$resultat]++;
                $lignes[] = ['societe_id' => $societe, 'point_id' => (int) $p->id, 'heure' => $heure, 'resultat' => $resultat, 'note' => $note];
            }
            $e = ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'vacation_id' => $vacationId, 'agent_id' => $agentId, 'debut' => $debut, 'fin' => $fin,
                'statut' => Calcul::statutExecution(count($points), $compte['non_visite']), 'nb_points' => count($points), 'nb_ok' => $compte['ok'],
                'nb_anomalies' => $compte['anomalie'], 'nb_non_visites' => $compte['non_visite'], 'observations' => $observations, 'created_by' => $acteur->id]);
            $e->refresh();
            DB::table('controles_ronde_031')->insert(array_map(static fn (array $l): array => $l + ['execution_id' => (int) $e->id], $lignes));
            $this->auditer($societe, 'executions_ronde_031', (int) $e->id, 'create', null, $e->getAttributes());
            return $e;
        });
    }

    // ------------------------------------------------------------------ historique et taux

    /** @param array{poste_id?: mixed, ronde_id?: mixed, statut?: ?string, du?: ?string, au?: ?string, anomalies?: mixed} $f */
    public function executions(array $f): Builder
    {
        $t = 'executions_ronde_031';
        $q = ExecutionRonde031::query()->join('rondes_031 as r', 'r.id', '=', $t.'.ronde_id')->join('postes_garde_030 as p', 'p.id', '=', 'r.poste_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')
            ->select($t.'.*', 'r.nom as ronde_nom', 'p.nom as poste_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom');
        if (! empty($f['poste_id'])) {
            $q->where('r.poste_id', (int) $f['poste_id']);
        }
        if (! empty($f['ronde_id'])) {
            $q->where($t.'.ronde_id', (int) $f['ronde_id']);
        }
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.debut', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.debut', '<=', $f['au'].' 23:59:59');
        }
        if (! empty($f['anomalies'])) {
            $q->where($t.'.nb_anomalies', '>', 0);
        }
        return $q->orderByDesc($t.'.debut')->orderByDesc($t.'.id');
    }

    /** @return array{execution: object, controles: list<object>, incidents: list<object>} */
    public function detail(int $executionId): array
    {
        $societe = SocieteActive::id(Auth::user());
        $e = $this->executions([])->where('executions_ronde_031.id', $executionId)->firstOrFail();
        $controles = DB::table('controles_ronde_031 as c')->join('points_ronde_031 as p', 'p.id', '=', 'c.point_id')
            ->where('c.societe_id', $societe)->where('c.execution_id', $executionId)->orderBy('p.ordre')->orderBy('p.id')
            ->get(['p.libelle', 'p.repere', 'c.resultat', 'c.note', 'c.heure'])->all();
        $incidents = DB::table('incidents_031')->where('societe_id', $societe)->where('execution_id', $executionId)->orderBy('id')->get(['id', 'type', 'gravite', 'statut', 'survenu_le'])->all();
        return ['execution' => $e, 'controles' => $controles, 'incidents' => $incidents];
    }

    /**
     * Taux de réalisation des rondes d'un mois : pour chaque ronde active à fréquence, une ronde est attendue par période complète de présence
     * pointée sur le poste (vacations terminées du mois) ; sont comptées les exécutions COMPLÈTES rattachées à ces vacations.
     *
     * @return array{mois: string, lignes: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function tauxRealisation(string $mois, ?int $posteId = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages(['mois' => 'Mois invalide (AAAA-MM).']);
        }
        $debut = CarbonImmutable::parse($mois.'-01')->startOfMonth();
        $vq = Vacation030::query()->where('statut', 'terminee')->whereNotNull('arrivee_le')->whereNotNull('depart_le')
            ->whereBetween('debut', [$debut->format('Y-m-d H:i:s'), $debut->endOfMonth()->format('Y-m-d H:i:s')]);
        $rq = Ronde031::query()->join('postes_garde_030 as p', 'p.id', '=', 'rondes_031.poste_id')->select('rondes_031.*', 'p.nom as poste_nom')->orderBy('p.nom')->orderBy('rondes_031.nom');
        if ($posteId !== null) {
            $vq->where('poste_id', $posteId);
            $rq->where('rondes_031.poste_id', $posteId);
        }
        $vacations = $vq->get(['id', 'poste_id', 'arrivee_le', 'depart_le']);
        $parPoste = [];
        foreach ($vacations as $v) {
            $parPoste[(int) $v->poste_id][] = (int) $v->id;
        }
        $minutes = [];
        foreach ($vacations as $v) {
            $minutes[(int) $v->id] = (int) round((CarbonImmutable::parse((string) $v->depart_le)->getTimestamp() - CarbonImmutable::parse((string) $v->arrivee_le)->getTimestamp()) / 60);
        }
        $executions = $vacations->isEmpty() ? collect() : ExecutionRonde031::query()->whereIn('vacation_id', array_keys($minutes))->get(['ronde_id', 'vacation_id', 'statut', 'nb_anomalies']);
        $lignes = [];
        $total = ['attendues' => 0, 'completes' => 0, 'incompletes' => 0, 'anomalies' => 0];
        foreach ($rq->get() as $r) {
            $idsVacations = $parPoste[(int) $r->poste_id] ?? [];
            $attendues = 0;
            if ($r->actif && $r->frequence_min !== null) {
                foreach ($idsVacations as $vid) {
                    $attendues += Calcul::attendues($minutes[$vid], (int) $r->frequence_min);
                }
            }
            $faites = $executions->where('ronde_id', $r->id);
            $completes = $faites->where('statut', 'complete')->count();
            $incompletes = $faites->where('statut', 'incomplete')->count();
            if ($attendues === 0 && $faites->isEmpty()) {
                continue;
            }
            $anomalies = (int) $faites->sum('nb_anomalies');
            $lignes[] = ['ronde' => $r->nom, 'poste' => $r->poste_nom, 'frequence_min' => $r->frequence_min, 'actif' => (bool) $r->actif, 'attendues' => $attendues,
                'completes' => $completes, 'incompletes' => $incompletes, 'anomalies' => $anomalies, 'taux' => Calcul::taux($completes, $attendues)];
            $total['attendues'] += $attendues;
            $total['completes'] += $completes;
            $total['incompletes'] += $incompletes;
            $total['anomalies'] += $anomalies;
        }
        return ['mois' => $mois, 'lignes' => $lignes, 'total' => $total + ['taux' => Calcul::taux(min($total['completes'], $total['attendues']), $total['attendues'])]];
    }

    // ------------------------------------------------------------------ interne

    private function exiger(User $acteur, string $droit): void
    {
        $ok = $droit === 'gerer' ? AccesGardiennage030::gerer($acteur) : AccesGardiennage030::planifier($acteur);
        abort_unless($ok && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, ?Ronde031 $existante): array
    {
        $poste = PosteGarde030::query()->find((int) ($d['poste_id'] ?? 0));
        if ($poste === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 150) {
            throw ValidationException::withMessages(['nom' => 'Nom de la ronde obligatoire (150 caractères maximum).']);
        }
        $doublon = Ronde031::query()->where('poste_id', $poste->id)->where('nom', $nom);
        if ($existante !== null) {
            $doublon->whereKeyNot($existante->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['nom' => 'Ce poste a déjà une ronde portant ce nom.']);
        }
        $freq = ($d['frequence_min'] ?? null) === null || $d['frequence_min'] === '' ? null : (int) $d['frequence_min'];
        if ($freq !== null && ($freq < 15 || $freq > 720)) {
            throw ValidationException::withMessages(['frequence_min' => 'Fréquence entre 15 et 720 minutes (vide pour une ronde ponctuelle).']);
        }
        $consignes = trim((string) ($d['consignes'] ?? ''));
        if (mb_strlen($consignes) > 5000) {
            throw ValidationException::withMessages(['consignes' => '5000 caractères maximum.']);
        }
        return ['poste_id' => (int) $poste->id, 'nom' => $nom, 'consignes' => $consignes === '' ? null : $consignes, 'frequence_min' => $freq];
    }

    /** @return list<array{libelle: string, repere: ?string}> */
    private function parserPoints(string $texte): array
    {
        $points = [];
        $libelles = [];
        $reperes = [];
        foreach (preg_split('/\R/u', $texte) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '') {
                continue;
            }
            [$libelle, $repere] = array_map('trim', array_pad(explode('|', $ligne, 2), 2, ''));
            if ($libelle === '' || mb_strlen($libelle) > 150 || mb_strlen($repere) > 80) {
                throw ValidationException::withMessages(['points' => 'Chaque point : un libellé (150 caractères) et, facultativement, un repère (80 caractères) après « | ».']);
            }
            if (isset($libelles[mb_strtolower($libelle)])) {
                throw ValidationException::withMessages(['points' => 'Point en double : '.$libelle.'.']);
            }
            $libelles[mb_strtolower($libelle)] = true;
            if ($repere !== '') {
                if (isset($reperes[mb_strtolower($repere)])) {
                    throw ValidationException::withMessages(['points' => 'Repère en double : '.$repere.'.']);
                }
                $reperes[mb_strtolower($repere)] = true;
            }
            $points[] = ['libelle' => $libelle, 'repere' => $repere === '' ? null : $repere];
        }
        if ($points === [] || count($points) > self::MAX_POINTS) {
            throw ValidationException::withMessages(['points' => 'Une ronde compte de 1 à '.self::MAX_POINTS.' points (un par ligne).']);
        }
        return $points;
    }

    /**
     * Aligne les points sur la liste donnée : correspondance par libellé ; un point retiré qui a déjà des contrôles est désactivé (l'historique
     * reste lisible), sinon supprimé ; un point retiré puis rajouté est réactivé. @param list<array{libelle: string, repere: ?string}> $points
     */
    private function synchroniserPoints(int $societe, int $rondeId, array $points): bool
    {
        $existants = DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->lockForUpdate()->get()
            ->keyBy(static fn ($p): string => mb_strtolower((string) $p->libelle));
        $avant = $existants->map(static fn ($p): array => [$p->libelle, $p->repere, (int) $p->ordre, (int) $p->actif])->all();
        DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->update(['repere' => null]); // évite les collisions d'unicité lors d'un échange de repères
        $gardes = [];
        foreach ($points as $i => $p) {
            $cle = mb_strtolower($p['libelle']);
            $gardes[$cle] = true;
            if (isset($existants[$cle])) {
                DB::table('points_ronde_031')->where('id', $existants[$cle]->id)->update(['libelle' => $p['libelle'], 'repere' => $p['repere'], 'ordre' => $i + 1, 'actif' => 1, 'updated_at' => now()]);
            } else {
                DB::table('points_ronde_031')->insert(['societe_id' => $societe, 'ronde_id' => $rondeId, 'ordre' => $i + 1, 'libelle' => $p['libelle'], 'repere' => $p['repere'],
                    'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ($existants as $cle => $p) {
            if (isset($gardes[$cle])) {
                continue;
            }
            if (DB::table('controles_ronde_031')->where('point_id', $p->id)->exists()) {
                DB::table('points_ronde_031')->where('id', $p->id)->update(['actif' => 0, 'updated_at' => now()]);
            } else {
                DB::table('points_ronde_031')->where('id', $p->id)->delete();
            }
        }
        $apres = DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->orderBy('id')->get()
            ->keyBy(static fn ($p): string => mb_strtolower((string) $p->libelle))->map(static fn ($p): array => [$p->libelle, $p->repere, (int) $p->ordre, (int) $p->actif])->all();
        return $avant !== $apres;
    }

    private function dateHeure(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($valeur));
            if ($d !== false && $d->format($format) === trim($valeur)) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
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
    private function auditer(int $societe, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/IncidentsGarde031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\SuiviOperations;
use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\AccesOperations;
use App\Support\CalculRondes031;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Main courante des incidents de gardiennage. Déclarer, compléter et suivre : direction et stock ; clore un incident majeur ou critique : direction.
 * Un incident peut ouvrir un ticket d'intervention (priorité selon la gravité), une seule fois. Aucune donnée de santé ni d'identité dans les textes.
 */
final class IncidentsGarde031
{
    public const TYPES = ['intrusion' => 'Intrusion', 'alarme' => 'Déclenchement d’alarme', 'incendie' => 'Incendie', 'agression' => 'Agression', 'degradation' => 'Dégradation',
        'vol' => 'Vol', 'malaise' => 'Malaise / secours', 'autre' => 'Autre'];
    public const GRAVITES = ['mineure' => 'Mineure', 'majeure' => 'Majeure', 'critique' => 'Critique'];
    public const STATUTS = ['ouvert' => 'Ouvert', 'suivi' => 'En suivi', 'clos' => 'Clos'];
    public const ANCIENNETE_MAX_JOURS = 60;
    public const TOLERANCE_VACATION_HEURES = 2;

    /** @param array{statut?: ?string, gravite?: ?string, type?: ?string, poste_id?: mixed, du?: ?string, au?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'incidents_031';
        $q = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')->leftJoin('tickets_services as tk', 'tk.id', '=', $t.'.ticket_id')
            ->select($t.'.*', 'p.nom as poste_nom', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'tk.reference as ticket_reference');
        foreach (['statut', 'gravite', 'type'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($t.'.'.$champ, $f[$champ]);
            }
        }
        if (! empty($f['poste_id'])) {
            $q->where($t.'.poste_id', (int) $f['poste_id']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.survenu_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.survenu_le', '<=', $f['au'].' 23:59:59');
        }
        return $q->orderByRaw("($t.statut = 'clos') ASC")->orderByRaw("FIELD($t.gravite, 'critique', 'majeure', 'mineure')")->orderByDesc($t.'.survenu_le')->orderByDesc($t.'.id');
    }

    public function detail(int $id): object
    {
        return $this->liste([])->where('incidents_031.id', $id)->firstOrFail();
    }

    /** @param array<string, mixed> $d poste_id, survenu_le, type, gravite, description, mesures_prises?, vacation_id?, agent_id?, execution_id? */
    public function declarer(User $acteur, array $d): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = PosteGarde030::query()->find((int) ($d['poste_id'] ?? 0));
        if ($poste === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        $survenu = $this->dateHeure((string) ($d['survenu_le'] ?? ''), 'survenu_le');
        if ($survenu > CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['survenu_le' => 'Un incident ne peut pas survenir dans le futur.']);
        }
        if ($survenu < CarbonImmutable::now()->subDays(self::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['survenu_le' => 'Un incident de plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se déclare plus.']);
        }
        $type = (string) ($d['type'] ?? '');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type d’incident inconnu.']);
        }
        $gravite = (string) ($d['gravite'] ?? '');
        if (! array_key_exists($gravite, self::GRAVITES)) {
            throw ValidationException::withMessages(['gravite' => 'Gravité inconnue.']);
        }
        $description = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($description) < 5 || mb_strlen($description) > 2000) {
            throw ValidationException::withMessages(['description' => 'Description obligatoire (5 à 2000 caractères).']);
        }
        $mesures = $this->texte($d['mesures_prises'] ?? null, 2000, 'mesures_prises');
        $vacationId = ($d['vacation_id'] ?? null) === null || $d['vacation_id'] === '' ? null : (int) $d['vacation_id'];
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];
        $executionId = ($d['execution_id'] ?? null) === null || $d['execution_id'] === '' ? null : (int) $d['execution_id'];
        if ($vacationId !== null) {
            $v = Vacation030::query()->find($vacationId);
            if ($v === null || (int) $v->poste_id !== (int) $poste->id) {
                throw ValidationException::withMessages(['vacation_id' => 'Vacation introuvable ou rattachée à un autre poste.']);
            }
            $marge = self::TOLERANCE_VACATION_HEURES;
            $debut = CarbonImmutable::parse((string) $v->debut)->subHours($marge)->format('Y-m-d H:i:s');
            $fin = CarbonImmutable::parse((string) ($v->depart_le ?? $v->fin))->addHours($marge)->format('Y-m-d H:i:s');
            if ($survenu < $debut || $survenu > $fin) {
                throw ValidationException::withMessages(['survenu_le' => 'L’incident doit se situer pendant la vacation (à '.$marge.' h près).']);
            }
            $agentId = $v->agent_id === null ? $agentId : (int) $v->agent_id;
        }
        if ($agentId !== null && Agent030::query()->find($agentId) === null) {
            throw ValidationException::withMessages(['agent_id' => 'Agent introuvable dans cette société.']);
        }
        if ($executionId !== null) {
            $e = ExecutionRonde031::query()->join('rondes_031 as r', 'r.id', '=', 'executions_ronde_031.ronde_id')->where('executions_ronde_031.id', $executionId)->first(['r.poste_id']);
            if ($e === null || (int) $e->poste_id !== (int) $poste->id) {
                throw ValidationException::withMessages(['execution_id' => 'Ronde introuvable ou rattachée à un autre poste.']);
            }
        }
        return DB::transaction(function () use ($acteur, $societe, $poste, $survenu, $type, $gravite, $description, $mesures, $vacationId, $agentId, $executionId): Incident031 {
            $i = Incident031::query()->create(['poste_id' => $poste->id, 'vacation_id' => $vacationId, 'agent_id' => $agentId, 'execution_id' => $executionId, 'survenu_le' => $survenu,
                'type' => $type, 'gravite' => $gravite, 'description' => $description, 'mesures_prises' => $mesures, 'statut' => 'ouvert', 'declare_par' => $acteur->id]);
            $i->refresh();
            $this->auditer($societe, (int) $i->id, 'create', null, $i->getAttributes());
            return $i;
        });
    }

    /** Ajoute une mesure à l'historique de l'incident (horodatée, jamais écrasée). */
    public function ajouterMesure(User $acteur, int $id, string $texte): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $texte = trim($texte);
        if (mb_strlen($texte) < 3 || mb_strlen($texte) > 1000) {
            throw ValidationException::withMessages(['mesure' => 'Mesure obligatoire (3 à 1000 caractères).']);
        }
        return DB::transaction(function () use ($acteur, $societe, $id, $texte): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->statut === 'clos') {
                throw ValidationException::withMessages(['statut' => 'Un incident clos ne reçoit plus de mesure : rouvrez-le d’abord.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['mesures_prises' => $this->annoter($i->mesures_prises, $texte, $acteur)])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut, ?string $mesure = null): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        return DB::transaction(function () use ($acteur, $societe, $id, $statut, $mesure): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’incident est déjà dans cet état.']);
            }
            if (($statut === 'clos' || $i->statut === 'clos') && $i->gravite !== 'mineure') {
                abort_unless(AccesGardiennage030::gerer($acteur), 403); // clore ou rouvrir un incident majeur ou critique : direction
            }
            $mesures = $i->mesures_prises;
            if ($mesure !== null && trim($mesure) !== '') {
                if (mb_strlen(trim($mesure)) < 3 || mb_strlen(trim($mesure)) > 1000) {
                    throw ValidationException::withMessages(['mesure' => 'Mesure : 3 à 1000 caractères.']);
                }
                $mesures = $this->annoter($mesures, trim($mesure), $acteur);
            }
            if ($statut === 'clos' && ($mesures === null || mb_strlen(trim((string) $mesures)) < 3)) {
                throw ValidationException::withMessages(['mesure' => 'Indiquez les mesures prises avant de clore l’incident.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['statut' => $statut, 'mesures_prises' => $mesures, 'clos_le' => $statut === 'clos' ? now()->format('Y-m-d H:i:s') : null])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    /** Ouvre un ticket d'intervention pour cet incident (une seule fois) ; l'incident passe « en suivi ». */
    public function ouvrirTicket(User $acteur, int $id): Incident031
    {
        $this->exiger($acteur);
        abort_unless(AccesOperations::ecrire($acteur), 403);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($acteur, $societe, $id): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->ticket_id !== null) {
                throw ValidationException::withMessages(['ticket' => 'Un ticket est déjà ouvert pour cet incident.']);
            }
            if ($i->statut === 'clos') {
                throw ValidationException::withMessages(['ticket' => 'Un incident clos n’ouvre plus de ticket : rouvrez-le d’abord.']);
            }
            $poste = PosteGarde030::query()->findOrFail($i->poste_id);
            $reference = 'INC-'.$i->id;
            if (DB::table('tickets_services')->where('societe_id', $societe)->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['ticket' => 'La référence '.$reference.' est déjà utilisée par un autre ticket.']);
            }
            $ticket = app(SuiviOperations::class)->creerTicket([
                'client_id' => (int) $poste->client_id, 'site_client_id' => $poste->site_client_id === null ? null : (int) $poste->site_client_id,
                'contrat_id' => $poste->contrat_id === null ? null : (int) $poste->contrat_id, 'reference' => $reference, 'type' => 'autre',
                'priorite' => CalculRondes031::prioriteTicket((string) $i->gravite),
                'objet' => mb_substr('Incident gardiennage — '.self::TYPES[$i->type].' — '.$poste->nom, 0, 200),
                'description' => mb_substr('Incident du '.substr((string) $i->survenu_le, 0, 16).' (gravité '.$i->gravite.').'."\n".$i->description, 0, 5000),
                'date_demande' => now()->toDateString(),
            ]);
            $avant = $i->getAttributes();
            $i->forceFill(['ticket_id' => $ticket->id, 'statut' => $i->statut === 'ouvert' ? 'suivi' : $i->statut])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function annoter(?string $existant, string $texte, User $acteur): string
    {
        $ligne = '['.now()->format('Y-m-d H:i').' '.mb_substr((string) (DB::table('users')->where('id', $acteur->id)->value('nom') ?? 'Utilisateur'), 0, 40).'] '.$texte;
        return mb_substr($existant === null || trim($existant) === '' ? $ligne : $existant."\n".$ligne, 0, 20000);
    }

    private function dateHeure(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($valeur));
            if ($d !== false && $d->format($format) === trim($valeur)) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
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
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'incidents_031', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Services/IndicateursSentinel031.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Incident031;
use Carbon\CarbonImmutable;

/** Tableau de bord Sentinel : présence (vacations), rondes (mois en cours) et incidents. Lecture seule, société active. */
final class IndicateursSentinel031
{
    /** @return array<string, mixed> */
    public function lire(): array
    {
        $maintenant = CarbonImmutable::now();
        $mois = $maintenant->format('Y-m');
        $debutMois = $maintenant->startOfMonth()->format('Y-m-d H:i:s');
        $depuis90 = $maintenant->subDays(90)->startOfDay()->format('Y-m-d H:i:s');
        $rondes = app(RondesGarde031::class)->tauxRealisation($mois);
        $ouverts = Incident031::query()->where('statut', '!=', 'clos')->selectRaw('gravite, COUNT(*) AS n')->groupBy('gravite')->pluck('n', 'gravite');
        $delai = Incident031::query()->where('statut', 'clos')->where('clos_le', '>=', $depuis90)
            ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, survenu_le, clos_le)) AS m')->value('m');
        $critiques = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', 'incidents_031.poste_id')->where('incidents_031.statut', '!=', 'clos')
            ->where('incidents_031.gravite', 'critique')->orderBy('incidents_031.survenu_le')->limit(5)
            ->get(['incidents_031.id', 'incidents_031.type', 'incidents_031.survenu_le', 'incidents_031.statut', 'p.nom as poste_nom']);
        $parPoste = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', 'incidents_031.poste_id')->where('incidents_031.survenu_le', '>=', $depuis90)
            ->groupBy('incidents_031.poste_id', 'p.nom')->selectRaw('p.nom AS poste, COUNT(*) AS n')->orderByDesc('n')->orderBy('p.nom')->limit(5)->get();
        return [
            'presence' => app(RapportGarde030::class)->indicateurs(),
            'rondes' => ['mois' => $mois, 'taux' => $rondes['total']['taux'], 'attendues' => $rondes['total']['attendues'], 'completes' => $rondes['total']['completes'],
                'incompletes' => $rondes['total']['incompletes'], 'anomalies' => $rondes['total']['anomalies']],
            'incidents' => [
                'ouverts' => (int) $ouverts->sum(), 'critiques' => (int) ($ouverts['critique'] ?? 0), 'majeurs' => (int) ($ouverts['majeure'] ?? 0), 'mineurs' => (int) ($ouverts['mineure'] ?? 0),
                'du_mois' => Incident031::query()->where('survenu_le', '>=', $debutMois)->count(),
                'delai_cloture_h' => $delai === null ? null : round(((float) $delai) / 60, 1),
                'critiques_ouverts' => $critiques->all(), 'par_poste' => $parPoste->map(static fn ($r): array => ['poste' => $r->poste, 'incidents' => (int) $r->n])->all(),
            ],
        ];
    }
}
```

### FILE: app/Http/Controllers/RondesGarde031Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\Vacation030;
use App\Services\RondesGarde031;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class RondesGarde031Controller extends Controller
{
    private const CHAMPS = ['poste_id', 'nom', 'consignes', 'frequence_min', 'points'];

    public function index(Request $request, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['poste_id' => ['nullable', 'integer'], 'actif' => ['nullable', 'in:0,1'], 'mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $mois = $f['mois'] ?? now()->format('Y-m');
        return view('gardiennage031.rondes', ['rondes' => $rondes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'mois' => $mois,
            'taux' => $rondes->tauxRealisation($mois, isset($f['poste_id']) ? (int) $f['poste_id'] : null), 'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']),
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage031.ronde_formulaire', ['ronde' => null, 'valeurs' => ['frequence_min' => 120], 'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function store(GestionGarde030Request $request, RondesGarde031 $rondes): RedirectResponse
    {
        $r = $rondes->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.rondes')->with('succes', 'Ronde « '.$r->nom.' » enregistrée.');
    }

    public function edit(Request $request, int $ronde, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $r = Ronde031::query()->findOrFail($ronde);
        return view('gardiennage031.ronde_formulaire', ['ronde' => $r, 'valeurs' => $r->getAttributes() + ['points' => $rondes->pointsTexte($ronde)],
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function update(GestionGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $rondes->modifier($request->user(), $ronde, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.rondes')->with('succes', 'Ronde mise à jour.');
    }

    public function basculer(GestionGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $rondes->basculer($request->user(), $ronde, $request->boolean('actif'));
        return redirect()->route('operations.garde.rondes')->with('succes', $request->boolean('actif') ? 'Ronde réactivée.' : 'Ronde désactivée.');
    }

    public function saisie(Request $request, int $ronde, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::planifier($request->user()), 403);
        $r = Ronde031::query()->findOrFail($ronde);
        $vacations = Vacation030::query()->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')->where('vacations_030.poste_id', $r->poste_id)
            ->whereIn('vacations_030.statut', ['en_cours', 'terminee'])->whereNotNull('vacations_030.arrivee_le')
            ->where('vacations_030.debut', '>=', now()->subDays(RondesGarde031::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s'))->orderByDesc('vacations_030.debut')->limit(60)
            ->get(['vacations_030.id', 'vacations_030.debut', 'vacations_030.fin', 'vacations_030.arrivee_le', 'vacations_030.depart_le', 'a.nom as agent_nom', 'a.prenom as agent_prenom']);
        return view('gardiennage031.ronde_saisie', ['ronde' => $r, 'points' => $rondes->points($ronde), 'vacations' => $vacations, 'resultats' => RondesGarde031::RESULTATS,
            'agents' => Agent030::query()->where('statut', 'actif')->orderBy('nom')->get(['id', 'nom', 'prenom']), 'maintenant' => now()->format('Y-m-d\TH:i'),
            'avant' => now()->subMinutes(30)->format('Y-m-d\TH:i')]);
    }

    public function executer(PlanificationGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $e = $rondes->saisir($request->user(), $ronde, $request->all());
        return redirect()->route('operations.garde.executions.show', $e->id)->with('succes', $e->statut === 'complete' ? 'Ronde enregistrée : tous les points ont été contrôlés.' : 'Ronde enregistrée comme incomplète : '.$e->nb_non_visites.' point(s) non visité(s).');
    }

    public function historique(Request $request, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['poste_id' => ['nullable', 'integer'], 'ronde_id' => ['nullable', 'integer'], 'statut' => ['nullable', Rule::in(['complete', 'incomplete'])],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d'], 'anomalies' => ['nullable', 'in:1']]);
        return view('gardiennage031.executions', ['executions' => $rondes->executions($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']), 'rondes' => Ronde031::query()->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function execution(Request $request, int $execution, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        return view('gardiennage031.execution', $rondes->detail($execution) + ['resultats' => RondesGarde031::RESULTATS, 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }
}
```

### FILE: app/Http/Controllers/IncidentsGarde031Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Services\IncidentsGarde031;
use App\Support\AccesGardiennage030;
use App\Support\AccesOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class IncidentsGarde031Controller extends Controller
{
    private const CHAMPS = ['poste_id', 'survenu_le', 'type', 'gravite', 'description', 'mesures_prises', 'vacation_id', 'agent_id', 'execution_id'];

    public function index(Request $request, IncidentsGarde031 $incidents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(IncidentsGarde031::STATUTS))], 'gravite' => ['nullable', Rule::in(array_keys(IncidentsGarde031::GRAVITES))],
            'type' => ['nullable', Rule::in(array_keys(IncidentsGarde031::TYPES))], 'poste_id' => ['nullable', 'integer'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);
        return view('gardiennage031.incidents', ['incidents' => $incidents->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']), 'agents' => Agent030::query()->orderBy('nom')->get(['id', 'nom', 'prenom']),
            'types' => IncidentsGarde031::TYPES, 'gravites' => IncidentsGarde031::GRAVITES, 'statuts' => IncidentsGarde031::STATUTS,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(PlanificationGarde030Request $request, IncidentsGarde031 $incidents): RedirectResponse
    {
        $i = $incidents->declarer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.incidents.show', $i->id)->with('succes', 'Incident enregistré dans la main courante.');
    }

    public function show(Request $request, int $incident, IncidentsGarde031 $incidents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $i = $incidents->detail($incident);
        return view('gardiennage031.incident', ['i' => $i, 'types' => IncidentsGarde031::TYPES, 'gravites' => IncidentsGarde031::GRAVITES, 'statuts' => IncidentsGarde031::STATUTS,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'peutClore' => $i->gravite === 'mineure' ? AccesGardiennage030::planifier($request->user()) : AccesGardiennage030::gerer($request->user()),
            'peutOuvrirTicket' => AccesGardiennage030::planifier($request->user()) && AccesOperations::ecrire($request->user())]);
    }

    public function statut(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $incidents->changerStatut($request->user(), $incident, (string) $request->input('statut'), $request->input('mesure'));
        return redirect()->route('operations.garde.incidents.show', $incident)->with('succes', 'Statut de l’incident enregistré.');
    }

    public function mesure(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $incidents->ajouterMesure($request->user(), $incident, (string) $request->input('mesure'));
        return redirect()->route('operations.garde.incidents.show', $incident)->with('succes', 'Mesure ajoutée.');
    }

    public function ticket(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $i = $incidents->ouvrirTicket($request->user(), $incident);
        return redirect()->route('operations.garde.incidents.show', $i->id)->with('succes', 'Ticket d’intervention ouvert pour cet incident.');
    }
}
```

### FILE: app/Http/Controllers/TableauGarde030Controller.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AgentsGarde030;
use App\Services\IndicateursSentinel031;
use App\Services\RapportGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class TableauGarde030Controller extends Controller
{
    public function index(Request $request, IndicateursSentinel031 $indicateurs, AgentsGarde030 $agents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        return view('gardiennage030.tableau', ['t' => $indicateurs->lire(), 'habilitations' => $agents->habilitationsProches()->limit(15)->get(), 'aujourdhui' => now()->toDateString(),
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

### FILE: app/Providers/Gardiennage030ServiceProvider.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Gardiennage (030 et 031) : enregistre les routes du module sans toucher au bootstrap de l'application. */
final class Gardiennage030ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            foreach (['gardiennage030.php', 'gardiennage031.php'] as $fichier) {
                if (is_file(base_path('routes/'.$fichier))) {
                    Route::middleware('web')->group(base_path('routes/'.$fichier));
                }
            }
        }
    }
}
```

### FILE: routes/gardiennage031.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\IncidentsGarde031Controller as Incidents;
use App\Http\Controllers\RondesGarde031Controller as Rondes;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Mêmes protections et mêmes droits fins (AccesGardiennage030) que la 030.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/rondes', [Rondes::class, 'index'])->name('rondes');
        Route::get('/rondes/nouvelle', [Rondes::class, 'create'])->name('rondes.create');
        Route::post('/rondes', [Rondes::class, 'store'])->name('rondes.store');
        Route::get('/rondes/{ronde}/modifier', [Rondes::class, 'edit'])->whereNumber('ronde')->name('rondes.edit');
        Route::put('/rondes/{ronde}', [Rondes::class, 'update'])->whereNumber('ronde')->name('rondes.update');
        Route::post('/rondes/{ronde}/bascule', [Rondes::class, 'basculer'])->whereNumber('ronde')->name('rondes.bascule');
        Route::get('/rondes/{ronde}/saisir', [Rondes::class, 'saisie'])->whereNumber('ronde')->name('rondes.saisie');
        Route::post('/rondes/{ronde}/executions', [Rondes::class, 'executer'])->whereNumber('ronde')->name('rondes.executer');
        Route::get('/executions', [Rondes::class, 'historique'])->name('executions');
        Route::get('/executions/{execution}', [Rondes::class, 'execution'])->whereNumber('execution')->name('executions.show');

        Route::get('/incidents', [Incidents::class, 'index'])->name('incidents');
        Route::post('/incidents', [Incidents::class, 'store'])->name('incidents.store');
        Route::get('/incidents/{incident}', [Incidents::class, 'show'])->whereNumber('incident')->name('incidents.show');
        Route::post('/incidents/{incident}/statut', [Incidents::class, 'statut'])->whereNumber('incident')->name('incidents.statut');
        Route::post('/incidents/{incident}/mesure', [Incidents::class, 'mesure'])->whereNumber('incident')->name('incidents.mesure');
        Route::post('/incidents/{incident}/ticket', [Incidents::class, 'ticket'])->whereNumber('incident')->name('incidents.ticket');
    });
```

### FILE: resources/views/gardiennage031/rondes.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Rondes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
@php $classeTaux = fn ($v) => $v === null ? '' : ($v < 70 ? 'x31-taux-bas' : ($v < 90 ? 'x31-taux-moyen' : 'x31-taux-bon')); @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Rondes</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.rondes.create') }}">Nouvelle ronde</a>@endif
            <a class="x28-bouton" href="{{ route('operations.garde.executions') }}">Historique des rondes</a> <a class="x28-bouton" href="{{ route('operations.garde.incidents') }}">Incidents</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="x28-panel">
        <h2>Taux de réalisation — {{ $mois }}</h2>
        <p class="x28-note">Une ronde est attendue par période complète de sa fréquence pendant la présence pointée des agents (vacations terminées du mois). Sont comptées les rondes <strong>complètes</strong> rattachées à ces vacations.</p>
        <form method="GET" action="{{ route('operations.garde.rondes') }}" class="x28-filtres">
            <label>Mois<input type="month" name="mois" value="{{ $mois }}"></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ronde</th><th>Poste</th><th>Fréquence</th><th>Attendues</th><th>Complètes</th><th>Incomplètes</th><th>Anomalies</th><th>Taux</th></tr></thead>
            <tbody>
            @forelse($taux['lignes'] as $l)
                <tr><td>{{ $l['ronde'] }}@if(! $l['actif']) <small>(désactivée)</small>@endif</td><td>{{ $l['poste'] }}</td><td>{{ $l['frequence_min'] ? $l['frequence_min'].' min' : 'ponctuelle' }}</td>
                    <td>{{ $l['attendues'] }}</td><td>{{ $l['completes'] }}</td><td>{{ $l['incompletes'] }}</td><td>{{ $l['anomalies'] }}</td>
                    <td class="x31-taux {{ $classeTaux($l['taux']) }}">{{ $l['taux'] === null ? '—' : number_format($l['taux'], 1, ',', ' ').' %' }}</td></tr>
            @empty
                <tr><td colspan="8">Aucune ronde attendue ou réalisée ce mois-ci.</td></tr>
            @endforelse
            </tbody>
            @if(count($taux['lignes']) > 0)
            <tfoot><tr><th colspan="3">Total</th><th>{{ $taux['total']['attendues'] }}</th><th>{{ $taux['total']['completes'] }}</th><th>{{ $taux['total']['incompletes'] }}</th><th>{{ $taux['total']['anomalies'] }}</th>
                <th class="x31-taux {{ $classeTaux($taux['total']['taux']) }}">{{ $taux['total']['taux'] === null ? '—' : number_format($taux['total']['taux'], 1, ',', ' ').' %' }}</th></tr></tfoot>
            @endif
        </table></div>
    </section>

    <section class="x28-panel">
        <h2>Rondes définies</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ronde</th><th>Poste</th><th>Fréquence</th><th>Points</th><th>Dernière exécution</th><th>État</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($rondes as $r)
                <tr><td>{{ $r->nom }}</td><td>{{ $r->poste_nom }}<br><small>{{ $r->client_nom }}</small></td><td>{{ $r->frequence_min ? $r->frequence_min.' min' : 'ponctuelle' }}</td><td>{{ $r->nb_points }}</td>
                    <td>{{ $r->derniere_execution ? substr((string) $r->derniere_execution, 0, 16) : '—' }}</td><td>{{ $r->actif ? 'Active' : 'Désactivée' }}</td>
                    <td class="x28-actions">
                        @if($peutPlanifier && $r->actif)<a href="{{ route('operations.garde.rondes.saisie', $r->id) }}">Saisir une ronde</a>@endif
                        @if($peutGerer)<a href="{{ route('operations.garde.rondes.edit', $r->id) }}">Modifier</a>
                            <form method="POST" action="{{ route('operations.garde.rondes.bascule', $r->id) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $r->actif ? 0 : 1 }}"><button type="submit">{{ $r->actif ? 'Désactiver' : 'Réactiver' }}</button></form>@endif
                    </td></tr>
            @empty
                <tr><td colspan="7">Aucune ronde définie.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $rondes->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/ronde_formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $ronde === null ? 'Nouvelle ronde' : 'Modifier la ronde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $ronde === null ? 'Nouvelle ronde' : 'Modifier la ronde' }}</h1>
    <p class="x28-note">Un point par ligne, au format « libellé | repère » (le repère — code d’étiquette, QR ou NFC — est facultatif). Un point retiré qui a déjà été contrôlé est désactivé et reste lisible dans l’historique.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $ronde === null ? route('operations.garde.rondes.store') : route('operations.garde.rondes.update', $ronde->id) }}" class="x28-form">@csrf
        @if($ronde !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            @if($ronde === null)
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) $v('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            @else
                <input type="hidden" name="poste_id" value="{{ $ronde->poste_id }}">
                <p class="x28-large">Poste : <strong>{{ $postes->firstWhere('id', $ronde->poste_id)?->nom }}</strong> (ne se modifie pas)</p>
            @endif
            <label>Nom de la ronde<input type="text" name="nom" maxlength="150" value="{{ $v('nom') }}" required></label>
            <label>Fréquence attendue (minutes, vide si ponctuelle)<input type="number" name="frequence_min" min="15" max="720" value="{{ $v('frequence_min') }}"></label>
            <label class="x28-large">Consignes<textarea name="consignes" rows="3" maxlength="5000">{{ $v('consignes') }}</textarea></label>
            <label class="x28-large">Points de contrôle<textarea name="points" rows="10" required placeholder="Portail principal | PT-01&#10;Parking visiteurs | PT-02&#10;Local technique">{{ $v('points') }}</textarea></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.rondes') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/ronde_saisie.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Saisir une ronde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <h1>Saisir une ronde — {{ $ronde->nom }}</h1>
    <p class="x28-note">La ronde doit se situer pendant la présence pointée de l’agent (vacation en cours ou terminée du même poste). Un point non renseigné est compté « non visité » et rend la ronde incomplète.
        @if($ronde->consignes)<br><strong>Consignes :</strong> {{ $ronde->consignes }}@endif</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.garde.rondes.executer', $ronde->id) }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Vacation (agent en poste)<select name="vacation_id"><option value="">Sans vacation (agent à préciser)</option>
                @foreach($vacations as $v)<option value="{{ $v->id }}" @selected((int) old('vacation_id') === (int) $v->id)>{{ substr((string) $v->debut, 0, 16) }} — {{ $v->agent_prenom }} {{ $v->agent_nom }} ({{ $v->depart_le ? 'terminée' : 'en cours' }})</option>@endforeach</select></label>
            <label>Agent (si pas de vacation)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
            <label>Début de la ronde<input type="datetime-local" name="debut" max="{{ $maintenant }}" value="{{ old('debut', $avant) }}" required></label>
            <label>Fin de la ronde<input type="datetime-local" name="fin" max="{{ $maintenant }}" value="{{ old('fin', $maintenant) }}" required></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="300" value="{{ old('observations') }}"></label>
        </section>
        <section class="x28-panel">
            <h2>Points de contrôle</h2>
            <div class="x28-scroll"><table class="x28-table">
                <thead><tr><th>Point</th><th>Résultat</th><th>Note (obligatoire en cas d’anomalie)</th><th>Heure</th></tr></thead>
                <tbody>
                @foreach($points as $p)
                    <tr><td>{{ $p->ordre }}. {{ $p->libelle }}@if($p->repere) <small>({{ $p->repere }})</small>@endif</td>
                        <td><select name="controles[{{ $p->id }}][resultat]" aria-label="Résultat pour {{ $p->libelle }}">@foreach($resultats as $k => $l)<option value="{{ $k }}" @selected(old('controles.'.$p->id.'.resultat', 'ok') === $k)>{{ $l }}</option>@endforeach</select></td>
                        <td><input type="text" name="controles[{{ $p->id }}][note]" maxlength="300" value="{{ old('controles.'.$p->id.'.note') }}" aria-label="Note pour {{ $p->libelle }}"></td>
                        <td><input type="datetime-local" name="controles[{{ $p->id }}][heure]" value="{{ old('controles.'.$p->id.'.heure') }}" aria-label="Heure du contrôle de {{ $p->libelle }}"></td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer la ronde</button> <a href="{{ route('operations.garde.rondes') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/executions.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Historique des rondes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Historique des rondes</h1><a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a></div>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.executions') }}" class="x28-filtres">
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <label>Ronde<select name="ronde_id"><option value="">Toutes</option>@foreach($rondes as $r)<option value="{{ $r->id }}" @selected((int) ($filtres['ronde_id'] ?? 0) === (int) $r->id)>{{ $r->nom }}</option>@endforeach</select></label>
            <label>État<select name="statut"><option value="">Tous</option><option value="complete" @selected(($filtres['statut'] ?? '') === 'complete')>Complètes</option><option value="incomplete" @selected(($filtres['statut'] ?? '') === 'incomplete')>Incomplètes</option></select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <label class="x28-case"><input type="checkbox" name="anomalies" value="1" @checked(($filtres['anomalies'] ?? '') === '1')> Avec anomalie</label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Début</th><th>Ronde</th><th>Agent</th><th>État</th><th>Conformes</th><th>Anomalies</th><th>Non visités</th></tr></thead>
            <tbody>
            @forelse($executions as $e)
                <tr><td><a href="{{ route('operations.garde.executions.show', $e->id) }}">{{ substr((string) $e->debut, 0, 16) }}</a></td><td>{{ $e->ronde_nom }}<br><small>{{ $e->poste_nom }}</small></td>
                    <td>{{ $e->agent_nom ? $e->agent_prenom.' '.$e->agent_nom : '—' }}</td><td><span class="x28-statut x31-{{ $e->statut }}">{{ $e->statut === 'complete' ? 'Complète' : 'Incomplète' }}</span></td>
                    <td>{{ $e->nb_ok }}</td><td class="{{ $e->nb_anomalies > 0 ? 'x30-alerte' : '' }}">{{ $e->nb_anomalies }}</td><td>{{ $e->nb_non_visites }}</td></tr>
            @empty
                <tr><td colspan="7">Aucune ronde pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $executions->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/execution.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Ronde réalisée')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>{{ $execution->ronde_nom }} — {{ substr((string) $execution->debut, 0, 16) }}</h1>
        <span class="x28-statut x31-{{ $execution->statut }}">{{ $execution->statut === 'complete' ? 'Complète' : 'Incomplète' }}</span></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    <section class="x28-panel">
        <dl class="x28-dl">
            <dt>Poste</dt><dd>{{ $execution->poste_nom }}</dd>
            <dt>Agent</dt><dd>{{ $execution->agent_nom ? $execution->agent_prenom.' '.$execution->agent_nom : '—' }}</dd>
            <dt>Plage</dt><dd>{{ substr((string) $execution->debut, 0, 16) }} → {{ substr((string) $execution->fin, 0, 16) }}</dd>
            <dt>Résultat</dt><dd>{{ $execution->nb_ok }} conforme(s), {{ $execution->nb_anomalies }} anomalie(s), {{ $execution->nb_non_visites }} non visité(s) sur {{ $execution->nb_points }} point(s)</dd>
            <dt>Observations</dt><dd>{{ $execution->observations ?? '—' }}</dd>
        </dl>
    </section>
    <section class="x28-panel">
        <h2>Contrôles</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Point</th><th>Résultat</th><th>Note</th><th>Heure</th></tr></thead>
            <tbody>
            @foreach($controles as $c)
                <tr><td>{{ $c->libelle }}@if($c->repere) <small>({{ $c->repere }})</small>@endif</td><td><span class="x28-statut x31-res-{{ $c->resultat }}">{{ $resultats[$c->resultat] }}</span></td>
                    <td>{{ $c->note ?? '—' }}</td><td>{{ $c->heure ? substr((string) $c->heure, 11, 5) : '—' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @if($execution->nb_anomalies > 0 || count($incidents) > 0)
    <section class="x28-panel">
        <h2>Incidents liés</h2>
        @forelse($incidents as $i)<p><a href="{{ route('operations.garde.incidents.show', $i->id) }}">Incident n°{{ $i->id }}</a> — {{ $i->type }}, gravité {{ $i->gravite }} ({{ $i->statut }})</p>
        @empty<p>Aucun incident n’a été déclaré pour cette ronde.</p>@endforelse
        @if($peutPlanifier)<a class="x28-bouton" href="{{ route('operations.garde.incidents', ['execution' => $execution->id]) }}">Déclarer un incident</a>@endif
    </section>
    @endif
    <p><a href="{{ route('operations.garde.executions') }}">Retour à l’historique</a></p>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/incidents.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Incidents')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Main courante — incidents</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    <p class="x28-note">Décrivez les faits de façon factuelle. Ne saisissez ni donnée de santé, ni identité de tiers, ni mot de passe ou code d’accès.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutPlanifier)
    <section class="x28-panel">
        <details @if(request()->has('execution') || $errors->any()) open @endif><summary><strong>Déclarer un incident</strong></summary>
            <form method="POST" action="{{ route('operations.garde.incidents.store') }}" class="x28-bloc">@csrf
                @if(request()->integer('execution'))<input type="hidden" name="execution_id" value="{{ request()->integer('execution') }}">@endif
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) old('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
                <label>Survenu le<input type="datetime-local" name="survenu_le" max="{{ $maintenant }}" value="{{ old('survenu_le', $maintenant) }}" required></label>
                <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Gravité<select name="gravite">@foreach($gravites as $k => $l)<option value="{{ $k }}" @selected(old('gravite', 'mineure') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Agent concerné (facultatif)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <label class="x28-large">Description des faits<textarea name="description" rows="4" minlength="5" maxlength="2000" required>{{ old('description') }}</textarea></label>
                <label class="x28-large">Mesures prises (facultatif)<textarea name="mesures_prises" rows="2" maxlength="2000">{{ old('mesures_prises') }}</textarea></label>
                <button type="submit">Enregistrer l’incident</button>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.incidents') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Gravité<select name="gravite"><option value="">Toutes</option>@foreach($gravites as $k => $l)<option value="{{ $k }}" @selected(($filtres['gravite'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Survenu le</th><th>Poste</th><th>Type</th><th>Gravité</th><th>État</th><th>Ticket</th></tr></thead>
            <tbody>
            @forelse($incidents as $i)
                <tr><td><a href="{{ route('operations.garde.incidents.show', $i->id) }}">{{ substr((string) $i->survenu_le, 0, 16) }}</a></td><td>{{ $i->poste_nom }}<br><small>{{ $i->client_nom }}</small></td><td>{{ $types[$i->type] }}</td>
                    <td><span class="x28-statut x31-grav-{{ $i->gravite }}">{{ $gravites[$i->gravite] }}</span></td><td>{{ $statuts[$i->statut] }}</td><td>{{ $i->ticket_reference ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="6">Aucun incident pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $incidents->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/gardiennage031/incident.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Incident')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Incident n°{{ $i->id }} — {{ $types[$i->type] }}</h1>
        <span class="x28-statut x31-grav-{{ $i->gravite }}">{{ $gravites[$i->gravite] }}</span></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <dl class="x28-dl">
            <dt>Poste</dt><dd>{{ $i->poste_nom }} — {{ $i->client_nom }}</dd>
            <dt>Survenu le</dt><dd>{{ substr((string) $i->survenu_le, 0, 16) }}</dd>
            <dt>Agent</dt><dd>{{ $i->agent_nom ? $i->agent_prenom.' '.$i->agent_nom : '—' }}</dd>
            <dt>État</dt><dd>{{ $statuts[$i->statut] }}@if($i->clos_le) (clos le {{ substr((string) $i->clos_le, 0, 16) }})@endif</dd>
            <dt>Ticket</dt><dd>@if($i->ticket_id)<a href="{{ route('operations.tickets.show', $i->ticket_id) }}">{{ $i->ticket_reference }}</a>@else Aucun @endif</dd>
            @if($i->execution_id)<dt>Ronde</dt><dd><a href="{{ route('operations.garde.executions.show', $i->execution_id) }}">Ronde n°{{ $i->execution_id }}</a></dd>@endif
        </dl>
        <h2>Description</h2>
        <p class="x31-historique">{{ $i->description }}</p>
        <h2>Mesures prises</h2>
        <p class="x31-historique">{{ $i->mesures_prises ?? 'Aucune mesure enregistrée.' }}</p>
    </section>
    @if($peutPlanifier)
    <section class="x28-panel">
        <h2>Suivi</h2>
        @if($i->statut !== 'clos')
        <form method="POST" action="{{ route('operations.garde.incidents.mesure', $i->id) }}" class="x28-bloc">@csrf
            <label>Ajouter une mesure<input type="text" name="mesure" minlength="3" maxlength="1000" required></label><button type="submit">Ajouter</button></form>
        @endif
        <form method="POST" action="{{ route('operations.garde.incidents.statut', $i->id) }}" class="x28-bloc">@csrf
            <label>Nouvel état<select name="statut">@foreach($statuts as $k => $l)@if($k !== $i->statut && ($k !== 'clos' || $peutClore) && ($i->statut !== 'clos' || $peutClore))<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select></label>
            <label>Mesure (obligatoire pour clore si aucune n’est enregistrée)<input type="text" name="mesure" maxlength="1000"></label>
            <button type="submit">Changer l’état</button></form>
        @if(! $peutClore && $i->gravite !== 'mineure')<p class="x28-note">Seule la direction clôt ou rouvre un incident majeur ou critique.</p>@endif
        @if($peutOuvrirTicket && $i->ticket_id === null && $i->statut !== 'clos')
        <form method="POST" action="{{ route('operations.garde.incidents.ticket', $i->id) }}">@csrf<button type="submit">Ouvrir un ticket d’intervention</button></form>
        @endif
    </section>
    @endif
    <p><a href="{{ route('operations.garde.incidents') }}">Retour à la main courante</a></p>
</main>
@endsection
```

### FILE: resources/views/gardiennage030/tableau.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('title', 'Gardiennage')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
@php
    $p = $t['presence']; $r = $t['rondes']; $inc = $t['incidents'];
    $classeTaux = fn ($v) => $v === null ? '' : ($v < 70 ? 'x31-taux-bas' : ($v < 90 ? 'x31-taux-moyen' : 'x31-taux-bon'));
@endphp
<main class="x28-page">
    <div class="x28-entete">
        <h1>Gardiennage (Sentinel)</h1>
        <p class="x28-actions">
            <a class="x28-bouton" href="{{ route('operations.garde.planning') }}">Planning des vacations</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a>
            <a class="x28-bouton" href="{{ route('operations.garde.incidents') }}">Incidents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.agents') }}">Agents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.postes') }}">Postes de garde</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a>
        </p>
    </div>
    <section class="x28-panel">
        <h2>Présence</h2>
        <div class="x28-kpis">
            <div><span>Agents en service</span><strong>{{ $p['en_service'] }}</strong></div>
            <div><span>Vacations aujourd’hui</span><strong>{{ $p['aujourdhui'] }}</strong></div>
            <div><span>À pourvoir (7 jours)</span><strong class="{{ $p['a_pourvoir_7j'] > 0 ? 'x30-note-alerte' : '' }}">{{ $p['a_pourvoir_7j'] }}</strong></div>
            <div><span>Non pointées</span><strong class="{{ $p['non_pointees'] > 0 ? 'x30-alerte' : '' }}">{{ $p['non_pointees'] }}</strong><small>agent affecté, pas arrivé après 15 min</small></div>
            <div><span>Habilitations à renouveler</span><strong class="{{ $p['habilitations_proches'] > 0 ? 'x30-note-alerte' : '' }}">{{ $p['habilitations_proches'] }}</strong><small>expirées ou sous 30 jours</small></div>
            <div><span>Heures prestées ce mois</span><strong>{{ number_format((float) $p['heures_mois'], 1, ',', ' ') }} h</strong></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Rondes — {{ $r['mois'] }}</h2>
        <div class="x28-kpis">
            <div><span>Taux de réalisation</span><strong class="x31-taux {{ $classeTaux($r['taux']) }}">{{ $r['taux'] === null ? '—' : number_format($r['taux'], 1, ',', ' ').' %' }}</strong><small>{{ $r['completes'] }} complète(s) sur {{ $r['attendues'] }} attendue(s)</small></div>
            <div><span>Rondes incomplètes</span><strong class="{{ $r['incompletes'] > 0 ? 'x30-note-alerte' : '' }}">{{ $r['incompletes'] }}</strong></div>
            <div><span>Anomalies relevées</span><strong class="{{ $r['anomalies'] > 0 ? 'x30-alerte' : '' }}">{{ $r['anomalies'] }}</strong><small><a href="{{ route('operations.garde.executions', ['anomalies' => 1]) }}">voir les rondes concernées</a></small></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Incidents</h2>
        <div class="x28-kpis">
            <div><span>Ouverts</span><strong>{{ $inc['ouverts'] }}</strong></div>
            <div><span>Critiques ouverts</span><strong class="{{ $inc['critiques'] > 0 ? 'x30-alerte' : '' }}">{{ $inc['critiques'] }}</strong></div>
            <div><span>Majeurs ouverts</span><strong class="{{ $inc['majeurs'] > 0 ? 'x30-note-alerte' : '' }}">{{ $inc['majeurs'] }}</strong></div>
            <div><span>Mineurs ouverts</span><strong>{{ $inc['mineurs'] }}</strong></div>
            <div><span>Déclarés ce mois</span><strong>{{ $inc['du_mois'] }}</strong></div>
            <div><span>Délai moyen de clôture (90 j)</span><strong>{{ $inc['delai_cloture_h'] === null ? '—' : number_format($inc['delai_cloture_h'], 1, ',', ' ').' h' }}</strong></div>
        </div>
        @if(count($inc['critiques_ouverts']) > 0)
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Incident critique ouvert</th><th>Poste</th><th>Survenu le</th><th>État</th></tr></thead>
            <tbody>@foreach($inc['critiques_ouverts'] as $c)<tr><td><a href="{{ route('operations.garde.incidents.show', $c->id) }}">Incident n°{{ $c->id }}</a> — {{ $c->type }}</td><td>{{ $c->poste_nom }}</td><td>{{ substr((string) $c->survenu_le, 0, 16) }}</td><td>{{ $c->statut }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
        @if(count($inc['par_poste']) > 0)
        <h3>Postes les plus concernés (90 jours)</h3>
        <div class="x28-scroll"><table class="x28-table"><thead><tr><th>Poste</th><th>Incidents</th></tr></thead>
            <tbody>@foreach($inc['par_poste'] as $x)<tr><td>{{ $x['poste'] }}</td><td>{{ $x['incidents'] }}</td></tr>@endforeach</tbody></table></div>
        @endif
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
    <p class="x28-note">Un agent dont l’habilitation expire avant la fin d’une vacation ne peut pas y être affecté. Les données des agents et les incidents sont réservés aux membres de la société (jamais aux prestataires en mandat).</p>
</main>
@endsection
```

### FILE: public/css/fortitude031.css | MODE: create
```css
/* Rondes et incidents (Sentinel) — complète fortitude028.css et fortitude030.css. */
.x31-res-ok{background:#e8f5ec;border-color:#b9dcc4}.x31-res-anomalie{background:#fdecec;border-color:#f0bcbc}.x31-res-non_visite{background:#fff4e0;border-color:#f1d49a}
.x31-grav-mineure{background:#eef3fb;border-color:#c3d3ee}.x31-grav-majeure{background:#fff4e0;border-color:#f1d49a}.x31-grav-critique{background:#fdecec;border-color:#e08a8a;font-weight:700}
.x31-complete{background:#e8f5ec;border-color:#b9dcc4}.x31-incomplete{background:#fff4e0;border-color:#f1d49a}
.x31-historique{white-space:pre-wrap;background:#f7f9fb;border:1px solid #e1e5e9;border-radius:6px;padding:8px}
.x31-taux{font-weight:700}.x31-taux-bas{color:#a32a2a}.x31-taux-moyen{color:#9a6200}.x31-taux-bon{color:#1f6b3b}
```

### FILE: tests/Unit/CalculRondes031UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CalculRondes031 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class CalculRondes031UnitTest extends TestCase
{
    public function test_rondes_attendues_selon_la_frequence(): void
    {
        self::assertSame(4, C::attendues(480, 120), '8 h de présence, une ronde toutes les 2 h');
        self::assertSame(2, C::attendues(285, 120), 'une période incomplète ne compte pas');
        self::assertSame(0, C::attendues(119, 120));
        self::assertSame(1, C::attendues(120, 120), 'période exactement complète');
        self::assertSame(0, C::attendues(480, null), 'ronde ponctuelle : aucune attente');
        self::assertSame(0, C::attendues(480, 0));
        self::assertSame(0, C::attendues(0, 60));
        self::assertSame(0, C::attendues(-30, 60));
        self::assertSame(48, C::attendues(720, 15));
    }

    public function test_taux_de_realisation(): void
    {
        self::assertSame(75.0, C::taux(3, 4));
        self::assertSame(83.3, C::taux(5, 6));
        self::assertSame(100.0, C::taux(4, 4));
        self::assertSame(100.0, C::taux(7, 4), 'plafonné à 100 %');
        self::assertSame(0.0, C::taux(0, 4));
        self::assertNull(C::taux(0, 0), 'rien d’attendu : pas de taux');
        self::assertNull(C::taux(3, 0));
        self::assertSame(33.3, C::taux(1, 3));
    }

    public function test_statut_dune_execution_et_priorite_de_ticket(): void
    {
        self::assertSame('complete', C::statutExecution(5, 0));
        self::assertSame('incomplete', C::statutExecution(5, 1));
        self::assertSame('incomplete', C::statutExecution(5, 5));
        self::assertSame('incomplete', C::statutExecution(0, 0), 'une ronde sans point n’est jamais complète');
        self::assertSame('urgente', C::prioriteTicket('critique'));
        self::assertSame('haute', C::prioriteTicket('majeure'));
        self::assertSame('normale', C::prioriteTicket('mineure'));
        self::assertSame('normale', C::prioriteTicket('inconnue'));
    }

    public function test_vues_routes_et_fournisseur_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $fichiers = glob($racine.'/resources/views/gardiennage031/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach (array_merge($fichiers, glob($racine.'/resources/views/gardiennage030/*.blade.php')) as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
            self::assertSame(0, preg_match('/[A-Za-z0-9_]@(?:if|foreach|forelse|else|endif|endforeach|empty)\b/', $source), basename($f).' : directive Blade collée à un mot');
        }
        $provider = (string) file_get_contents($racine.'/app/Providers/Gardiennage030ServiceProvider.php');
        self::assertStringContainsString('gardiennage030.php', $provider);
        self::assertStringContainsString('gardiennage031.php', $provider);
        self::assertStringContainsString('routesAreCached', $provider);
        self::assertFileExists($racine.'/routes/gardiennage031.php');
    }
}
```

### FILE: tests/Feature/RondesGarde031FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RondesGarde031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private RondesGarde031 $svc;
    private PosteGarde030 $poste;
    private PosteGarde030 $poste2;
    private Agent030 $a1;
    private Agent030 $a2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        foreach (['rondes_031', 'points_ronde_031', 'executions_ronde_031', 'controles_ronde_031', 'incidents_031'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        $this->svc = app(RondesGarde031::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->poste = $postes->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->poste2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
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

    private function donnees(array $sur = []): array
    {
        return $sur + ['poste_id' => $this->poste->id, 'nom' => 'Ronde de nuit', 'frequence_min' => 120, 'consignes' => 'Rester vigilant.', 'points' => "Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique"];
    }

    private function ronde(array $sur = []): Ronde031
    {
        $this->connecter($this->direction, $this->a);
        return $this->svc->creer($this->direction, $this->donnees($sur));
    }

    /** Vacation terminée il y a $joursAvant jours : présence de 08:00 à 16:00 (ou durée donnée). */
    private function vacation(?Agent030 $agent = null, int $joursAvant = 1, string $statut = 'terminee', int $minutes = 480, ?PosteGarde030 $poste = null): Vacation030
    {
        $debut = now()->subDays($joursAvant)->setTime(8, 0);
        $fin = $debut->copy()->addMinutes($minutes);
        return Vacation030::query()->create(['poste_id' => ($poste ?? $this->poste)->id, 'agent_id' => ($agent ?? $this->a1)->id, 'debut' => $debut->format('Y-m-d H:i:s'),
            'fin' => $fin->format('Y-m-d H:i:s'), 'statut' => $statut, 'arrivee_le' => $statut === 'planifiee' ? null : $debut->format('Y-m-d H:i:s'),
            'depart_le' => $statut === 'terminee' ? $fin->format('Y-m-d H:i:s') : null]);
    }

    private function controles(Ronde031 $r, string $resultat = 'ok', array $sur = []): array
    {
        $c = [];
        foreach ($this->svc->points((int) $r->id) as $p) {
            $c[$p->id] = ['resultat' => $resultat];
        }
        return $sur + $c;
    }

    private function saisie(Ronde031 $r, ?Vacation030 $v, string $debut = '09:00', string $fin = '09:30', ?array $controles = null, array $sur = []): ExecutionRonde031
    {
        $jour = $v === null ? now()->subDay()->toDateString() : substr((string) $v->debut, 0, 10);
        $this->connecter($this->stock, $this->a);
        return $this->svc->saisir($this->stock, (int) $r->id, $sur + ['vacation_id' => $v?->id, 'debut' => $jour.' '.$debut.':00', 'fin' => $jour.' '.$fin.':00', 'controles' => $controles ?? $this->controles($r)]);
    }

    // ---------------------------------------------------------------- gestion des rondes et de leurs points

    public function test_creation_points_ordonnes_et_audit(): void
    {
        $r = $this->ronde();
        self::assertSame(['Ronde de nuit', 120, 1, $this->a], [$r->nom, (int) $r->frequence_min, (int) $r->actif, (int) $r->societe_id]);
        $pts = $this->svc->points((int) $r->id);
        self::assertSame([['Portail principal', 'PT-01', 1], ['Parking visiteurs', 'PT-02', 2], ['Local technique', null, 3]], array_map(static fn ($p) => [$p->libelle, $p->repere, (int) $p->ordre], $pts));
        self::assertSame("Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique", $this->svc->pointsTexte((int) $r->id));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->where('action', 'create')->count());
        $ponctuelle = $this->ronde(['nom' => 'Ronde ponctuelle', 'frequence_min' => '', 'points' => 'Un seul point']);
        self::assertNull($ponctuelle->frequence_min);
    }

    public function test_validations_de_la_ronde_et_des_points(): void
    {
        $this->ronde();
        $posteB = null;
        $this->connecter($this->directionB, $this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $this->nouveauClient($this->b), 'nom' => 'Poste B2', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $this->connecter($this->direction, $this->a);
        $c = fn (array $sur) => fn () => $this->svc->creer($this->direction, $this->donnees($sur));
        $this->refus($c(['poste_id' => 999999999, 'nom' => 'X']), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id, 'nom' => 'X']), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['nom' => str_repeat('n', 151)]), 'nom', 'nom long');
        $this->refus($c([]), 'nom', 'doublon pour le poste');
        $this->refus($c(['nom' => 'Autre', 'frequence_min' => 14]), 'frequence_min', 'fréquence trop courte');
        $this->refus($c(['nom' => 'Autre', 'frequence_min' => 721]), 'frequence_min', 'fréquence trop longue');
        $this->refus($c(['nom' => 'Autre', 'consignes' => str_repeat('c', 5001)]), 'consignes', 'consignes longues');
        $this->refus($c(['nom' => 'Autre', 'points' => '']), 'points', 'aucun point');
        $this->refus($c(['nom' => 'Autre', 'points' => " \n  \n"]), 'points', 'lignes vides');
        $this->refus($c(['nom' => 'Autre', 'points' => ' | PT-01']), 'points', 'libellé vide');
        $this->refus($c(['nom' => 'Autre', 'points' => str_repeat('p', 151)]), 'points', 'libellé long');
        $this->refus($c(['nom' => 'Autre', 'points' => 'A | '.str_repeat('r', 81)]), 'points', 'repère long');
        $this->refus($c(['nom' => 'Autre', 'points' => "Portail\nPORTAIL"]), 'points', 'libellé en double (casse ignorée)');
        $this->refus($c(['nom' => 'Autre', 'points' => "A | R1\nB | r1"]), 'points', 'repère en double');
        $this->refus($c(['nom' => 'Autre', 'points' => implode("\n", array_map(static fn ($i) => 'Point '.$i, range(1, 51)))]), 'points', 'plus de 50 points');
        self::assertSame(1, Ronde031::query()->count(), 'aucune ronde créée après les refus');
        $ok = $this->svc->creer($this->direction, $this->donnees(['nom' => 'Cinquante', 'points' => implode("\n", array_map(static fn ($i) => 'Point '.$i, range(1, 50)))]));
        self::assertCount(50, $this->svc->points((int) $ok->id));
        $meme = $this->svc->creer($this->direction, $this->donnees(['poste_id' => $this->poste2->id]));
        self::assertSame((int) $this->poste2->id, (int) $meme->poste_id, 'le même nom est admis sur un autre poste');
    }

    public function test_modification_poste_immuable_et_synchronisation_des_points(): void
    {
        $r = $this->ronde();
        $ids = array_column(array_map(static fn ($p) => (array) $p, $this->svc->points((int) $r->id)), 'id', 'libelle');
        $this->refus(fn () => $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['poste_id' => $this->poste2->id])), 'poste_id', 'changement de poste');
        // Échange des repères, renommage par ajout/retrait, réordonnancement.
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        $pts = array_column(array_map(static fn ($p) => (array) $p, $this->svc->points((int) $r->id)), null, 'libelle');
        self::assertSame(['PT-01', 'PT-02', null], [$pts['Local technique']['repere'], $pts['Portail principal']['repere'], $pts['Toiture']['repere']], 'échange de repères sans collision d’unicité');
        self::assertSame([(int) $ids['Portail principal'], (int) $ids['Local technique']], [(int) $pts['Portail principal']['id'], (int) $pts['Local technique']['id']], 'les points conservent leur identité');
        self::assertFalse(DB::table('points_ronde_031')->where('id', $ids['Parking visiteurs'])->exists(), 'point retiré sans contrôle : supprimé');
        self::assertSame(['Local technique', 'Portail principal', 'Toiture'], array_column($this->svc->points((int) $r->id), 'libelle'), 'ordre des lignes');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count());
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count(), 'sans changement : pas d’audit');
        $m = $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['nom' => 'Ronde renommée', 'frequence_min' => 60, 'points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        self::assertSame(['Ronde renommée', 60], [$m->nom, (int) $m->frequence_min]);
    }

    public function test_un_point_deja_controle_est_desactive_puis_reactive(): void
    {
        $r = $this->ronde();
        $this->saisie($r, $this->vacation());
        $this->connecter($this->direction, $this->a);
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Portail principal | PT-01\nLocal technique"]));
        $parking = DB::table('points_ronde_031')->where('ronde_id', $r->id)->where('libelle', 'Parking visiteurs')->first();
        self::assertSame(0, (int) $parking->actif, 'point contrôlé retiré : désactivé, pas supprimé');
        self::assertSame(['Portail principal', 'Local technique'], array_column($this->svc->points((int) $r->id), 'libelle'));
        self::assertCount(3, $this->svc->points((int) $r->id, false));
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique"]));
        self::assertSame(1, (int) DB::table('points_ronde_031')->where('id', $parking->id)->value('actif'), 'rajouté : réactivé');
        self::assertSame(3, DB::table('points_ronde_031')->where('ronde_id', $r->id)->count());
    }

    public function test_bascule_et_droits_de_gestion(): void
    {
        $r = $this->ronde();
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        self::assertSame(0, (int) $r->fresh()->actif);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        $this->svc->basculer($this->direction, (int) $r->id, true);
        self::assertSame(1, (int) $r->fresh()->actif);
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count(), 'création + désactivation + réactivation');
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->svc->creer($interdit, $this->donnees(['nom' => 'X'])), fn () => $this->svc->basculer($interdit, (int) $r->id, false),
                fn () => $this->svc->modifier($interdit, (int) $r->id, $this->donnees())] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
    }

    // ---------------------------------------------------------------- saisie d'une ronde réalisée

    public function test_saisie_complete_avec_agent_deduit_de_la_vacation(): void
    {
        $r = $this->ronde();
        $v = $this->vacation($this->a2);
        $e = $this->saisie($r, $v, '09:00', '09:40', null, ['observations' => 'RAS', ]);
        self::assertSame(['complete', 3, 3, 0, 0, (int) $this->a2->id, (int) $v->id], [$e->statut, (int) $e->nb_points, (int) $e->nb_ok, (int) $e->nb_anomalies, (int) $e->nb_non_visites, (int) $e->agent_id, (int) $e->vacation_id]);
        self::assertSame(3, DB::table('controles_ronde_031')->where('execution_id', $e->id)->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'executions_ronde_031')->where('row_id', $e->id)->where('action', 'create')->count());
        $detail = $this->svc->detail((int) $e->id);
        self::assertSame(['Portail principal', 'Parking visiteurs', 'Local technique'], array_column($detail['controles'], 'libelle'));
        self::assertSame('Marie', $detail['execution']->agent_prenom);
    }

    public function test_anomalie_non_visite_et_points_manquants(): void
    {
        $r = $this->ronde();
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $e = $this->saisie($r, $this->vacation(), '09:00', '09:30', [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé'], $ids[1] => ['resultat' => 'ok']]);
        self::assertSame(['incomplete', 1, 1, 1], [$e->statut, (int) $e->nb_ok, (int) $e->nb_anomalies, (int) $e->nb_non_visites], 'le point non renseigné est « non visité »');
        self::assertSame('non_visite', DB::table('controles_ronde_031')->where('execution_id', $e->id)->where('point_id', $ids[2])->value('resultat'));
        $v = $this->vacation($this->a1, 2);
        $e2 = $this->saisie($r, $v, '09:00', '09:30', [$ids[0] => ['resultat' => 'ok'], $ids[1] => ['resultat' => 'anomalie', 'note' => 'Éclairage HS'], $ids[2] => ['resultat' => 'ok']]);
        self::assertSame(['complete', 1], [$e2->statut, (int) $e2->nb_anomalies], 'une anomalie constatée ne rend pas la ronde incomplète');
        $e3 = $this->saisie($r, $this->vacation($this->a1, 3), '09:00', '09:30', [$ids[0] => ['resultat' => 'non_visite'], $ids[1] => ['resultat' => 'non_visite'], $ids[2] => ['resultat' => 'non_visite']]);
        self::assertSame(['incomplete', 3], [$e3->statut, (int) $e3->nb_non_visites]);
    }

    public function test_validations_de_la_saisie_sans_effet_partiel(): void
    {
        $r = $this->ronde();
        $v = $this->vacation();
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $jour = substr((string) $v->debut, 0, 10);
        $s = fn (array $sur) => fn () => $this->svc->saisir($this->stock, (int) $r->id, $sur + ['vacation_id' => $v->id, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)]);
        $this->connecter($this->stock, $this->a);
        $this->refus($s(['debut' => 'ce matin']), 'debut', 'date invalide');
        $this->refus($s(['fin' => $jour.' 08:30:00']), 'fin', 'fin avant le début');
        $this->refus($s(['fin' => now()->addHours(3)->format('Y-m-d H:i:s'), 'debut' => now()->addHour()->format('Y-m-d H:i:s'), 'vacation_id' => null]), 'fin', 'dans le futur');
        $this->refus($s(['debut' => now()->subDays(46)->format('Y-m-d H:i:s'), 'fin' => now()->subDays(46)->addMinutes(20)->format('Y-m-d H:i:s'), 'vacation_id' => null]), 'debut', 'plus de 45 jours');
        $this->refus($s(['debut' => $jour.' 08:00:00', 'fin' => $jour.' 16:01:00']), 'fin', 'plus de 8 heures');
        $this->refus($s(['observations' => str_repeat('o', 301)]), 'observations', 'observations longues');
        $this->refus($s(['controles' => $this->controles($r) + [999999999 => ['resultat' => 'ok']]]), 'controles.999999999', 'point étranger à la ronde');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'magie']] + $this->controles($r)]), 'controles.'.$ids[0].'.resultat', 'résultat inconnu');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'anomalie']] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'anomalie sans note');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => 'ok']] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'note trop courte');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'note' => str_repeat('n', 301)]] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'note longue');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'heure' => $jour.' 11:00:00']] + $this->controles($r)]), 'controles.'.$ids[0].'.heure', 'heure hors de la ronde');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'heure' => 'midi']] + $this->controles($r)]), 'controles.'.$ids[0].'.heure', 'heure invalide');
        self::assertSame(0, ExecutionRonde031::query()->count());
        self::assertSame(0, DB::table('controles_ronde_031')->count());
        $this->saisie($r, $v, '09:00', '09:30', [$ids[0] => ['resultat' => 'ok', 'heure' => $jour.' 09:10:00']] + $this->controles($r));
        self::assertSame(1, ExecutionRonde031::query()->count());
    }

    public function test_la_ronde_doit_se_situer_pendant_la_presence_de_lagent(): void
    {
        $r = $this->ronde();
        $v = $this->vacation();       // présence 08:00 → 16:00
        $jour = substr((string) $v->debut, 0, 10);
        $this->connecter($this->stock, $this->a);
        $s = fn (string $debut, string $fin, ?Vacation030 $vac = null) => fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => ($vac ?? $v)->id, 'debut' => $jour.' '.$debut.':00', 'fin' => $jour.' '.$fin.':00', 'controles' => $this->controles($r)]);
        $this->refus($s('07:30', '08:30'), 'debut', 'avant l’arrivée');
        $this->refus($s('15:30', '16:30'), 'debut', 'après le départ');
        $this->refus($s('06:00', '07:00'), 'debut', 'avant la présence');
        $this->saisie($r, $v, '08:00', '08:30');   // pile à l'arrivée : admis
        $this->saisie($r, $v, '15:30', '16:00');   // pile au départ : admis
        $autrePoste = $this->vacation($this->a1, 2, 'terminee', 480, $this->poste2);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $autrePoste->id, 'debut' => substr((string) $autrePoste->debut, 0, 10).' 09:00:00', 'fin' => substr((string) $autrePoste->debut, 0, 10).' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation d’un autre poste');
        $nonPointee = $this->vacation($this->a2, 3, 'planifiee');
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $nonPointee->id, 'debut' => substr((string) $nonPointee->debut, 0, 10).' 09:00:00', 'fin' => substr((string) $nonPointee->debut, 0, 10).' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation non pointée');
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => 999999999, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation inconnue');
        // Agent encore en poste : la ronde peut aller jusqu'à maintenant.
        $enCours = Vacation030::query()->create(['poste_id' => $this->poste->id, 'agent_id' => $this->a2->id, 'debut' => now()->subHours(3)->format('Y-m-d H:i:s'), 'fin' => now()->addHours(5)->format('Y-m-d H:i:s'),
            'statut' => 'en_cours', 'arrivee_le' => now()->subHours(3)->format('Y-m-d H:i:s')]);
        $e = $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $enCours->id, 'debut' => now()->subHour()->format('Y-m-d H:i:s'), 'fin' => now()->subMinutes(30)->format('Y-m-d H:i:s'), 'controles' => $this->controles($r)]);
        self::assertSame((int) $this->a2->id, (int) $e->agent_id);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $enCours->id, 'debut' => now()->subHours(4)->format('Y-m-d H:i:s'), 'fin' => now()->subHours(3)->subMinutes(30)->format('Y-m-d H:i:s'), 'controles' => []]), 'debut', 'avant l’arrivée de l’agent en cours');
    }

    public function test_agent_sans_vacation_doublons_et_ronde_inactive(): void
    {
        $r = $this->ronde();
        $this->connecter($this->stock, $this->a);
        $jour = now()->subDay()->toDateString();
        $base = ['debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)];
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => 999999999] + $base), 'agent_id', 'agent inconnu');
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a2->id] + $base), 'agent_id', 'agent suspendu');
        $e = $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id] + $base);
        self::assertSame([(int) $this->a1->id, null], [(int) $e->agent_id, $e->vacation_id]);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:20:00', 'fin' => $jour.' 09:50:00', 'controles' => $this->controles($r)]), 'debut', 'plage déjà saisie');
        $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:30:00', 'fin' => $jour.' 10:00:00', 'controles' => $this->controles($r)]); // plages qui se touchent : admis
        $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => null, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)]); // sans agent : une autre « identité »
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 12:00:00', 'fin' => $jour.' 12:30:00', 'controles' => []]), 'ronde', 'ronde désactivée');
    }

    public function test_droits_et_isolation_de_la_saisie(): void
    {
        $r = $this->ronde();
        $jour = now()->subDay()->toDateString();
        $donnees = ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)];
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->saisir($interdit, (int) $r->id, $donnees);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        try {
            $this->svc->saisir($this->directionB, (int) $r->id, $donnees);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], $this->svc->liste([])->get()->all());
        self::assertSame(0, ExecutionRonde031::query()->count());
    }

    // ---------------------------------------------------------------- taux de réalisation

    public function test_taux_de_realisation_du_mois(): void
    {
        $r = $this->ronde();                                                          // toutes les 2 h
        $ponctuelle = $this->ronde(['nom' => 'Ronde ponctuelle', 'frequence_min' => '', 'points' => 'Point unique']);
        $inactive = $this->ronde(['nom' => 'Ronde ancienne', 'frequence_min' => 60, 'points' => 'Point ancien']);
        $v1 = $this->vacation($this->a1, 1, 'terminee', 480);                         // 4 rondes attendues
        $v2 = $this->vacation($this->a2, 1, 'terminee', 285);                         // 2 rondes attendues (285 min / 120)
        $debutV1 = substr((string) $v1->debut, 0, 7);
        $creneaux = [[ '08:30', '09:00'], ['10:30', '11:00'], ['12:30', '13:00'], ['14:30', '15:00']];
        foreach ([0, 1, 2] as $i) {
            $this->saisie($r, $v1, $creneaux[$i][0], $creneaux[$i][1]);
        }
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $this->saisie($r, $v1, $creneaux[3][0], $creneaux[3][1], [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé'], $ids[1] => ['resultat' => 'ok']]);   // incomplète, 1 anomalie
        $this->saisie($r, $v2, '08:30', '09:00');
        $this->saisie($r, $v2, '10:30', '11:00');
        $this->saisie($ponctuelle, $v1, '09:30', '09:45');
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $inactive->id, false);
        $this->saisie($r, null, '09:00', '09:30');                                    // sans vacation : exclue du taux
        $t = $this->svc->tauxRealisation($debutV1);
        $l = array_column($t['lignes'], null, 'ronde');
        self::assertSame([6, 5, 1, 1, 83.3], [$l['Ronde de nuit']['attendues'], $l['Ronde de nuit']['completes'], $l['Ronde de nuit']['incompletes'], $l['Ronde de nuit']['anomalies'], $l['Ronde de nuit']['taux']]);
        self::assertSame([0, 1, null], [$l['Ronde ponctuelle']['attendues'], $l['Ronde ponctuelle']['completes'], $l['Ronde ponctuelle']['taux']]);
        self::assertArrayNotHasKey('Ronde ancienne', $l, 'rien d’attendu ni de réalisé : ligne absente');
        self::assertSame([6, 6, 1, 1], [$t['total']['attendues'], $t['total']['completes'], $t['total']['incompletes'], $t['total']['anomalies']]);
        self::assertSame(100.0, $t['total']['taux'], 'complètes (5 + 1 ponctuelle) plafonnées à 100 %');
        $seul = $this->svc->tauxRealisation($debutV1, (int) $this->poste2->id);
        self::assertSame([], $seul['lignes']);
        self::assertNull($seul['total']['taux']);
        self::assertSame([], $this->svc->tauxRealisation(now()->subMonths(5)->format('Y-m'))['lignes']);
        foreach (['2026-13', 'mars', ''] as $mauvais) {
            try {
                $this->svc->tauxRealisation($mauvais);
                self::fail('Refus attendu : '.$mauvais);
            } catch (\Illuminate\Validation\ValidationException $e) {
                self::assertArrayHasKey('mois', $e->errors());
            }
        }
    }

    public function test_les_vacations_non_terminees_ne_generent_pas_dattente(): void
    {
        $r = $this->ronde();
        $this->vacation($this->a1, 1, 'en_cours');
        $this->vacation($this->a2, 2, 'planifiee');
        $this->vacation($this->a1, 3, 'absente');
        $this->connecter($this->direction, $this->a);
        self::assertSame([], $this->svc->tauxRealisation(now()->subDays(1)->format('Y-m'))['lignes']);
        self::assertNotNull($r);
    }

    // ---------------------------------------------------------------- historique, contraintes SQL, HTTP

    public function test_historique_filtre_et_contraintes_sql(): void
    {
        $r = $this->ronde();
        $r2 = $this->ronde(['nom' => 'Seconde', 'poste_id' => $this->poste2->id, 'points' => 'Hall']);
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $v = $this->vacation();
        $this->saisie($r, $v, '09:00', '09:30');
        $this->saisie($r, $v, '11:00', '11:30', [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Porte ouverte']]);
        $v2 = $this->vacation($this->a2, 2, 'terminee', 480, $this->poste2);
        $this->saisie($r2, $v2, '09:00', '09:30');
        $this->connecter($this->direction, $this->a);
        self::assertSame(3, $this->svc->executions([])->count());
        self::assertSame(2, $this->svc->executions(['poste_id' => $this->poste->id])->count());
        self::assertSame(1, $this->svc->executions(['ronde_id' => $r2->id])->count());
        self::assertSame(1, $this->svc->executions(['statut' => 'incomplete'])->count());
        self::assertSame(1, $this->svc->executions(['anomalies' => 1])->count());
        self::assertSame(2, $this->svc->executions(['du' => substr((string) $v->debut, 0, 10), 'au' => substr((string) $v->debut, 0, 10)])->count());
        self::assertSame('11:00', substr((string) $this->svc->executions([])->where('r.nom', 'Ronde de nuit')->first()->debut, 11, 5), 'plus récentes d’abord');
        $base = ['societe_id' => $this->a, 'ronde_id' => $r->id, 'debut' => '2026-05-01 09:00:00', 'fin' => '2026-05-01 09:30:00', 'statut' => 'complete', 'nb_points' => 3, 'nb_ok' => 3, 'nb_anomalies' => 0, 'nb_non_visites' => 0, 'created_at' => now(), 'updated_at' => now()];
        $cas = ['fin avant début' => ['fin' => '2026-05-01 08:00:00'] + $base, 'plus de 8 h' => ['fin' => '2026-05-01 17:01:00'] + $base, 'compteurs incohérents' => ['nb_ok' => 2] + $base,
            'fréquence trop courte' => null, 'doublon de point' => null];
        foreach (['fin avant début', 'plus de 8 h', 'compteurs incohérents'] as $nom) {
            try {
                DB::table('executions_ronde_031')->insert($cas[$nom]);
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            DB::table('rondes_031')->insert(['societe_id' => $this->a, 'poste_id' => $this->poste->id, 'nom' => 'Trop rapide', 'frequence_min' => 10, 'created_at' => now(), 'updated_at' => now()]);
            self::fail('Contrainte attendue : fréquence');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
        try {
            DB::table('points_ronde_031')->insert(['societe_id' => $this->a, 'ronde_id' => $r->id, 'ordre' => 9, 'libelle' => 'Portail principal', 'created_at' => now(), 'updated_at' => now()]);
            self::fail('Contrainte attendue : libellé en double');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_parcours_http_des_rondes(): void
    {
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes')->assertOk()->assertSee('Rondes')->assertSee('Nouvelle ronde');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes/nouvelle')->assertOk();
        $corps = $this->donnees(['nom' => '<b>Ronde</b>']);
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes', ['points' => ''] + $corps)->assertSessionHasErrors('points');
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes', $corps)->assertRedirect('/operations/garde/rondes');
        $r = Ronde031::query()->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes')->assertOk()->assertSee('&lt;b&gt;Ronde&lt;/b&gt;', false)->assertDontSee('<b>Ronde</b>', false);
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes/'.$r->id.'/modifier')->assertOk()->assertSee('Portail principal');
        $this->http($this->direction, $this->a)->put('/operations/garde/rondes/'.$r->id, ['nom' => 'Renommée'] + $corps)->assertRedirect('/operations/garde/rondes');
        self::assertSame('Renommée', $r->fresh()->nom);
        $v = $this->vacation();
        $jour = substr((string) $v->debut, 0, 10);
        $this->http($this->stock, $this->a)->get('/operations/garde/rondes/'.$r->id.'/saisir')->assertOk()->assertSee('Portail principal')->assertSee('Parking visiteurs');
        $saisie = ['vacation_id' => $v->id, 'debut' => $jour.'T09:00', 'fin' => $jour.'T09:30', 'controles' => $this->controles($r)];
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['fin' => $jour.'T08:00'] + $saisie)->assertSessionHasErrors('fin');
        $ids = array_keys($this->controles($r));
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => '']] + $this->controles($r)] + $saisie)->assertSessionHasErrors('controles.'.$ids[0].'.note');
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé']] + $this->controles($r)] + $saisie)->assertRedirect()->assertSessionHas('succes');
        $e = ExecutionRonde031::query()->firstOrFail();
        $this->http($this->stock, $this->a)->get('/operations/garde/executions/'.$e->id)->assertOk()->assertSee('Cadenas forcé')->assertSee('Complète')->assertSee('Déclarer un incident');
        $this->http($this->stock, $this->a)->get('/operations/garde/executions?anomalies=1')->assertOk()->assertSee('Renommée');
        $this->http($this->stock, $this->a)->get('/operations/garde/executions?statut=inconnu')->assertSessionHasErrors('statut');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes?mois='.substr((string) $v->debut, 0, 7))->assertOk()->assertSee('Taux de réalisation');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes?mois=mars')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes/'.$r->id.'/bascule', ['actif' => 0])->assertRedirect('/operations/garde/rondes');
        self::assertSame(0, (int) $r->fresh()->actif);

        $this->http($this->stock, $this->a)->get('/operations/garde/rondes')->assertOk()->assertDontSee('Nouvelle ronde');
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes', $this->donnees(['nom' => 'X']))->assertForbidden();
        $this->http($this->comptable, $this->a)->get('/operations/garde/rondes')->assertOk();
        $this->http($this->comptable, $this->a)->get('/operations/garde/rondes/'.$r->id.'/saisir')->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', $saisie)->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach (['/operations/garde/rondes', '/operations/garde/executions', '/operations/garde/executions/'.$e->id] as $url) {
            $this->http($intervenant, $this->a)->get($url)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/garde/executions/'.$e->id)->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rondes/'.$r->id.'/modifier')->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rondes')->assertOk()->assertDontSee('Renommée');
    }
}
```

### FILE: tests/Feature/IncidentsGarde031FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\TicketService;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\IncidentsGarde031;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class IncidentsGarde031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private IncidentsGarde031 $svc;
    private PosteGarde030 $poste;
    private PosteGarde030 $poste2;
    private Agent030 $a1;
    private int $contrat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        $this->svc = app(IncidentsGarde031::class);
        $this->connecter($this->direction, $this->a);
        $this->contrat = $this->nouveauContrat($this->a, $this->client);
        $postes = app(PostesGarde030::class);
        $this->poste = $postes->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'contrat_id' => $this->contrat, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->poste2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
        $this->a1 = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'intrusion', 'gravite' => 'mineure',
            'description' => 'Portail forcé pendant la ronde de nuit.'];
    }

    private function declarer(array $sur = [], $acteur = null): Incident031
    {
        $acteur ??= $this->stock;
        $this->connecter($acteur, $this->a);
        return $this->svc->declarer($acteur, $this->donnees($sur));
    }

    // ---------------------------------------------------------------- déclaration

    public function test_declaration_et_audit(): void
    {
        $i = $this->declarer(['mesures_prises' => 'Alerte donnée au responsable.']);
        self::assertSame(['ouvert', 'intrusion', 'mineure', $this->poste->id, $this->stock->id, $this->a], [$i->statut, $i->type, $i->gravite, (int) $i->poste_id, (int) $i->declare_par, (int) $i->societe_id]);
        self::assertNull($i->clos_le);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'incidents_031')->where('row_id', $i->id)->where('action', 'create')->count());
    }

    public function test_validations_de_la_declaration(): void
    {
        $this->connecter($this->directionB, $this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $this->nouveauClient($this->b), 'nom' => 'Poste B2', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $this->connecter($this->direction, $this->a);
        $debutV = now()->subDays(3)->setTime(8, 0);
        $v = Vacation030::query()->create(['poste_id' => $this->poste->id, 'agent_id' => $this->a1->id, 'debut' => $debutV->format('Y-m-d H:i:s'), 'fin' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s'),
            'statut' => 'terminee', 'arrivee_le' => $debutV->format('Y-m-d H:i:s'), 'depart_le' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s')]);
        $vAutre = Vacation030::query()->create(['poste_id' => $this->poste2->id, 'agent_id' => $this->a1->id, 'debut' => $debutV->format('Y-m-d H:i:s'), 'fin' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s'), 'statut' => 'planifiee']);
        $c = fn (array $sur) => fn () => $this->svc->declarer($this->stock, $this->donnees($sur));
        $this->connecter($this->stock, $this->a);
        $this->refus($c(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id]), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['survenu_le' => 'hier']), 'survenu_le', 'date invalide');
        $this->refus($c(['survenu_le' => now()->addHours(2)->format('Y-m-d H:i:s')]), 'survenu_le', 'dans le futur');
        $this->refus($c(['survenu_le' => now()->subDays(61)->format('Y-m-d H:i:s')]), 'survenu_le', 'plus de 60 jours');
        $this->refus($c(['type' => 'ovni']), 'type', 'type inconnu');
        $this->refus($c(['gravite' => 'enorme']), 'gravite', 'gravité inconnue');
        $this->refus($c(['description' => 'oups']), 'description', 'description courte');
        $this->refus($c(['description' => str_repeat('d', 2001)]), 'description', 'description longue');
        $this->refus($c(['mesures_prises' => str_repeat('m', 2001)]), 'mesures_prises', 'mesures longues');
        $this->refus($c(['vacation_id' => 999999999]), 'vacation_id', 'vacation inconnue');
        $this->refus($c(['vacation_id' => $vAutre->id]), 'vacation_id', 'vacation d’un autre poste');
        $this->refus($c(['vacation_id' => $v->id]), 'survenu_le', 'incident hors de la vacation');
        $this->refus($c(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->subHours(3)->format('Y-m-d H:i:s')]), 'survenu_le', 'trois heures avant la vacation');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        $this->refus($c(['execution_id' => 999999999]), 'execution_id', 'ronde inconnue');
        self::assertSame(0, Incident031::query()->count(), 'aucun incident après les refus');
        $dans = $this->svc->declarer($this->stock, $this->donnees(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->subHours(2)->format('Y-m-d H:i:s')]));
        self::assertSame([(int) $v->id, (int) $this->a1->id], [(int) $dans->vacation_id, (int) $dans->agent_id], 'à 2 h près du début : admis ; l’agent est déduit de la vacation');
        $apres = $this->svc->declarer($this->stock, $this->donnees(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->addHours(10)->format('Y-m-d H:i:s')]));
        self::assertNotNull($apres->id);
    }

    public function test_une_ronde_ne_se_lie_quau_meme_poste(): void
    {
        $this->connecter($this->direction, $this->a);
        $ronde = app(RondesGarde031::class)->creer($this->direction, ['poste_id' => $this->poste2->id, 'nom' => 'Ronde B', 'frequence_min' => 60, 'points' => 'Hall']);
        $e = ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'debut' => now()->subHours(2)->format('Y-m-d H:i:s'), 'fin' => now()->subHour()->format('Y-m-d H:i:s'), 'statut' => 'complete',
            'nb_points' => 1, 'nb_ok' => 1, 'nb_anomalies' => 0, 'nb_non_visites' => 0]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->declarer($this->stock, $this->donnees(['execution_id' => $e->id])), 'execution_id', 'ronde d’un autre poste');
        $i = $this->svc->declarer($this->stock, $this->donnees(['poste_id' => $this->poste2->id, 'execution_id' => $e->id]));
        self::assertSame((int) $e->id, (int) $i->execution_id);
        self::assertSame('Ronde B', (string) DB::table('rondes_031')->where('id', $ronde->id)->value('nom'));
    }

    // ---------------------------------------------------------------- mesures et statuts

    public function test_mesures_horodatees_jamais_ecrasees(): void
    {
        $i = $this->declarer(['mesures_prises' => null]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, 'ok'), 'mesure', 'mesure courte');
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, str_repeat('m', 1001)), 'mesure', 'mesure longue');
        $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Responsable prévenu.');
        $m = $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Patrouille envoyée.');
        $lignes = explode("\n", (string) $m->mesures_prises);
        self::assertCount(2, $lignes);
        self::assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2} Compte de test 028\] Responsable prévenu\.$/', $lignes[0]);
        self::assertStringEndsWith('Patrouille envoyée.', $lignes[1]);
        $this->svc->changerStatut($this->stock, (int) $i->id, 'clos');
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Trop tard.'), 'statut', 'incident clos');
    }

    public function test_transitions_et_obligation_de_mesures_pour_clore(): void
    {
        $i = $this->declarer(['mesures_prises' => null]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'inconnu'), 'statut', 'statut inconnu');
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert'), 'statut', 'déjà ouvert');
        self::assertSame('suivi', $this->svc->changerStatut($this->stock, (int) $i->id, 'suivi')->statut);
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'clos'), 'mesure', 'clôture sans mesure');
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'clos', 'ok'), 'mesure', 'mesure trop courte');
        self::assertNull($i->fresh()->clos_le);
        $c = $this->svc->changerStatut($this->stock, (int) $i->id, 'clos', 'Porte remplacée, rapport transmis.');
        self::assertSame('clos', $c->statut);
        self::assertNotNull($c->clos_le);
        self::assertStringContainsString('Porte remplacée', (string) $c->mesures_prises);
        $r = $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert');
        self::assertSame(['ouvert', null], [$r->statut, $r->clos_le], 'réouverture : date de clôture effacée (incident mineur)');
        $avecMesure = $this->declarer(['mesures_prises' => 'Déjà traité.']);
        self::assertSame('clos', $this->svc->changerStatut($this->stock, (int) $avecMesure->id, 'clos')->statut, 'des mesures déjà enregistrées suffisent');
        self::assertSame(6, DB::table('audit_log')->where('table_name', 'incidents_031')->count(), 'premier incident : création, suivi, clôture, réouverture ; second : création, clôture');
    }

    public function test_clore_ou_rouvrir_un_incident_grave_est_reserve_a_la_direction(): void
    {
        $this->connecter($this->stock, $this->a);
        foreach (['majeure', 'critique'] as $gravite) {
            $i = $this->declarer(['gravite' => $gravite, 'mesures_prises' => 'Mesures initiales.']);
            $this->connecter($this->stock, $this->a);
            try {
                $this->svc->changerStatut($this->stock, (int) $i->id, 'clos');
                self::fail('403 attendu : '.$gravite);
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
            self::assertSame('suivi', $this->svc->changerStatut($this->stock, (int) $i->id, 'suivi')->statut, 'le suivi reste ouvert au stock');
            $this->connecter($this->direction, $this->a);
            self::assertSame('clos', $this->svc->changerStatut($this->direction, (int) $i->id, 'clos')->statut);
            $this->connecter($this->stock, $this->a);
            try {
                $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert');
                self::fail('403 attendu pour la réouverture : '.$gravite);
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
            $this->connecter($this->direction, $this->a);
            self::assertSame('ouvert', $this->svc->changerStatut($this->direction, (int) $i->id, 'ouvert')->statut);
        }
    }

    // ---------------------------------------------------------------- ticket d'intervention

    public function test_ouverture_dun_ticket_avec_priorite_selon_la_gravite(): void
    {
        foreach (['critique' => 'urgente', 'majeure' => 'haute', 'mineure' => 'normale'] as $gravite => $priorite) {
            $i = $this->declarer(['gravite' => $gravite, 'type' => 'degradation']);
            $this->connecter($this->stock, $this->a);
            $maj = $this->svc->ouvrirTicket($this->stock, (int) $i->id);
            $t = TicketService::query()->findOrFail($maj->ticket_id);
            self::assertSame(['INC-'.$i->id, 'autre', $priorite, $this->client, $this->site, $this->contrat, 'suivi'],
                [$t->reference, $t->type, $t->priorite, (int) $t->client_id, (int) $t->site_client_id, (int) $t->contrat_id, $maj->statut], $gravite);
            self::assertStringContainsString('Poste principal', $t->objet);
            self::assertStringContainsString('Dégradation', $t->objet);
            self::assertStringContainsString('Portail forcé', $t->description);
        }
        self::assertSame(3, Incident031::query()->whereNotNull('ticket_id')->count());
    }

    public function test_un_seul_ticket_par_incident_et_cas_refuses(): void
    {
        $i = $this->declarer();
        $this->connecter($this->stock, $this->a);
        $this->svc->ouvrirTicket($this->stock, (int) $i->id);
        try {
            $this->svc->ouvrirTicket($this->stock, (int) $i->id);
            self::fail('Refus attendu : second ticket');
        } catch (\Illuminate\Validation\ValidationException $e) {
            self::assertStringContainsString('déjà ouvert pour cet incident', $e->errors()['ticket'][0], 'refus par le garde-fou « un ticket par incident », pas par la collision de référence');
        }
        self::assertSame(1, TicketService::query()->count());
        $clos = $this->declarer(['mesures_prises' => 'Traité.']);
        $this->connecter($this->stock, $this->a);
        $this->svc->changerStatut($this->stock, (int) $clos->id, 'clos');
        $this->refus(fn () => $this->svc->ouvrirTicket($this->stock, (int) $clos->id), 'ticket', 'incident clos');
        $pris = $this->declarer();
        $this->connecter($this->direction, $this->a);
        app(SuiviOperations::class)->creerTicket(['client_id' => $this->client, 'site_client_id' => null, 'reference' => 'INC-'.$pris->id, 'type' => 'autre', 'priorite' => 'normale',
            'objet' => 'Ticket existant', 'description' => 'x', 'date_demande' => now()->toDateString()]);
        $this->refus(fn () => $this->svc->ouvrirTicket($this->direction, (int) $pris->id), 'ticket', 'référence déjà utilisée');
        self::assertNull($pris->fresh()->ticket_id);
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $autre = $this->declarer();
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->ouvrirTicket($interdit, (int) $autre->id);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    // ---------------------------------------------------------------- liste, détail, droits, SQL

    public function test_liste_filtres_et_ordre_de_gravite(): void
    {
        $a = $this->declarer(['gravite' => 'mineure', 'survenu_le' => now()->subDays(5)->format('Y-m-d H:i:s'), 'type' => 'vol']);
        $b = $this->declarer(['gravite' => 'critique', 'survenu_le' => now()->subDays(4)->format('Y-m-d H:i:s'), 'type' => 'incendie']);
        $c = $this->declarer(['gravite' => 'majeure', 'survenu_le' => now()->subDays(3)->format('Y-m-d H:i:s'), 'poste_id' => $this->poste2->id, 'type' => 'alarme']);
        $d = $this->declarer(['gravite' => 'critique', 'survenu_le' => now()->subDays(2)->format('Y-m-d H:i:s'), 'mesures_prises' => 'Traité.']);
        $this->connecter($this->direction, $this->a);
        $this->svc->changerStatut($this->direction, (int) $d->id, 'clos');
        $ids = fn (array $f) => $this->svc->liste($f)->pluck('id')->map(fn ($x) => (int) $x)->all();
        self::assertSame([(int) $b->id, (int) $c->id, (int) $a->id, (int) $d->id], $ids([]), 'ouverts d’abord, du plus grave au moins grave, puis clos');
        self::assertSame([(int) $b->id], $ids(['gravite' => 'critique', 'statut' => 'ouvert']));
        self::assertSame([(int) $d->id], $ids(['statut' => 'clos']));
        self::assertSame([(int) $c->id], $ids(['poste_id' => $this->poste2->id]));
        self::assertSame([(int) $a->id], $ids(['type' => 'vol']));
        self::assertSame([(int) $c->id], $ids(['du' => now()->subDays(3)->toDateString(), 'au' => now()->subDays(3)->toDateString()]));
        $detail = $this->svc->detail((int) $c->id);
        self::assertSame(['Poste B', 'Hôtel Soleil'], [$detail->poste_nom, $detail->client_nom]);
    }

    public function test_isolation_et_contraintes_sql(): void
    {
        $i = $this->declarer();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Incident031::query()->count());
        foreach ([fn () => $this->svc->detail((int) $i->id), fn () => $this->svc->changerStatut($this->directionB, (int) $i->id, 'suivi'),
            fn () => $this->svc->ajouterMesure($this->directionB, (int) $i->id, 'Intrusion'), fn () => $this->svc->ouvrirTicket($this->directionB, (int) $i->id)] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException|HttpException $e) {
                self::assertTrue($e instanceof ModelNotFoundException || $e->getStatusCode() === 403);
            }
        }
        $base = ['societe_id' => $this->a, 'poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'vol', 'gravite' => 'mineure', 'description' => 'Test', 'created_at' => now(), 'updated_at' => now()];
        $cas = ['clos sans date de clôture' => ['statut' => 'clos'] + $base, 'date de clôture sur un incident ouvert' => ['statut' => 'ouvert', 'clos_le' => now()->format('Y-m-d H:i:s')] + $base,
            'gravité hors liste' => ['gravite' => 'grave'] + $base];
        foreach ($cas as $nom => $ligne) {
            try {
                DB::table('incidents_031')->insert($ligne);
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $this->connecter($this->direction, $this->a);
        $ticket = app(SuiviOperations::class)->creerTicket(['client_id' => $this->client, 'site_client_id' => null, 'reference' => 'TK-UN', 'type' => 'autre', 'priorite' => 'normale', 'objet' => 'x', 'description' => 'x', 'date_demande' => now()->toDateString()]);
        DB::table('incidents_031')->where('id', $i->id)->update(['ticket_id' => $ticket->id]);
        try {
            DB::table('incidents_031')->insert(['ticket_id' => $ticket->id] + $base);
            self::fail('Contrainte attendue : un ticket ne sert qu’à un incident');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_des_incidents(): void
    {
        $corps = $this->donnees(['description' => '<script>alert(1)</script> forçage du portail', 'survenu_le' => now()->subHour()->format('Y-m-d\TH:i')]);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents')->assertOk()->assertSee('Main courante')->assertSee('Déclarer un incident');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents', ['description' => 'x'] + $corps)->assertSessionHasErrors('description');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents', ['gravite' => 'critique'] + $corps)->assertRedirect()->assertSessionHas('succes');
        $i = Incident031::query()->firstOrFail();
        $page = $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('Critique')->assertSee('Ouvrir un ticket d’intervention');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents?gravite=critique')->assertOk()->assertSee('Critique');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents?gravite=enorme')->assertSessionHasErrors('gravite');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'x'])->assertSessionHasErrors('mesure');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'Responsable prévenu à 22 h.'])->assertRedirect('/operations/garde/incidents/'.$i->id);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('Responsable prévenu à 22 h.');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/ticket')->assertRedirect('/operations/garde/incidents/'.$i->id);
        self::assertSame('suivi', $i->fresh()->statut);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('INC-'.$i->id)->assertDontSee('Ouvrir un ticket d’intervention');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/ticket')->assertSessionHasErrors('ticket');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'clos'])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'clos'])->assertRedirect('/operations/garde/incidents/'.$i->id);
        self::assertSame('clos', $i->fresh()->statut);
        $this->http($this->direction, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('clos le');

        $this->http($this->comptable, $this->a)->get('/operations/garde/incidents')->assertOk()->assertDontSee('Déclarer un incident');
        $this->http($this->comptable, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertDontSee('Suivi');
        $this->http($this->comptable, $this->a)->post('/operations/garde/incidents', $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'Sans droit'])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde/incidents')->assertForbidden();
        $this->http($intervenant, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents/'.$i->id)->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'ouvert'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents')->assertOk()->assertDontSee('forçage');
    }
}
```

### FILE: tests/Feature/IndicateursSentinel031FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\IndicateursSentinel031;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class IndicateursSentinel031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private IndicateursSentinel031 $ind;
    private PosteGarde030 $p1;
    private PosteGarde030 $p2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        $this->ind = app(IndicateursSentinel031::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->p1 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->p2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function incident(PosteGarde030 $p, string $gravite, string $statut, string $survenu, ?string $clos = null, string $type = 'intrusion'): Incident031
    {
        return Incident031::query()->create(['poste_id' => $p->id, 'survenu_le' => $survenu, 'type' => $type, 'gravite' => $gravite, 'description' => 'Incident de test',
            'statut' => $statut, 'clos_le' => $clos]);
    }

    private function jeuIncidents(): void
    {
        $f = static fn (CarbonImmutable $d): string => $d->format('Y-m-d H:i:s');
        $n = CarbonImmutable::now();
        $this->incident($this->p1, 'critique', 'ouvert', $f($n->subDays(2)));
        $this->incident($this->p1, 'majeure', 'suivi', $f($n->subDays(3)));
        $this->incident($this->p2, 'mineure', 'ouvert', $f($n->subHour()));
        $dix = $n->subDays(10)->setTime(8, 0);
        $this->incident($this->p1, 'mineure', 'clos', $f($dix), $f($dix->addHours(5)));                       // clôturé en 5 h
        $vingt = $n->subDays(20)->setTime(8, 0);
        $this->incident($this->p2, 'majeure', 'clos', $f($vingt), $f($vingt->addHours(10)));                  // clôturé en 10 h
        $ancien = $n->subDays(200)->setTime(8, 0);
        $this->incident($this->p1, 'critique', 'clos', $f($ancien), $f($ancien->addHours(100)));              // hors période de 90 jours
    }

    public function test_indicateurs_des_incidents(): void
    {
        $this->jeuIncidents();
        $this->connecter($this->direction, $this->a);
        $i = $this->ind->lire()['incidents'];
        self::assertSame([3, 1, 1, 1], [$i['ouverts'], $i['critiques'], $i['majeurs'], $i['mineurs']]);
        self::assertSame(7.5, $i['delai_cloture_h'], '(5 h + 10 h) / 2 ; l’incident de 200 jours est hors période');
        $debutMois = CarbonImmutable::now()->startOfMonth();
        $attendu = Incident031::query()->where('survenu_le', '>=', $debutMois->format('Y-m-d H:i:s'))->count();
        self::assertSame($attendu, $i['du_mois']);
        self::assertSame([['poste' => 'Poste principal', 'incidents' => 3], ['poste' => 'Poste B', 'incidents' => 2]], $i['par_poste'], 'sur 90 jours, le plus concerné d’abord');
        self::assertCount(1, $i['critiques_ouverts']);
        self::assertSame(['Poste principal', 'ouvert'], [$i['critiques_ouverts'][0]->poste_nom, $i['critiques_ouverts'][0]->statut]);
    }

    public function test_aucun_incident_aucune_division_par_zero(): void
    {
        $this->connecter($this->direction, $this->a);
        $t = $this->ind->lire();
        self::assertSame([0, 0, 0, 0, null, 0, [], []], [$t['incidents']['ouverts'], $t['incidents']['critiques'], $t['incidents']['majeurs'], $t['incidents']['mineurs'],
            $t['incidents']['delai_cloture_h'], $t['incidents']['du_mois'], $t['incidents']['critiques_ouverts'], $t['incidents']['par_poste']]);
        self::assertSame([null, 0, 0, 0], [$t['rondes']['taux'], $t['rondes']['attendues'], $t['rondes']['completes'], $t['rondes']['anomalies']]);
        self::assertArrayHasKey('en_service', $t['presence']);
    }

    public function test_taux_de_realisation_des_rondes_du_mois(): void
    {
        $this->connecter($this->direction, $this->a);
        $agent = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $ronde = app(RondesGarde031::class)->creer($this->direction, ['poste_id' => $this->p1->id, 'nom' => 'Ronde de nuit', 'frequence_min' => 120, 'points' => "Portail\nParking"]);
        $debut = CarbonImmutable::now()->startOfMonth()->addHours(8);
        $f = static fn (CarbonImmutable $d): string => $d->format('Y-m-d H:i:s');
        $v = Vacation030::query()->create(['poste_id' => $this->p1->id, 'agent_id' => $agent->id, 'debut' => $f($debut), 'fin' => $f($debut->addHours(8)), 'statut' => 'terminee',
            'arrivee_le' => $f($debut), 'depart_le' => $f($debut->addHours(8))]);                                    // 4 rondes attendues
        foreach ([[0, 'complete', 0, 0], [2, 'complete', 1, 0], [4, 'complete', 0, 0], [6, 'incomplete', 2, 1]] as [$h, $statut, $anomalies, $nonVisites]) {
            ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'vacation_id' => $v->id, 'agent_id' => $agent->id, 'debut' => $f($debut->addHours($h)), 'fin' => $f($debut->addHours($h)->addMinutes(30)),
                'statut' => $statut, 'nb_points' => 3, 'nb_ok' => 3 - $anomalies - $nonVisites, 'nb_anomalies' => $anomalies, 'nb_non_visites' => $nonVisites]);
        }
        $r = $this->ind->lire()['rondes'];
        self::assertSame([CarbonImmutable::now()->format('Y-m'), 75.0, 4, 3, 1, 3], [$r['mois'], $r['taux'], $r['attendues'], $r['completes'], $r['incompletes'], $r['anomalies']]);
        $this->connecter($this->directionB, $this->b);
        self::assertSame([null, 0], [$this->ind->lire()['rondes']['taux'], $this->ind->lire()['incidents']['ouverts']], 'isolation entre sociétés');
    }

    public function test_page_du_tableau_de_bord_et_droits(): void
    {
        $this->jeuIncidents();
        $page = $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk();
        $page->assertSee('Gardiennage (Sentinel)')->assertSee('Taux de réalisation')->assertSee('Critiques ouverts')->assertSee('Délai moyen de clôture')->assertSee('7,5 h')
            ->assertSee('Postes les plus concernés')->assertSee('Poste principal')->assertSee('Rondes incomplètes')->assertSee('Agents en service');
        $this->http($this->comptable, $this->a)->get('/operations/garde')->assertOk()->assertSee('Incidents');
        $this->http($this->lecteurGroupe, $this->a)->get('/operations/garde')->assertOk();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde')->assertOk()->assertDontSee('Poste principal')->assertSee('Gardiennage (Sentinel)');
        self::assertSame(2, DB::table('postes_garde_030')->where('societe_id', $this->a)->count());
    }
}
```

### FILE: tests/Feature/AgentsPostesGarde030FeatureTest.php | MODE: replace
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
        $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk()->assertSee('Gardiennage (Sentinel)');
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

### FILE: phpunit.fortitude031.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 031 — Gardiennage : rondes, incidents et tableau de bord">
        <file>tests/Unit/CalculRondes031UnitTest.php</file>
        <file>tests/Feature/RondesGarde031FeatureTest.php</file>
        <file>tests/Feature/IncidentsGarde031FeatureTest.php</file>
        <file>tests/Feature/IndicateursSentinel031FeatureTest.php</file>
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

### FILE: GUIDE_031_GARDIENNAGE_RONDES_INCIDENTS.md | MODE: create
````markdown
# Livraison 031 — Gardiennage (Sentinel) : rondes, incidents et tableau de bord

Seconde partie du module Sentinel. Prérequis : livraison 030.
Cette livraison **remplace 4 fichiers de la 030** (sauvegardés dans `.fortitude_backups`) : la page d'accueil du gardiennage (contrôleur et vue), le fournisseur de routes
et le test des agents et postes (titre de la page d'accueil). Elle ne nécessite ni script d'édition ni modification du menu.

## 1. Rondes
- Une **ronde** = un parcours rattaché à un poste, avec des **points de contrôle** (un par ligne, « libellé | repère », le repère — étiquette, QR, NFC — étant facultatif)
  et une **fréquence attendue** (15 à 720 minutes ; vide pour une ronde ponctuelle). Maximum 50 points.
- Un point retiré qui a déjà été contrôlé est **désactivé** (l'historique reste lisible) ; un point retiré puis rajouté est réactivé ; l'identité des points est conservée
  quand on les réordonne ou qu'on échange leurs repères.
- **Saisie d'une ronde réalisée** (direction, stock) : début, fin, agent, résultat de chaque point (conforme, anomalie, non visité), note obligatoire en cas d'anomalie,
  heure facultative par contrôle. **La ronde doit se situer pendant la présence pointée de l'agent** (vacation en cours ou terminée du même poste) : on ne peut pas
  déclarer une ronde faite par un agent absent. Un point non renseigné est compté « non visité ».
- Une ronde est **complète** si tous ses points ont été contrôlés (conformes ou en anomalie), **incomplète** sinon. Doublons sur une même plage refusés ;
  une ronde ne se saisit ni dans le futur, ni au-delà de 45 jours, ni sur plus de 8 heures.
- **Taux de réalisation** par mois, poste et ronde : une ronde est attendue par période complète de sa fréquence pendant la présence pointée (vacations terminées du mois) ;
  sont comptées les rondes complètes rattachées à ces vacations ; incomplètes et anomalies sont listées à part. Historique filtrable (poste, ronde, état, période, avec anomalie).

## 2. Incidents (main courante)
- Déclaration : poste, date et heure, **type** (intrusion, alarme, incendie, agression, dégradation, vol, malaise / secours, autre), **gravité** (mineure, majeure, critique),
  description factuelle, mesures prises ; rattachement facultatif à une vacation (l'incident doit tomber pendant la vacation, à 2 h près) ou à une ronde du même poste.
- Suivi : **mesures horodatées et jamais écrasées**, états ouvert → en suivi → clos. **Clore exige des mesures** ; clore ou rouvrir un incident **majeur ou critique est réservé à la direction**
  (un incident mineur peut être clos par la direction ou le stock).
- **Ticket d'intervention** : un clic ouvre, une seule fois, un ticket d'exploitation (référence `INC-n`, priorité urgente / haute / normale selon la gravité) rattaché au client, au site
  et au contrat du poste ; l'incident passe « en suivi ». Les délais d'intervention (SLA) de la livraison 029 s'appliquent alors au ticket.
- Liste filtrable (état, gravité, type, poste, période), les incidents ouverts les plus graves d'abord.

## 3. Tableau de bord Sentinel
La page « Gardiennage (Sentinel) » regroupe : la **présence** (agents en service, vacations du jour, à pourvoir, non pointées, habilitations, heures prestées), les **rondes du mois**
(taux de réalisation, rondes incomplètes, anomalies avec lien vers les rondes concernées) et les **incidents** (ouverts par gravité, déclarés ce mois, délai moyen de clôture sur 90 jours,
incidents critiques ouverts, postes les plus concernés sur 90 jours).

## Droits et protection des données
Mêmes droits que la 030 : consultation par les membres **directs** de la société ; gestion des rondes : direction ; saisie des rondes, déclaration et suivi des incidents : direction et stock ;
ouverture d'un ticket : droits d'écriture sur l'exploitation en plus. **Un prestataire en mandat n'a jamais accès** aux rondes ni aux incidents. Les textes de la main courante ne doivent
contenir ni donnée de santé, ni identité de tiers, ni code d'accès (rappel affiché sur la page).

## Installation
```cmd
php apply_patch.php livraison_031_gardiennage_rondes_incidents.md
php artisan migrate
php artisan optimize:clear
```
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (**supprime rondes, exécutions et incidents** ; les tickets déjà ouverts depuis des incidents restent).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude031.xml
vendor\bin\phpunit -c phpunit.fortitude030.xml
```

## Recette manuelle
1. Gardiennage > Rondes > Nouvelle ronde (poste, toutes les 2 h, quelques points « libellé | repère »).
2. Avoir une vacation terminée sur ce poste (030) ; « Saisir une ronde » en choisissant cette vacation et une plage pendant la présence : enregistrée « complète ».
3. Saisir une seconde ronde en laissant un point non renseigné : « incomplète » ; mettre une anomalie sans note : refus.
4. Essayer une ronde avant l'arrivée de l'agent : refus avec les heures de présence. Rondes > « Taux de réalisation » : attendues, complètes, taux du mois.
5. Gardiennage > Incidents > Déclarer un incident critique ; « Ouvrir un ticket d'intervention » : un ticket `INC-n` en priorité urgente apparaît dans les opérations.
6. Avec un compte stock : ajouter une mesure, passer en suivi, essayer de clore l'incident critique : refusé ; avec la direction : clôture possible après saisie d'une mesure.
7. La page d'accueil du gardiennage affiche le taux de rondes, les incidents ouverts et le délai moyen de clôture.

## Limites connues
- La saisie des rondes est faite par la direction ou le stock (compte rendu de l'agent) : pas de scan QR/NFC ni de géolocalisation, pas de saisie par l'agent lui-même.
- Le taux ne compte que les rondes **rattachées à une vacation** ; une ronde saisie sans vacation reste dans l'historique mais pas dans le taux.
- Pas encore de **véhicules** (patrouilles, interventions rapides) ni d'export de la main courante ; pas de notification automatique d'un incident critique (il est mis en évidence sur le tableau de bord).
- La fréquence est une moyenne : elle ne tient pas compte d'horaires de rondes imposés (ex. 22 h, 0 h, 2 h).
- Le garde-fou « droits d'écriture sur l'exploitation » à l'ouverture d'un ticket double aujourd'hui celui de la planification (tout rôle autorisé à planifier peut écrire) ; il est conservé au cas où les rôles évolueraient.
````
