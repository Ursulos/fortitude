<?php
declare(strict_types=1);
namespace App\Models;
use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
final class ContratClient extends Model
{
    use AppartientASociete;
    protected $table = 'contrats_clients';
    protected $fillable = ['client_id', 'site_client_id', 'proforma_id', 'opportunite_id',
        'reference', 'objet', 'date_debut', 'date_fin', 'periodicite', 'montant_ht_previsionnel', 'notes'];
}
