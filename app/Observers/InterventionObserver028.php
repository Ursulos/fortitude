<?php
declare(strict_types=1);

namespace App\Observers;

use App\Models\InterventionService;
use App\Services\MaintenancePreventive028;
use Illuminate\Support\Facades\Schema;

/** Réagit à la fin d'une intervention, QUEL QUE SOIT l'écran utilisé (clôture simple ou détaillée). */
final class InterventionObserver028
{
    public function updated(InterventionService $intervention): void
    {
        if ($intervention->wasChanged('statut') && $intervention->statut === 'terminee' && Schema::hasTable('visites_maintenance_028')) {
            app(MaintenancePreventive028::class)->apresIntervention($intervention);
        }
    }
}
