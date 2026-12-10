<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\InterventionService;
use App\Models\PlanMaintenance;
use App\Models\TicketService;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SuiviOperations
{
    /** @param array<string, mixed> $donnees */
    public function creerTicket(array $donnees): TicketService
    {
        return DB::transaction(function () use ($donnees): TicketService {
            $ticket = new TicketService();
            $ticket->fill($donnees);
            $ticket->created_by = Auth::id();
            $ticket->save();
            $this->auditer('tickets_services', (int) $ticket->id, 'create', null, $ticket->getAttributes());
            return $ticket;
        });
    }

    public function changerStatut(TicketService $ticket, string $statut): void
    {
        DB::transaction(function () use ($ticket, $statut): void {
            $verrou = TicketService::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $autorisations = [
                'ouvert' => ['en_cours', 'resolu'],
                'en_cours' => ['resolu'],
                'resolu' => ['en_cours', 'ferme'],
                'ferme' => [],
            ];
            if (!in_array($statut, $autorisations[$verrou->statut] ?? [], true)) {
                throw ValidationException::withMessages(['statut' => 'Transition de ticket non autorisée.']);
            }
            if ($statut === 'ferme' && InterventionService::query()->where('ticket_id', $verrou->id)
                ->where('statut', 'planifiee')->exists()) {
                throw ValidationException::withMessages(['statut' => 'Une intervention planifiée empêche la fermeture du ticket.']);
            }
            $avant = $verrou->getAttributes();
            $verrou->statut = $statut;
            $verrou->save();
            $this->auditer('tickets_services', (int) $verrou->id, 'update', $avant, $verrou->getAttributes());
        });
    }

    /** @param array<string, mixed> $donnees */
    public function planifierIntervention(TicketService $ticket, array $donnees): InterventionService
    {
        return DB::transaction(function () use ($ticket, $donnees): InterventionService {
            $verrou = TicketService::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if (in_array($verrou->statut, ['resolu', 'ferme'], true)) {
                throw ValidationException::withMessages(['ticket' => 'Un ticket résolu ou fermé ne peut recevoir de nouvelle intervention.']);
            }
            $intervention = new InterventionService();
            $intervention->fill($donnees);
            $intervention->ticket_id = $verrou->id;
            $intervention->created_by = Auth::id();
            $intervention->save();
            $this->auditer('interventions_services', (int) $intervention->id, 'create', null, $intervention->getAttributes());
            if ($verrou->statut === 'ouvert') {
                $avant = $verrou->getAttributes();
                $verrou->statut = 'en_cours';
                $verrou->save();
                $this->auditer('tickets_services', (int) $verrou->id, 'update', $avant, $verrou->getAttributes());
            }
            return $intervention;
        });
    }

    /** @param array<string, mixed> $donnees */
    public function terminerIntervention(TicketService $ticket, InterventionService $intervention, array $donnees): void
    {
        DB::transaction(function () use ($ticket, $intervention, $donnees): void {
            $verrouTicket = TicketService::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $ligne = InterventionService::query()->whereKey($intervention->id)
                ->where('ticket_id', $verrouTicket->id)->lockForUpdate()->firstOrFail();
            if ($verrouTicket->statut === 'ferme' || $ligne->statut !== 'planifiee') {
                throw ValidationException::withMessages(['intervention' => 'Cette intervention ne peut plus être terminée.']);
            }
            $avant = $ligne->getAttributes();
            $ligne->statut = 'terminee';
            $ligne->date_realisation = $donnees['date_realisation'];
            $ligne->compte_rendu = $donnees['compte_rendu'];
            $ligne->resultat = $donnees['resultat'];
            $ligne->save();
            $this->auditer('interventions_services', (int) $ligne->id, 'update', $avant, $ligne->getAttributes());
            // La résolution du ticket reste une action humaine distincte.
        });
    }

    /** @param array<string, mixed> $donnees */
    public function creerPlan(array $donnees): PlanMaintenance
    {
        return DB::transaction(function () use ($donnees): PlanMaintenance {
            $plan = new PlanMaintenance();
            $plan->fill($donnees);
            $plan->created_by = Auth::id();
            $plan->save();
            $this->auditer('plans_maintenance', (int) $plan->id, 'create', null, $plan->getAttributes());
            return $plan;
        });
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id(Auth::user()),
            'user_id' => Auth::id(),
            'table_name' => $table,
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
