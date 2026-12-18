<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Site surveillé par la télésurveillance. Le mot de passe verbal chiffré n'est jamais exposé (masqué à la sérialisation). */
final class AbonneAlarme035 extends Model
{
    use AppartientASociete;

    protected $table = 'abonnes_alarme_035';
    protected $fillable = ['site_client_id', 'contrat_id', 'numero_abonne', 'statut', 'transmetteur_reference', 'consignes_operateur', 'mot_de_passe_chiffre', 'created_by'];
    protected $hidden = ['mot_de_passe_chiffre'];
}
