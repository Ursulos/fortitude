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
