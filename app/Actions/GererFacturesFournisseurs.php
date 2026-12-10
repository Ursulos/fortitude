<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\FactureFournisseur;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GererFacturesFournisseurs
{
    public function __construct(private readonly JournaliserPiece $journal) {}

    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): FactureFournisseur
    {
        abort_if(Auth::user() === null, 403);
        return DB::transaction(function () use ($donnees): FactureFournisseur {
            // Montant payé = 0 par défaut dans le schéma, jamais fourni par le navigateur.
            $facture = FactureFournisseur::query()->create($donnees);
            $this->journal->creation('fournisseurs_factures', (int) $facture->id, $facture->getAttributes());
            return $facture;
        });
    }

    /** @param array{montant:string, date_paiement:string} $donnees */
    public function enregistrerPaiement(FactureFournisseur $facture, array $donnees): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        DB::transaction(function () use ($facture, $donnees, $user): void {
            // Verrouille l'écriture concurrente, le scope société reste appliqué.
            $verrouillee = FactureFournisseur::query()->lockForUpdate()->findOrFail($facture->id);
            $avant = $verrouillee->getAttributes();
            $reste = BigDecimal::of((string) $verrouillee->montant_ttc)
                ->minus((string) $verrouillee->montant_paye)->toScale(2);
            $versement = BigDecimal::of($donnees['montant'])->toScale(2);
            if ($reste->isLessThanOrEqualTo('0.00') || $versement->isGreaterThan($reste)) {
                throw ValidationException::withMessages([
                    'montant' => 'Le versement doit être positif et ne pas dépasser le reste à payer.',
                ]);
            }
            $verrouillee->montant_paye = (string) BigDecimal::of((string) $verrouillee->montant_paye)
                ->plus($versement)->toScale(2);
            // Le schéma ne dispose que d'une date de paiement : elle suit la dernière saisie.
            $verrouillee->date_paiement = $donnees['date_paiement'];
            $verrouillee->save();
            DB::table('audit_log')->insert([
                'societe_id' => (int) $verrouillee->societe_id,
                'user_id' => $user->id,
                'table_name' => 'fournisseurs_factures',
                'row_id' => (int) $verrouillee->id,
                'action' => 'update',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR),
                'apres' => json_encode($verrouillee->getAttributes(), JSON_THROW_ON_ERROR),
            ]);
        });
    }
}
