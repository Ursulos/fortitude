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
