# Livraison 029 — Planning, délais d'intervention et tableau de bord d'exploitation

Installation : voir GUIDE_029_PLANNING_SLA_TABLEAU_DE_BORD.md.
1. `php apply_patch.php livraison_029_planning_sla_tableau_de_bord.md`
2. `php artisan migrate`
3. `php apply_edits_029.php`
4. `php apply_nav_029.php`

### FILE: database/migrations/2026_11_12_029000_planning_sla_exploitation_029.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Planning des techniciens, délais d'intervention (SLA) et tableau de bord d'exploitation.
 * - tickets_services.resolu_le : date de résolution, posée automatiquement ; reconstituée ici pour les tickets déjà résolus
 *   à partir du journal d'audit (première résolution constatée), à défaut de la dernière modification.
 * - sla_operations_029 : cibles de délai par société et priorité (valeurs par défaut du code si aucune ligne).
 * - index de planification des interventions.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('tickets_services', static function (Blueprint $t): void {
            $t->dateTime('resolu_le')->nullable();
            $t->index(['societe_id', 'resolu_le'], 'ix_029_ticket_resolu');
        });
        DB::statement(<<<'SQL'
            UPDATE tickets_services t
            SET t.resolu_le = COALESCE(
                (SELECT MIN(a.created_at) FROM audit_log a
                  WHERE a.table_name = 'tickets_services' AND a.row_id = t.id AND a.action = 'update'
                    AND (a.apres LIKE '%"statut":"resolu"%' OR a.apres LIKE '%"statut":"ferme"%')),
                t.updated_at)
            WHERE t.statut IN ('resolu', 'ferme') AND t.resolu_le IS NULL
            SQL);

        Schema::table('interventions_services', static function (Blueprint $t): void {
            $t->index(['technicien_id', 'statut', 'date_prevue'], 'ix_029_planning');
        });
        // L'index composite sert désormais la clé étrangère technicien_id : l'éventuel index de remplacement d'un retour arrière précédent devient inutile.
        if (Schema::hasIndex('interventions_services', 'ix_029_technicien_retour')) {
            Schema::table('interventions_services', static function (Blueprint $t): void {
                $t->dropIndex('ix_029_technicien_retour');
            });
        }

        Schema::create('sla_operations_029', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('societe_id');
            $t->enum('priorite', ['normale', 'haute', 'urgente']);
            $t->unsignedSmallInteger('delai_prise_en_charge_h');
            $t->unsignedSmallInteger('delai_resolution_h');
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->useCurrent();
            $t->primary(['societe_id', 'priorite'], 'pk_029_sla');
            $t->foreign('societe_id', 'fk_029_sla_societe')->references('id')->on('societes');
            $t->foreign('updated_by', 'fk_029_sla_user')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE sla_operations_029 ADD CONSTRAINT chk_029_sla CHECK (delai_prise_en_charge_h BETWEEN 1 AND 720 AND delai_resolution_h BETWEEN 1 AND 8760 AND delai_prise_en_charge_h <= delai_resolution_h)');
    }

    public function down(): void
    {
        // Création de l'index composite, le moteur a retiré l'index implicite de la clé étrangère technicien_id : on le rétablit
        // avant de supprimer l'index composite (sinon la suppression est refusée et le retour arrière reste à moitié fait).
        if (! Schema::hasIndex('interventions_services', 'ix_029_technicien_retour')) {
            Schema::table('interventions_services', static function (Blueprint $t): void {
                $t->index('technicien_id', 'ix_029_technicien_retour');
            });
        }
        Schema::table('interventions_services', static function (Blueprint $t): void {
            $t->dropIndex('ix_029_planning');
        });
        Schema::table('tickets_services', static function (Blueprint $t): void {
            $t->dropIndex('ix_029_ticket_resolu');
            $t->dropColumn('resolu_le');
        });
        Schema::dropIfExists('sla_operations_029');
    }
};
```

### FILE: app/Support/CalculPlanning029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/** Calculs purs de planning et de délais (aucun accès base) : semaines, chevauchements, classement des délais d'intervention. */
final class CalculPlanning029
{
    /** Part du délai consommée à partir de laquelle un ticket ouvert est « à risque ». */
    public const SEUIL_RISQUE = 0.75;

    /** @return array{debut: string, fin: string, jours: list<string>, precedente: string, suivante: string} semaine du lundi au dimanche */
    public static function semaine(string $date): array
    {
        $lundi = CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY);
        $jours = [];
        for ($i = 0; $i < 7; $i++) {
            $jours[] = $lundi->addDays($i)->toDateString();
        }
        return ['debut' => $jours[0], 'fin' => $jours[6], 'jours' => $jours,
            'precedente' => $lundi->subWeek()->toDateString(), 'suivante' => $lundi->addWeek()->toDateString()];
    }

    public static function fin(string $debut, int $dureeMin): string
    {
        return CarbonImmutable::parse($debut)->addMinutes($dureeMin)->format('Y-m-d H:i:s');
    }

    /** Deux plages se chevauchent si l'une commence avant la fin de l'autre ; des plages qui se touchent ne se chevauchent pas. */
    public static function chevauche(string $debutA, int $dureeA, string $debutB, int $dureeB): bool
    {
        $a0 = CarbonImmutable::parse($debutA)->getTimestamp();
        $b0 = CarbonImmutable::parse($debutB)->getTimestamp();
        return $a0 < $b0 + $dureeB * 60 && $b0 < $a0 + $dureeA * 60;
    }

    /** « ok », « a_risque » (75 % du délai consommé) ou « en_retard » (délai dépassé) pour un ticket encore ouvert. */
    public static function classerSla(float $ecouleHeures, int $cibleHeures): string
    {
        if ($ecouleHeures > $cibleHeures) {
            return 'en_retard';
        }
        return $ecouleHeures >= $cibleHeures * self::SEUIL_RISQUE ? 'a_risque' : 'ok';
    }

    /** Arrondit à la prochaine tranche de 15 minutes (une heure pile reste inchangée). */
    public static function arrondirQuartHeure(CarbonImmutable $instant): CarbonImmutable
    {
        $instant = $instant->setSecond(0);
        $reste = ((int) $instant->format('i')) % 15;
        return $reste === 0 ? $instant : $instant->addMinutes(15 - $reste);
    }

    public static function heures(string $de, string $a): float
    {
        return round((CarbonImmutable::parse($a)->getTimestamp() - CarbonImmutable::parse($de)->getTimestamp()) / 3600, 1);
    }
}
```

### FILE: app/Services/PlanningTechniciens029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\InterventionService;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\CalculPlanning029 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning des techniciens. Règle : un technicien ne peut pas avoir deux interventions PLANIFIÉES qui se chevauchent,
 * toutes sociétés confondues (un prestataire sert plusieurs sociétés) ; le détail d'une autre société n'est jamais révélé.
 */
final class PlanningTechniciens029
{
    public const DEBUT_JOURNEE = '09:00:00';
    public const FIN_JOURNEE = '18:00:00';

    /** Première intervention planifiée du technicien qui chevauche [début, début + durée), hors $exclure. */
    public function conflit(?int $technicien, string $debut, int $dureeMin, ?int $exclure = null): ?object
    {
        if ($technicien === null) {
            return null;
        }
        $debut = CarbonImmutable::parse($debut)->format('Y-m-d H:i:s');
        $q = DB::table('interventions_services as i')->join('tickets_services as t', 't.id', '=', 'i.ticket_id')
            ->where('i.technicien_id', $technicien)->where('i.statut', 'planifiee')
            ->where('i.date_prevue', '<', Calcul::fin($debut, $dureeMin))
            ->whereRaw('DATE_ADD(i.date_prevue, INTERVAL i.duree_prevue_min MINUTE) > ?', [$debut]);
        if ($exclure !== null) {
            $q->where('i.id', '!=', $exclure);
        }
        return $q->orderBy('i.date_prevue')->first(['i.id', 'i.societe_id', 'i.date_prevue', 'i.duree_prevue_min', 't.reference']);
    }

    public function messageConflit(int $societe, object $c): string
    {
        $plage = CarbonImmutable::parse((string) $c->date_prevue)->format('H:i').' à '.CarbonImmutable::parse(Calcul::fin((string) $c->date_prevue, (int) $c->duree_prevue_min))->format('H:i');
        $jour = CarbonImmutable::parse((string) $c->date_prevue)->format('d/m/Y');
        return (int) $c->societe_id === $societe
            ? 'Le technicien est déjà planifié sur le ticket '.$c->reference.' le '.$jour.' de '.$plage.'.'
            : 'Le technicien est déjà planifié sur une intervention d’une autre société le '.$jour.' de '.$plage.'.';
    }

    /** Premier créneau libre à partir de 9 h le jour demandé (puis les jours suivants), dans la journée de 9 h à 18 h. */
    public function prochainCreneauLibre(?int $technicien, string $jour, int $dureeMin): string
    {
        $candidat = CarbonImmutable::parse($jour.' '.self::DEBUT_JOURNEE);
        if ($technicien === null) {
            return $candidat->format('Y-m-d H:i:s');
        }
        for ($essai = 0; $essai < 300; $essai++) {
            $finJournee = CarbonImmutable::parse($candidat->toDateString().' '.self::FIN_JOURNEE);
            if ($dureeMin <= 540 && $candidat->addMinutes($dureeMin) > $finJournee) {
                $candidat = CarbonImmutable::parse($candidat->addDay()->toDateString().' '.self::DEBUT_JOURNEE);
                continue;
            }
            $c = $this->conflit($technicien, $candidat->format('Y-m-d H:i:s'), $dureeMin);
            if ($c === null) {
                return $candidat->format('Y-m-d H:i:s');
            }
            $candidat = Calcul::arrondirQuartHeure(CarbonImmutable::parse(Calcul::fin((string) $c->date_prevue, (int) $c->duree_prevue_min)));
        }
        throw ValidationException::withMessages(['date_prevue' => 'Aucun créneau libre trouvé pour ce technicien.']);
    }

    /** @return \Illuminate\Support\Collection<int, object> membres de la société active */
    public function techniciens()
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id(Auth::user()))
            ->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }

    /** @param array{date_prevue?: string, technicien_id?: mixed, duree_prevue_min?: mixed} $d */
    public function deplacer(User $acteur, int $interventionId, array $d): InterventionService
    {
        abort_unless(AccesOperations::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        InterventionService::query()->findOrFail($interventionId); // 404 d'abord : une intervention d'une autre société n'existe pas
        $date = $this->dateHeure((string) ($d['date_prevue'] ?? ''));
        if (substr($date, 0, 10) < now()->toDateString()) {
            throw ValidationException::withMessages(['date_prevue' => 'Une intervention ne se déplace pas dans le passé.']);
        }
        $tech = ($d['technicien_id'] ?? null) === null || $d['technicien_id'] === '' ? null : (int) $d['technicien_id'];
        if ($tech !== null && ! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $tech)->exists()) {
            throw ValidationException::withMessages(['technicien_id' => 'Technicien introuvable dans cette société.']);
        }
        $duree = (int) ($d['duree_prevue_min'] ?? 60);
        if ($duree < 15 || $duree > 720) {
            throw ValidationException::withMessages(['duree_prevue_min' => 'Durée entre 15 et 720 minutes.']);
        }
        return DB::transaction(function () use ($societe, $interventionId, $date, $tech, $duree): InterventionService {
            $i = InterventionService::query()->whereKey($interventionId)->lockForUpdate()->firstOrFail();
            if ($i->statut !== 'planifiee') {
                throw ValidationException::withMessages(['intervention' => 'Seule une intervention planifiée se déplace.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['date_prevue' => $date, 'technicien_id' => $tech, 'duree_prevue_min' => $duree]);
            if ($i->isDirty()) {
                $i->save(); // l'observateur de planning refuse tout chevauchement
                DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'interventions_services', 'row_id' => (int) $i->id,
                    'action' => 'update', 'avant' => json_encode(['date_prevue' => $avant['date_prevue'], 'technicien_id' => $avant['technicien_id'], 'duree_prevue_min' => $avant['duree_prevue_min']], JSON_THROW_ON_ERROR),
                    'apres' => json_encode(['date_prevue' => $date, 'technicien_id' => $tech, 'duree_prevue_min' => $duree, 'replanifiee' => true], JSON_THROW_ON_ERROR)]);
            }
            return $i;
        });
    }

    /**
     * Semaine de planning de la société active : une ligne par technicien (et « non affectées »), une colonne par jour.
     *
     * @return array{semaine: array<string, mixed>, lignes: list<array<string, mixed>>, conflits: int, total: int}
     */
    public function semaine(string $date, ?int $technicienId = null): array
    {
        $semaine = Calcul::semaine($date);
        $t = 'interventions_services';
        $q = InterventionService::query()
            ->join('tickets_services as tk', 'tk.id', '=', $t.'.ticket_id')
            ->join('clients as c', 'c.id', '=', 'tk.client_id')
            ->leftJoin('sites_clients as s', 's.id', '=', 'tk.site_client_id')
            ->whereIn($t.'.statut', ['planifiee', 'terminee'])
            ->whereBetween($t.'.date_prevue', [$semaine['debut'].' 00:00:00', $semaine['fin'].' 23:59:59'])
            ->select($t.'.id', $t.'.ticket_id', $t.'.technicien_id', $t.'.date_prevue', $t.'.duree_prevue_min', $t.'.statut',
                'tk.reference', 'tk.objet', 'tk.type', 'tk.priorite', 'c.nom as client_nom', 's.nom as site_nom')
            ->orderBy($t.'.date_prevue')->orderBy($t.'.id');
        if ($technicienId !== null) {
            $q->where($t.'.technicien_id', $technicienId);
        }
        $parTech = [];
        foreach ($q->get() as $r) {
            $debut = CarbonImmutable::parse((string) $r->date_prevue);
            $parTech[$r->technicien_id === null ? 0 : (int) $r->technicien_id][] = [
                'id' => (int) $r->id, 'ticket_id' => (int) $r->ticket_id, 'reference' => $r->reference, 'objet' => $r->objet, 'type' => $r->type,
                'priorite' => $r->priorite, 'client' => $r->client_nom, 'site' => $r->site_nom, 'statut' => $r->statut,
                'jour' => $debut->toDateString(), 'debut' => $debut->format('Y-m-d H:i:s'), 'duree' => (int) $r->duree_prevue_min,
                'heure_debut' => $debut->format('H:i'), 'heure_fin' => $debut->addMinutes((int) $r->duree_prevue_min)->format('H:i'), 'conflit' => false];
        }
        $conflits = 0;
        foreach ($parTech as $id => &$cellules) {
            if ($id === 0) {
                continue;
            }
            foreach ($cellules as $i => $a) {
                foreach ($cellules as $j => $b) {
                    if ($i < $j && $a['statut'] === 'planifiee' && $b['statut'] === 'planifiee' && Calcul::chevauche($a['debut'], $a['duree'], $b['debut'], $b['duree'])) {
                        $cellules[$i]['conflit'] = $cellules[$j]['conflit'] = true;
                    }
                }
            }
            $conflits += count(array_filter($cellules, static fn (array $c): bool => $c['conflit']));
        }
        unset($cellules);
        $lignes = [];
        $total = 0;
        foreach ($this->techniciens() as $tech) {
            if ($technicienId !== null && (int) $tech->id !== $technicienId) {
                continue;
            }
            $lignes[] = $this->ligne((int) $tech->id, (string) $tech->nom, $parTech[(int) $tech->id] ?? [], $semaine['jours']);
            $total += count($parTech[(int) $tech->id] ?? []);
        }
        if ($technicienId === null && isset($parTech[0])) {
            $lignes[] = $this->ligne(0, 'Non affectées', $parTech[0], $semaine['jours']);
            $total += count($parTech[0]);
        }
        return ['semaine' => $semaine, 'lignes' => $lignes, 'conflits' => $conflits, 'total' => $total];
    }

    /** @param list<array<string, mixed>> $cellules @param list<string> $jours @return array<string, mixed> */
    private function ligne(int $id, string $nom, array $cellules, array $jours): array
    {
        $parJour = array_fill_keys($jours, []);
        foreach ($cellules as $c) {
            $parJour[$c['jour']][] = $c;
        }
        return ['technicien_id' => $id === 0 ? null : $id, 'nom' => $nom, 'jours' => $parJour, 'nombre' => count($cellules)];
    }

    private function dateHeure(string $valeur): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, $valeur);
            if ($d !== false && $d->format($format) === $valeur) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages(['date_prevue' => 'Date et heure invalides.']);
    }
}
```

### FILE: app/Services/SlaOperations029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\TicketService;
use App\Models\User;
use App\Support\AccesGroupe017;
use App\Support\CalculPlanning029 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Délais d'intervention (SLA) par priorité, en heures calendaires depuis la création du ticket :
 *  - prise en charge = première intervention planifiée ou réalisée (hors annulée) ;
 *  - résolution = passage du ticket à « résolu » (ou fermé).
 * Cibles par défaut dans le code, modifiables par société (direction). Aucune notification : les retards sont affichés.
 */
final class SlaOperations029
{
    public const PRIORITES = ['normale' => 'Normale', 'haute' => 'Haute', 'urgente' => 'Urgente'];
    /** @var array<string, array{prise_en_charge: int, resolution: int}> heures */
    public const DEFAUTS = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48],
        'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];

    public static function peutConfigurer(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (AccesGroupe017::administrer($user)) {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', SocieteActive::id($user))->where('role', 'direction')->whereNull('mandat_id')->exists();
    }

    /** @return array<string, array{prise_en_charge: int, resolution: int, personnalise: bool}> */
    public function cibles(int $societe): array
    {
        $cibles = [];
        foreach (self::DEFAUTS as $p => $d) {
            $cibles[$p] = $d + ['personnalise' => false];
        }
        foreach (DB::table('sla_operations_029')->where('societe_id', $societe)->get() as $l) {
            $cibles[$l->priorite] = ['prise_en_charge' => (int) $l->delai_prise_en_charge_h, 'resolution' => (int) $l->delai_resolution_h, 'personnalise' => true];
        }
        return $cibles;
    }

    /** @param array<string, array{prise_en_charge?: mixed, resolution?: mixed}> $d */
    public function enregistrer(User $acteur, array $d): void
    {
        abort_unless(self::peutConfigurer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $lignes = [];
        foreach (array_keys(self::PRIORITES) as $p) {
            $pec = $d[$p]['prise_en_charge'] ?? null;
            $res = $d[$p]['resolution'] ?? null;
            if (! is_numeric($pec) || (int) $pec != $pec || $pec < 1 || $pec > 720) {
                throw ValidationException::withMessages([$p.'.prise_en_charge' => 'Prise en charge : entre 1 et 720 heures.']);
            }
            if (! is_numeric($res) || (int) $res != $res || $res < 1 || $res > 8760) {
                throw ValidationException::withMessages([$p.'.resolution' => 'Résolution : entre 1 et 8760 heures.']);
            }
            if ((int) $pec > (int) $res) {
                throw ValidationException::withMessages([$p.'.resolution' => 'Le délai de résolution ne peut pas être inférieur à celui de prise en charge.']);
            }
            $lignes[$p] = ['prise_en_charge' => (int) $pec, 'resolution' => (int) $res];
        }
        DB::transaction(function () use ($acteur, $societe, $lignes): void {
            $avant = $this->cibles($societe);
            foreach ($lignes as $p => $l) {
                DB::table('sla_operations_029')->updateOrInsert(['societe_id' => $societe, 'priorite' => $p],
                    ['delai_prise_en_charge_h' => $l['prise_en_charge'], 'delai_resolution_h' => $l['resolution'], 'updated_by' => $acteur->id, 'updated_at' => now()]);
            }
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'sla_operations_029', 'row_id' => $societe, 'action' => 'update',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($lignes, JSON_THROW_ON_ERROR)]);
        });
    }

    /**
     * État SLA d'un ticket : { priorite, clos, prise_en_charge: {cible_h, ecoule_h, etat, limite}, resolution: {…} }.
     * États : ok, a_risque, en_retard (ticket ouvert) ; respecte, depasse (réalisé) ; sans_objet (clos sans intervention).
     *
     * @return array<string, mixed>|null
     */
    public function etatTicket(int $ticketId, ?CarbonImmutable $maintenant = null): ?array
    {
        $t = TicketService::query()->find($ticketId);
        if ($t === null) {
            return null;
        }
        $premiere = DB::table('interventions_services')->where('ticket_id', $t->id)->where('statut', '!=', 'annulee')->min('created_at');
        return $this->etat($t->getAttributes() + ['premiere_intervention' => $premiere], $this->cibles((int) $t->societe_id), $maintenant ?? CarbonImmutable::now());
    }

    /**
     * Tickets ouverts avec leur état SLA, les plus en retard d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function ouverts(?CarbonImmutable $maintenant = null, int $limite = 2000): array
    {
        $maintenant ??= CarbonImmutable::now();
        $societe = SocieteActive::id(Auth::user());
        $cibles = $this->cibles($societe);
        $lignes = TicketService::query()->whereIn('statut', ['ouvert', 'en_cours'])
            ->selectRaw('tickets_services.*, (SELECT MIN(i.created_at) FROM interventions_services i WHERE i.ticket_id = tickets_services.id AND i.statut <> \'annulee\') AS premiere_intervention')
            ->orderBy('created_at')->limit($limite)->get();
        $sortie = [];
        foreach ($lignes as $t) {
            $e = $this->etat($t->getAttributes(), $cibles, $maintenant);
            $sortie[] = $e + ['ticket_id' => (int) $t->id, 'reference' => $t->reference, 'objet' => $t->objet, 'type' => $t->type, 'cree_le' => (string) $t->created_at];
        }
        $poids = ['en_retard' => 0, 'a_risque' => 1, 'ok' => 2];
        usort($sortie, static fn (array $a, array $b): int => [$poids[$a['pire']], $a['cree_le']] <=> [$poids[$b['pire']], $b['cree_le']]);
        return $sortie;
    }

    /**
     * @param array<string, mixed> $t attributs du ticket + premiere_intervention
     * @param array<string, array{prise_en_charge: int, resolution: int, personnalise?: bool}> $cibles
     * @return array<string, mixed>
     */
    private function etat(array $t, array $cibles, CarbonImmutable $maintenant): array
    {
        $priorite = isset($cibles[$t['priorite']]) ? (string) $t['priorite'] : 'normale';
        $cible = $cibles[$priorite];
        $cree = (string) $t['created_at'];
        $clos = in_array($t['statut'], ['resolu', 'ferme'], true);
        $maintenantTexte = $maintenant->format('Y-m-d H:i:s');
        $limite = static fn (int $h): string => CarbonImmutable::parse($cree)->addHours($h)->format('Y-m-d H:i:s');

        $premiere = $t['premiere_intervention'] ?? null;
        if ($premiere !== null) {
            $ecoule = Calcul::heures($cree, (string) $premiere);
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => $ecoule, 'etat' => $ecoule <= $cible['prise_en_charge'] ? 'respecte' : 'depasse', 'limite' => $limite($cible['prise_en_charge'])];
        } elseif ($clos) {
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => null, 'etat' => 'sans_objet', 'limite' => $limite($cible['prise_en_charge'])];
        } else {
            $ecoule = Calcul::heures($cree, $maintenantTexte);
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => $ecoule, 'etat' => Calcul::classerSla($ecoule, $cible['prise_en_charge']), 'limite' => $limite($cible['prise_en_charge'])];
        }
        if ($clos) {
            $fin = (string) ($t['resolu_le'] ?? $t['updated_at'] ?? $maintenantTexte);
            $ecoule = Calcul::heures($cree, $fin);
            $res = ['cible_h' => $cible['resolution'], 'ecoule_h' => $ecoule, 'etat' => $ecoule <= $cible['resolution'] ? 'respecte' : 'depasse', 'limite' => $limite($cible['resolution'])];
        } else {
            $ecoule = Calcul::heures($cree, $maintenantTexte);
            $res = ['cible_h' => $cible['resolution'], 'ecoule_h' => $ecoule, 'etat' => Calcul::classerSla($ecoule, $cible['resolution']), 'limite' => $limite($cible['resolution'])];
        }
        $rang = ['en_retard' => 0, 'a_risque' => 1, 'ok' => 2];
        $pire = 'ok';
        foreach ([$pec['etat'], $res['etat']] as $e) {
            if (isset($rang[$e]) && $rang[$e] < $rang[$pire]) {
                $pire = $e;
            }
        }
        return ['priorite' => $priorite, 'clos' => $clos, 'prise_en_charge' => $pec, 'resolution' => $res, 'pire' => $pire];
    }
}
```

### FILE: app/Services/TableauBordExploitation029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\InterventionService;
use App\Models\TicketService;
use App\Support\CalculPlanning029 as Calcul;
use Carbon\CarbonImmutable;

/** Tableau de bord d'exploitation de la société active : file de travail du moment et résultats sur une période glissante. */
final class TableauBordExploitation029
{
    public const PERIODES = [30, 90, 180, 365];

    /** @return array<string, mixed> */
    public function lire(int $jours = 90, ?CarbonImmutable $maintenant = null): array
    {
        $maintenant ??= CarbonImmutable::now();
        $debut = $maintenant->subDays($jours)->startOfDay()->format('Y-m-d H:i:s');
        $sla = app(SlaOperations029::class);
        $ouverts = $sla->ouverts($maintenant);
        $enRetard = array_values(array_filter($ouverts, static fn (array $o): bool => $o['pire'] === 'en_retard'));
        $aRisque = array_values(array_filter($ouverts, static fn (array $o): bool => $o['pire'] === 'a_risque'));
        $semaine = Calcul::semaine($maintenant->toDateString());
        $planifiees = static fn () => InterventionService::query()->where('statut', 'planifiee');

        // Tickets résolus sur la période : délai moyen, respect des délais, résolution au premier passage.
        $cibles = $sla->cibles((int) \App\Support\SocieteActive::id(\Illuminate\Support\Facades\Auth::user()));
        $resolus = TicketService::query()->whereNotNull('resolu_le')->where('resolu_le', '>=', $debut)->get(['id', 'priorite', 'created_at', 'resolu_le']);
        $delais = [];
        $respectes = 0;
        foreach ($resolus as $t) {
            $h = Calcul::heures((string) $t->created_at, (string) $t->resolu_le);
            $delais[] = $h;
            $respectes += $h <= ($cibles[$t->priorite]['resolution'] ?? $cibles['normale']['resolution']) ? 1 : 0;
        }
        $terminees = $resolus->isEmpty() ? collect() : InterventionService::query()->whereIn('ticket_id', $resolus->pluck('id'))->where('statut', 'terminee')
            ->groupBy('ticket_id')->selectRaw('ticket_id, COUNT(*) AS n')->pluck('n', 'ticket_id');
        $premierPassage = $terminees->filter(static fn ($n): bool => (int) $n === 1)->count();

        $pc = InterventionService::query()->join('tickets_services as tk', 'tk.id', '=', 'interventions_services.ticket_id')
            ->where('interventions_services.statut', 'terminee')->where('interventions_services.date_realisation', '>=', $debut)
            ->selectRaw("COALESCE(SUM(tk.type = 'maintenance'), 0) AS p, COALESCE(SUM(tk.type <> 'maintenance'), 0) AS c")->first();
        $parTech = InterventionService::query()->leftJoin('users as u', 'u.id', '=', 'interventions_services.technicien_id')
            ->where('interventions_services.statut', 'terminee')->where('interventions_services.date_realisation', '>=', $debut)
            ->whereNotNull('interventions_services.heure_arrivee')->whereNotNull('interventions_services.heure_depart')
            ->groupBy('interventions_services.technicien_id', 'u.nom')
            ->selectRaw('u.nom AS technicien, COUNT(*) AS interventions, SUM(TIMESTAMPDIFF(MINUTE, interventions_services.heure_arrivee, interventions_services.heure_depart)) AS minutes')
            ->orderByDesc('minutes')->limit(10)->get();
        $totalInterventionsMesurees = (int) $parTech->sum('interventions');
        $totalMinutes = (int) $parTech->sum('minutes');

        $parc = app(ParcEquipements028::class)->indicateurs();
        $visites = app(MaintenancePreventive028::class)->aPlanifier()->get();
        $preventif = (int) $pc->p;
        $correctif = (int) $pc->c;

        return [
            'jours' => $jours, 'debut' => substr($debut, 0, 10),
            'tickets_ouverts' => count($ouverts), 'retard_sla' => count($enRetard), 'a_risque' => count($aRisque),
            'tickets_critiques' => array_slice(array_merge($enRetard, $aRisque), 0, 10),
            'interventions' => [
                'aujourdhui' => $planifiees()->whereBetween('date_prevue', [$maintenant->toDateString().' 00:00:00', $maintenant->toDateString().' 23:59:59'])->count(),
                'semaine' => $planifiees()->whereBetween('date_prevue', [$semaine['debut'].' 00:00:00', $semaine['fin'].' 23:59:59'])->count(),
                'en_retard' => $planifiees()->where('date_prevue', '<', $maintenant->format('Y-m-d H:i:s'))->count(),
            ],
            'periode' => [
                'crees' => TicketService::query()->where('created_at', '>=', $debut)->count(), 'resolus' => count($delais),
                'delai_moyen_h' => $delais === [] ? null : round(array_sum($delais) / count($delais), 1),
                'sla_respecte_pct' => $delais === [] ? null : round($respectes * 100 / count($delais), 1),
                'premier_passage_pct' => $terminees->isEmpty() ? null : round($premierPassage * 100 / $terminees->count(), 1),
                'premier_passage_base' => $terminees->count(),
            ],
            'repartition' => ['preventif' => $preventif, 'correctif' => $correctif,
                'part_preventif_pct' => $preventif + $correctif === 0 ? null : round($preventif * 100 / ($preventif + $correctif), 1)],
            'terrain' => ['duree_moyenne_min' => $totalInterventionsMesurees === 0 ? null : round($totalMinutes / $totalInterventionsMesurees, 1),
                'mesurees' => $totalInterventionsMesurees, 'par_technicien' => $parTech->map(static fn ($r): array => ['technicien' => $r->technicien ?? 'Non affecté',
                    'interventions' => (int) $r->interventions, 'heures' => round((int) $r->minutes / 60, 1)])->all()],
            'parc' => $parc + ['visites_a_planifier' => $visites->count(), 'visites_en_retard' => $visites->where('en_retard', 1)->count()],
        ];
    }
}
```

### FILE: app/Services/MaintenancePreventive028.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\SuiviOperations;
use App\Models\InterventionService;
use App\Models\PlanMaintenance;
use App\Models\TicketService;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maintenance préventive. Aucune tâche planifiée : la liste « visites à planifier » est CALCULÉE à chaque lecture.
 * Une visite générée = un ticket de maintenance + une intervention planifiée, rattachés à l'échéance du plan (une seule fois par échéance).
 * À la réalisation de l'intervention, le plan avance tout seul à l'échéance suivante, calculée depuis l'échéance d'origine (sans dérive).
 */
final class MaintenancePreventive028
{
    public const PAS_MOIS = ['mensuel' => 1, 'trimestriel' => 3, 'semestriel' => 6, 'annuel' => 12];

    // ------------------------------------------------------------------ lecture

    public function plans(): Builder
    {
        $t = 'plans_maintenance';
        return PlanMaintenance::query()
            ->join('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->join('sites_clients as s', static fn ($j) => $j->on('s.id', '=', $t.'.site_client_id')->on('s.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('contrats_clients as k', static fn ($j) => $j->on('k.id', '=', $t.'.contrat_id')->on('k.societe_id', '=', $t.'.societe_id'))
            ->select($t.'.*', 'c.nom as client_nom', 's.nom as site_nom', 'k.reference as contrat_reference', 'k.statut as contrat_statut')
            ->orderByDesc($t.'.actif')->orderBy($t.'.prochaine_visite')->orderBy($t.'.id');
    }

    /** Plans actifs dont l'échéance entre dans la fenêtre de préavis et qui n'ont pas encore de visite générée pour cette échéance. */
    public function aPlanifier(): Builder
    {
        $t = 'plans_maintenance';
        $aujourdhui = now()->toDateString();
        return $this->plans()->reorder()
            ->where($t.'.actif', 1)
            ->where(static fn ($w) => $w->whereNull($t.'.contrat_id')->orWhere('k.statut', 'actif'))
            ->whereRaw($t.'.prochaine_visite <= DATE_ADD(?, INTERVAL '.$t.'.preavis_jours DAY)', [$aujourdhui])
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('visites_maintenance_028 as v')
                ->whereColumn('v.plan_id', $t.'.id')->whereColumn('v.echeance', $t.'.prochaine_visite'))
            ->selectRaw($t.'.prochaine_visite < ? AS en_retard', [$aujourdhui])
            ->orderBy($t.'.prochaine_visite')->orderBy($t.'.id');
    }

    /** @return list<object> visites générées (récentes d'abord) pour la société active */
    public function visites(int $limite = 100): array
    {
        return DB::table('visites_maintenance_028 as v')
            ->join('plans_maintenance as p', 'p.id', '=', 'v.plan_id')->join('tickets_services as t', 't.id', '=', 'v.ticket_id')
            ->join('clients as c', 'c.id', '=', 'p.client_id')
            ->where('v.societe_id', SocieteActive::id(Auth::user()))->orderByDesc('v.id')->limit($limite)
            ->get(['v.echeance', 'v.statut', 'v.realisee_le', 'v.ticket_id', 't.reference', 'p.objet', 'c.nom as client_nom'])->all();
    }

    public static function suivante(string $echeance, string $periodicite, string $apres): string
    {
        $pas = self::PAS_MOIS[$periodicite] ?? throw new \InvalidArgumentException('Périodicité inconnue.');
        $base = \Carbon\CarbonImmutable::parse($echeance);
        $k = 1;
        do {
            $suivante = $base->addMonthsNoOverflow($pas * $k)->toDateString();
            $k++;
        } while ($suivante <= $apres && $k < 1200);
        return $suivante;
    }

    // ------------------------------------------------------------------ plans

    /** @param array<string, mixed> $d */
    public function modifierPlan(User $acteur, int $id, array $d): PlanMaintenance
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $objet = trim((string) ($d['objet'] ?? ''));
        if ($objet === '' || mb_strlen($objet) > 200) {
            throw ValidationException::withMessages(['objet' => 'Objet obligatoire (200 caractères maximum).']);
        }
        $periodicite = (string) ($d['periodicite'] ?? '');
        if (! isset(self::PAS_MOIS[$periodicite])) {
            throw ValidationException::withMessages(['periodicite' => 'Périodicité inconnue.']);
        }
        $prochaine = $this->date((string) ($d['prochaine_visite'] ?? ''), 'prochaine_visite');
        $preavis = (int) ($d['preavis_jours'] ?? 14);
        if ($preavis < 0 || $preavis > 90) {
            throw ValidationException::withMessages(['preavis_jours' => 'Préavis entre 0 et 90 jours.']);
        }
        $duree = (int) ($d['duree_visite_min'] ?? 90);
        if ($duree < 15 || $duree > 720) {
            throw ValidationException::withMessages(['duree_visite_min' => 'Durée entre 15 et 720 minutes.']);
        }
        $tech = ($d['technicien_defaut_id'] ?? null) === null || $d['technicien_defaut_id'] === '' ? null : (int) $d['technicien_defaut_id'];
        if ($tech !== null && ! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $tech)->exists()) {
            throw ValidationException::withMessages(['technicien_defaut_id' => 'Technicien introuvable dans cette société.']);
        }
        return DB::transaction(function () use ($societe, $id, $objet, $periodicite, $prochaine, $preavis, $duree, $tech, $d): PlanMaintenance {
            $plan = PlanMaintenance::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $avant = $plan->getAttributes();
            $obs = isset($d['observations']) ? trim((string) $d['observations']) : $plan->observations;
            $plan->forceFill(['objet' => $objet, 'periodicite' => $periodicite, 'prochaine_visite' => $prochaine, 'preavis_jours' => $preavis,
                'duree_visite_min' => $duree, 'technicien_defaut_id' => $tech, 'observations' => $obs === '' ? null : $obs]);
            if ($plan->isDirty()) {
                $plan->save();
                $this->auditer($societe, 'plans_maintenance', (int) $plan->id, 'update', $avant, $plan->getAttributes());
            }
            return $plan;
        });
    }

    public function basculer(User $acteur, int $id, bool $actif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id, $actif): void {
            $plan = PlanMaintenance::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $plan->actif === $actif) {
                return;
            }
            $avant = $plan->getAttributes();
            $plan->forceFill(['actif' => $actif ? 1 : 0])->save();
            $this->auditer($societe, 'plans_maintenance', (int) $plan->id, 'update', $avant, $plan->getAttributes());
        });
    }

    // ------------------------------------------------------------------ génération

    /** @param array{date_prevue?: string, technicien_id?: mixed} $d */
    public function generer(User $acteur, int $planId, array $d): TicketService
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $datePrevue = $this->datetime((string) ($d['date_prevue'] ?? ''), 'date_prevue');
        if (substr($datePrevue, 0, 10) < now()->toDateString()) {
            throw ValidationException::withMessages(['date_prevue' => 'La visite ne peut pas être planifiée dans le passé.']);
        }
        $tech = ($d['technicien_id'] ?? null) === null || $d['technicien_id'] === '' ? null : (int) $d['technicien_id'];
        if ($tech !== null && ! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $tech)->exists()) {
            throw ValidationException::withMessages(['technicien_id' => 'Technicien introuvable dans cette société.']);
        }
        return DB::transaction(function () use ($acteur, $societe, $planId, $datePrevue, $tech): TicketService {
            $plan = PlanMaintenance::query()->whereKey($planId)->lockForUpdate()->firstOrFail();
            if (! $plan->actif) {
                throw ValidationException::withMessages(['plan' => 'Ce plan est suspendu.']);
            }
            if ($plan->contrat_id !== null && DB::table('contrats_clients')->where('societe_id', $societe)->where('id', $plan->contrat_id)->value('statut') !== 'actif') {
                throw ValidationException::withMessages(['plan' => 'Le contrat lié à ce plan n’est pas actif : aucune visite à générer.']);
            }
            $echeance = (string) $plan->prochaine_visite;
            if (DB::table('visites_maintenance_028')->where('plan_id', $plan->id)->where('echeance', $echeance)->exists()) {
                throw ValidationException::withMessages(['plan' => 'La visite du '.$echeance.' est déjà générée pour ce plan.']);
            }
            $planning = app(PlanningTechniciens029::class);
            $conflit = $planning->conflit($tech, $datePrevue, (int) $plan->duree_visite_min);
            if ($conflit !== null) {
                throw ValidationException::withMessages(['date_prevue' => $planning->messageConflit($societe, $conflit)]);
            }
            $ops = app(SuiviOperations::class);
            $ticket = $ops->creerTicket([
                'client_id' => (int) $plan->client_id, 'site_client_id' => (int) $plan->site_client_id,
                'contrat_id' => $plan->contrat_id === null ? null : (int) $plan->contrat_id,
                'reference' => 'PM-'.$plan->id.'-'.str_replace('-', '', $echeance), 'type' => 'maintenance', 'priorite' => 'normale',
                'objet' => mb_substr('Visite préventive — '.$plan->objet, 0, 200),
                'description' => 'Visite préventive prévue le '.$echeance.' (plan de maintenance n°'.$plan->id.', périodicité '.$plan->periodicite.').',
                'date_demande' => now()->toDateString(),
            ]);
            $intervention = $ops->planifierIntervention($ticket, ['technicien_id' => $tech, 'date_prevue' => $datePrevue]);
            $intervention->forceFill(['duree_prevue_min' => (int) $plan->duree_visite_min])->save();
            $id = DB::table('visites_maintenance_028')->insertGetId(['societe_id' => $societe, 'plan_id' => $plan->id, 'echeance' => $echeance,
                'ticket_id' => $ticket->id, 'statut' => 'planifiee', 'created_by' => $acteur->id]);
            $this->auditer($societe, 'visites_maintenance_028', $id, 'create', null, ['plan' => $plan->id, 'echeance' => $echeance, 'ticket' => $ticket->reference]);
            return $ticket;
        });
    }

    /** Génère toutes les visites dues (échéance ou lendemain, premier créneau libre dès 9 h du technicien par défaut du plan). @return array{generees: int, echecs: list<string>} */
    public function genererToutes(User $acteur): array
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $generees = 0;
        $echecs = [];
        foreach ($this->aPlanifier()->get() as $plan) {
            $jour = max((string) $plan->prochaine_visite, now()->addDay()->toDateString());
            $tech = $plan->technicien_defaut_id !== null && DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $plan->technicien_defaut_id)->exists()
                ? (int) $plan->technicien_defaut_id : null;
            try {
                // Plusieurs visites pour le même technicien : créneaux successifs, sans chevauchement.
                $creneau = app(PlanningTechniciens029::class)->prochainCreneauLibre($tech, $jour, (int) $plan->duree_visite_min);
                $this->generer($acteur, (int) $plan->id, ['date_prevue' => $creneau, 'technicien_id' => $tech]);
                $generees++;
            } catch (ValidationException $e) {
                $echecs[] = $plan->objet.' : '.implode(' ', array_merge(...array_values($e->errors())));
            }
        }
        return ['generees' => $generees, 'echecs' => $echecs];
    }

    // ------------------------------------------------------------------ réactions automatiques (observateurs)

    /** Intervention terminée : la visite correspondante est réalisée et le plan passe à l'échéance suivante. */
    public function apresIntervention(InterventionService $i): void
    {
        $visite = DB::table('visites_maintenance_028')->where('societe_id', $i->societe_id)->where('ticket_id', $i->ticket_id)
            ->where('statut', 'planifiee')->lockForUpdate()->first();
        if ($visite === null) {
            return;
        }
        $date = substr((string) $i->date_realisation, 0, 10);
        DB::table('visites_maintenance_028')->where('id', $visite->id)->update(['statut' => 'realisee', 'realisee_le' => $date]);
        $this->avancerPlan((int) $i->societe_id, $visite, $date, 'réalisée');
    }

    /** Ticket de visite clos sans intervention réalisée : la visite est annulée et le plan passe au cycle suivant. */
    public function apresTicketClos(TicketService $t): void
    {
        $visite = DB::table('visites_maintenance_028')->where('societe_id', $t->societe_id)->where('ticket_id', $t->id)
            ->where('statut', 'planifiee')->lockForUpdate()->first();
        if ($visite === null) {
            return;
        }
        DB::table('visites_maintenance_028')->where('id', $visite->id)->update(['statut' => 'annulee']);
        $this->avancerPlan((int) $t->societe_id, $visite, now()->toDateString(), 'annulée (ticket clos sans intervention)');
    }

    private function avancerPlan(int $societe, object $visite, string $apres, string $motif): void
    {
        $plan = DB::table('plans_maintenance')->where('societe_id', $societe)->where('id', $visite->plan_id)->lockForUpdate()->first();
        if ($plan === null || (string) $plan->prochaine_visite !== (string) $visite->echeance) {
            return; // échéance déjà modifiée à la main : on ne l'écrase pas.
        }
        $suivante = self::suivante((string) $visite->echeance, (string) $plan->periodicite, $apres);
        DB::table('plans_maintenance')->where('id', $plan->id)->update(['prochaine_visite' => $suivante, 'updated_at' => now()]);
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'plans_maintenance', 'row_id' => (int) $plan->id,
            'action' => 'update', 'avant' => json_encode(['prochaine_visite' => $plan->prochaine_visite], JSON_THROW_ON_ERROR),
            'apres' => json_encode(['prochaine_visite' => $suivante, 'visite' => $motif], JSON_THROW_ON_ERROR)]);
    }

    // ------------------------------------------------------------------ interne

    private function exiger(User $acteur): void
    {
        abort_unless(AccesOperations::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    private function datetime(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, $valeur);
            if ($d !== false && $d->format($format) === $valeur) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
```

### FILE: app/Observers/InterventionPlanningObserver029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Observers;

use App\Models\InterventionService;
use App\Services\PlanningTechniciens029;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Refuse tout chevauchement d'interventions planifiées pour un même technicien, quel que soit l'écran (planification du ticket,
 * génération de visites, planning). Ne s'applique qu'aux créations et aux changements de créneau, de technicien, de durée ou de statut.
 */
final class InterventionPlanningObserver029
{
    public function creating(InterventionService $i): void
    {
        $this->verifier($i);
    }

    public function updating(InterventionService $i): void
    {
        if ($i->isDirty(['date_prevue', 'technicien_id', 'duree_prevue_min', 'statut'])) {
            $this->verifier($i);
        }
    }

    private function verifier(InterventionService $i): void
    {
        // À la création, l'état n'est pas encore renseigné : la valeur par défaut de la base est « planifiée ».
        if (($i->statut ?? 'planifiee') !== 'planifiee' || $i->technicien_id === null || $i->date_prevue === null || ! Schema::hasColumn('interventions_services', 'duree_prevue_min')) {
            return;
        }
        $planning = app(PlanningTechniciens029::class);
        $conflit = $planning->conflit((int) $i->technicien_id, (string) $i->date_prevue, (int) ($i->duree_prevue_min ?? 60), $i->exists ? (int) $i->id : null);
        if ($conflit !== null) {
            throw ValidationException::withMessages(['date_prevue' => $planning->messageConflit((int) $i->societe_id, $conflit)]);
        }
    }
}
```

### FILE: app/Observers/TicketObserver029.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Observers;

use App\Models\TicketService;
use Illuminate\Support\Facades\Schema;

/** Date de résolution : posée à la première résolution ou fermeture, effacée si le ticket est rouvert. */
final class TicketObserver029
{
    public function updating(TicketService $ticket): void
    {
        if (! $ticket->isDirty('statut') || ! Schema::hasColumn('tickets_services', 'resolu_le')) {
            return;
        }
        if (in_array($ticket->statut, ['resolu', 'ferme'], true)) {
            $ticket->resolu_le ??= now()->format('Y-m-d H:i:s');
        } elseif (in_array($ticket->statut, ['ouvert', 'en_cours'], true)) {
            $ticket->resolu_le = null;
        }
    }
}
```

### FILE: app/Providers/Exploitation028ServiceProvider.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use App\Models\InterventionService;
use App\Models\TicketService;
use App\Observers\InterventionObserver028;
use App\Observers\InterventionPlanningObserver029;
use App\Observers\TicketObserver028;
use App\Observers\TicketObserver029;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Exploitation terrain (028) et planning / délais (029) : routes et règles automatiques, sans toucher au bootstrap de l'application. */
final class Exploitation028ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        InterventionService::observe(InterventionObserver028::class);
        TicketService::observe(TicketObserver028::class);
        InterventionService::observe(InterventionPlanningObserver029::class);
        TicketService::observe(TicketObserver029::class);
        if (! $this->app->routesAreCached()) {
            foreach (['exploitation028.php', 'exploitation029.php'] as $fichier) {
                if (is_file(base_path('routes/'.$fichier))) {
                    Route::middleware('web')->group(base_path('routes/'.$fichier));
                }
            }
        }
    }
}
```

### FILE: app/Http/Requests/DeplacerIntervention029Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DeplacerIntervention029Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        $s = SocieteActive::id($this->user());
        return [
            'date_prevue' => ['required', 'date_format:Y-m-d\TH:i'],
            'technicien_id' => ['nullable', 'integer', Rule::exists('user_societes', 'user_id')->where('societe_id', $s)],
            'duree_prevue_min' => ['required', 'integer', 'between:15,720'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
```

### FILE: app/Http/Requests/ConfigurerSla029Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\SlaOperations029;
use Illuminate\Foundation\Http\FormRequest;

final class ConfigurerSla029Request extends FormRequest
{
    public function authorize(): bool
    {
        return SlaOperations029::peutConfigurer($this->user());
    }

    public function rules(): array
    {
        $r = [];
        foreach (array_keys(SlaOperations029::PRIORITES) as $p) {
            $r['sla.'.$p.'.prise_en_charge'] = ['required', 'integer', 'between:1,720'];
            $r['sla.'.$p.'.resolution'] = ['required', 'integer', 'between:1,8760'];
        }
        return $r + ['sla' => ['required', 'array']];
    }
}
```

### FILE: app/Http/Controllers/PlanningTechniciens029Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DeplacerIntervention029Request;
use App\Models\InterventionService;
use App\Services\PlanningTechniciens029;
use App\Support\AccesOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PlanningTechniciens029Controller extends Controller
{
    public function index(Request $request, PlanningTechniciens029 $planning): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        $f = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'technicien_id' => ['nullable', 'integer']]);
        $date = $f['date'] ?? now()->toDateString();
        return view('exploitation029.planning', [
            'planning' => $planning->semaine($date, isset($f['technicien_id']) ? (int) $f['technicien_id'] : null),
            'techniciens' => $planning->techniciens(), 'technicienId' => $f['technicien_id'] ?? null,
            'peutEcrire' => AccesOperations::ecrire($request->user()), 'aujourdhui' => now()->toDateString(),
        ]);
    }

    public function deplacer(DeplacerIntervention029Request $request, InterventionService $intervention, PlanningTechniciens029 $planning): RedirectResponse
    {
        $v = $request->validated();
        $planning->deplacer($request->user(), (int) $intervention->id, $v);
        return redirect()->route('operations.planning.index', array_filter(['date' => $v['date'] ?? substr((string) $intervention->date_prevue, 0, 10)]))
            ->with('succes', 'Intervention replanifiée.');
    }
}
```

### FILE: app/Http/Controllers/SlaOperations029Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConfigurerSla029Request;
use App\Services\SlaOperations029;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SlaOperations029Controller extends Controller
{
    public function edit(Request $request, SlaOperations029 $sla): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        return view('exploitation029.sla', ['cibles' => $sla->cibles(SocieteActive::id($request->user())), 'priorites' => SlaOperations029::PRIORITES,
            'defauts' => SlaOperations029::DEFAUTS, 'peutConfigurer' => SlaOperations029::peutConfigurer($request->user())]);
    }

    public function update(ConfigurerSla029Request $request, SlaOperations029 $sla): RedirectResponse
    {
        $sla->enregistrer($request->user(), (array) $request->validated('sla'));
        return redirect()->route('operations.sla.edit')->with('succes', 'Délais d’intervention enregistrés.');
    }
}
```

### FILE: app/Http/Controllers/TableauBordExploitation029Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\TableauBordExploitation029;
use App\Support\AccesOperations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TableauBordExploitation029Controller extends Controller
{
    public function index(Request $request, TableauBordExploitation029 $tableau): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        $f = $request->validate(['jours' => ['nullable', 'integer', Rule::in(TableauBordExploitation029::PERIODES)]]);
        return view('exploitation029.tableau', ['t' => $tableau->lire((int) ($f['jours'] ?? 90)), 'periodes' => TableauBordExploitation029::PERIODES]);
    }
}
```

### FILE: routes/exploitation029.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\PlanningTechniciens029Controller as Planning;
use App\Http\Controllers\SlaOperations029Controller as Sla;
use App\Http\Controllers\TableauBordExploitation029Controller as Tableau;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Exploitation028ServiceProvider avec le groupe « web ». Les noms « operations.* » rattachent ces routes
// au module « operations » du commutateur 022 ; mêmes protections que le reste de l'application.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations')->name('operations.')->group(function (): void {
        Route::get('/planning', [Planning::class, 'index'])->name('planning.index');
        Route::post('/planning/interventions/{intervention}/deplacer', [Planning::class, 'deplacer'])->name('planning.deplacer');
        Route::get('/sla', [Sla::class, 'edit'])->name('sla.edit');
        Route::put('/sla', [Sla::class, 'update'])->name('sla.update');
        Route::get('/tableau-de-bord', [Tableau::class, 'index'])->name('tableau.index');
    });
```

### FILE: resources/views/exploitation029/planning.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Planning des techniciens')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude029.css') }}">
@php
    $s = $planning['semaine'];
    $noms = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
    $query = fn (string $d) => array_filter(['date' => $d, 'technicien_id' => $technicienId]);
@endphp
<main class="x28-page">
    <div class="x28-entete">
        <h1>Planning des techniciens</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.tableau.index') }}">Tableau de bord</a> <a class="x28-bouton" href="{{ route('operations.preventif.index') }}">Maintenance préventive</a></p>
    </div>
    <p class="x28-note">Un technicien ne peut pas avoir deux interventions planifiées qui se chevauchent, toutes sociétés confondues. Durée par défaut d’une intervention : 60 minutes.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <div class="x28-nav-semaine">
            <a class="x28-bouton" href="{{ route('operations.planning.index', $query($s['precedente'])) }}">← Semaine précédente</a>
            <strong>Du {{ \Carbon\Carbon::parse($s['debut'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($s['fin'])->format('d/m/Y') }}</strong>
            <a class="x28-bouton" href="{{ route('operations.planning.index', $query($s['suivante'])) }}">Semaine suivante →</a>
            <a href="{{ route('operations.planning.index', array_filter(['technicien_id' => $technicienId])) }}">Cette semaine</a>
            <form method="GET" action="{{ route('operations.planning.index') }}" class="x28-inline">
                <input type="hidden" name="date" value="{{ $s['debut'] }}">
                <select name="technicien_id" aria-label="Technicien"><option value="">Tous les techniciens</option>@foreach($techniciens as $t)<option value="{{ $t->id }}" @selected((int) $technicienId === (int) $t->id)>{{ $t->nom }}</option>@endforeach</select>
                <button type="submit">Filtrer</button>
            </form>
        </div>
        <p>{{ $planning['total'] }} intervention(s) cette semaine @if($planning['conflits'] > 0)— <strong class="x28-garantie-expiree">{{ $planning['conflits'] }} en chevauchement</strong>@endif</p>
        <div class="x28-scroll"><table class="x28-planning">
            <thead><tr><th class="x28-tech">Technicien</th>@foreach($s['jours'] as $i => $j)<th>{{ $noms[$i] }} {{ \Carbon\Carbon::parse($j)->format('d/m') }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse($planning['lignes'] as $ligne)
                <tr>
                    <th class="x28-tech">{{ $ligne['nom'] }}<br><small>{{ $ligne['nombre'] }} intervention(s)</small></th>
                    @foreach($s['jours'] as $j)
                    <td class="{{ $j === $aujourdhui ? 'x28-aujourdhui' : '' }}">
                        @foreach($ligne['jours'][$j] as $c)
                        <div class="x28-carte {{ $c['statut'] === 'terminee' ? 'x28-carte-terminee' : '' }} {{ $c['conflit'] ? 'x28-carte-conflit' : '' }}">
                            <strong>{{ $c['heure_debut'] }}–{{ $c['heure_fin'] }}</strong> <a href="{{ route('operations.tickets.show', $c['ticket_id']) }}">{{ $c['reference'] }}</a>
                            <small>{{ $c['client'] }}@if($c['site']) · {{ $c['site'] }}@endif</small>
                            <small>{{ $c['type'] }} · {{ $c['priorite'] }}@if($c['statut'] === 'terminee') · terminée @endif @if($c['conflit']) · <strong>chevauchement</strong>@endif</small>
                            @if($peutEcrire && $c['statut'] === 'planifiee')
                            <details><summary>Déplacer</summary>
                                <form method="POST" action="{{ route('operations.planning.deplacer', $c['id']) }}" class="x28-bloc">@csrf
                                    <input type="hidden" name="date" value="{{ $s['debut'] }}">
                                    <label>Date et heure<input type="datetime-local" name="date_prevue" value="{{ str_replace(' ', 'T', substr($c['debut'], 0, 16)) }}" required></label>
                                    <label>Technicien<select name="technicien_id"><option value="">À affecter</option>@foreach($techniciens as $t)<option value="{{ $t->id }}" @selected((int) $ligne['technicien_id'] === (int) $t->id)>{{ $t->nom }}</option>@endforeach</select></label>
                                    <label>Durée (min)<input type="number" name="duree_prevue_min" min="15" max="720" value="{{ $c['duree'] }}" required></label>
                                    <button type="submit">Replanifier</button>
                                </form>
                            </details>
                            @endif
                        </div>
                        @endforeach
                    </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="8">Aucun technicien dans cette société.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: resources/views/exploitation029/sla.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Délais d’intervention')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Délais d’intervention (SLA)</h1><a class="x28-bouton" href="{{ route('operations.tableau.index') }}">Tableau de bord</a></div>
    <p class="x28-note">Délais en heures calendaires, comptés depuis la création du ticket. Prise en charge : première intervention planifiée ou réalisée. Résolution : passage du ticket à « résolu ». Les retards sont affichés sur la fiche du ticket et le tableau de bord ; aucune alerte n’est envoyée.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.sla.update') }}" class="x28-form">@csrf @method('PUT')
        <section class="x28-panel">
            <div class="x28-scroll"><table class="x28-table">
                <thead><tr><th>Priorité</th><th>Prise en charge (heures)</th><th>Résolution (heures)</th><th>Origine</th></tr></thead>
                <tbody>
                @foreach($priorites as $code => $libelle)
                    <tr><td>{{ $libelle }}</td>
                        <td>@if($peutConfigurer)<input type="number" name="sla[{{ $code }}][prise_en_charge]" min="1" max="720" value="{{ old('sla.'.$code.'.prise_en_charge', $cibles[$code]['prise_en_charge']) }}" required aria-label="Prise en charge {{ $libelle }}">@else {{ $cibles[$code]['prise_en_charge'] }} h @endif</td>
                        <td>@if($peutConfigurer)<input type="number" name="sla[{{ $code }}][resolution]" min="1" max="8760" value="{{ old('sla.'.$code.'.resolution', $cibles[$code]['resolution']) }}" required aria-label="Résolution {{ $libelle }}">@else {{ $cibles[$code]['resolution'] }} h @endif</td>
                        <td>{{ $cibles[$code]['personnalise'] ? 'Personnalisé' : 'Par défaut ('.$defauts[$code]['prise_en_charge'].' h / '.$defauts[$code]['resolution'].' h)' }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        @if($peutConfigurer)<p><button type="submit" class="x28-bouton">Enregistrer</button></p>@else<p class="x28-note">Seule la direction de la société modifie ces délais.</p>@endif
    </form>
</main>
@endsection
```

### FILE: resources/views/exploitation029/sla_ticket.blade.php | MODE: create
```blade
@php
    $sla = app(\App\Services\SlaOperations029::class)->etatTicket((int) $ticket->id);
    $libelles = ['ok' => 'Dans les délais', 'a_risque' => 'À risque', 'en_retard' => 'En retard', 'respecte' => 'Respecté', 'depasse' => 'Dépassé', 'sans_objet' => 'Sans objet'];
@endphp
@if($sla)
<section class="detail-panel">
    <link rel="stylesheet" href="{{ asset('css/fortitude029.css') }}">
    <h2>Délais d’intervention (priorité {{ $sla['priorite'] }})</h2>
    <div class="x28-sla-bloc">
        @foreach(['prise_en_charge' => 'Prise en charge', 'resolution' => 'Résolution'] as $cle => $titre)
        <div class="x28-sla-{{ $sla[$cle]['etat'] }}">
            <strong>{{ $titre }} : {{ $libelles[$sla[$cle]['etat']] }}</strong><br>
            <small>Cible {{ $sla[$cle]['cible_h'] }} h @if($sla[$cle]['ecoule_h'] !== null) — {{ $sla['clos'] || $cle === 'prise_en_charge' && $sla[$cle]['etat'] === 'respecte' ? 'réalisé en' : 'écoulé :' }} {{ $sla[$cle]['ecoule_h'] }} h @endif — limite {{ \Carbon\Carbon::parse($sla[$cle]['limite'])->format('d/m/Y H:i') }}</small>
        </div>
        @endforeach
    </div>
</section>
@endif
```

### FILE: resources/views/exploitation029/tableau.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Tableau de bord d’exploitation')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude029.css') }}">
@php $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', ' ').' %'; $h = fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', ' ').' h'; @endphp
<main class="x28-page">
    <div class="x28-entete">
        <h1>Tableau de bord d’exploitation</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.planning.index') }}">Planning</a> <a class="x28-bouton" href="{{ route('operations.sla.edit') }}">Délais (SLA)</a> <a class="x28-bouton" href="{{ route('operations.parc.index') }}">Parc</a></p>
    </div>
    <section class="x28-panel">
        <h2>À traiter maintenant</h2>
        <div class="x28-kpis">
            <div><span>Tickets ouverts</span><strong>{{ $t['tickets_ouverts'] }}</strong></div>
            <div><span>En retard (délais)</span><strong>{{ $t['retard_sla'] }}</strong></div>
            <div><span>À risque</span><strong>{{ $t['a_risque'] }}</strong></div>
            <div><span>Interventions aujourd’hui</span><strong>{{ $t['interventions']['aujourdhui'] }}</strong></div>
            <div><span>Interventions cette semaine</span><strong>{{ $t['interventions']['semaine'] }}</strong></div>
            <div><span>Interventions dépassées</span><strong>{{ $t['interventions']['en_retard'] }}</strong><small>planifiées, date passée</small></div>
            <div><span>Visites à planifier</span><strong>{{ $t['parc']['visites_a_planifier'] }}</strong><small>dont {{ $t['parc']['visites_en_retard'] }} en retard</small></div>
            <div><span>Équipements en panne</span><strong>{{ $t['parc']['en_panne'] }}</strong><small>{{ $t['parc']['garantie_proche'] }} garantie(s) proche(s)</small></div>
        </div>
        @if(count($t['tickets_critiques']) > 0)
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ticket</th><th>Objet</th><th>Priorité</th><th>Prise en charge</th><th>Résolution</th></tr></thead>
            <tbody>
            @foreach($t['tickets_critiques'] as $c)
                <tr><td><a href="{{ route('operations.tickets.show', $c['ticket_id']) }}">{{ $c['reference'] }}</a></td><td>{{ $c['objet'] }}</td><td>{{ $c['priorite'] }}</td>
                    <td><span class="x28-statut x28-sla-{{ $c['prise_en_charge']['etat'] }}">{{ ['ok' => 'Dans les délais', 'a_risque' => 'À risque', 'en_retard' => 'En retard', 'respecte' => 'Respecté', 'depasse' => 'Dépassé', 'sans_objet' => 'Sans objet'][$c['prise_en_charge']['etat']] }}</span></td>
                    <td><span class="x28-statut x28-sla-{{ $c['resolution']['etat'] }}">{{ ['ok' => 'Dans les délais', 'a_risque' => 'À risque', 'en_retard' => 'En retard'][$c['resolution']['etat']] ?? $c['resolution']['etat'] }}</span> <small>{{ $c['resolution']['ecoule_h'] }} h / {{ $c['resolution']['cible_h'] }} h</small></td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>
    <section class="x28-panel">
        <div class="x28-entete"><h2>Résultats sur {{ $t['jours'] }} jours</h2>
            <form method="GET" action="{{ route('operations.tableau.index') }}" class="x28-inline"><select name="jours" aria-label="Période">@foreach($periodes as $p)<option value="{{ $p }}" @selected($t['jours'] === $p)>{{ $p }} jours</option>@endforeach</select><button type="submit">Afficher</button></form></div>
        <div class="x28-kpis">
            <div><span>Tickets créés</span><strong>{{ $t['periode']['crees'] }}</strong></div>
            <div><span>Tickets résolus</span><strong>{{ $t['periode']['resolus'] }}</strong></div>
            <div><span>Délai moyen de résolution</span><strong>{{ $h($t['periode']['delai_moyen_h']) }}</strong></div>
            <div><span>Délais respectés</span><strong>{{ $pct($t['periode']['sla_respecte_pct']) }}</strong></div>
            <div><span>Résolus au premier passage</span><strong>{{ $pct($t['periode']['premier_passage_pct']) }}</strong><small>sur {{ $t['periode']['premier_passage_base'] }} ticket(s) avec intervention</small></div>
            <div><span>Part de préventif</span><strong>{{ $pct($t['repartition']['part_preventif_pct']) }}</strong><small>{{ $t['repartition']['preventif'] }} préventive(s), {{ $t['repartition']['correctif'] }} corrective(s)</small></div>
            <div><span>Durée moyenne sur site</span><strong>{{ $t['terrain']['duree_moyenne_min'] === null ? '—' : number_format((float) $t['terrain']['duree_moyenne_min'], 0, ',', ' ').' min' }}</strong><small>{{ $t['terrain']['mesurees'] }} intervention(s) mesurée(s)</small></div>
        </div>
        @if(count($t['terrain']['par_technicien']) > 0)
        <h3>Temps passé sur site par technicien</h3>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Technicien</th><th>Interventions</th><th>Heures sur site</th></tr></thead>
            <tbody>@foreach($t['terrain']['par_technicien'] as $r)<tr><td>{{ $r['technicien'] }}</td><td>{{ $r['interventions'] }}</td><td>{{ number_format($r['heures'], 1, ',', ' ') }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
        <p class="x28-note">Délais calculés en heures calendaires depuis la création du ticket. Le temps sur site provient des heures d’arrivée et de départ saisies à la clôture détaillée.</p>
    </section>
</main>
@endsection
```

### FILE: public/css/fortitude029.css | MODE: create
```css
/* Planning, délais et tableau de bord d'exploitation (complète fortitude028.css). */
.x28-planning{width:100%;border-collapse:collapse;table-layout:fixed;min-width:980px}
.x28-planning th,.x28-planning td{border:1px solid #e1e5e9;padding:6px;vertical-align:top;font-size:.8rem}
.x28-planning th{background:#f3f5f8}.x28-planning th.x28-tech{width:130px;text-align:left}
.x28-planning td.x28-aujourdhui{background:#f4f9ff}
.x28-carte{border:1px solid #cfd7df;border-left:4px solid #3b6ea5;border-radius:6px;padding:5px 6px;margin-bottom:6px;background:#fff}
.x28-carte-terminee{opacity:.65;border-left-color:#6b8f71}
.x28-carte-conflit{border-left-color:#c0392b;background:#fff5f4}
.x28-carte small{display:block;color:#59687b}
.x28-carte details{margin-top:4px}
.x28-sla-ok,.x28-sla-respecte{background:#e8f5ec;border-color:#b9dcc4}
.x28-sla-a_risque{background:#fff4e0;border-color:#f1d49a}
.x28-sla-en_retard,.x28-sla-depasse{background:#fdecec;border-color:#f0bcbc}
.x28-sla-sans_objet{background:#eef0f2;border-color:#c5ccd3}
.x28-sla-bloc{display:flex;gap:10px;flex-wrap:wrap}
.x28-sla-bloc>div{flex:1;min-width:210px;border-radius:7px;border:1px solid;padding:8px 10px}
.x28-nav-semaine{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
```

### FILE: apply_edits_029.php | MODE: create
```php
<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 029 (planning, délais, tableau de bord d'exploitation).
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées. Sauvegarde dans .fortitude_backups/edits029_<horodatage>/.
 * À lancer après « php artisan migrate ».
 */
$ancreTitre = <<<'TXT'
<h1>Ticket {{ $ticket->reference }}</h1>
TXT;
$titreSla = <<<'TXT'
<h1>Ticket {{ $ticket->reference }}</h1>
@include('exploitation029.sla_ticket', ['ticket' => $ticket])
TXT;
$ancreLiens = <<<'TXT'
<a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a>
TXT;
$liensIndex = <<<'TXT'
<a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a> · <a href="{{ route('operations.planning.index') }}">Planning des techniciens</a> · <a href="{{ route('operations.tableau.index') }}">Tableau de bord</a> · <a href="{{ route('operations.sla.edit') }}">Délais (SLA)</a>
TXT;

$edits = [
    ['resources/views/operations/ticket.blade.php', 'exploitation029.sla_ticket', $ancreTitre, $titreSla],
    ['resources/views/operations/index.blade.php', 'operations.planning.index', $ancreLiens, $liensIndex],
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
$dir = $racine.'/.fortitude_backups/edits029_'.date('Ymd_His');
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

### FILE: apply_nav_029.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute au menu Exploitation les liens « Planning techniciens » et « Tableau de bord exploitation ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'operations.planning.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('operations.preventif.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href=\"{{ route('operations.planning.index') }}\" @if(request()->routeIs('operations.planning.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Planning techniciens</span></a> @endif".$sepIns;
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href=\"{{ route('operations.tableau.index') }}\" @if(request()->routeIs('operations.tableau.*', 'operations.sla.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Tableau de bord exploitation</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (livraison 028 requise) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav029_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Concerns/FixturesExploitation028.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Concerns;

use App\Actions\SuiviOperations;
use App\Models\InterventionService;
use App\Models\TicketService;
use App\Models\User;
use App\Services\StockMateriel021I;
use App\Services\InterventionsTerrain028;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Fixtures des suites 028 : trois sociétés temporaires, comptes par rôle, client/site/contrat, articles, stock, tickets, plans. */
trait FixturesExploitation028
{
    private int $a;
    private int $b;
    private int $p;
    private User $admin;
    private User $direction;
    private User $stock;
    private User $comptable;
    private User $lecteurGroupe;
    private User $directionB;
    private int $client;
    private int $site;

    protected function preparerBase(string $suite): void
    {
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test' || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307 || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite '.$suite.' exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'clients', 'sites_clients', 'contrats_clients', 'articles', 'mouvements_stock',
            'tickets_services', 'interventions_services', 'plans_maintenance', 'equipements_028', 'evenements_equipement_028',
            'interventions_equipements_028', 'visites_maintenance_028'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T028'.$i, 'nom' => 'Société de test 028 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour '.$suite.'.');
        }
        [$this->a, $this->b, $this->p] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->direction = $this->membre('direction', $this->a);
        $this->stock = $this->membre('stock', $this->a);
        $this->comptable = $this->membre('comptable', $this->a);
        $this->directionB = $this->membre('direction', $this->b);
        $this->client = $this->nouveauClient($this->a);
        $this->site = $this->nouveauSite($this->a, $this->client);
    }

    protected function terminerBase(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
    }

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId(['nom' => 'Compte de test 028', 'email' => 'test028'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest028!', PASSWORD_BCRYPT, ['cost' => 4]),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function membre(string $role, int $societe, ?int $appartenance = null): User
    {
        $u = $this->utilisateur('aucun', $appartenance);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function connecter(User $u, int $societe): void
    {
        $this->actingAs($u);
        session()->put('societe_active_id', $societe);
    }

    private function http(User $u, int $societe): static
    {
        return $this->actingAs($u)->withSession(['societe_active_id' => $societe, 'fortitude_mfa_user_id' => $u->id]);
    }

    private function nouveauClient(int $societe, string $nom = 'Hôtel Soleil'): int
    {
        return (int) DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => 'C'.bin2hex(random_bytes(5)), 'nom' => $nom]);
    }

    private function nouveauSite(int $societe, int $client, string $nom = 'Siège'): int
    {
        return (int) DB::table('sites_clients')->insertGetId(['societe_id' => $societe, 'client_id' => $client, 'code' => 'S'.bin2hex(random_bytes(5)), 'nom' => $nom]);
    }

    private function nouveauContrat(int $societe, int $client, string $statut = 'actif'): int
    {
        return (int) DB::table('contrats_clients')->insertGetId(['societe_id' => $societe, 'client_id' => $client, 'reference' => 'K'.bin2hex(random_bytes(5)),
            'objet' => 'Télésurveillance', 'date_debut' => now()->subMonth()->toDateString(), 'periodicite' => 'mensuel', 'montant_ht_previsionnel' => '100000.00', 'statut' => $statut]);
    }

    private function nouvelArticle(int $societe, string $designation, bool $serie = false): int
    {
        return (int) DB::table('articles')->insertGetId(['societe_id' => $societe, 'reference' => 'A'.bin2hex(random_bytes(4)), 'designation' => $designation,
            'suivi_serie_021i' => $serie ? 1 : 0, 'actif' => 1]);
    }

    /** Entrée de stock au dépôt (achat), avec numéro de série pour les articles suivis. */
    private function entreeStock(int $societe, int $article, string $quantite, ?string $serie = null): void
    {
        app(StockMateriel021I::class)->mouvement($societe, ['article_id' => $article, 'type' => 'entree_achat', 'quantite' => $quantite,
            'date_mouvement' => now()->subDays(30)->toDateString(), 'numero_serie' => $serie, 'reference_document' => 'ACH-TEST',
            'operation_uuid_021i' => InterventionsTerrain028::uuid('achat-'.$article.'-'.$serie.'-'.$quantite.'-'.bin2hex(random_bytes(4)))], $this->admin->id);
    }

    private function stockDe(int $article): string
    {
        return (string) DB::table('mouvements_stock')->where('article_id', $article)
            ->selectRaw("COALESCE(SUM(CASE WHEN type LIKE 'entree_%' THEN quantite ELSE -quantite END), 0) AS s")->value('s');
    }

    /** Ticket + intervention planifiée, créés par $acteur ; retourne [ticket, intervention]. */
    private function ticketAvecIntervention(User $acteur, int $societe, ?int $technicien = null, string $type = 'panne', ?int $client = null, ?int $site = null, ?int $contrat = null): array
    {
        $this->connecter($acteur, $societe);
        $ops = app(SuiviOperations::class);
        $ticket = $ops->creerTicket(['client_id' => $client ?? $this->client, 'site_client_id' => $site ?? $this->site, 'contrat_id' => $contrat,
            'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => $type, 'priorite' => 'normale', 'objet' => 'Intervention de test',
            'description' => 'Test', 'date_demande' => now()->toDateString()]);
        // Un créneau d'une heure distinct par appel : un même technicien n'a jamais deux interventions qui se chevauchent (règle 029).
        static $rang = 0;
        $intervention = $ops->planifierIntervention($ticket, ['technicien_id' => $technicien, 'date_prevue' => now()->subHours(2 + (++$rang % 40))->format('Y-m-d H:i:s')]);
        return [$ticket->fresh(), $intervention->fresh()];
    }

    private function nouveauPlan(int $societe, array $sur = []): int
    {
        return (int) DB::table('plans_maintenance')->insertGetId($sur + ['societe_id' => $societe, 'client_id' => $this->client, 'site_client_id' => $this->site,
            'objet' => 'Contrôle semestriel des détecteurs', 'periodicite' => 'semestriel', 'prochaine_visite' => now()->addDays(10)->toDateString(), 'actif' => 1]);
    }

    private function refus(callable $action, string $cle, string $contexte = ''): void
    {
        try {
            $action();
            self::fail('Refus attendu : '.$contexte);
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cle, $e->errors(), $contexte.' — erreurs : '.json_encode(array_keys($e->errors())));
        }
    }

    private function intervention(int $id): InterventionService
    {
        return InterventionService::query()->findOrFail($id);
    }

    private function ticketDe(int $id): TicketService
    {
        return TicketService::query()->findOrFail($id);
    }
}
```

### FILE: tests/Unit/PlanningEtSla029UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SlaOperations029;
use App\Support\CalculPlanning029 as C;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class PlanningEtSla029UnitTest extends TestCase
{
    public function test_semaine_du_lundi_au_dimanche(): void
    {
        $s = C::semaine('2026-11-11'); // mercredi
        self::assertSame(['2026-11-09', '2026-11-15', '2026-11-02', '2026-11-16'], [$s['debut'], $s['fin'], $s['precedente'], $s['suivante']]);
        self::assertCount(7, $s['jours']);
        self::assertSame('2026-11-12', $s['jours'][3]);
        self::assertSame('2026-11-09', C::semaine('2026-11-15')['debut'], 'un dimanche appartient à la semaine qui finit ce jour-là');
        self::assertSame('2026-11-09', C::semaine('2026-11-09')['debut']);
        self::assertSame('2026-11-16', C::semaine('2026-11-16')['debut']);
        self::assertSame('2026-12-28', C::semaine('2027-01-01')['debut'], 'passage d’année');
    }

    public function test_chevauchement_de_plages(): void
    {
        self::assertTrue(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-10 10:30:00', 60));
        self::assertTrue(C::chevauche('2026-11-10 10:30:00', 60, '2026-11-10 10:00:00', 60), 'symétrique');
        self::assertTrue(C::chevauche('2026-11-10 09:00:00', 240, '2026-11-10 10:00:00', 30), 'plage incluse');
        self::assertFalse(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-10 11:00:00', 60), 'des plages qui se touchent ne se chevauchent pas');
        self::assertFalse(C::chevauche('2026-11-10 11:00:00', 60, '2026-11-10 10:00:00', 60));
        self::assertFalse(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-11 10:00:00', 60));
        self::assertTrue(C::chevauche('2026-11-10 23:30:00', 90, '2026-11-11 00:15:00', 30), 'à cheval sur minuit');
        self::assertSame('2026-11-10 11:30:00', C::fin('2026-11-10 10:00:00', 90));
    }

    public function test_classement_des_delais_et_bornes(): void
    {
        self::assertSame('ok', C::classerSla(0.0, 24));
        self::assertSame('ok', C::classerSla(17.9, 24));
        self::assertSame('a_risque', C::classerSla(18.0, 24), '75 % du délai : à risque');
        self::assertSame('a_risque', C::classerSla(24.0, 24), 'à la limite exacte : pas encore en retard');
        self::assertSame('en_retard', C::classerSla(24.1, 24));
        self::assertSame('ok', C::classerSla(1.4, 2));
        self::assertSame('a_risque', C::classerSla(1.5, 2));
    }

    public function test_arrondi_au_quart_dheure_et_heures(): void
    {
        $t = static fn (string $d): string => C::arrondirQuartHeure(CarbonImmutable::parse($d))->format('H:i:s');
        self::assertSame('10:15:00', $t('2026-11-10 10:07:00'));
        self::assertSame('10:00:00', $t('2026-11-10 10:00:00'));
        self::assertSame('11:00:00', $t('2026-11-10 10:46:00'));
        self::assertSame('10:15:00', $t('2026-11-10 10:15:00'));
        self::assertSame('10:00:00', $t('2026-11-10 10:00:42'), 'les secondes sont ignorées');
        self::assertSame(1.5, C::heures('2026-11-10 10:00:00', '2026-11-10 11:30:00'));
        self::assertSame(25.0, C::heures('2026-11-10 10:00:00', '2026-11-11 11:00:00'));
    }

    public function test_cibles_par_defaut_coherentes(): void
    {
        foreach (SlaOperations029::DEFAUTS as $priorite => $d) {
            self::assertArrayHasKey($priorite, SlaOperations029::PRIORITES);
            self::assertLessThanOrEqual($d['resolution'], $d['prise_en_charge'], $priorite);
        }
        self::assertSame(['normale' => 24, 'haute' => 8, 'urgente' => 2], array_map(static fn (array $d): int => $d['prise_en_charge'], SlaOperations029::DEFAUTS));
        self::assertGreaterThan(SlaOperations029::DEFAUTS['haute']['resolution'], SlaOperations029::DEFAUTS['normale']['resolution']);
        self::assertGreaterThan(SlaOperations029::DEFAUTS['urgente']['resolution'], SlaOperations029::DEFAUTS['haute']['resolution']);
    }

    public function test_vues_compilent_et_sans_sortie_non_echappee(): void
    {
        $fichiers = glob(dirname(__DIR__, 2).'/resources/views/exploitation029/*.blade.php');
        self::assertCount(4, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_fournisseur_et_scripts_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $provider = (string) file_get_contents($racine.'/app/Providers/Exploitation028ServiceProvider.php');
        foreach (['InterventionPlanningObserver029', 'TicketObserver029', 'exploitation029.php'] as $m) {
            self::assertStringContainsString($m, $provider, $m);
        }
        self::assertStringContainsString("str_contains(\$contenu, 'operations.planning.index')", (string) file_get_contents($racine.'/apply_nav_029.php'));
        $edits = (string) file_get_contents($racine.'/apply_edits_029.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('edits029_', $edits);
    }
}
```

### FILE: tests/Feature/PlanningTechniciens029FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\InterventionService;
use App\Services\MaintenancePreventive028;
use App\Services\PlanningTechniciens029;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class PlanningTechniciens029FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private PlanningTechniciens029 $planning;
    private int $t1;
    private int $t2;
    private string $jour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('029');
        $this->planning = app(PlanningTechniciens029::class);
        $this->t1 = $this->membre('stock', $this->a)->id;
        $this->t2 = $this->membre('stock', $this->a)->id;
        $this->jour = now()->addDays(3)->toDateString();
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Intervention planifiée pour un technicien à $heure ce jour-là (via l'action métier, donc avec les règles). */
    private function planifier(?int $technicien, string $heure, ?int $duree = null, ?int $societe = null, ?string $jour = null): InterventionService
    {
        $societe ??= $this->a;
        $acteur = $societe === $this->a ? $this->direction : $this->directionB;
        $client = $societe === $this->a ? $this->client : $this->nouveauClient($this->b);
        $site = $societe === $this->a ? $this->site : $this->nouveauSite($this->b, $client);
        $this->connecter($acteur, $societe);
        $ops = app(SuiviOperations::class);
        $ticket = $ops->creerTicket(['client_id' => $client, 'site_client_id' => $site, 'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => 'panne', 'priorite' => 'normale',
            'objet' => 'Intervention de test', 'description' => 'Test', 'date_demande' => now()->toDateString()]);
        $i = $ops->planifierIntervention($ticket, ['technicien_id' => $technicien, 'date_prevue' => ($jour ?? $this->jour).' '.$heure.':00']);
        if ($duree !== null) {
            $i->forceFill(['duree_prevue_min' => $duree])->save();
        }
        return $i->fresh();
    }

    private function refusPlanning(callable $action, string $cible = 'date_prevue', string $contient = ''): ValidationException
    {
        try {
            $action();
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cible, $e->errors(), json_encode(array_keys($e->errors())));
            if ($contient !== '') {
                self::assertStringContainsString($contient, $e->errors()[$cible][0]);
            }
            return $e;
        }
        self::fail('Refus attendu');
    }

    // ---------------------------------------------------------------- règle de chevauchement

    public function test_un_technicien_ne_peut_pas_etre_double_reserve(): void
    {
        $premiere = $this->planifier($this->t1, '10:00');
        $this->refusPlanning(fn () => $this->planifier($this->t1, '10:30'), 'date_prevue', substr((string) DB::table('tickets_services')->where('id', $premiere->ticket_id)->value('reference'), 0, 3));
        $this->refusPlanning(fn () => $this->planifier($this->t1, '09:30'), 'date_prevue', 'de 10:00 à 11:00');
        $this->refusPlanning(fn () => $this->planifier($this->t1, '10:00'));
        self::assertSame(1, InterventionService::query()->count());
        $this->planifier($this->t1, '11:00');   // plages qui se touchent : admis
        $this->planifier($this->t1, '09:00');   // 09:00–10:00 : admis
        $this->planifier($this->t2, '10:30');   // autre technicien
        $this->planifier(null, '10:30');        // non affecté : aucune contrainte
        $this->planifier($this->t1, '10:30', null, null, now()->addDays(4)->toDateString()); // autre jour
        self::assertSame(6, InterventionService::query()->count());
    }

    public function test_seules_les_interventions_planifiees_bloquent(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $i->forceFill(['statut' => 'annulee'])->save();
        $autre = $this->planifier($this->t1, '10:00');
        $autre->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        $this->planifier($this->t1, '10:15');
        // Réactiver l'annulée sur un créneau désormais occupé est refusé ; sur un créneau libre, accepté.
        $this->refusPlanning(fn () => $i->forceFill(['statut' => 'planifiee'])->save());
        self::assertSame('annulee', $this->intervention((int) $i->id)->statut);
        $i->forceFill(['date_prevue' => $this->jour.' 14:00:00'])->save();
        $i->forceFill(['statut' => 'planifiee'])->save();
        self::assertSame('planifiee', $this->intervention((int) $i->id)->statut);
    }

    public function test_changements_de_duree_ou_de_technicien_sont_controles(): void
    {
        $a = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t1, '11:00');
        $c = $this->planifier($this->t2, '10:30');
        $this->refusPlanning(fn () => $a->forceFill(['duree_prevue_min' => 90])->save(), 'date_prevue', 'de 11:00 à 12:00');
        $this->refusPlanning(fn () => $c->forceFill(['technicien_id' => $this->t1])->save());
        $a->forceFill(['duree_prevue_min' => 30])->save();
        self::assertSame(30, (int) $this->intervention((int) $a->id)->duree_prevue_min);
        $a->forceFill(['duree_prevue_min' => 60])->save();
        self::assertSame(60, (int) $this->intervention((int) $a->id)->duree_prevue_min);
    }

    public function test_les_chevauchements_sont_detectes_entre_societes_sans_rien_reveler(): void
    {
        $prestataire = $this->utilisateur();
        DB::table('user_societes')->insert([['user_id' => $prestataire->id, 'societe_id' => $this->a, 'role' => 'stock'], ['user_id' => $prestataire->id, 'societe_id' => $this->b, 'role' => 'stock']]);
        $chezB = $this->planifier($prestataire->id, '10:00', null, $this->b);
        $refB = (string) DB::table('tickets_services')->where('id', $chezB->ticket_id)->value('reference');
        $e = $this->refusPlanning(fn () => $this->planifier($prestataire->id, '10:30', null, $this->a), 'date_prevue', 'une autre société');
        self::assertStringNotContainsString($refB, $e->errors()['date_prevue'][0], 'la référence du ticket de l’autre société n’est jamais révélée');
        $this->refusPlanning(fn () => $this->planifier($prestataire->id, '10:30', null, $this->b), 'date_prevue', $refB);
    }

    // ---------------------------------------------------------------- déplacements

    public function test_deplacement_valide_avec_audit_et_refus(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t2, '15:00');
        $this->connecter($this->direction, $this->a);
        $d = fn (array $sur) => fn () => $this->planning->deplacer($this->direction, (int) $i->id, $sur + ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 60]);
        $this->refusPlanning($d(['date_prevue' => now()->subDay()->format('Y-m-d H:i:s')]), 'date_prevue', 'passé');
        $this->refusPlanning($d(['date_prevue' => 'bientôt']), 'date_prevue');
        $this->refusPlanning($d(['technicien_id' => $this->membre('stock', $this->b)->id]), 'technicien_id');
        $this->refusPlanning($d(['duree_prevue_min' => 10]), 'duree_prevue_min');
        $this->refusPlanning($d(['duree_prevue_min' => 721]), 'duree_prevue_min');
        $this->refusPlanning($d(['date_prevue' => $this->jour.' 14:30:00']), 'date_prevue', 'de 15:00 à 16:00');
        self::assertSame([$this->jour.' 10:00:00', $this->t1], [(string) $this->intervention((int) $i->id)->date_prevue, (int) $this->intervention((int) $i->id)->technicien_id], 'aucun effet après un refus');

        $deplacee = $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 90]);
        self::assertSame([$this->jour.' 11:30:00', $this->t2, 90], [(string) $deplacee->date_prevue, (int) $deplacee->technicien_id, (int) $deplacee->duree_prevue_min]);
        $audit = DB::table('audit_log')->where('table_name', 'interventions_services')->where('row_id', $i->id)->where('apres', 'like', '%replanifiee%')->get();
        self::assertCount(1, $audit);
        self::assertSame($this->t1, json_decode((string) $audit[0]->avant, true)['technicien_id']);
        $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 90]);
        self::assertSame(1, DB::table('audit_log')->where('row_id', $i->id)->where('apres', 'like', '%replanifiee%')->count(), 'sans changement : pas d’audit');
        $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => '', 'duree_prevue_min' => 90]);
        self::assertNull($this->intervention((int) $i->id)->technicien_id, 'retour à « non affecté »');
    }

    public function test_deplacement_reserve_aux_interventions_planifiees_et_aux_roles_autorises(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $fin = $this->planifier($this->t1, '12:00');
        $fin->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        $donnees = ['date_prevue' => $this->jour.' 16:00:00', 'technicien_id' => $this->t1, 'duree_prevue_min' => 60];
        $this->connecter($this->direction, $this->a);
        $this->refusPlanning(fn () => $this->planning->deplacer($this->direction, (int) $fin->id, $donnees), 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->planning->deplacer($interdit, (int) $i->id, $donnees);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        try {
            $this->planning->deplacer($this->directionB, (int) $i->id, $donnees);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- créneaux libres et génération groupée

    public function test_prochain_creneau_libre(): void
    {
        $this->planifier($this->t1, '09:00', 60);
        $this->planifier($this->t1, '10:00', 67);
        $slot = fn (int $duree, ?int $t = null) => $this->planning->prochainCreneauLibre($t ?? $this->t1, $this->jour, $duree);
        self::assertSame($this->jour.' 11:15:00', $slot(60), 'après 10:00 + 67 min = 11:07, arrondi au quart d’heure');
        self::assertSame($this->jour.' 09:00:00', $slot(60, $this->t2));
        self::assertSame($this->jour.' 09:00:00', $this->planning->prochainCreneauLibre(null, $this->jour, 60));
        $this->planifier($this->t2, '09:00', 480); // 09:00–17:00
        self::assertSame(now()->addDays(4)->toDateString().' 09:00:00', $slot(120, $this->t2), 'la journée de 9 h à 18 h est pleine : jour suivant');
        self::assertSame($this->jour.' 17:00:00', $slot(60, $this->t2), 'une heure tient encore avant 18 h');
    }

    public function test_generation_groupee_enchaine_les_visites_du_meme_technicien(): void
    {
        for ($k = 0; $k < 7; $k++) {
            $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'technicien_defaut_id' => $this->t1, 'duree_visite_min' => 90, 'objet' => 'Plan '.$k]);
        }
        $this->connecter($this->direction, $this->a);
        $r = app(MaintenancePreventive028::class)->genererToutes($this->direction);
        self::assertSame([7, []], [$r['generees'], $r['echecs']]);
        $jour = now()->addDays(2)->toDateString();
        $suivant = now()->addDays(3)->toDateString();
        $creneaux = DB::table('interventions_services as i')->join('visites_maintenance_028 as v', 'v.ticket_id', '=', 'i.ticket_id')->orderBy('i.date_prevue')->pluck('i.date_prevue')->all();
        self::assertSame([$jour.' 09:00:00', $jour.' 10:30:00', $jour.' 12:00:00', $jour.' 13:30:00', $jour.' 15:00:00', $jour.' 16:30:00', $suivant.' 09:00:00'], $creneaux,
            'créneaux successifs de 90 minutes ; la septième visite passe au jour suivant');
    }

    public function test_generation_manuelle_sur_un_creneau_occupe_est_refusee_et_la_groupee_evite_lexistant(): void
    {
        $this->planifier($this->t1, '09:00', 180, null, now()->addDay()->toDateString()); // 09:00–12:00 demain
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'technicien_defaut_id' => $this->t1, 'duree_visite_min' => 60]);
        $prev = app(MaintenancePreventive028::class);
        $this->connecter($this->direction, $this->a);
        $this->refusPlanning(fn () => $prev->generer($this->direction, $plan, ['date_prevue' => now()->addDay()->format('Y-m-d').' 10:00:00', 'technicien_id' => $this->t1]));
        self::assertSame(0, DB::table('visites_maintenance_028')->count(), 'aucun ticket ni visite créés');
        $r = $prev->genererToutes($this->direction);
        self::assertSame(1, $r['generees']);
        self::assertSame(now()->addDays(2)->toDateString().' 09:00:00', (string) DB::table('interventions_services as i')->join('visites_maintenance_028 as v', 'v.ticket_id', '=', 'i.ticket_id')->value('i.date_prevue'));
    }

    // ---------------------------------------------------------------- vue hebdomadaire

    public function test_semaine_regroupe_par_technicien_et_par_jour(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->startOfWeek()->toDateString();
        $dimanche = \Carbon\CarbonImmutable::parse($lundi)->addDays(6)->toDateString();
        $this->planifier($this->t1, '10:00', null, null, $lundi);
        $this->planifier($this->t1, '14:00', 90, null, $lundi);
        $this->planifier($this->t2, '23:30', 30, null, $dimanche);
        $this->planifier($this->t2, '00:00', null, null, \Carbon\CarbonImmutable::parse($lundi)->addWeek()->toDateString()); // semaine suivante
        $this->planifier(null, '08:00', null, null, $lundi);
        $annulee = $this->planifier($this->t2, '08:00', null, null, $lundi);
        $annulee->forceFill(['statut' => 'annulee'])->save();
        $this->planifier($this->membre('stock', $this->b)->id, '10:00', null, $this->b, $lundi);
        $this->connecter($this->direction, $this->a);
        $s = $this->planning->semaine($this->jour);
        self::assertSame([$lundi, $dimanche, 4], [$s['semaine']['debut'], $s['semaine']['fin'], $s['total']]);
        $parId = array_column($s['lignes'], 'nombre', 'technicien_id');
        self::assertSame([2, 1], [$parId[$this->t1], $parId[$this->t2]]);
        $derniere = $s['lignes'][array_key_last($s['lignes'])];
        self::assertSame(['Non affectées', 1], [$derniere['nom'], $derniere['nombre']]);
        $ligne1 = array_values(array_filter($s['lignes'], fn ($l) => $l['technicien_id'] === $this->t1))[0];
        self::assertSame(['10:00', '14:00'], array_column($ligne1['jours'][$lundi], 'heure_debut'));
        self::assertSame(['11:00', '15:30'], array_column($ligne1['jours'][$lundi], 'heure_fin'));
        $ligne2 = array_values(array_filter($s['lignes'], fn ($l) => $l['technicien_id'] === $this->t2))[0];
        self::assertSame('23:30', $ligne2['jours'][$dimanche][0]['heure_debut'], 'dimanche 23 h 30 appartient à la semaine');
        self::assertSame(0, $s['conflits']);
        $seul = $this->planning->semaine($this->jour, $this->t1);
        self::assertSame([2, 1], [$seul['total'], count($seul['lignes'])]);
    }

    public function test_les_chevauchements_historiques_sont_signales_sans_bloquer(): void
    {
        $a = $this->planifier($this->t1, '10:00');
        $b = $this->planifier($this->t1, '12:00');
        DB::table('interventions_services')->where('id', $b->id)->update(['date_prevue' => $this->jour.' 10:30:00']); // héritage : contourne la règle
        $c = $this->planifier($this->t1, '15:00');
        $c->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        DB::table('interventions_services')->where('id', $c->id)->update(['date_prevue' => $this->jour.' 10:15:00']);
        $this->connecter($this->direction, $this->a);
        $s = $this->planning->semaine($this->jour);
        $cellules = [];
        foreach ($s['lignes'] as $l) {
            foreach ($l['jours'] as $jours) {
                array_push($cellules, ...$jours);
            }
        }
        $flags = array_column($cellules, 'conflit', 'id');
        self::assertSame([true, true, false], [$flags[(int) $a->id], $flags[(int) $b->id], $flags[(int) $c->id]], 'une terminée ne compte pas dans les chevauchements');
        self::assertSame(2, $s['conflits']);
        // Un chevauchement hérité n'empêche pas de terminer une autre intervention.
        $a->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        self::assertSame('terminee', $this->intervention((int) $a->id)->statut);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_du_planning(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t1, '11:00');
        DB::table('clients')->where('id', $this->client)->update(['nom' => '<script>alert(1)</script>']);
        $page = $this->http($this->direction, $this->a)->get('/operations/planning?date='.$this->jour)->assertOk();
        $page->assertSee('Planning des techniciens')->assertSee('10:00–11:00')->assertSee('Compte de test 028')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->direction, $this->a)->get('/operations/planning?date=hier')->assertSessionHasErrors('date');
        $this->http($this->direction, $this->a)->get('/operations/planning?technicien_id='.$this->t2.'&date='.$this->jour)->assertOk()->assertDontSee('10:00–11:00');
        $url = '/operations/planning/interventions/'.$i->id.'/deplacer';
        $corps = ['date_prevue' => $this->jour.'T11:30', 'technicien_id' => $this->t1, 'duree_prevue_min' => 60, 'date' => $this->jour];
        $this->http($this->direction, $this->a)->post($url, $corps)->assertRedirect()->assertSessionHasErrors('date_prevue'); // chevauche 11:00–12:00
        self::assertSame($this->jour.' 10:00:00', (string) $this->intervention((int) $i->id)->date_prevue);
        $this->http($this->direction, $this->a)->post($url, ['duree_prevue_min' => 5] + $corps)->assertSessionHasErrors('duree_prevue_min');
        $ok = $this->http($this->direction, $this->a)->post($url, ['date_prevue' => $this->jour.'T16:00'] + $corps);
        $ok->assertRedirect(route('operations.planning.index', ['date' => $this->jour]))->assertSessionHas('succes');
        self::assertSame($this->jour.' 16:00:00', (string) $this->intervention((int) $i->id)->date_prevue);
        $this->http($this->comptable, $this->a)->get('/operations/planning?date='.$this->jour)->assertOk()->assertDontSee('Replanifier');
        $this->http($this->comptable, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, $corps)->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/planning?date='.$this->jour)->assertOk()->assertDontSee((string) DB::table('tickets_services')->where('id', $i->ticket_id)->value('reference'));
    }
}
```

### FILE: tests/Feature/SlaOperations029FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\TicketService;
use App\Services\SlaOperations029;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class SlaOperations029FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private SlaOperations029 $sla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('029');
        $this->sla = app(SlaOperations029::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Ticket créé il y a $minutes minutes (priorité donnée), sans intervention. */
    private function ticket(string $priorite, int $minutes, ?int $societe = null, string $type = 'panne'): int
    {
        $societe ??= $this->a;
        $acteur = $societe === $this->a ? $this->direction : $this->directionB;
        $client = $societe === $this->a ? $this->client : $this->nouveauClient($this->b);
        $this->connecter($acteur, $societe);
        $t = app(SuiviOperations::class)->creerTicket(['client_id' => $client, 'site_client_id' => null, 'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => $type,
            'priorite' => $priorite, 'objet' => 'Ticket de test', 'description' => 'Test', 'date_demande' => now()->toDateString()]);
        DB::table('tickets_services')->where('id', $t->id)->update(['created_at' => now()->subMinutes($minutes)->format('Y-m-d H:i:s')]);
        return (int) $t->id;
    }

    /** Ajoute une intervention créée $minutesApresCreation minutes après la création du ticket. */
    private function intervention(int $ticketId, int $minutesApresCreation, string $statut = 'planifiee'): int
    {
        static $heure = 0;
        $ticket = DB::table('tickets_services')->where('id', $ticketId)->first();
        $this->connecter($this->direction, (int) $ticket->societe_id);
        $i = app(SuiviOperations::class)->planifierIntervention(TicketService::query()->findOrFail($ticketId), ['technicien_id' => null, 'date_prevue' => now()->addDays(20)->setTime(8 + (++$heure % 9), 0)->format('Y-m-d H:i:s')]);
        DB::table('interventions_services')->where('id', $i->id)->update(['statut' => $statut, 'created_at' => CarbonImmutable::parse((string) $ticket->created_at)->addMinutes($minutesApresCreation)->format('Y-m-d H:i:s')]);
        return (int) $i->id;
    }

    private function etat(int $ticketId): array
    {
        $this->connecter($this->direction, $this->a);
        return $this->sla->etatTicket($ticketId, CarbonImmutable::now());
    }

    // ---------------------------------------------------------------- cibles et configuration

    public function test_cibles_par_defaut_puis_personnalisees_par_societe(): void
    {
        self::assertSame(['normale' => [24, 120, false], 'haute' => [8, 48, false], 'urgente' => [2, 24, false]],
            array_map(static fn ($c) => [$c['prise_en_charge'], $c['resolution'], $c['personnalise']], $this->sla->cibles($this->a)));
        $this->connecter($this->direction, $this->a);
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 48, 'resolution' => 240], 'haute' => ['prise_en_charge' => 4, 'resolution' => 24], 'urgente' => ['prise_en_charge' => 1, 'resolution' => 8]]);
        self::assertSame(['normale' => [48, 240, true], 'haute' => [4, 24, true], 'urgente' => [1, 8, true]],
            array_map(static fn ($c) => [$c['prise_en_charge'], $c['resolution'], $c['personnalise']], $this->sla->cibles($this->a)));
        self::assertFalse($this->sla->cibles($this->b)['urgente']['personnalise'], 'la société B garde les valeurs par défaut');
        $audit = DB::table('audit_log')->where('table_name', 'sla_operations_029')->where('societe_id', $this->a)->first();
        self::assertSame(24, json_decode((string) $audit->avant, true)['haute']['resolution'] / 2, 'avant : 48 h par défaut');
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]]);
        self::assertSame(3, DB::table('sla_operations_029')->where('societe_id', $this->a)->count(), 'mise à jour sur place, pas de doublon');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'sla_operations_029')->count());
    }

    public function test_configuration_refusee_pour_des_valeurs_incoherentes(): void
    {
        $ok = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];
        $this->connecter($this->direction, $this->a);
        $cas = [
            'prise en charge nulle' => [['haute' => ['prise_en_charge' => 0, 'resolution' => 48]], 'haute.prise_en_charge'],
            'prise en charge > 720' => [['haute' => ['prise_en_charge' => 721, 'resolution' => 800]], 'haute.prise_en_charge'],
            'résolution > 8760' => [['normale' => ['prise_en_charge' => 24, 'resolution' => 8761]], 'normale.resolution'],
            'résolution < prise en charge' => [['urgente' => ['prise_en_charge' => 10, 'resolution' => 5]], 'urgente.resolution'],
            'décimal' => [['urgente' => ['prise_en_charge' => 1.5, 'resolution' => 24]], 'urgente.prise_en_charge'],
            'texte' => [['normale' => ['prise_en_charge' => 'vite', 'resolution' => 24]], 'normale.prise_en_charge'],
        ];
        foreach ($cas as $nom => [$sur, $cle]) {
            $this->refus(fn () => $this->sla->enregistrer($this->direction, array_merge($ok, $sur)), $cle, $nom);
        }
        $manquante = $ok;
        unset($manquante['haute']);
        $this->refus(fn () => $this->sla->enregistrer($this->direction, $manquante), 'haute.prise_en_charge', 'priorité manquante');
        self::assertSame(0, DB::table('sla_operations_029')->count(), 'aucune écriture partielle');
    }

    public function test_seule_la_direction_configure(): void
    {
        $ok = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            self::assertFalse(SlaOperations029::peutConfigurer($interdit));
            try {
                $this->sla->enregistrer($interdit, $ok);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->direction, $this->a);
        self::assertTrue(SlaOperations029::peutConfigurer($this->direction));
        $this->connecter($this->admin, $this->a);
        self::assertTrue(SlaOperations029::peutConfigurer($this->admin));
        self::assertFalse(SlaOperations029::peutConfigurer(null));
        $this->connecter($this->directionB, $this->b);
        self::assertTrue(SlaOperations029::peutConfigurer($this->directionB), 'direction de B pour B');
        $this->connecter($this->directionB, $this->a === $this->b ? $this->a : $this->b);
        $this->sla->enregistrer($this->directionB, ['normale' => ['prise_en_charge' => 5, 'resolution' => 6], 'haute' => ['prise_en_charge' => 3, 'resolution' => 4], 'urgente' => ['prise_en_charge' => 1, 'resolution' => 2]]);
        self::assertSame(0, DB::table('sla_operations_029')->where('societe_id', $this->a)->count(), 'jamais d’écriture dans une autre société');
    }

    // ---------------------------------------------------------------- date de résolution

    public function test_date_de_resolution_posee_une_fois_et_effacee_a_la_reouverture(): void
    {
        $id = $this->ticket('normale', 60);
        $t = fn () => TicketService::query()->findOrFail($id);
        $statut = function (string $s) use ($t): TicketService {
            $x = $t();
            $x->forceFill(['statut' => $s])->save();
            return $t();
        };
        self::assertNull($statut('en_cours')->resolu_le);
        $r = $statut('resolu');
        self::assertNotNull($r->resolu_le);
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => '2026-01-02 10:00:00']);
        self::assertSame('2026-01-02 10:00:00', (string) $statut('ferme')->resolu_le, 'la fermeture ne réécrit pas la date de première résolution');
        self::assertNull($statut('en_cours')->resolu_le, 'réouverture : date effacée');
        $re = $statut('resolu');
        self::assertNotSame('2026-01-02 10:00:00', (string) $re->resolu_le);
        $t()->forceFill(['objet' => 'Objet modifié'])->save();
        self::assertNotNull($t()->resolu_le, 'une modification sans changement de statut n’efface rien');
    }

    // ---------------------------------------------------------------- état d'un ticket

    public function test_ticket_ouvert_sans_intervention(): void
    {
        $e = $this->etat($this->ticket('urgente', 60));
        self::assertSame(['ok', 'ok', 'ok', false, 2, 24], [$e['prise_en_charge']['etat'], $e['resolution']['etat'], $e['pire'], $e['clos'], $e['prise_en_charge']['cible_h'], $e['resolution']['cible_h']]);
        self::assertEqualsWithDelta(1.0, $e['prise_en_charge']['ecoule_h'], 0.1);
        self::assertSame('a_risque', $this->etat($this->ticket('urgente', 100))['prise_en_charge']['etat'], '1,7 h sur 2 h');
        $retard = $this->etat($this->ticket('urgente', 200));
        self::assertSame(['en_retard', 'ok', 'en_retard'], [$retard['prise_en_charge']['etat'], $retard['resolution']['etat'], $retard['pire']]);
        $normale = $this->etat($this->ticket('normale', 100 * 60));
        self::assertSame(['en_retard', 'a_risque', 'en_retard'], [$normale['prise_en_charge']['etat'], $normale['resolution']['etat'], $normale['pire']], '100 h : prise en charge très en retard, résolution à 83 % de 120 h');
        self::assertSame('en_retard', $this->etat($this->ticket('haute', 50 * 60))['resolution']['etat'], '50 h > 48 h');
        $limite = $this->etat($this->ticket('urgente', 60))['prise_en_charge']['limite'];
        self::assertSame(CarbonImmutable::now()->subMinutes(60)->addHours(2)->format('Y-m-d H:i'), substr($limite, 0, 16));
    }

    public function test_priorite_inconnue_retombe_sur_la_normale_et_cibles_personnalisees_sappliquent(): void
    {
        $id = $this->ticket('normale', 30 * 60);
        $this->connecter($this->direction, $this->a);
        self::assertSame('en_retard', $this->etat($id)['prise_en_charge']['etat'], '30 h > 24 h');
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 72, 'resolution' => 240], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]]);
        self::assertSame(['ok', 72], [$this->etat($id)['prise_en_charge']['etat'], $this->etat($id)['prise_en_charge']['cible_h']]);
    }

    public function test_prise_en_charge_mesuree_sur_la_premiere_intervention_non_annulee(): void
    {
        $dans = $this->ticket('urgente', 300);
        $this->intervention($dans, 60);
        $e = $this->etat($dans);
        self::assertSame(['respecte', 1.0], [$e['prise_en_charge']['etat'], $e['prise_en_charge']['ecoule_h']]);
        $hors = $this->ticket('urgente', 600);
        $this->intervention($hors, 180);
        self::assertSame(['depasse', 3.0], [$this->etat($hors)['prise_en_charge']['etat'], $this->etat($hors)['prise_en_charge']['ecoule_h']]);
        $this->intervention($hors, 30); // une intervention plus précoce change la première prise en charge
        self::assertSame(['respecte', 0.5], [$this->etat($hors)['prise_en_charge']['etat'], $this->etat($hors)['prise_en_charge']['ecoule_h']]);
        $annulee = $this->ticket('urgente', 600);
        $this->intervention($annulee, 30, 'annulee');
        self::assertSame('en_retard', $this->etat($annulee)['prise_en_charge']['etat'], 'une intervention annulée ne vaut pas prise en charge');
        $terminee = $this->ticket('urgente', 600);
        $this->intervention($terminee, 90, 'terminee');
        self::assertSame('respecte', $this->etat($terminee)['prise_en_charge']['etat']);
    }

    public function test_ticket_resolu_ou_ferme(): void
    {
        $id = $this->ticket('urgente', 30 * 60);
        $this->connecter($this->direction, $this->a);
        $ticket = TicketService::query()->findOrFail($id);
        $ticket->forceFill(['statut' => 'resolu'])->save();
        $cree = (string) DB::table('tickets_services')->where('id', $id)->value('created_at');
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => CarbonImmutable::parse($cree)->addHours(20)->format('Y-m-d H:i:s')]);
        $e = $this->etat($id);
        self::assertSame([true, 'respecte', 20.0, 'sans_objet', null], [$e['clos'], $e['resolution']['etat'], $e['resolution']['ecoule_h'], $e['prise_en_charge']['etat'], $e['prise_en_charge']['ecoule_h']]);
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => CarbonImmutable::parse($cree)->addHours(26)->format('Y-m-d H:i:s')]);
        self::assertSame(['depasse', 26.0, 'ok'], [$this->etat($id)['resolution']['etat'], $this->etat($id)['resolution']['ecoule_h'], $this->etat($id)['pire']], 'un ticket clos n’est plus « en retard »');
        $ticket = TicketService::query()->findOrFail($id);
        $ticket->forceFill(['statut' => 'ferme'])->save();
        self::assertSame(['ferme', 26.0], [$ticket->fresh()->statut, $this->etat($id)['resolution']['ecoule_h']], 'fermé : même date de résolution, même état');
        self::assertNull($this->sla->etatTicket(999999999), 'ticket inconnu');
    }

    public function test_tickets_ouverts_tries_et_isoles(): void
    {
        $ok = $this->ticket('normale', 60);
        $risque = $this->ticket('haute', 7 * 60);
        $retard = $this->ticket('urgente', 5 * 60);
        $clos = $this->ticket('urgente', 9 * 60);
        $this->connecter($this->direction, $this->a);
        TicketService::query()->findOrFail($clos)->forceFill(['statut' => 'resolu'])->save();
        $this->ticket('urgente', 10 * 60, $this->b);
        $this->connecter($this->direction, $this->a);
        $liste = $this->sla->ouverts(CarbonImmutable::now());
        self::assertSame([$retard, $risque, $ok], array_column($liste, 'ticket_id'), 'en retard, puis à risque, puis dans les délais ; ni résolu ni autre société');
        self::assertSame(['en_retard', 'a_risque', 'ok'], array_column($liste, 'pire'));
        self::assertCount(1, $this->sla->ouverts(CarbonImmutable::now(), 1), 'limite appliquée');
        $this->connecter($this->directionB, $this->b);
        self::assertCount(1, $this->sla->ouverts(CarbonImmutable::now()));
    }

    // ---------------------------------------------------------------- HTTP

    public function test_fiche_ticket_et_page_des_delais(): void
    {
        $id = $this->ticket('urgente', 5 * 60);
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$id)->assertOk()->assertSee('Délais d’intervention')
            ->assertSee('Prise en charge : En retard', false)->assertSee('Résolution : Dans les délais', false);
        $this->http($this->comptable, $this->a)->get('/operations/sla')->assertOk()->assertSee('Délais d’intervention (SLA)')->assertSee('Par défaut (2 h / 24 h)')
            ->assertSee('Seule la direction de la société modifie ces délais.')->assertDontSee('name="sla[urgente][resolution]"', false);
        $this->http($this->direction, $this->a)->get('/operations/sla')->assertOk()->assertSee('name="sla[urgente][resolution]"', false);
        $corps = ['sla' => ['normale' => ['prise_en_charge' => 48, 'resolution' => 240], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 8, 'resolution' => 30]]];
        $this->http($this->direction, $this->a)->put('/operations/sla', ['sla' => ['urgente' => ['prise_en_charge' => 50, 'resolution' => 30]] + $corps['sla']])->assertSessionHasErrors();
        $this->http($this->direction, $this->a)->put('/operations/sla', ['sla' => ['normale' => ['prise_en_charge' => 'x', 'resolution' => 5]] + $corps['sla']])->assertSessionHasErrors('sla.normale.prise_en_charge');
        self::assertSame(0, DB::table('sla_operations_029')->count());
        $this->http($this->direction, $this->a)->put('/operations/sla', $corps)->assertRedirect('/operations/sla')->assertSessionHas('succes');
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$id)->assertOk()->assertSee('Prise en charge : Dans les délais', false);
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->http($interdit, $this->a)->put('/operations/sla', $corps)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/sla')->assertOk()->assertSee('Par défaut (2 h / 24 h)');
        $this->http($this->directionB, $this->b)->get('/operations/tickets/'.$id)->assertNotFound();
    }
}
```

### FILE: tests/Feature/TableauBordExploitation029FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\TicketService;
use App\Services\TableauBordExploitation029;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class TableauBordExploitation029FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private TableauBordExploitation029 $tableau;
    private int $tech1;
    private int $tech2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('029');
        $this->tableau = app(TableauBordExploitation029::class);
        $this->tech1 = $this->membre('stock', $this->a)->id;
        $this->tech2 = $this->membre('stock', $this->a)->id;
        DB::table('users')->where('id', $this->tech1)->update(['nom' => 'Technicien Un']);
        DB::table('users')->where('id', $this->tech2)->update(['nom' => 'Technicien Deux']);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function ticket(string $priorite, string $type, float $heuresDepuisCreation, ?float $heuresPourResoudre = null, ?int $societe = null): int
    {
        $societe ??= $this->a;
        $acteur = $societe === $this->a ? $this->direction : $this->directionB;
        $client = $societe === $this->a ? $this->client : $this->nouveauClient($this->b);
        $this->connecter($acteur, $societe);
        $t = app(SuiviOperations::class)->creerTicket(['client_id' => $client, 'site_client_id' => null, 'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => $type,
            'priorite' => $priorite, 'objet' => 'Ticket de test', 'description' => 'Test', 'date_demande' => now()->toDateString()]);
        $cree = now()->subMinutes((int) round($heuresDepuisCreation * 60));
        DB::table('tickets_services')->where('id', $t->id)->update(['created_at' => $cree->format('Y-m-d H:i:s')]);
        if ($heuresPourResoudre !== null) {
            TicketService::query()->findOrFail($t->id)->forceFill(['statut' => 'resolu'])->save();
            DB::table('tickets_services')->where('id', $t->id)->update(['resolu_le' => $cree->addMinutes((int) round($heuresPourResoudre * 60))->format('Y-m-d H:i:s')]);
        }
        return (int) $t->id;
    }

    /** Intervention terminée (insérée via l'action puis finalisée en base) avec ou sans heures sur site. */
    private function terminee(int $ticketId, ?int $technicien, ?int $minutesSurSite): void
    {
        static $rang = 0;
        $ticket = TicketService::query()->findOrFail($ticketId);
        $this->connecter($this->direction, $this->a);
        $i = app(SuiviOperations::class)->planifierIntervention($ticket, ['technicien_id' => null, 'date_prevue' => now()->subDays(8)->setTime(8 + (++$rang % 10), 0)->format('Y-m-d H:i:s')]);
        $fin = now()->subDays(2)->setTime(10, 0);
        DB::table('interventions_services')->where('id', $i->id)->update(['statut' => 'terminee', 'technicien_id' => $technicien, 'resultat' => 'resolu', 'compte_rendu' => 'Fait',
            'date_realisation' => $fin->format('Y-m-d H:i:s'), 'heure_arrivee' => $minutesSurSite === null ? null : $fin->format('Y-m-d H:i:s'),
            'heure_depart' => $minutesSurSite === null ? null : $fin->addMinutes($minutesSurSite)->format('Y-m-d H:i:s')]);
    }

    /** Résout un ticket (après ses interventions, car un ticket résolu n'en reçoit plus) : date de résolution = création + $heures. */
    private function resoudre(int $ticketId, float $heuresDepuisCreation, float $heures): void
    {
        $this->connecter($this->direction, $this->a);
        TicketService::query()->findOrFail($ticketId)->forceFill(['statut' => 'resolu'])->save();
        DB::table('tickets_services')->where('id', $ticketId)->update(['resolu_le' => now()->subMinutes((int) round($heuresDepuisCreation * 60))->addMinutes((int) round($heures * 60))->format('Y-m-d H:i:s')]);
    }

    private function jeu(): void
    {
        $t1 = $this->ticket('normale', 'panne', 100);        // résolu en 10 h  : respecté (120 h)
        $t2 = $this->ticket('normale', 'panne', 300);        // résolu en 200 h : dépassé
        $t3 = $this->ticket('urgente', 'panne', 50);         // résolu en 5 h   : respecté (24 h)
        $t6 = $this->ticket('normale', 'maintenance', 20);   // résolu en 2 h   : respecté, préventif
        $this->terminee($t1, $this->tech1, 60);
        $this->terminee($t2, $this->tech2, 90);
        $this->terminee($t2, $this->tech2, 30);
        $this->terminee($t3, $this->tech1, 120);
        $this->terminee($t6, $this->tech2, null);            // pas d'heures saisies : exclue des durées
        $this->resoudre($t1, 100, 10);
        $this->resoudre($t2, 300, 200);
        $this->resoudre($t3, 50, 5);
        $this->resoudre($t6, 20, 2);
        $this->ticket('normale', 'panne', 150);              // ouvert, en retard
        $this->ticket('normale', 'panne', 1);                // ouvert, dans les délais
        $this->ticket('urgente', 'panne', 100 / 60);         // ouvert, 1,67 h sur 2 h : à risque
    }

    public function test_indicateurs_chiffres(): void
    {
        $this->jeu();
        $this->connecter($this->direction, $this->a);
        $t = $this->tableau->lire(30);
        self::assertSame([3, 1, 1], [$t['tickets_ouverts'], $t['retard_sla'], $t['a_risque']]);
        self::assertCount(2, $t['tickets_critiques']);
        self::assertSame(['en_retard', 'a_risque'], array_column($t['tickets_critiques'], 'pire'), 'les plus en retard d’abord');
        $p = $t['periode'];
        self::assertSame([7, 4], [$p['crees'], $p['resolus']]);
        self::assertEqualsWithDelta(54.3, $p['delai_moyen_h'], 0.001, '(10 + 200 + 5 + 2) / 4 = 54,25');
        self::assertEqualsWithDelta(75.0, $p['sla_respecte_pct'], 0.001, '3 respectés sur 4');
        self::assertEqualsWithDelta(75.0, $p['premier_passage_pct'], 0.001, '3 résolus au premier passage sur 4 tickets avec intervention');
        self::assertSame(4, $p['premier_passage_base']);
        self::assertSame([1, 4], [$t['repartition']['preventif'], $t['repartition']['correctif']]);
        self::assertEqualsWithDelta(20.0, $t['repartition']['part_preventif_pct'], 0.001);
        self::assertSame(4, $t['terrain']['mesurees']);
        self::assertEqualsWithDelta(75.0, $t['terrain']['duree_moyenne_min'], 0.001, '(60 + 90 + 30 + 120) / 4');
        self::assertSame([['technicien' => 'Technicien Un', 'interventions' => 2, 'heures' => 3.0], ['technicien' => 'Technicien Deux', 'interventions' => 2, 'heures' => 2.0]], $t['terrain']['par_technicien']);
        self::assertSame(30, $t['jours']);
    }

    public function test_la_periode_delimite_les_resultats_mais_pas_la_file_de_travail(): void
    {
        $this->jeu();
        $vieux = $this->ticket('normale', 'panne', 60 * 24, 5); // créé il y a 60 jours, résolu en 5 h
        $this->connecter($this->direction, $this->a);
        $court = $this->tableau->lire(30);
        $long = $this->tableau->lire(90);
        self::assertSame([7, 4], [$court['periode']['crees'], $court['periode']['resolus']]);
        self::assertSame([8, 5], [$long['periode']['crees'], $long['periode']['resolus']], 'la période de 90 jours inclut le ticket de 60 jours');
        self::assertSame($court['tickets_ouverts'], $long['tickets_ouverts'], 'les tickets ouverts ne dépendent pas de la période');
        self::assertNotNull($vieux);
    }

    public function test_interventions_a_venir_et_parc(): void
    {
        $this->connecter($this->direction, $this->a);
        $ops = app(SuiviOperations::class);
        $ticket = $ops->creerTicket(['client_id' => $this->client, 'site_client_id' => $this->site, 'reference' => 'T'.bin2hex(random_bytes(4)), 'type' => 'panne', 'priorite' => 'normale', 'objet' => 'x', 'description' => 'x', 'date_demande' => now()->toDateString()]);
        $hier = now()->subDay()->setTime(10, 0);
        $aujourdhui = now()->setTime(23, 59, 0);
        $ops->planifierIntervention($ticket, ['technicien_id' => $this->tech1, 'date_prevue' => $hier->format('Y-m-d H:i:s')]);
        $ops->planifierIntervention($ticket, ['technicien_id' => $this->tech2, 'date_prevue' => $aujourdhui->format('Y-m-d H:i:s')]);
        DB::table('equipements_028')->insert(['societe_id' => $this->a, 'client_id' => $this->client, 'designation' => 'Sirène', 'date_installation' => '2026-01-10',
            'statut' => 'en_panne', 'garantie_jusqu_au' => now()->addDays(20)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('equipements_028')->insert(['societe_id' => $this->a, 'client_id' => $this->client, 'designation' => 'Clavier', 'date_installation' => '2026-01-10',
            'statut' => 'en_service', 'created_at' => now(), 'updated_at' => now()]);
        $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(5)->toDateString()]);
        $this->nouveauPlan($this->a, ['prochaine_visite' => now()->subDays(3)->toDateString()]);
        $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(60)->toDateString()]);
        $t = $this->tableau->lire(30, CarbonImmutable::now());
        $semaine = \App\Support\CalculPlanning029::semaine(now()->toDateString());
        $attenduSemaine = 1 + (substr($hier->toDateString(), 0, 10) >= $semaine['debut'] ? 1 : 0);
        self::assertSame([1, $attenduSemaine, 1], [$t['interventions']['aujourdhui'], $t['interventions']['semaine'], $t['interventions']['en_retard']]);
        self::assertSame([1, 1, 1, 1, 1], [$t['parc']['en_panne'], $t['parc']['en_service'], $t['parc']['garantie_proche'], $t['parc']['visites_en_retard'], $t['parc']['visites_a_planifier'] - 1]);
    }

    public function test_tableau_vide_sans_division_par_zero(): void
    {
        $this->connecter($this->direction, $this->a);
        $t = $this->tableau->lire(90);
        self::assertSame([0, 0, 0, 0], [$t['tickets_ouverts'], $t['periode']['crees'], $t['periode']['resolus'], $t['terrain']['mesurees']]);
        self::assertSame([null, null, null, null, null], [$t['periode']['delai_moyen_h'], $t['periode']['sla_respecte_pct'], $t['periode']['premier_passage_pct'],
            $t['repartition']['part_preventif_pct'], $t['terrain']['duree_moyenne_min']]);
        self::assertSame([], $t['terrain']['par_technicien']);
    }

    public function test_isolation_entre_societes(): void
    {
        $this->jeu();
        $this->ticket('urgente', 'panne', 80, 3, $this->b);
        $this->ticket('normale', 'panne', 200, null, $this->b);
        $this->connecter($this->directionB, $this->b);
        $b = $this->tableau->lire(30);
        self::assertSame([1, 1, 1, 1], [$b['tickets_ouverts'], $b['retard_sla'], $b['periode']['crees'] - 1, $b['periode']['resolus']]);
        self::assertSame([0, 0], [$b['repartition']['preventif'], $b['terrain']['mesurees']]);
        $this->connecter($this->direction, $this->a);
        self::assertSame(7, $this->tableau->lire(30)['periode']['crees'], 'la société A ne voit rien de B');
    }

    public function test_page_http_et_droits(): void
    {
        $this->jeu();
        $page = $this->http($this->direction, $this->a)->get('/operations/tableau-de-bord?jours=30')->assertOk();
        $page->assertSee('Tableau de bord d’exploitation')->assertSee('54,3 h')->assertSee('75,0 %')->assertSee('20,0 %')->assertSee('75 min')
            ->assertSee('Technicien Un')->assertSee('Résultats sur 30 jours')->assertSee('En retard');
        $this->http($this->direction, $this->a)->get('/operations/tableau-de-bord')->assertOk()->assertSee('Résultats sur 90 jours');
        $this->http($this->direction, $this->a)->get('/operations/tableau-de-bord?jours=45')->assertSessionHasErrors('jours');
        $this->http($this->direction, $this->a)->get('/operations/tableau-de-bord?jours=abc')->assertSessionHasErrors('jours');
        $this->http($this->comptable, $this->a)->get('/operations/tableau-de-bord')->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->get('/operations/tableau-de-bord')->assertOk();
        $this->http($this->sansAcces ?? $this->utilisateur(), $this->a)->get('/operations/tableau-de-bord')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/tableau-de-bord?jours=30')->assertOk()->assertDontSee('Technicien Un')->assertSee('Résultats sur 30 jours');
    }
}
```

### FILE: phpunit.fortitude029.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 029 — Planning, délais d’intervention et tableau de bord d’exploitation">
        <file>tests/Unit/PlanningEtSla029UnitTest.php</file>
        <file>tests/Feature/PlanningTechniciens029FeatureTest.php</file>
        <file>tests/Feature/SlaOperations029FeatureTest.php</file>
        <file>tests/Feature/TableauBordExploitation029FeatureTest.php</file>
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

### FILE: GUIDE_029_PLANNING_SLA_TABLEAU_DE_BORD.md | MODE: create
````markdown
# Livraison 029 — Planning des techniciens, délais d'intervention (SLA) et tableau de bord d'exploitation

Suite et fin du module « exploitation terrain » (Aegis, Argos, Sentinel). Prérequis : livraison 028.
Cette livraison **remplace 3 fichiers de la 028** (sauvegardés dans `.fortitude_backups`) et modifie deux vues existantes par script.

## 1. Planning des techniciens
- Page **Planning des techniciens** : une semaine (lundi → dimanche), une ligne par technicien et une ligne « Non affectées », les interventions
  de chaque jour avec heure de début et de fin, client, site, type, priorité. Navigation semaine précédente / suivante, filtre par technicien.
- **Déplacer** une intervention planifiée (date et heure, technicien, durée) depuis le planning ; audit à chaque replanification.
- **Règle : un technicien ne peut pas avoir deux interventions planifiées qui se chevauchent**, quel que soit l'écran utilisé (planification du ticket,
  génération de visites, planning) et **toutes sociétés confondues** (un prestataire sert plusieurs sociétés). Des plages qui se touchent sont admises.
  Le message ne révèle jamais le détail d'une intervention d'une autre société. La durée par défaut d'une intervention est de 60 minutes.
- Les chevauchements déjà présents dans les données sont **signalés en rouge** sans rien bloquer (terminer ou annuler reste possible).
- La génération groupée des visites préventives enchaîne désormais les visites d'un même technicien sur des **créneaux libres successifs**
  (dès 9 h, journée de 9 h à 18 h, jour suivant si la journée est pleine) ; une génération manuelle sur un créneau occupé est refusée.

## 2. Délais d'intervention (SLA)
- Deux délais par priorité, en **heures calendaires depuis la création du ticket** : **prise en charge** (première intervention planifiée ou réalisée,
  hors annulée) et **résolution** (passage du ticket à « résolu »).
- Valeurs par défaut : normale 24 h / 120 h, haute 8 h / 48 h, urgente 2 h / 24 h. La **direction** de la société les modifie (page « Délais (SLA) ») ;
  chaque société a les siens. Un délai de résolution ne peut pas être inférieur à celui de prise en charge.
- États : dans les délais, **à risque** (75 % du délai consommé), **en retard** ; pour un ticket traité : respecté, dépassé ; sans objet (clos sans intervention).
- L'état s'affiche sur la **fiche du ticket** et alimente le tableau de bord. Aucune alerte n'est envoyée.
- La **date de résolution** des tickets est désormais enregistrée automatiquement (première résolution ; effacée si le ticket est rouvert).
  Pour les tickets déjà résolus, elle est reconstituée à la migration à partir du journal d'audit, à défaut de la dernière modification.

## 3. Tableau de bord d'exploitation
- **À traiter maintenant** : tickets ouverts, en retard, à risque (les plus critiques listés), interventions du jour, de la semaine et dépassées,
  visites préventives à planifier (dont en retard), équipements en panne et garanties proches.
- **Résultats sur 30, 90, 180 ou 365 jours** : tickets créés et résolus, délai moyen de résolution, part des délais respectés, résolution au premier passage
  (un seul passage sur les tickets résolus avec intervention), part de préventif contre correctif, durée moyenne sur site et heures par technicien
  (d'après les heures d'arrivée et de départ de la clôture détaillée).

## Droits
Consultation : tout membre de la société. Déplacement d'intervention : direction, stock, prestataire `intervenant`, accès groupe complet.
Configuration des délais : direction de la société (rôle local) ou accès groupe complet.

## Installation
```cmd
php apply_patch.php livraison_029_planning_sla_tableau_de_bord.md
php artisan migrate
php apply_edits_029.php
php apply_nav_029.php
php artisan optimize:clear
```
`apply_edits_029.php` ajoute le bloc de délais à la fiche du ticket et les liens à la page Opérations ; `apply_nav_029.php` ajoute les liens au menu.
Les deux scripts sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les délais personnalisés et la date de résolution).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude029.xml
vendor\bin\phpunit -c phpunit.fortitude028.xml
vendor\bin\phpunit -c phpunit.fortitude022.xml tests\Feature\Operations015Test.php
```

## Recette manuelle
1. Planning : planifier deux interventions du même technicien qui se chevauchent depuis la fiche d'un ticket : la seconde est refusée avec l'heure et le ticket en conflit.
2. Planning : « Déplacer » une intervention vers un créneau libre ; elle change de case ; sur un créneau occupé, elle est refusée.
3. Maintenance préventive : plusieurs plans dus avec le même technicien par défaut : « Générer toutes » crée des visites à 9 h, 10 h 30, 12 h… sans chevauchement.
4. Délais (SLA) : avec la direction, passer l'urgente à 1 h / 8 h ; avec un autre rôle, la page est en lecture seule.
5. Créer un ticket urgent, attendre ou vieillir sa date : la fiche affiche « Prise en charge : En retard » ; planifier une intervention puis résoudre le ticket : « Respecté » ou « Dépassé ».
6. Tableau de bord : les chiffres du jour et de la période ; changer la période (30/90/180/365 jours).

## Limites connues
- Délais en **heures calendaires** : pas de jours ouvrés, d'heures de bureau ni de jours fériés.
- Pas d'alerte ni de notification : les retards sont affichés, pas envoyés. Pas de glisser-déposer sur le planning (formulaire « Déplacer »).
- La règle de chevauchement s'applique aux créations et aux modifications ; les chevauchements historiques ne sont que signalés.
- Les anciennes interventions ont une durée de 60 minutes par défaut ; les heures d'arrivée et de départ ne sont renseignées que par la clôture détaillée.
- Les dates de résolution reconstituées pour l'historique sont une approximation (première résolution du journal d'audit, sinon dernière modification).
- Module suivant prévu : Sentinel (rondes, agents, incidents).
````
