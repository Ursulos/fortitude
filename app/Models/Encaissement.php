<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Encaissement extends Model
{
    use AppartientASociete;

    protected $table = 'encaissements';
    public $timestamps = false;
    protected $fillable = ['date_encaissement', 'numero_facture', 'mode_paiement', 'compte_id', 'reference', 'montant', 'statut', 'observations', 'created_by'];
}
