<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Devis commercial natif. Isolé par société (scope global). Distinct de la table historique `devis`. */
final class DevisCommercial025 extends Model
{
    use AppartientASociete;

    public const LIBELLES = ['brouillon' => 'Brouillon', 'envoye' => 'Envoyé', 'accepte' => 'Accepté',
        'refuse' => 'Refusé', 'expire' => 'Expiré', 'annule' => 'Annulé'];

    protected $table = 'devis_commerciaux_025';
    protected $fillable = ['annee', 'sequence', 'numero', 'revision', 'devis_parent_id', 'opportunite_id', 'prospect_id',
        'client_id', 'commercial_id', 'objet', 'statut', 'date_devis', 'date_validite', 'conditions',
        'total_ht', 'total_tva', 'total_ttc', 'date_envoi', 'date_decision', 'signataire_client',
        'reference_bon_commande', 'motif_decision', 'contrat_id', 'created_by'];

    /** Statut affiché : un devis envoyé dont la validité est dépassée est expiré (aucune écriture nécessaire). */
    public function statutEffectif(?string $aujourdhui = null): string
    {
        $aujourdhui ??= now()->toDateString();
        if ($this->statut === 'envoye' && (string) $this->date_validite < $aujourdhui) {
            return 'expire';
        }
        return (string) $this->statut;
    }
}
