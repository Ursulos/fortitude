<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\Avoir;
use App\Models\Encaissement;
use App\Models\Facture;
use App\Support\Montant;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class CreerPieceComptable
{
    public function __construct(private readonly JournaliserPiece $journal) {}

    /** @param array<string, mixed> $donnees */
    public function facture(array $donnees): Facture
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        return DB::transaction(function () use ($donnees, $societe, $user): Facture {
            $taux = (string) DB::table('societes')->where('id', $societe)->value('tva_taux');
            $donnees['tva'] = ($donnees['tva'] ?? null) === null || $donnees['tva'] === ''
                ? Montant::tva((string) $donnees['montant_ht'], $taux)
                : $donnees['tva'];
            $donnees['created_by'] = $user->id;
            $facture = Facture::query()->create($donnees);
            $this->journal->creation('factures', (int) $facture->id, $facture->getAttributes());
            return $facture;
        });
    }

    /** @param array<string, mixed> $donnees */
    public function encaissement(array $donnees): Encaissement
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        return DB::transaction(function () use ($donnees, $user): Encaissement {
            $donnees['created_by'] = $user->id;
            $paiement = Encaissement::query()->create($donnees);
            $this->journal->creation('encaissements', (int) $paiement->id, $paiement->getAttributes());
            return $paiement;
        });
    }

    /** @param array<string, mixed> $donnees */
    public function avoir(array $donnees): Avoir
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        return DB::transaction(function () use ($donnees, $user): Avoir {
            if (! empty($donnees['facture_numero'])) {
                // Le client de l'avoir sur facture est imposé par la facture de la société active.
                $facture = Facture::query()->where('numero', $donnees['facture_numero'])->firstOrFail();
                $donnees['client_id'] = $facture->client_id;
            } else {
                $donnees['facture_numero'] = null;
            }
            $donnees['created_by'] = $user->id;
            $avoir = Avoir::query()->create($donnees);
            $this->journal->creation('avoirs', (int) $avoir->id, $avoir->getAttributes());
            return $avoir;
        });
    }
}
