<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class TacheOperationnelle extends Model
{
    use AppartientASociete;

    protected $table = 'taches_operationnelles';

    protected $fillable = [
        'responsable_user_id', 'client_id', 'ticket_id', 'contrat_id',
        'titre', 'description', 'priorite', 'echeance_le',
    ];
}
