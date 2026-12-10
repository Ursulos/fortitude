<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class TicketService extends Model
{
    use AppartientASociete;

    protected $table = 'tickets_services';
    protected $fillable = ['client_id', 'site_client_id', 'contrat_id', 'reclamation_id',
        'reference', 'type', 'priorite', 'objet', 'description', 'date_demande'];
}
