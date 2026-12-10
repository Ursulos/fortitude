<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EchangeReclamation extends Model
{
    use AppartientASociete;

    protected $table = 'echanges_reclamations';
    public $timestamps = false;

    protected $fillable = [
        'reclamation_id', 'date_echange', 'type_echange', 'contenu',
    ];

    public function reclamation(): BelongsTo
    {
        return $this->belongsTo(Reclamation::class, 'reclamation_id');
    }
}
