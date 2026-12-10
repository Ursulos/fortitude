<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Facture extends Model
{
    use AppartientASociete;

    protected $table = 'factures';
    public $timestamps = false;
    protected $fillable = ['numero', 'date_facture', 'client_id', 'type_service', 'periode_facturee', 'montant_ht', 'tva', 'delai_jours', 'origine', 'observations', 'created_by'];
}
