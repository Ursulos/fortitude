<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Ligne du journal d'une alarme : historique non modifiable (aucune mise à jour, aucune suppression par l'application). */
final class ActionAlarme035 extends Model
{
    use AppartientASociete;

    public const UPDATED_AT = null;
    protected $table = 'actions_alarme_035';
    protected $fillable = ['alarme_id', 'horodatage', 'type', 'contact_id', 'resultat', 'commentaire', 'user_id'];
}
