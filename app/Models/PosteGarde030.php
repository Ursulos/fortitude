<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Poste de garde chez un client (site, contrat, consignes, effectif requis). Isolé par société. */
final class PosteGarde030 extends Model
{
    use AppartientASociete;

    protected $table = 'postes_garde_030';
    protected $fillable = ['client_id', 'site_client_id', 'contrat_id', 'nom', 'type', 'consignes', 'effectif_requis', 'actif', 'created_by'];
}
