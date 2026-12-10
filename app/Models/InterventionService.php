<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class InterventionService extends Model
{
    use AppartientASociete;

    protected $table = 'interventions_services';
    protected $fillable = ['ticket_id', 'technicien_id', 'date_prevue'];
}
