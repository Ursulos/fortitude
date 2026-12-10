<?php
declare(strict_types=1);

namespace App\Observers;

use App\Models\TicketService;
use App\Services\MaintenancePreventive028;
use Illuminate\Support\Facades\Schema;

/** Un ticket de visite préventive clos sans intervention réalisée annule la visite et fait passer le plan au cycle suivant. */
final class TicketObserver028
{
    public function updated(TicketService $ticket): void
    {
        if ($ticket->wasChanged('statut') && in_array($ticket->statut, ['resolu', 'ferme'], true) && Schema::hasTable('visites_maintenance_028')) {
            app(MaintenancePreventive028::class)->apresTicketClos($ticket);
        }
    }
}
