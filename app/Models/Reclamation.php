<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Reclamation extends Model
{
    use AppartientASociete;

    protected $table = 'reclamations';
    public $timestamps = false;

    protected $fillable = [
        'client_id', 'date_reclamation', 'facture_numero', 'motif', 'statut', 'observations',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function echanges(): HasMany
    {
        return $this->hasMany(EchangeReclamation::class, 'reclamation_id')
            ->orderBy('date_echange')->orderBy('id');
    }
}
