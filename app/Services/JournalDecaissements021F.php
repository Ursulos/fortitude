<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Journal déclaratif de sorties réellement effectuées. N'altère jamais la comptabilité V2. */
final class JournalDecaissements021F
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): int
    {
        return DB::transaction(function () use ($donnees): int {
            $societe = SocieteActive::id(Auth::user());
            // Les références étrangères sont recontrôlées au niveau serveur, dans la transaction.
            if (! empty($donnees['compte_id']) && ! DB::table('comptes')
                ->where('societe_id',$societe)->where('id',$donnees['compte_id'])
                ->where('actif',1)->exists()) {
                throw ValidationException::withMessages(['compte_id'=>'Compte inaccessible ou inactif.']);
            }
            if (! empty($donnees['fournisseur_facture_id']) && ! DB::table('fournisseurs_factures')
                ->where('societe_id',$societe)->where('id',$donnees['fournisseur_facture_id'])->exists()) {
                throw ValidationException::withMessages(['fournisseur_facture_id'=>'Facture fournisseur inaccessible.']);
            }
            $ligne = array_merge($donnees, [
                'societe_id'=>$societe, 'statut'=>'actif',
                'created_by'=>Auth::id(), 'created_at'=>now(), 'updated_at'=>now(),
            ]);
            $id = (int) DB::table('decaissements_021f')->insertGetId($ligne);
            $this->auditer($societe,$id,'create',null,$ligne);
            return $id;
        });
    }

    public function annuler(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $societe = SocieteActive::id(Auth::user());
            $avant = DB::table('decaissements_021f')->where('societe_id',$societe)
                ->where('id',$id)->lockForUpdate()->first();
            if (! $avant) { abort(404); }
            if ($avant->statut !== 'actif') {
                throw ValidationException::withMessages(['statut'=>'Cette sortie est déjà annulée.']);
            }
            DB::table('decaissements_021f')->where('societe_id',$societe)->where('id',$id)->update([
                'statut'=>'annule','annule_par'=>Auth::id(),
                'annule_le'=>now(),'updated_at'=>now(),
            ]);
            $apres = DB::table('decaissements_021f')->where('societe_id',$societe)
                ->where('id',$id)->first();
            $this->auditer($societe,$id,'update',(array)$avant,(array)$apres);
        });
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id'=>$societe,'user_id'=>Auth::id(),
            'table_name'=>'decaissements_021f','row_id'=>$id,'action'=>$action,
            'avant'=>$avant === null ? null : json_encode($avant,JSON_THROW_ON_ERROR),
            'apres'=>json_encode($apres,JSON_THROW_ON_ERROR),
        ]);
    }

    /** Calcul DECIMAL sans float, centimes préservés. */
    public static function netIndicatif(string $entrees, string $sorties): string
    {
        return (string) BigDecimal::of($entrees)->minus(BigDecimal::of($sorties))->toScale(2);
    }
}
