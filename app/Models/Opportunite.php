<?php
declare(strict_types=1);
namespace App\Models;
use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
final class Opportunite extends Model
{
    use AppartientASociete;
    protected $table = 'opportunites';
    protected $fillable = ['prospect_id', 'titre', 'etape', 'montant_estime_ht', 'probabilite', 'cloture_prevue', 'devis_id', 'proforma_id', 'notes'];
}
