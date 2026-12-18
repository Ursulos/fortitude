<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Alarme035 extends Model
{
    use AppartientASociete;

    protected $table = 'alarmes_035';
    protected $fillable = ['abonne_id', 'type', 'zone', 'source', 'priorite', 'delai_cible_secondes', 'recu_le', 'statut', 'operateur_id', 'prise_en_charge_le',
        'intervention_demandee_le', 'resultat', 'commentaire_cloture', 'cloture_le', 'created_by'];
}
