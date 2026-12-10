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
