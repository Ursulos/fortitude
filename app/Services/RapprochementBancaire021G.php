<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Livre de caisse indicatif : ouverture + crédits V2 par compte − sorties 021F
 * et transferts internes. Les relevés servent à vérifier, jamais à doubler le livre.
 * Les dates V2 sont déclaratives : le solde n'est pas une certification bancaire.
 */
final class RapprochementBancaire021G
{
    public static function argent(string|int|float|null $valeur): BigDecimal
    {
        return BigDecimal::of((string)($valeur ?? '0'))->toScale(2);
    }

    public function compte(int $societe, int $compte): object
    {
        $ligne = DB::table('comptes')->where('societe_id',$societe)->where('id',$compte)->first();
        if (!$ligne) { abort(404); }
        return $ligne;
    }

    public function ouverture(int $societe, int $compte): ?object
    {
        return DB::table('soldes_ouverture_021g')->where('societe_id',$societe)->where('compte_id',$compte)->first();
    }

    public function enregistrerOuverture(int $societe,int $compte,array $data,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$compte,$data,$auteur): void {
            $c=$this->compte($societe,$compte);
            if (!$c->actif) { throw ValidationException::withMessages(['compte'=>'Compte inactif.']); }
            if ($this->ouverture($societe,$compte)) {
                throw ValidationException::withMessages(['compte'=>'Ouverture déjà fixée : aucune réécriture silencieuse autorisée.']);
            }
            $id=DB::table('soldes_ouverture_021g')->insertGetId([
                'societe_id'=>$societe,'compte_id'=>$compte,'date_ouverture'=>$data['date_ouverture'],
                'solde'=>(string)self::argent($data['solde']),'created_by'=>$auteur,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $this->audit($societe,(int)$id,'soldes_ouverture_021g','create',null,$data,$auteur);
        });
    }

    private function dateLimite(int $societe,int $compte): string
    {
        $o=$this->ouverture($societe,$compte);
        if (!$o) { throw ValidationException::withMessages(['compte'=>'Définir un solde d’ouverture avant cette opération.']); }
        return (string)$o->date_ouverture;
    }

    public function enregistrerVirement(int $societe,array $data,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$data,$auteur): void {
            $depart=(int)$data['compte_source_id']; $arrivee=(int)$data['compte_destination_id'];
            if ($depart===$arrivee) { throw ValidationException::withMessages(['compte_destination_id'=>'Choisir deux comptes différents.']); }
            foreach ([$depart,$arrivee] as $id) {
                $c=$this->compte($societe,$id);
                if (!$c->actif) { throw ValidationException::withMessages(['compte_source_id'=>'Compte inactif.']); }
                if ($data['date_virement'] <= $this->dateLimite($societe,$id)) {
                    throw ValidationException::withMessages(['date_virement'=>'Date postérieure aux deux ouvertures requise.']);
                }
            }
            $row=[
                'societe_id'=>$societe,'compte_source_id'=>$depart,'compte_destination_id'=>$arrivee,
                'date_virement'=>$data['date_virement'],'montant'=>(string)self::argent($data['montant']),
                'reference'=>$data['reference'],'statut'=>'actif','created_by'=>$auteur,
                'created_at'=>now(),'updated_at'=>now(),
            ];
            $id=(int)DB::table('virements_internes_021g')->insertGetId($row);
            $this->audit($societe,$id,'virements_internes_021g','create',null,$row,$auteur);
        });
    }

    public function annulerVirement(int $societe,int $id,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$id,$auteur): void {
            $v=DB::table('virements_internes_021g')->where('societe_id',$societe)->where('id',$id)
                ->lockForUpdate()->first();
            if (!$v) { abort(404); }
            if ($v->statut!=='actif') { throw ValidationException::withMessages(['virement'=>'Déjà annulé.']); }
            if (DB::table('lignes_releve_021g')->where('societe_id',$societe)->where('statut','actif')
                ->whereIn('source_type',['virement_entree','virement_sortie'])->where('source_id',$id)->exists()) {
                throw ValidationException::withMessages(['virement'=>'Dissocier les deux rapprochements avant annulation.']);
            }
            DB::table('virements_internes_021g')->where('id',$id)->where('societe_id',$societe)->update([
                'statut'=>'annule','annule_par'=>$auteur,'annule_le'=>now(),'updated_at'=>now(),
            ]);
            $this->audit($societe,$id,'virements_internes_021g','update',(array)$v,['statut'=>'annule'],$auteur);
        });
    }

    public function ajouterLigne(int $societe,int $compte,array $data,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$compte,$data,$auteur): void {
            $c=$this->compte($societe,$compte);
            if (!$c->actif) { throw ValidationException::withMessages(['compte'=>'Compte inactif.']); }
            if ($data['date_operation'] <= $this->dateLimite($societe,$compte)) {
                throw ValidationException::withMessages(['date_operation'=>'Date postérieure au solde d’ouverture requise.']);
            }
            $row=[
                'societe_id'=>$societe,'compte_id'=>$compte,'date_operation'=>$data['date_operation'],
                'sens'=>$data['sens'],'montant'=>(string)self::argent($data['montant']),
                'reference'=>$data['reference'],'libelle'=>$data['libelle'],
                'solde_apres'=>isset($data['solde_apres']) && $data['solde_apres']!=='' ? (string)self::argent($data['solde_apres']):null,
                'statut'=>'actif','created_by'=>$auteur,'created_at'=>now(),'updated_at'=>now(),
            ];
            $id=(int)DB::table('lignes_releve_021g')->insertGetId($row);
            $this->audit($societe,$id,'lignes_releve_021g','create',null,$row,$auteur);
        });
    }

    /** Vérification explicite stricte de la société, du compte, du sens et du montant. */
    public function rapprochement(int $societe,int $compte,int $ligne,string $type,int $source,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$compte,$ligne,$type,$source,$auteur): void {
            $releve=DB::table('lignes_releve_021g')->where('societe_id',$societe)
                ->where('compte_id',$compte)->where('id',$ligne)->lockForUpdate()->first();
            if (!$releve) { abort(404); }
            if ($releve->statut!=='actif'||$releve->source_type!==null) {
                throw ValidationException::withMessages(['ligne'=>'Cette ligne n’est plus disponible.']);
            }
            [$sens,$montant,$date]=$this->source($societe,$compte,$type,$source);
            if ($sens!==$releve->sens || !self::argent($montant)->isEqualTo(self::argent($releve->montant))) {
                throw ValidationException::withMessages(['source_id'=>'Montant ou sens incompatible : aucun rapprochement partiel automatique.']);
            }
            if ($date <= $this->dateLimite($societe,$compte)) {
                throw ValidationException::withMessages(['source_id'=>'L’opération précède ou coïncide avec le solde d’ouverture.']);
            }
            if (DB::table('lignes_releve_021g')->where('source_type',$type)->where('source_id',$source)->exists()) {
                throw ValidationException::withMessages(['source_id'=>'Cette écriture est déjà rapprochée.']);
            }
            DB::table('lignes_releve_021g')->where('id',$ligne)->where('societe_id',$societe)
                ->update(['source_type'=>$type,'source_id'=>$source,'updated_at'=>now()]);
            $this->audit($societe,$ligne,'lignes_releve_021g','update',(array)$releve,
                ['source_type'=>$type,'source_id'=>$source],$auteur);
        });
    }

    /** @return array{0:string,1:string,2:string} */
    private function source(int $societe,int $compte,string $type,int $id): array
    {
        if ($type==='encaissement') {
            $r=DB::table('encaissements')->where('societe_id',$societe)->where('compte_id',$compte)
                ->where('id',$id)->where('statut','credite')->first();
            if ($r) { return ['credit',(string)$r->montant,(string)$r->date_encaissement]; }
        }
        if ($type==='decaissement') {
            $r=DB::table('decaissements_021f')->where('societe_id',$societe)->where('compte_id',$compte)
                ->where('id',$id)->where('statut','actif')->first();
            if ($r) { return ['debit',(string)$r->montant,(string)$r->date_paiement]; }
        }
        if (in_array($type,['virement_entree','virement_sortie'],true)) {
            $champ=$type==='virement_entree'?'compte_destination_id':'compte_source_id';
            $r=DB::table('virements_internes_021g')->where('societe_id',$societe)
                ->where($champ,$compte)->where('id',$id)->where('statut','actif')->first();
            if ($r) { return [$type==='virement_entree'?'credit':'debit',(string)$r->montant,(string)$r->date_virement]; }
        }
        throw ValidationException::withMessages(['source_id'=>'Écriture inexistante, non créditée, annulée ou affectée à un autre compte.']);
    }

    public function dissocier(int $societe,int $compte,int $ligne,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$compte,$ligne,$auteur): void {
            $r=DB::table('lignes_releve_021g')->where('societe_id',$societe)->where('compte_id',$compte)
                ->where('id',$ligne)->lockForUpdate()->first();
            if (!$r) { abort(404); }
            if ($r->statut!=='actif'||$r->source_type===null) {
                throw ValidationException::withMessages(['ligne'=>'Aucun rapprochement à dissocier.']);
            }
            DB::table('lignes_releve_021g')->where('id',$ligne)->where('societe_id',$societe)
                ->update(['source_type'=>null,'source_id'=>null,'updated_at'=>now()]);
            $this->audit($societe,$ligne,'lignes_releve_021g','update',(array)$r,
                ['source_type'=>null,'source_id'=>null],$auteur);
        });
    }

    public function annulerLigne(int $societe,int $compte,int $ligne,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$compte,$ligne,$auteur): void {
            $r=DB::table('lignes_releve_021g')->where('societe_id',$societe)->where('compte_id',$compte)
                ->where('id',$ligne)->lockForUpdate()->first();
            if (!$r) { abort(404); }
            if ($r->statut!=='actif'||$r->source_type!==null) {
                throw ValidationException::withMessages(['ligne'=>'Dissocier le rapprochement avant annulation.']);
            }
            DB::table('lignes_releve_021g')->where('id',$ligne)->where('societe_id',$societe)
                ->update(['statut'=>'annule','updated_at'=>now()]);
            $this->audit($societe,$ligne,'lignes_releve_021g','update',(array)$r,['statut'=>'annule'],$auteur);
        });
    }

    /** Calcul par compte et par date, utilisant uniquement les flux affectés au compte. */
    public function solde(int $societe,int $compte,?string $dateFin=null): ?array
    {
        $o=$this->ouverture($societe,$compte); if (!$o) { return null; }
        $debut=(string)$o->date_ouverture;
        $fin=$dateFin??now()->toDateString();
        if ($fin<$debut) { return null; }
        $entrees=DB::table('encaissements')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','credite')->where('date_encaissement','>',$debut)
            ->where('date_encaissement','<=',$fin)->sum('montant');
        $sorties=DB::table('decaissements_021f')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','actif')->where('date_paiement','>',$debut)
            ->where('date_paiement','<=',$fin)->sum('montant');
        $virementsEntrants=DB::table('virements_internes_021g')->where('societe_id',$societe)
            ->where('compte_destination_id',$compte)->where('statut','actif')
            ->where('date_virement','>',$debut)->where('date_virement','<=',$fin)->sum('montant');
        $virementsSortants=DB::table('virements_internes_021g')->where('societe_id',$societe)
            ->where('compte_source_id',$compte)->where('statut','actif')
            ->where('date_virement','>',$debut)->where('date_virement','<=',$fin)->sum('montant');
        $total=self::argent($o->solde)->plus(self::argent($entrees))->plus(self::argent($virementsEntrants))
            ->minus(self::argent($sorties))->minus(self::argent($virementsSortants));
        return ['ouverture'=>(string)$o->solde,'date_ouverture'=>$debut,
            'entrees'=>(string)self::argent($entrees),'sorties'=>(string)self::argent($sorties),
            'transferts_entree'=>(string)self::argent($virementsEntrants),
            'transferts_sortie'=>(string)self::argent($virementsSortants),
            'calcule'=>(string)$total->toScale(2)];
    }

    /** @return array<string,mixed> */
    public function bilan(int $societe,int $compte): array
    {
        $solde=$this->solde($societe,$compte);
        $statut=DB::table('lignes_releve_021g')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','actif')->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN source_type IS NOT NULL THEN 1 ELSE 0 END) AS rapproches')
            ->selectRaw('SUM(CASE WHEN source_type IS NULL THEN 1 ELSE 0 END) AS non_rapproches')->first();
        $dernier=DB::table('lignes_releve_021g')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','actif')->whereNotNull('solde_apres')
            ->orderByDesc('date_operation')->orderByDesc('id')->first();
        $ecart=null;
        if ($dernier && ($aCetteDate=$this->solde($societe,$compte,(string)$dernier->date_operation))!==null) {
            $ecart=(string)self::argent($dernier->solde_apres)->minus(self::argent($aCetteDate['calcule']))->toScale(2);
        }
        return ['solde'=>$solde,'nombre_releves'=>(int)($statut->total??0),
            'rapproches'=>(int)($statut->rapproches??0),'non_rapproches'=>(int)($statut->non_rapproches??0),
            'dernier_releve'=>$dernier,'ecart_indicatif'=>$ecart];
    }

    /** Suggestions limitées : journal et relevé ne sont JAMAIS comptés deux fois. */
    public function propositions(int $societe,int $compte): array
    {
        $ouverture=$this->ouverture($societe,$compte);
        if (!$ouverture) { return []; }
        $date=(string)$ouverture->date_ouverture;
        $fait=static fn(string $type)=>DB::table('lignes_releve_021g')
            ->where('source_type',$type)->select('source_id');
        $l=[];
        $q=DB::table('encaissements')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','credite')->where('date_encaissement','>',$date)
            ->whereNotIn('id',$fait('encaissement'))->orderByDesc('date_encaissement')->limit(40)
            ->get(['id','date_encaissement as date','reference','montant']);
        foreach($q as $v) { $l[]=['type'=>'encaissement','id'=>$v->id,'sens'=>'credit','date'=>$v->date,
            'reference'=>$v->reference?:('Encaissement #'.$v->id),'montant'=>$v->montant]; }
        $q=DB::table('decaissements_021f')->where('societe_id',$societe)->where('compte_id',$compte)
            ->where('statut','actif')->where('date_paiement','>',$date)
            ->whereNotIn('id',$fait('decaissement'))->orderByDesc('date_paiement')->limit(40)
            ->get(['id','date_paiement as date','reference','montant']);
        foreach($q as $v) { $l[]=['type'=>'decaissement','id'=>$v->id,'sens'=>'debit','date'=>$v->date,'reference'=>$v->reference,'montant'=>$v->montant]; }
        foreach(['virement_entree'=>['compte_destination_id','credit'],'virement_sortie'=>['compte_source_id','debit']] as $type=>$regle) {
            [$champ,$sens]=$regle;
            $q=DB::table('virements_internes_021g')->where('societe_id',$societe)->where($champ,$compte)
                ->where('statut','actif')->where('date_virement','>',$date)
                ->whereNotIn('id',$fait($type))->orderByDesc('date_virement')->limit(40)
                ->get(['id','date_virement as date','reference','montant']);
            foreach($q as $v) { $l[]=['type'=>$type,'id'=>$v->id,'sens'=>$sens,'date'=>$v->date,'reference'=>$v->reference,'montant'=>$v->montant]; }
        }
        return $l;
    }

    private function audit(int $societe,int $id,string $table,string $action,?array $avant,array $apres,?int $user): void
    {
        DB::table('audit_log')->insert(['societe_id'=>$societe,'user_id'=>$user,'table_name'=>$table,
            'row_id'=>$id,'action'=>$action,
            'avant'=>$avant===null?null:json_encode($avant,JSON_THROW_ON_ERROR),
            'apres'=>json_encode($apres,JSON_THROW_ON_ERROR)]);
    }
}
