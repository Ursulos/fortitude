# FORTITUDE — LIVRAISON 021-K : PERFORMANCE DES COMMERCIAUX
**Prérequis :** livraisons 013, 014, 021-J installées et leurs migrations appliquées sur `fortitude_test` et `fortitude`.
**Périmètre :** objectifs mensuels, attributions vérifiées, production HT des proformas validées, devis, visites, conversion de cohorte, contrats démarrés, résiliations et audit.
**Conventions :** CA signé, facturé et encaissé ne sont pas confondus. Le résultat des proformas n’est **pas** un encaissement.
**Bases :** installation et migration sur `fortitude_test` d’abord, puis sauvegarde + `--pretend` avant toute migration de `fortitude`.
**Confidentialité :** aucune donnée du classeur Excel confidentiel n’est présente dans ce correctif.

### FILE: database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Extensions additives : ne modifie ni proformas, ni devis, ni contrats ou factures.
        Schema::create('objectifs_commerciaux_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('commercial_id');
            $t->date('periode_debut'); // Toujours le premier jour du mois.
            $t->decimal('objectif_proformas_ht', 15, 2)->default(0);
            $t->unsignedInteger('objectif_contrats')->default(0);
            $t->unsignedInteger('objectif_visites')->default(0);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id','commercial_id','periode_debut'], 'uq_021k_objectif');
            $t->index(['societe_id','periode_debut'], 'ix_021k_objectif_periode');
            $t->foreign('societe_id', 'fk_021k_obj_soc')->references('id')->on('societes');
            $t->foreign('commercial_id', 'fk_021k_obj_com')->references('id')->on('commerciaux');
        });
        Schema::create('journal_performance_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('action', 40);
            $t->string('objet_type', 40);
            $t->unsignedBigInteger('objet_id')->nullable();
            $t->json('avant')->nullable();
            $t->json('apres')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['societe_id','created_at'], 'ix_021k_audit_date');
            $t->foreign('societe_id', 'fk_021k_audit_soc')->references('id')->on('societes');
        });
        Schema::create('affectations_commerciales_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->enum('source_type', ['prospect','opportunite','devis','proforma','contrat']);
            $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('commercial_id');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamps();
            // Polymorphisme contrôlé applicativement : la source est vérifiée dans sa société.
            $t->unique(['societe_id','source_type','source_id'], 'uq_021k_attribution_source');
            $t->index(['societe_id','commercial_id','source_type'], 'ix_021k_attribution_commercial');
            $t->foreign('societe_id', 'fk_021k_aff_soc')->references('id')->on('societes');
            $t->foreign('commercial_id', 'fk_021k_aff_com')->references('id')->on('commerciaux');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affectations_commerciales_021k');
        Schema::dropIfExists('objectifs_commerciaux_021k');
        Schema::dropIfExists('journal_performance_021k');
    }
};
```

### FILE: app/Support/AccesPerformance021K.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesPerformance021K
{
    public static function voir(User $user): bool
    {
        if (!$user->actif) { return false; }
        return AccesCommercial::voir($user);
    }

    public static function administrer(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', SocieteActive::id($user))
            ->where('role','direction')->exists();
    }
}
```

### FILE: app/Support/IndicateursCommerciaux021K.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class IndicateursCommerciaux021K
{
    public static function somme(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2, RoundingMode::HalfUp);
    }

    public static function pourcentage(string $realise, string $objectif): ?float
    {
        if (BigDecimal::of($objectif)->isZero() || BigDecimal::of($objectif)->isNegative()) { return null; }
        return round((float) $realise / (float) $objectif * 100, 1);
    }

    public static function equivalenceMensuelle(string $montant, string $periodicite): string
    {
        $diviseur = ['mensuel'=>1,'trimestriel'=>3,'semestriel'=>6,'annuel'=>12][$periodicite] ?? null;
        if ($diviseur === null) { throw new \InvalidArgumentException('Périodicité inconnue.'); }
        return (string) BigDecimal::of($montant)->dividedBy($diviseur, 2, RoundingMode::HalfUp);
    }

    public static function dates(string $du, string $au): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$du) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$au)) {
            throw new \InvalidArgumentException('Mois invalide.');
        }
        $debut = \DateTimeImmutable::createFromFormat('!Y-m-d', $du.'-01');
        $fin = \DateTimeImmutable::createFromFormat('!Y-m-d', $au.'-01');
        if (!$debut || !$fin || $debut > $fin || (int)$debut->diff($fin)->format('%y')*12 + (int)$debut->diff($fin)->format('%m') > 23) {
            throw new \InvalidArgumentException('Période limitée à 24 mois consécutifs.');
        }
        return [$debut->format('Y-m-d'),$fin->modify('last day of this month')->format('Y-m-d')];
    }
}
```

### FILE: app/Services/PerformanceCommerciale021K.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\IndicateursCommerciaux021K as I;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reporting de la société active : aucune attribution financière déduite du seul client. */
final class PerformanceCommerciale021K
{
    private const SOURCES = [
        'prospect'=>'prospects','opportunite'=>'opportunites','devis'=>'devis',
        'proforma'=>'proformas','contrat'=>'contrats_clients',
    ];

    private static function journal(int $societe, string $action, string $objetType, ?int $objetId, mixed $avant, mixed $apres, ?int $user): void
    {
        DB::table('journal_performance_021k')->insert([
            'societe_id'=>$societe,'action'=>$action,'objet_type'=>$objetType,'objet_id'=>$objetId,
            'avant'=>$avant===null?null:json_encode($avant,JSON_THROW_ON_ERROR),
            'apres'=>$apres===null?null:json_encode($apres,JSON_THROW_ON_ERROR),
            'created_by'=>$user,'created_at'=>now(),
        ]);
    }

    public function objectif(int $societe, array $d, ?int $user): void
    {
        $this->verifierCommercial($societe,(int)$d['commercial_id']);
        [$debut] = I::dates($d['periode'],$d['periode']);
        DB::transaction(static function () use ($societe,$d,$user,$debut): void {
            $existe = DB::table('objectifs_commerciaux_021k')
                ->where('societe_id',$societe)->where('commercial_id',$d['commercial_id'])
                ->where('periode_debut',$debut)->lockForUpdate()->first();
            $valeurs = [
                'objectif_proformas_ht'=>$d['objectif_proformas_ht'],
                'objectif_contrats'=>$d['objectif_contrats'],
                'objectif_visites'=>$d['objectif_visites'],
                'updated_by'=>$user,'updated_at'=>now(),
            ];
            if ($existe) {
                DB::table('objectifs_commerciaux_021k')->where('id',$existe->id)->update($valeurs);
            } else {
                DB::table('objectifs_commerciaux_021k')->insert($valeurs+[
                    'societe_id'=>$societe,'commercial_id'=>$d['commercial_id'],
                    'periode_debut'=>$debut,'created_by'=>$user,'created_at'=>now(),
                ]);
            }
            self::journal($societe,$existe?'objectif_modifie':'objectif_cree','objectif',
                (int)$d['commercial_id'],$existe,$valeurs+['periode_debut'=>$debut],$user);
        });
    }

    public function affecter(int $societe, string $type, int $source, int $commercial, ?int $user): void
    {
        if (!isset(self::SOURCES[$type])) { throw ValidationException::withMessages(['source_type'=>'Type de source invalide.']); }
        DB::transaction(function () use ($societe,$type,$source,$commercial,$user): void {
            $this->verifierCommercial($societe,$commercial);
            $document = DB::table(self::SOURCES[$type])->where('societe_id',$societe)
                ->where('id',$source)->first();
            if (!$document) { throw ValidationException::withMessages(['source_id'=>'Document introuvable dans cette société.']); }
            // Une référence avec un commercial V2 explicite n'est pas réattribuée silencieusement.
            if (in_array($type,['devis','proforma'],true) && $document->commercial_id !== null
                && (int)$document->commercial_id !== $commercial) {
                throw ValidationException::withMessages(['commercial_id'=>'Document déjà attribué à un commercial V2.']);
            }
            $cle = ['societe_id'=>$societe,'source_type'=>$type,'source_id'=>$source];
            $existe = DB::table('affectations_commerciales_021k')->where($cle)->lockForUpdate()->first();
            $valeurs=['commercial_id'=>$commercial,'updated_by'=>$user,'updated_at'=>now()];
            if ($existe) {
                DB::table('affectations_commerciales_021k')->where('id',$existe->id)->update($valeurs);
            } else {
                DB::table('affectations_commerciales_021k')->insert($cle+$valeurs+['created_by'=>$user,'created_at'=>now()]);
            }
            self::journal($societe,$existe?'attribution_modifiee':'attribution_creee',$type,$source,
                $existe,$cle+$valeurs,$user);
        });
    }

    public function creerCommercial(int $societe, string $nom, ?int $user=null): void
    {
        DB::transaction(static function () use ($societe,$nom,$user): void {
            $id=(int)DB::table('commerciaux')->insertGetId(['societe_id'=>$societe,'nom'=>$nom,'actif'=>1]);
            self::journal($societe,'commercial_cree','commercial',$id,null,['nom'=>$nom],$user);
        });
    }

    private function verifierCommercial(int $societe, int $commercial): void
    {
        if (!DB::table('commerciaux')->where('societe_id',$societe)->where('id',$commercial)->where('actif',1)->exists()) {
            throw ValidationException::withMessages(['commercial_id'=>'Commercial actif introuvable dans la société sélectionnée.']);
        }
    }

    private static function ajouter(object $ligne, string $cle, object $source, string $champ): void
    {
        $ligne->{$cle} = I::somme((string)$ligne->{$cle}, (string)$source->{$champ});
    }

    /** Regroupements SQL par type : évite de charger les lignes source une par une. */
    public function lire(int $societe, string $du, string $au, ?int $agence): array
    {
        [$debut,$fin]=I::dates($du,$au);
        $commerciaux=DB::table('commerciaux')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom','actif']);
        $lignes=[];
        foreach ($commerciaux as $c) {
            $lignes[(int)$c->id]=(object)[
                'id'=>(int)$c->id,'nom'=>$c->nom,'actif'=>(bool)$c->actif,
                'prospects'=>0,'prospects_convertis'=>0,'taux_conversion'=>null,'devis'=>0,'devis_valides'=>0,'proformas'=>0,
                'proformas_ht'=>'0.00','visites'=>0,'contrats'=>0,'resiliations'=>0,
                'recurrent_perdu'=>'0.00','objectif_ht'=>'0.00','objectif_contrats'=>0,
                'objectif_visites'=>0,'taux_objectif'=>null,'taux_contrats'=>null,'taux_visites'=>null,
                'taux_devis'=>null,
            ];
        }
        $nonAttribues=['proformas'=>0,'devis'=>0,'prospects'=>0,'visites'=>0,'contrats'=>0,'resiliations'=>0];
        $aff = static function ($j, string $type, string $alias, string $pk) use ($societe): void {
            $j->on('a.source_id','=',$pk)->where('a.source_type',$type)->where('a.societe_id',$societe);
        };
        $p=DB::table('proformas as p')->leftJoin('clients as c',static function ($j): void {
            $j->on('c.id','=','p.client_id')->on('c.societe_id','=','p.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function ($j) use ($aff): void {
            $aff($j,'proforma','a','p.id');
        })->where('p.societe_id',$societe)->whereBetween('p.date_validation',[$debut,$fin]);
        if($agence!==null){$p->whereRaw('COALESCE(p.agence_id,c.agence_id) = ?',[$agence]);}
        $ps=(clone $p)->selectRaw('COALESCE(p.commercial_id,a.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht),0) AS montant')
            ->groupByRaw('COALESCE(p.commercial_id,a.commercial_id)')->get();
        foreach($ps as $r){$id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null && isset($lignes[$id])){$lignes[$id]->proformas+=(int)$r->nombre;self::ajouter($lignes[$id],'proformas_ht',$r,'montant');}
            else{$nonAttribues['proformas']+=(int)$r->nombre;}}
        $mensuels=(clone $p)->selectRaw('MONTH(p.date_validation) AS mois, YEAR(p.date_validation) AS annee')
            ->selectRaw('COALESCE(SUM(p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht),0) AS montant')
            ->groupByRaw('YEAR(p.date_validation),MONTH(p.date_validation)')
            ->orderByRaw('YEAR(p.date_validation),MONTH(p.date_validation)')->get();
        $d=DB::table('devis as d')->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'devis','a','d.id');
        })->where('d.societe_id',$societe)->whereBetween('d.date_devis',[$debut,$fin]);
        if($agence!==null){$d->where('d.agence_id',$agence);}
        foreach($d->selectRaw('COALESCE(d.commercial_id,a.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->selectRaw("SUM(CASE WHEN d.etat='valide' THEN 1 ELSE 0 END) AS valides")
            ->groupByRaw('COALESCE(d.commercial_id,a.commercial_id)')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->devis+=(int)$r->nombre;$lignes[$id]->devis_valides+=(int)$r->valides;}
            else{$nonAttribues['devis']+=(int)$r->nombre;}
        }
        // Prospects et opportunités : attribution explicite, jamais dérivée du créateur par défaut.
        $pr=DB::table('prospects as pr')->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'prospect','a','pr.id');
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->where('pr.societe_id',$societe)->whereBetween('pr.created_at',[$debut.' 00:00:00',$fin.' 23:59:59']);
        if($agence!==null){$pr->where('c.agence_id',$agence);}
        foreach($pr->selectRaw('a.commercial_id AS vendeur, COUNT(*) AS nombre')->groupBy('a.commercial_id')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->prospects+=(int)$r->nombre;}
            else{$nonAttribues['prospects']+=(int)$r->nombre;}
        }
        $convertis=DB::table('prospects as pr')->join('affectations_commerciales_021k as a',static function($j)use($societe):void{
            $j->on('a.source_id','=','pr.id')->where('a.source_type','prospect')->where('a.societe_id',$societe);
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->where('pr.societe_id',$societe)
            ->whereBetween('pr.created_at',[$debut.' 00:00:00',$fin.' 23:59:59'])
            ->whereExists(static function($q):void{
                $q->selectRaw('1')->from('opportunites as op')->join('contrats_clients as ct',static function($j):void{
                    $j->on('ct.opportunite_id','=','op.id')->on('ct.societe_id','=','op.societe_id');
                })->whereColumn('op.prospect_id','pr.id')->whereColumn('op.societe_id','pr.societe_id')
                  ->whereIn('ct.statut',['actif','suspendu','clos']);
            });
        if($agence!==null){$convertis->where('c.agence_id',$agence);}
        foreach($convertis->selectRaw('a.commercial_id AS vendeur, COUNT(*) AS nombre')
            ->groupBy('a.commercial_id')->get() as $r){
            $id=(int)$r->vendeur;
            if(isset($lignes[$id])){$lignes[$id]->prospects_convertis+=(int)$r->nombre;}
        }
        $v=DB::table('activites_commerciales as ac')->join('opportunites as op',static function($j):void{
            $j->on('op.id','=','ac.opportunite_id')->on('op.societe_id','=','ac.societe_id');
        })->join('prospects as pr',static function($j):void{
            $j->on('pr.id','=','op.prospect_id')->on('pr.societe_id','=','op.societe_id');
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->leftJoin('affectations_commerciales_021k as ao',static function($j)use($societe):void{
            $j->on('ao.source_id','=','op.id')->where('ao.source_type','opportunite')->where('ao.societe_id',$societe);
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','pr.id')->where('ap.source_type','prospect')->where('ap.societe_id',$societe);
        })->where('ac.societe_id',$societe)->where('ac.type','visite')
          ->whereBetween('ac.date_activite',[$debut.' 00:00:00',$fin.' 23:59:59']);
        if($agence!==null){$v->where('c.agence_id',$agence);}
        foreach($v->selectRaw('COALESCE(ao.commercial_id,ap.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->groupByRaw('COALESCE(ao.commercial_id,ap.commercial_id)')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->visites+=(int)$r->nombre;}
            else{$nonAttribues['visites']+=(int)$r->nombre;}
        }
        $ct=DB::table('contrats_clients as ct')->join('clients as cl',static function($j):void{
            $j->on('cl.id','=','ct.client_id')->on('cl.societe_id','=','ct.societe_id');
        })->leftJoin('proformas as p',static function($j):void{
            $j->on('p.id','=','ct.proforma_id')->on('p.societe_id','=','ct.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'contrat','a','ct.id');
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','p.id')->where('ap.source_type','proforma')->where('ap.societe_id',$societe);
        })->where('ct.societe_id',$societe)->whereBetween('ct.date_debut',[$debut,$fin]);
        if($agence!==null){$ct->where('cl.agence_id',$agence);}
        $contratVendeur='COALESCE(a.commercial_id,p.commercial_id,ap.commercial_id)';
        foreach($ct->selectRaw($contratVendeur.' AS vendeur,COUNT(*) AS nombre')->groupByRaw($contratVendeur)->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->contrats+=(int)$r->nombre;}
            else{$nonAttribues['contrats']+=(int)$r->nombre;}
        }
        // Résiliations confirmées, jamais demandes/annulations, mois de date d'effet.
        $re=DB::table('dossiers_resiliation_021j as r')->join('contrats_clients as ct',static function($j):void{
            $j->on('ct.id','=','r.contrat_id')->on('ct.societe_id','=','r.societe_id');
        })->join('clients as cl',static function($j):void{
            $j->on('cl.id','=','r.client_id')->on('cl.societe_id','=','r.societe_id');
        })->leftJoin('proformas as p',static function($j):void{
            $j->on('p.id','=','ct.proforma_id')->on('p.societe_id','=','ct.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'contrat','a','ct.id');
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','p.id')->where('ap.source_type','proforma')->where('ap.societe_id',$societe);
        })->where('r.societe_id',$societe)->where('r.nature','resiliation')
          ->whereIn('r.statut',['validee','cloturee'])->whereBetween('r.date_effet',[$debut,$fin]);
        if($agence!==null){$re->where('cl.agence_id',$agence);}
        foreach($re->selectRaw($contratVendeur.' AS vendeur,ct.montant_ht_previsionnel,ct.periodicite')
            ->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){
                $lignes[$id]->resiliations++;
                self::ajouter($lignes[$id],'recurrent_perdu',(object)['montant'=>I::equivalenceMensuelle((string)$r->montant_ht_previsionnel,$r->periodicite)],'montant');
            } else {$nonAttribues['resiliations']++;}
        }
        $goals=DB::table('objectifs_commerciaux_021k')->where('societe_id',$societe)
            ->whereBetween('periode_debut',[$debut,$fin])->select('commercial_id')
            ->selectRaw('SUM(objectif_proformas_ht) AS ht,SUM(objectif_contrats) AS contrats,SUM(objectif_visites) AS visites')
            ->groupBy('commercial_id')->get();
        foreach($goals as $r){$id=(int)$r->commercial_id;if(!isset($lignes[$id]))continue;
            $lignes[$id]->objectif_ht=(string)$r->ht;
            $lignes[$id]->objectif_contrats=(int)$r->contrats;
            $lignes[$id]->objectif_visites=(int)$r->visites;}
        foreach($lignes as $r){
            $r->taux_objectif=I::pourcentage($r->proformas_ht,$r->objectif_ht);
            $r->taux_contrats=I::pourcentage((string)$r->contrats,(string)$r->objectif_contrats);
            $r->taux_visites=I::pourcentage((string)$r->visites,(string)$r->objectif_visites);
            $r->taux_devis=I::pourcentage((string)$r->devis_valides,(string)$r->devis);
            $r->taux_conversion=I::pourcentage((string)$r->prospects_convertis,(string)$r->prospects);
        }
        $total='0.00';$totalPerdu='0.00';
        foreach($lignes as $r){$total=I::somme($total,$r->proformas_ht);$totalPerdu=I::somme($totalPerdu,$r->recurrent_perdu);}
        // Non attribué = document sans propriétaire; on ne l'ajoute pas artificiellement à un commercial.
        $months=[];
        foreach($mensuels as $m){$months[]=['label'=>sprintf('%02d/%d',$m->mois,$m->annee),'montant'=>(string)$m->montant];}
        return ['rows'=>array_values($lignes),'months'=>$months,'total_attribue'=>$total,
            'recurrent_perdu'=>$totalPerdu,'non_attribues'=>$nonAttribues,
            'du'=>$debut,'au'=>$fin,'agence'=>$agence];
    }
}
```

### FILE: app/Http/Controllers/PerformanceCommerciale021KController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PerformanceCommerciale021K;
use App\Support\AccesPerformance021K as Acces;
use App\Support\IndicateursCommerciaux021K as I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PerformanceCommerciale021KController extends Controller
{
    private function societe(Request $request, bool $modifier=false): int
    {
        abort_unless($modifier ? Acces::administrer($request->user()) : Acces::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request, PerformanceCommerciale021K $service): View
    {
        $societe=$this->societe($request);
        $filtre=$request->validate([
            'du'=>['nullable','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'au'=>['nullable','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'agence'=>['nullable','integer',Rule::exists('agences','id')->where('societe_id',$societe)],
        ]);
        $du=$filtre['du'] ?? now()->startOfYear()->format('Y-m');
        $au=$filtre['au'] ?? now()->format('Y-m');
        try { I::dates($du,$au); }
        catch (\InvalidArgumentException $e) { abort(422,$e->getMessage()); }
        $agence=isset($filtre['agence']) ? (int)$filtre['agence'] : null;
        $bilan=$service->lire($societe,$du,$au,$agence);
        $commerciaux=DB::table('commerciaux')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom','actif']);
        $agences=DB::table('agences')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom']);
        $peutAdministrer=Acces::administrer($request->user());
        $journal=$peutAdministrer ? DB::table('journal_performance_021k')
            ->where('societe_id',$societe)->orderByDesc('id')->limit(20)
            ->get(['action','objet_type','objet_id','created_by','created_at']) : collect();
        return view('commercial021k.index',compact('bilan','commerciaux','agences','peutAdministrer','du','au','agence','journal'));
    }

    public function commercial(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'nom'=>['required','string','max:100',Rule::unique('commerciaux','nom')->where('societe_id',$s)],
        ]);
        $service->creerCommercial($s,trim($d['nom']),(int)$request->user()->id);
        return back()->with('succes','Commercial ajouté à la société active.');
    }

    public function objectif(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'commercial_id'=>['required','integer','min:1'],
            'periode'=>['required','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'objectif_proformas_ht'=>['required','numeric','decimal:0,2','between:0,9999999999999.99'],
            'objectif_contrats'=>['required','integer','min:0','max:1000000'],
            'objectif_visites'=>['required','integer','min:0','max:1000000'],
        ]);
        $service->objectif($s,$d,(int)$request->user()->id);
        return back()->with('succes','Objectif mensuel enregistré.');
    }

    public function attribution(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'commercial_id'=>['required','integer','min:1'],
            'source_type'=>['required',Rule::in(['prospect','opportunite','devis','proforma','contrat'])],
            'source_id'=>['required','integer','min:1'],
        ]);
        $service->affecter($s,$d['source_type'],(int)$d['source_id'],(int)$d['commercial_id'],(int)$request->user()->id);
        return back()->with('succes','Attribution enregistrée avec trace de modification.');
    }
}
```

### FILE: resources/views/commercial021k/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021k.css') }}?v=1">
<main class="k21">
    <header class="k21-header"><div><p class="k21-eyebrow">PILOTAGE COMMERCIAL · SOCIÉTÉ ACTIVE</p>
        <h1>Objectifs et performance des commerciaux</h1>
        <p>Activités, propositions validées, contrats démarrés et résiliations. Données attribuées uniquement quand une référence fiable existe.</p>
    </div><a class="k21-link" href="{{ route('commercial.index') }}">Ouvrir le CRM</a></header>
    @if(session('succes'))<p class="k21-ok" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="k21-errors" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form class="k21-filters" method="get" action="{{ route('performance021k.index') }}">
        <label>Du (mois) <input type="month" name="du" value="{{ $du }}" required></label>
        <label>Au (mois) <input type="month" name="au" value="{{ $au }}" required></label>
        <label>Agence des documents <select name="agence"><option value="">Toutes les agences</option>
            @foreach($agences as $a)<option value="{{ $a->id }}" @selected($agence===$a->id)>{{ $a->nom }}</option>@endforeach
        </select></label>
        <button>Actualiser</button>
    </form>
    <section class="k21-cards" aria-label="Synthèse commerciale">
        <article class="k21-card"><span>Production validée attribuée (HT)</span><strong>{{ number_format((float)$bilan['total_attribue'],0,',',' ') }} Ar</strong><small>Proformas validées sur la période</small></article>
        <article class="k21-card"><span>Commerciaux suivis</span><strong>{{ count($bilan['rows']) }}</strong><small>Actifs et inactifs conservés</small></article>
        <article class="k21-card"><span>Résiliations attribuées</span><strong>{{ array_sum(array_map(static fn($r) => $r->resiliations, $bilan['rows'])) }}</strong><small>Résiliations confirmées par date d'effet</small></article>
        <article class="k21-card"><span>Revenu récurrent exposé / mois</span><strong>{{ number_format((float)$bilan['recurrent_perdu'],0,',',' ') }} Ar</strong><small>Équivalent mensuel HT estimé, pas une perte encaissée</small></article>
    </section>
    <section class="k21-panel"><h2>Évolution des proformas validées (HT)</h2>
        <p class="k21-muted">Tous les documents de la société, y compris ceux sans commercial attribué ; période {{ $du }} → {{ $au }}.</p>
        @php
            $maxMois = max(1, ...array_map(static fn($x) => (float)$x['montant'], $bilan['months']));
        @endphp
        <div class="k21-chart" role="img" aria-label="Répartition mensuelle des proformas validées, incluant les éléments non attribués">
        @forelse($bilan['months'] as $m)
            <div class="k21-column" title="{{ $m['label'] }} : {{ number_format((float)$m['montant'],0,',',' ') }} Ar">
                <span>{{ number_format((float)$m['montant'],0,',',' ') }}</span>
                <div class="k21-bar-space"><div class="k21-bar" style="height: {{ max(2,round((float)$m['montant']/$maxMois*100)) }}%"></div></div>
                <small>{{ $m['label'] }}</small>
            </div>
        @empty<p>Aucune proforma validée sur cette période.</p>@endforelse
        </div>
    </section>
    <section class="k21-panel"><h2>Tableau de performance par commercial</h2><p class="k21-muted">Les objectifs sont la somme des mois sélectionnés. « — » signifie qu'aucun objectif chiffré n'a été saisi.</p>
        <div class="k21-scroll"><table><thead><tr><th>Commercial</th><th>Proformas validées</th><th>Production HT</th><th>Objectif HT</th><th>Réalisation</th><th>Prospects attribués</th><th>Visites</th><th>Contrats démarrés</th><th>Résiliations</th></tr></thead><tbody>
        @forelse($bilan['rows'] as $r)
        <tr><th scope="row">{{ $r->nom }} @unless($r->actif)<small>(inactif)</small>@endunless</th>
            <td>{{ $r->proformas }}</td><td>{{ number_format((float)$r->proformas_ht,0,',',' ') }}</td>
            <td>{{ $r->objectif_ht==='0.00' ? '—' : number_format((float)$r->objectif_ht,0,',',' ') }}</td>
            <td>{{ $r->taux_objectif===null ? '—' : number_format($r->taux_objectif,1,',',' ').' %' }}</td>
            <td>{{ $r->prospects }}</td><td>{{ $r->visites }} <small>/ {{ $r->objectif_visites ?: '—' }}</small></td>
            <td>{{ $r->contrats }} <small>/ {{ $r->objectif_contrats ?: '—' }}</small></td><td>{{ $r->resiliations }}</td>
        </tr>
        @empty<tr><td colspan="9">Aucun commercial enregistré pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <details class="k21-panel"><summary>Statistiques complémentaires <small>Devis, taux, impact contractuel</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Commercial</th><th>Devis datés</th><th>Devis actuellement validés</th><th>Taux devis validés</th><th>Prospects convertis</th><th>Conversion de cohorte</th><th>Équiv. mensuel résilié HT</th></tr></thead><tbody>
        @foreach($bilan['rows'] as $r)<tr><th scope="row">{{ $r->nom }}</th><td>{{ $r->devis }}</td><td>{{ $r->devis_valides }}</td><td>{{ $r->taux_devis===null ? '—' : number_format($r->taux_devis,1,',',' ').' %' }}</td><td>{{ $r->prospects_convertis }}</td><td>{{ $r->taux_conversion===null ? '—' : number_format($r->taux_conversion,1,',',' ').' %' }}</td><td>{{ number_format((float)$r->recurrent_perdu,0,',',' ') }}</td></tr>@endforeach
        </tbody></table></div>
    </details>
    <details class="k21-panel"><summary>Documents à attribuer <small>Contrôle de qualité des données</small></summary>
        <div class="k21-inner"><p>Ces volumes sont exclus des classements individuels ; les proformas concernées restent incluses dans le graphique global.</p>
            <div class="k21-cards k21-missing">@foreach($bilan['non_attribues'] as $type=>$nombre)<div class="k21-mini"><strong>{{ $nombre }}</strong><span>{{ ucfirst($type) }} non attribués</span></div>@endforeach</div>
        </div>
    </details>
    @if($peutAdministrer)
    <details class="k21-panel" @if($errors->any()) open @endif><summary>Administration des performances <small>Réservée à la direction</small></summary>
        <div class="k21-inner k21-admin">
            <form method="post" action="{{ route('performance021k.commercial') }}">@csrf<h3>Ajouter un commercial</h3><label>Nom <input name="nom" maxlength="100" required value="{{ old('nom') }}"></label><button>Ajouter</button></form>
            <form method="post" action="{{ route('performance021k.objectif') }}">@csrf<h3>Fixer un objectif mensuel</h3>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <label>Mois <input type="month" name="periode" value="{{ old('periode',now()->format('Y-m')) }}" required></label>
                <label>Objectif proformas validées HT (Ar) <input type="number" min="0" step="0.01" name="objectif_proformas_ht" required value="{{ old('objectif_proformas_ht','0') }}"></label>
                <label>Objectif contrats démarrés <input type="number" min="0" name="objectif_contrats" required value="{{ old('objectif_contrats','0') }}"></label>
                <label>Objectif visites documentées <input type="number" min="0" name="objectif_visites" required value="{{ old('objectif_visites','0') }}"></label><button>Enregistrer l'objectif</button>
            </form>
            <form method="post" action="{{ route('performance021k.attribution') }}">@csrf<h3>Attribuer un document existant</h3>
                <p class="k21-muted">Utiliser l'identifiant de la fiche dans Fortitude. Les devis ou proformas déjà attribués en V2 ne peuvent pas être transférés depuis ce formulaire.</p>
                <label>Document <select name="source_type" required>@foreach(['prospect'=>'Prospect','opportunite'=>'Opportunité','devis'=>'Devis','proforma'=>'Proforma','contrat'=>'Contrat'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select></label>
                <label>ID du document <input type="number" min="1" name="source_id" required></label>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <button>Enregistrer l'attribution</button>
            </form>
        </div>
    </details>
    <details class="k21-panel"><summary>Historique des modifications <small>20 dernières actions, toutes périodes</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Date</th><th>Action</th><th>Objet</th><th>ID</th><th>Utilisateur</th></tr></thead><tbody>
        @forelse($journal as $h)<tr><td>{{ $h->created_at }}</td><td>{{ $h->action }}</td><td>{{ $h->objet_type }}</td><td>{{ $h->objet_id }}</td><td>{{ $h->created_by ?? 'Système' }}</td></tr>
        @empty<tr><td colspan="5">Aucune modification enregistrée.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    @endif
    <details class="k21-panel"><summary>Définitions des indicateurs <small>Contrôle d'interprétation</small></summary><div class="k21-inner">
        <p><strong>Production HT :</strong> somme des quatre montants HT des proformas datées de validation dans la période, attribuées à un commercial. Ne pas additionner à nouveau les contrats correspondants.</p>
        <p><strong>Contrats démarrés :</strong> contrats dont la date de début est dans la période. Cela ne certifie ni une signature sur cette période ni une facture encaissée.</p>
        <p><strong>Devis validés :</strong> état actuel des devis datés de la période, non la date historique d'acceptation.</p>
        <p><strong>Conversion de cohorte :</strong> prospects créés sur la période et attribués, reliés par une opportunité à un contrat non brouillon à la date de consultation. Les contrats non reliés ne sont pas inventés.</p>
        <p><strong>Visites :</strong> activités CRM de type visite, attribuées au responsable de l'opportunité ou du prospect.</p>
        <p><strong>Résiliations :</strong> demandes confirmées dont la date d'effet est dans la période ; le revenu mensuel perdu est une estimation contractuelle.</p>
        <p><strong>CA facturé / encaissé par commercial :</strong> non affiché sans une affectation de facture traçable. Le chiffre d'affaires HT des proformas ne doit pas être présenté comme un encaissement.</p>
        <p><strong>Agence :</strong> agence de la proforma, du devis ou du client selon la source. Les documents sans agence fiable sont exclus d'un filtre d'agence.</p>
    </div></details>
</main>
@endsection
```

### FILE: public/css/fortitude021k.css | MODE: create
```css
.k21 {max-width:1520px;margin:0 auto;padding:24px 16px 50px;color:#27313c;font-size:14px}
.k21 * {box-sizing:border-box}
.k21-header {display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:18px}
.k21 h1 {font-size:clamp(24px,2.5vw,32px);line-height:1.15;margin:5px 0 10px;color:#1b2635}
.k21 h2 {font-size:17px;font-weight:700;margin:0 0 8px}
.k21 h3 {font-size:15px;margin:0 0 12px}
.k21-eyebrow {letter-spacing:.09em;font-size:11px;font-weight:700;color:#5b6876;margin:0}
.k21-header p:not(.k21-eyebrow) {margin:0;color:#596371;max-width:820px}
.k21-link {color:#283952;font-weight:600;text-decoration:underline;text-underline-offset:4px;white-space:nowrap}
.k21-filters,.k21-card,.k21-panel {background:#fffefb;border:1px solid #ddd9d3;border-radius:10px;box-shadow:0 2px 9px rgba(17,24,39,.025)}
.k21-filters {display:flex;align-items:end;flex-wrap:wrap;gap:12px;margin-bottom:14px;padding:16px}
.k21 label {display:flex;flex-direction:column;gap:6px;font-size:12px;font-weight:650;min-width:160px}
.k21 input,.k21 select {padding:9px 10px;border:1px solid #c9cdd1;background:white;border-radius:7px;color:#263442;min-height:39px;max-width:100%}
.k21 button {border:0;background:#263a50;color:#fff;border-radius:7px;min-height:38px;padding:8px 15px;cursor:pointer;font-weight:650}
.k21 button:hover {background:#1a2a3d}
.k21-cards {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:14px 0}
.k21-card {padding:17px;display:flex;flex-direction:column;gap:10px;min-height:120px}
.k21-card span {font-size:12px;color:#586574}
.k21-card strong {font-size:clamp(19px,2vw,25px);font-variant-numeric:tabular-nums;color:#15263b}
.k21-card small,.k21-muted {color:#6c7783;font-size:12px}
.k21-panel {padding:19px;margin:12px 0}
.k21-panel summary {cursor:pointer;list-style:revert;font-size:16px;font-weight:700}
.k21-panel summary small {font-weight:400;color:#6d7782;margin-left:12px;font-size:12px}
.k21-inner {padding-top:18px}
.k21-scroll {overflow-x:auto;max-width:100%}
.k21 table {width:100%;min-width:900px;border-collapse:collapse;font-size:12px}
.k21 th,.k21 td {padding:12px 10px;border-bottom:1px solid #e9e6e1;text-align:left;vertical-align:top}
.k21 th {font-weight:700}.k21 thead th {background:#f6f5f2;color:#4a5665;white-space:nowrap}
.k21 tbody tr:hover {background:#faf8f5}.k21 td small {color:#6a7885;display:block;font-size:10px}
.k21-chart {display:flex;gap:8px;align-items:end;min-height:170px;overflow-x:auto;padding:12px 0 4px}
.k21-column {min-width:62px;flex:1;max-width:115px;display:flex;align-items:center;flex-direction:column;font-size:10px;gap:5px}
.k21-bar-space {height:105px;width:100%;display:flex;align-items:end;justify-content:center;border-bottom:1px solid #d9d7d3}
.k21-bar {background:#455c73;width:58%;border-radius:3px 3px 0 0;min-height:2px}
.k21-column span {font-variant-numeric:tabular-nums;color:#52606d}
.k21-column small {color:#687481}
.k21-mini {border:1px solid #e2dfda;border-radius:7px;padding:12px;display:flex;flex-direction:column;gap:3px}
.k21-mini strong {font-size:22px}.k21-mini span {font-size:11px;color:#6b7580}
.k21-missing {grid-template-columns:repeat(3,minmax(0,1fr))}
.k21-admin {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px}
.k21-admin form {padding:14px;border:1px solid #e1dcd5;border-radius:8px;display:flex;flex-direction:column;align-items:stretch;gap:10px}
.k21-admin form button {margin-top:auto}
.k21-errors,.k21-ok {padding:14px;border-radius:7px;margin-bottom:12px}
.k21-errors {border:1px solid #e4b7b7;background:#fff7f7}.k21-ok {border:1px solid #bacdc5;background:#f5faf7}
@media(max-width:1080px){.k21-cards {grid-template-columns:repeat(2,minmax(0,1fr))}.k21-admin {grid-template-columns:1fr}}
@media(max-width:620px){.k21-header{display:block}.k21-link{display:inline-block;margin-top:12px}.k21-cards{grid-template-columns:1fr 1fr}.k21{padding:16px 10px}.k21-filters>label{flex:1 1 120px}.k21-missing{grid-template-columns:1fr 1fr}}
```

### FILE: routes/web.php | MODE: replace
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\Auth\ConnexionController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Controllers\AvoirController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\EncaissementController;
use App\Http\Controllers\FactureController;
use App\Http\Controllers\FournisseurController;
use App\Http\Controllers\ImportEcrituresController;
use App\Http\Controllers\RecouvrementController;
use App\Http\Controllers\RapprochementController;
use App\Http\Controllers\ReclamationController;
use App\Http\Controllers\SocieteController;
use App\Http\Controllers\TableauDeBordController;
use Illuminate\Support\Facades\Route;

Route::get('/connexion', [ConnexionController::class, 'form'])->name('connexion')->middleware('guest');
Route::post('/connexion', [ConnexionController::class, 'connexion'])->middleware('guest');
Route::post('/deconnexion', [ConnexionController::class, 'deconnexion'])->name('deconnexion')->middleware('auth');

// Le défi MFA reste accessible à une session authentifiée non encore vérifiée.
Route::middleware(['auth', 'throttle:30,1'])->group(function (): void {
    Route::get('/securite/mfa/configurer', [MfaController::class, 'configurer'])->name('mfa.configurer');
    Route::post('/securite/mfa/configurer', [MfaController::class, 'enregistrer'])
        ->middleware('throttle:5,1')->name('mfa.activer');
    Route::get('/securite/mfa/verifier', [MfaController::class, 'verifier'])->name('mfa.verifier');
    Route::post('/securite/mfa/verifier', [MfaController::class, 'valider'])
        ->middleware('throttle:5,1')->name('mfa.valider');
    Route::post('/securite/mfa/secours', [MfaController::class, 'secours'])
        ->middleware('throttle:5,1')->name('mfa.secours');
});

// Toutes les routes métier exigent le second facteur et respectent lecture groupe.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class])->group(function (): void {
    Route::get('/', TableauDeBordController::class)->name('tableau-de-bord');
    Route::post('/societe', [SocieteController::class, 'changer'])->name('societe.changer');

    // ROUTES-PERFORMANCE-021K : lecture commerciale et écriture réservée à la direction.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/commercial/performance', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'index'])
            ->name('performance021k.index');
        Route::post('/commercial/performance/commerciaux', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'commercial'])
            ->middleware('throttle:10,1')->name('performance021k.commercial');
        Route::post('/commercial/performance/objectifs', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'objectif'])
            ->middleware('throttle:10,1')->name('performance021k.objectif');
        Route::post('/commercial/performance/attributions', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'attribution'])
            ->middleware('throttle:10,1')->name('performance021k.attribution');
    });

    // ROUTES-STOCK-021I : stock V2, équipements installés, retours et traçabilité.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/stock', [\App\Http\Controllers\StockMateriel021IController::class,'index'])->name('stock021i.index');
        Route::get('/stock/clients/{client}', [\App\Http\Controllers\StockMateriel021IController::class,'client'])->whereNumber('client')->name('stock021i.client');
        Route::post('/stock/articles', [\App\Http\Controllers\StockMateriel021IController::class,'article'])->middleware('throttle:10,1')->name('stock021i.article');
        Route::put('/stock/articles/{article}', [\App\Http\Controllers\StockMateriel021IController::class,'modifierArticle'])->whereNumber('article')->middleware('throttle:10,1')->name('stock021i.article.update');
        Route::post('/stock/mouvements', [\App\Http\Controllers\StockMateriel021IController::class,'mouvement'])->middleware('throttle:15,1')->name('stock021i.mouvement');
    });

    // ROUTES-RESILIATIONS-021J : contrat, restitution et clôture du dossier.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/resiliations', [\App\Http\Controllers\Resiliation021JController::class, 'index'])->name('resiliations021j.index');
        Route::post('/resiliations', [\App\Http\Controllers\Resiliation021JController::class, 'store'])
            ->middleware('throttle:10,1')->name('resiliations021j.store');
        Route::get('/resiliations/{dossier}', [\App\Http\Controllers\Resiliation021JController::class, 'show'])
            ->whereNumber('dossier')->name('resiliations021j.show');
        Route::patch('/resiliations/{dossier}/valider', [\App\Http\Controllers\Resiliation021JController::class, 'valider'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.valider');
        Route::post('/resiliations/{dossier}/materiel/{ligne}/retour', [\App\Http\Controllers\Resiliation021JController::class, 'restituer'])
            ->whereNumber('dossier')->whereNumber('ligne')->middleware('throttle:10,1')->name('resiliations021j.restituer');
        Route::patch('/resiliations/{dossier}/cloturer', [\App\Http\Controllers\Resiliation021JController::class, 'cloturer'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.cloturer');
        Route::patch('/resiliations/{dossier}/annuler', [\App\Http\Controllers\Resiliation021JController::class, 'annuler'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.annuler');
    });

    // ROUTES-COMPTE-RESULTAT-021H : données d'exercice, indépendantes des flux bancaires.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/resultats', [\App\Http\Controllers\CompteResultat021HController::class,'index'])
            ->name('resultats021h.index');
        Route::get('/resultats/groupe', [\App\Http\Controllers\CompteResultat021HController::class,'groupe'])
            ->name('resultats021h.groupe');
        Route::post('/resultats/ecritures', [\App\Http\Controllers\CompteResultat021HController::class,'store'])
            ->middleware('throttle:10,1')->name('resultats021h.store');
        Route::patch('/resultats/ecritures/{ecriture}/annuler', [\App\Http\Controllers\CompteResultat021HController::class,'annuler'])
            ->whereNumber('ecriture')->middleware('throttle:10,1')->name('resultats021h.annuler');
    });

    // ROUTES-PILOTAGE-021C : lecture seule, droits recouvrement contrôlés côté serveur.
    Route::get('/pilotage-financier', \App\Http\Controllers\PilotageFinancier021CController::class)
        ->middleware('throttle:30,1')->name('pilotage021c.index');

    // ROUTES-AGENCES-019 : agence interne de la société active, jamais site client.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/agences', [\App\Http\Controllers\Agence019Controller::class, 'index'])->name('agences019.index');
        Route::post('/agences', [\App\Http\Controllers\Agence019Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('agences019.store');
        Route::put('/agences/{agence}', [\App\Http\Controllers\Agence019Controller::class, 'update'])
            ->whereNumber('agence')->middleware('throttle:10,1')->name('agences019.update');
    });

    // ROUTES-CATALOGUE-021 : accès société active, MFA et lecture groupe hérités.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'index'])->name('catalogue021.index');
        Route::post('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('catalogue021.store');
        Route::get('/catalogue/{reference}/modifier', [\App\Http\Controllers\Catalogue021Controller::class, 'edit'])
            ->whereNumber('reference')->name('catalogue021.edit');
        Route::put('/catalogue/{reference}', [\App\Http\Controllers\Catalogue021Controller::class, 'update'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.update');
        Route::patch('/catalogue/{reference}/statut', [\App\Http\Controllers\Catalogue021Controller::class, 'statut'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.statut');
    });

    // ROUTES-TRAVAIL-018 : tâches et notifications internes, sans écriture comptable.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/travail', [\App\Http\Controllers\Travail018Controller::class, 'index'])->name('travail018.index');
        Route::post('/travail/taches', [\App\Http\Controllers\Travail018Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('travail018.store');
        Route::get('/travail/taches/{tache}', [\App\Http\Controllers\Travail018Controller::class, 'show'])
            ->whereNumber('tache')->name('travail018.show');
        Route::patch('/travail/taches/{tache}/statut', [\App\Http\Controllers\Travail018Controller::class, 'statut'])
            ->whereNumber('tache')->name('travail018.statut');
        Route::patch('/travail/notifications/{notification}/lire', [\App\Http\Controllers\Travail018Controller::class, 'lire'])
            ->whereNumber('notification')->name('travail018.notifications.lire');
    });
    // ROUTES-GOUVERNANCE-GROUPE-017 : auth + MFA + lecture groupe hérités.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/groupe/gouvernance', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'index'])
            ->name('groupe017.index');
        Route::post('/groupe/societes', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'creerSociete'])
            ->middleware('throttle:5,1')->name('groupe017.societes.store');
        Route::post('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'attribuer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.store');
        Route::delete('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'retirer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.destroy');
    });
    // ROUTES-CLIENTS
    // ROUTES-TRESORERIE-021G : soldes des comptes, transferts internes, relevés et rapprochements.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/comptes', [\App\Http\Controllers\RapprochementBancaire021GController::class,'index'])
            ->name('tresorerie021g.index');
        Route::get('/tresorerie/comptes/{compte}', [\App\Http\Controllers\RapprochementBancaire021GController::class,'voirCompte'])
            ->whereNumber('compte')->name('tresorerie021g.compte');
        Route::post('/tresorerie/comptes/{compte}/ouverture', [\App\Http\Controllers\RapprochementBancaire021GController::class,'ouverture'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.ouverture');
        Route::post('/tresorerie/comptes/{compte}/releves', [\App\Http\Controllers\RapprochementBancaire021GController::class,'relever'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.releve');
        Route::post('/tresorerie/comptes/{compte}/lignes/{ligne}/rapprocher', [\App\Http\Controllers\RapprochementBancaire021GController::class,'rapprocher'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.rapprocher');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/dissocier', [\App\Http\Controllers\RapprochementBancaire021GController::class,'dissocier'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.dissocier');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerLigne'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.ligne.annuler');
        Route::post('/tresorerie/virements', [\App\Http\Controllers\RapprochementBancaire021GController::class,'virement'])
            ->middleware('throttle:10,1')->name('tresorerie021g.virement');
        Route::patch('/tresorerie/virements/{virement}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerVirement'])
            ->whereNumber('virement')->middleware('throttle:10,1')->name('tresorerie021g.virement.annuler');
    });
    // ROUTES-TRESORERIE-021F : journal des sorties effectivement payées, indépendant des prévisions.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'index'])
            ->name('tresorerie021f.index');
        Route::post('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'store'])
            ->middleware('throttle:10,1')->name('tresorerie021f.store');
        Route::patch('/tresorerie/decaissements/{decaissement}/annuler',
            [\App\Http\Controllers\Decaissements021FController::class,'annuler'])
            ->whereNumber('decaissement')->middleware('throttle:10,1')->name('tresorerie021f.annuler');
    });
    // ROUTES-TRESORERIE-016
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie', [\App\Http\Controllers\TresorerieController::class, 'index'])->name('tresorerie.index');
        Route::post('/tresorerie/previsions', [\App\Http\Controllers\TresorerieController::class, 'store'])
            ->middleware('throttle:10,1')->name('tresorerie.store');
        Route::patch('/tresorerie/previsions/{prevision}/annuler', [\App\Http\Controllers\TresorerieController::class, 'annuler'])
            ->whereNumber('prevision')->middleware('throttle:10,1')->name('tresorerie.annuler');
    });
    // ROUTES-OPERATIONS-015
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/operations', [\App\Http\Controllers\OperationsController::class, 'index'])->name('operations.index');
        Route::post('/operations/tickets', [\App\Http\Controllers\OperationsController::class, 'storeTicket'])->name('operations.tickets.store');
        Route::get('/operations/tickets/{ticket}', [\App\Http\Controllers\OperationsController::class, 'showTicket'])->whereNumber('ticket')->name('operations.tickets.show');
        Route::patch('/operations/tickets/{ticket}/statut', [\App\Http\Controllers\OperationsController::class, 'statutTicket'])->whereNumber('ticket')->name('operations.tickets.statut');
        Route::post('/operations/tickets/{ticket}/interventions', [\App\Http\Controllers\OperationsController::class, 'storeIntervention'])->whereNumber('ticket')->name('operations.interventions.store');
        Route::patch('/operations/tickets/{ticket}/interventions/{intervention}/terminer', [\App\Http\Controllers\OperationsController::class, 'terminerIntervention'])->whereNumber('ticket')->whereNumber('intervention')->name('operations.interventions.terminer');
        Route::post('/operations/maintenance', [\App\Http\Controllers\OperationsController::class, 'storePlan'])->name('operations.maintenance.store');
    });
    // ROUTES-CONTRATS-014
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/contrats', [\App\Http\Controllers\ContratClientController::class, 'index'])->name('contrats.index');
        Route::get('/contrats/nouveau', [\App\Http\Controllers\ContratClientController::class, 'create'])->name('contrats.create');
        Route::post('/contrats', [\App\Http\Controllers\ContratClientController::class, 'store'])->name('contrats.store');
        Route::get('/contrats/{contrat}', [\App\Http\Controllers\ContratClientController::class, 'show'])->whereNumber('contrat')->name('contrats.show');
        Route::patch('/contrats/{contrat}/statut', [\App\Http\Controllers\ContratClientController::class, 'statut'])->whereNumber('contrat')->name('contrats.statut');
        Route::post('/contrats/{contrat}/planifier', [\App\Http\Controllers\ContratClientController::class, 'planifier'])->whereNumber('contrat')->name('contrats.planifier');
        Route::patch('/contrats/{contrat}/echeances/{echeance}/preparer', [\App\Http\Controllers\ContratClientController::class, 'preparer'])->whereNumber('contrat')->whereNumber('echeance')->name('contrats.echeances.preparer');
    });
    // ROUTES-COMMERCIAL-013
    Route::middleware('throttle:50,1')->group(function (): void {
        Route::get('/commercial', [\App\Http\Controllers\CommercialController::class, 'index'])->name('commercial.index');
        Route::post('/commercial/prospects', [\App\Http\Controllers\CommercialController::class, 'storeProspect'])->name('commercial.prospects.store');
        Route::get('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'showProspect'])->name('commercial.prospects.show');
        Route::put('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'updateProspect'])->name('commercial.prospects.update');
        Route::post('/commercial/prospects/{prospect}/opportunites', [\App\Http\Controllers\CommercialController::class, 'storeOpportunite'])->name('commercial.opportunites.store');
        Route::get('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'showOpportunite'])->name('commercial.opportunites.show');
        Route::put('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'updateOpportunite'])->name('commercial.opportunites.update');
        Route::post('/commercial/opportunites/{opportunite}/activites', [\App\Http\Controllers\CommercialController::class, 'storeActivite'])->name('commercial.activites.store');
    });
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
        Route::get('/clients/nouveau', [ClientController::class, 'create'])->name('clients.create');
        Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('/clients/importer', [ClientController::class, 'importer'])->name('clients.import');
        Route::post('/clients/importer', [ClientController::class, 'importerFichier'])
            ->middleware('throttle:5,1')->name('clients.import.store');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
        Route::get('/clients/{client}/modifier', [ClientController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        // ROUTES-CLIENT-360 (LIVRAISON-012)
        Route::get('/clients/{client}/360', [\App\Http\Controllers\Client360Controller::class, 'show'])
            ->name('clients.360');
        Route::post('/clients/{client}/contacts', [\App\Http\Controllers\Client360Controller::class, 'storeContact'])
            ->middleware('throttle:20,1')->name('clients.contacts.store');
        Route::put('/clients/{client}/contacts/{contact}', [\App\Http\Controllers\Client360Controller::class, 'updateContact'])
            ->whereNumber('contact')->middleware('throttle:20,1')->name('clients.contacts.update');
        Route::post('/clients/{client}/sites', [\App\Http\Controllers\Client360Controller::class, 'storeSite'])
            ->middleware('throttle:20,1')->name('clients.sites.store');
        Route::put('/clients/{client}/sites/{site}', [\App\Http\Controllers\Client360Controller::class, 'updateSite'])
            ->whereNumber('site')->middleware('throttle:20,1')->name('clients.sites.update');
    });

    // ROUTES-FACTURES
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/factures', [FactureController::class, 'index'])->name('factures.index');
        Route::get('/factures/nouvelle', [FactureController::class, 'create'])->name('factures.create');
        Route::post('/factures', [FactureController::class, 'store'])->name('factures.store');
        Route::get('/factures/{facture}', [FactureController::class, 'show'])->name('factures.show');
        Route::get('/encaissements', [EncaissementController::class, 'index'])->name('encaissements.index');
        Route::get('/encaissements/nouveau', [EncaissementController::class, 'create'])->name('encaissements.create');
        Route::post('/encaissements', [EncaissementController::class, 'store'])->name('encaissements.store');
        Route::get('/factures-a-creer', [EncaissementController::class, 'aCreer'])->name('encaissements.a-creer');
        Route::get('/avoirs', [AvoirController::class, 'index'])->name('avoirs.index');
        Route::get('/avoirs/nouveau', [AvoirController::class, 'create'])->name('avoirs.create');
        Route::post('/avoirs', [AvoirController::class, 'store'])->name('avoirs.store');
    });
    // ROUTES-CENTRE-IMPORTS-020 : même groupe auth + MFA + lecture groupe.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports', [\App\Http\Controllers\CentreImport020Controller::class, 'index'])
            ->name('imports020.index');
        Route::post('/imports/charger', [\App\Http\Controllers\CentreImport020Controller::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports020.charger');
        Route::get('/imports/correspondance', [\App\Http\Controllers\CentreImport020Controller::class, 'correspondance'])
            ->name('imports020.correspondance');
        Route::post('/imports/preparer', [\App\Http\Controllers\CentreImport020Controller::class, 'preparer'])
            ->middleware('throttle:5,1')->name('imports020.preparer');
        Route::get('/imports/apercu', [\App\Http\Controllers\CentreImport020Controller::class, 'apercu'])
            ->name('imports020.apercu');
        Route::post('/imports/confirmer', [\App\Http\Controllers\CentreImport020Controller::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports020.confirmer');
    });
    // ROUTES-IMPORTS-FINANCIERS
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports-financiers', [ImportEcrituresController::class, 'index'])->name('imports-financiers.index');
        Route::post('/imports-financiers/apercu', [ImportEcrituresController::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports-financiers.charger');
        Route::get('/imports-financiers/apercu', [ImportEcrituresController::class, 'apercu'])
            ->name('imports-financiers.apercu');
        Route::post('/imports-financiers/confirmer', [ImportEcrituresController::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports-financiers.confirmer');
    });

    // ROUTES-RAPPROCHEMENT
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/rapprochement', [RapprochementController::class, 'index'])->name('rapprochement.index');
        Route::post('/rapprochement/comparer', [RapprochementController::class, 'comparer'])->name('rapprochement.comparer');
    });

    // ROUTES-FOURNISSEURS (LIVRAISON-007)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/fournisseurs', [FournisseurController::class, 'index'])->name('fournisseurs.index');
        Route::get('/fournisseurs/nouvelle', [FournisseurController::class, 'create'])->name('fournisseurs.create');
        Route::post('/fournisseurs', [FournisseurController::class, 'store'])->name('fournisseurs.store');
        Route::get('/fournisseurs/{factureFournisseur}', [FournisseurController::class, 'show'])->name('fournisseurs.show');
        Route::post('/fournisseurs/{factureFournisseur}/paiements', [FournisseurController::class, 'payer'])
            ->middleware('throttle:10,1')->name('fournisseurs.payer');
    });

    // ROUTES-RECLAMATIONS (LIVRAISON-008)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/reclamations', [ReclamationController::class, 'index'])->name('reclamations.index');
        Route::get('/reclamations/nouvelle', [ReclamationController::class, 'create'])->name('reclamations.create');
        Route::post('/reclamations', [ReclamationController::class, 'store'])
            ->middleware('throttle:10,1')->name('reclamations.store');
        Route::get('/reclamations/{reclamation}', [ReclamationController::class, 'show'])->name('reclamations.show');
        Route::put('/reclamations/{reclamation}/statut', [ReclamationController::class, 'changerStatut'])
            ->middleware('throttle:20,1')->name('reclamations.statut');
        Route::post('/reclamations/{reclamation}/echanges', [ReclamationController::class, 'ajouterEchange'])
            ->middleware('throttle:20,1')->name('reclamations.echanges.store');
    });


    // ROUTES-HOLDING (LIVRAISON-010)
    Route::get('/holding', \App\Http\Controllers\HoldingController::class)
        ->middleware('throttle:30,1')->name('holding.index');

    // ROUTES-STATISTIQUES (LIVRAISON-009)
    Route::get('/statistiques-periode', \App\Http\Controllers\StatistiquesPeriodeController::class)
        ->middleware('throttle:30,1')->name('statistiques.periode');

    // ROUTES-RECOUVREMENT
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/recouvrement', [RecouvrementController::class, 'index'])->name('recouvrement.index');
        Route::get('/recouvrement/rapport', [RecouvrementController::class, 'rapport'])->name('recouvrement.rapport');
        Route::get('/recouvrement/{client}', [RecouvrementController::class, 'show'])->name('recouvrement.show');
        Route::put('/recouvrement/{client}/dossier', [RecouvrementController::class, 'enregistrerDossier'])->name('recouvrement.dossier');
        Route::post('/recouvrement/{client}/actions', [RecouvrementController::class, 'enregistrerAction'])->name('recouvrement.actions.store');
    });
});
```

### FILE: resources/views/layouts/navigation019.blade.php | MODE: replace
```blade
<a class="nav-home-019" href="{{ route('tableau-de-bord') }}" @if(request()->routeIs('tableau-de-bord')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau de bord</span></a>
@if(\App\Support\AccesHolding::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('holding.*', 'groupe017.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'group'])<span>Holding et gouvernance</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('holding.index') }}" @if(request()->routeIs('holding.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Vue Holding</span></a>
            <a href="{{ route('groupe017.index') }}" @if(request()->routeIs('groupe017.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Gouvernance groupe</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Client::class)
    <details class="nav-group-019" @if(request()->routeIs('clients.*', 'agences019.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients et agences</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('clients.index') }}" @if(request()->routeIs('clients.index', 'clients.show', 'clients.360', 'clients.edit', 'clients.create')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients 360°</span></a>
            <a href="{{ route('agences019.index') }}" @if(request()->routeIs('agences019.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'agency'])<span>Agences</span></a>
            @can('import', \App\Models\Client::class)<a href="{{ route('clients.import') }}">@include('layouts.icon019b', ['name' => 'import'])<span>Importer des clients</span></a>@endcan
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('import', \App\Models\Client::class)
    || \App\Support\AccesComptable::ecrire(auth()->user())
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Client::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class))
    <details class="nav-group-019" @if(request()->routeIs('imports020.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'import'])<span>Importation des données</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('imports020.index') }}" @if(request()->routeIs('imports020.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Centre d'importation</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Prospect::class)
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*', 'performance021k.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a>
            <a href="{{ route('performance021k.index') }}" @if(request()->routeIs('performance021k.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Performance des commerciaux</span></a>
            <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a>
        </div>
    </details>
@endcan
@if(\App\Support\AccesStock021I::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('stock021i.*','resiliations021j.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stocks et équipements</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('stock021i.index') }}" @if(request()->routeIs('stock021i.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stock · Matériel chez les clients</span></a>
            <a href="{{ route('resiliations021j.index') }}" @if(request()->routeIs('resiliations021j.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Résiliations · Retours de matériel</span></a>
        </div>
    </details>
@endif
@if(\App\Support\AccesCatalogue021::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('catalogue021.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Catalogue commercial</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('catalogue021.index') }}" @if(request()->routeIs('catalogue021.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Produits · Services · Tarifs</span></a>
        </div>
    </details>
@endif
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\FactureFournisseur::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\PrevisionTresorerie::class))
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','resultats021h.*','fournisseurs.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'finance'])<span>Finance et trésorerie</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\Facture::class)
            <a href="{{ route('factures.index') }}" @if(request()->routeIs('factures.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a>
            <a href="{{ route('encaissements.index') }}" @if(request()->routeIs('encaissements.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Encaissements</span></a>
            <a href="{{ route('encaissements.a-creer') }}" @if(request()->routeIs('encaissements.a-creer')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures à créer</span></a>
            <a href="{{ route('avoirs.index') }}" @if(request()->routeIs('avoirs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Avoirs</span></a>
            <a href="{{ route('rapprochement.index') }}" @if(request()->routeIs('rapprochement.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'link'])<span>Rapprochement</span></a>
            <a href="{{ route('statistiques.periode') }}" @if(request()->routeIs('statistiques.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Statistiques par période</span></a>
            @can('create', \App\Models\Facture::class)
                <a href="{{ route('imports-financiers.index') }}" @if(request()->routeIs('imports-financiers.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Importer les écritures</span></a>
            @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                <a href="{{ route('fournisseurs.index') }}" @if(request()->routeIs('fournisseurs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'truck'])<span>Factures fournisseurs</span></a>
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                <a href="{{ route('tresorerie.index') }}" @if(request()->routeIs('tresorerie.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Trésorerie</span></a>
                <a href="{{ route('tresorerie021f.index') }}" @if(request()->routeIs('tresorerie021f.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Décaissements réalisés</span></a>
                <a href="{{ route('tresorerie021g.index') }}" @if(request()->routeIs('tresorerie021g.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Soldes et rapprochements</span></a>
                <a href="{{ route('resultats021h.index') }}" @if(request()->routeIs('resultats021h.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Résultat de gestion</span></a>
                @if(in_array((string)(auth()->user()->acces_groupe ?? ''),['lecture','complet'],true))
                    <a href="{{ route('resultats021h.groupe') }}" @if(request()->routeIs('resultats021h.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif résultats groupe</span></a>
                @endif
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*','pilotage021c.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a>
            <a href="{{ route('pilotage021c.index') }}" @if(request()->routeIs('pilotage021c.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage financier avancé</span></a>
            <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances à faire</span></a>
            <a href="{{ route('recouvrement.rapport') }}" @if(request()->routeIs('recouvrement.rapport')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Compte rendu journalier</span></a>
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Reclamation::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\TicketService::class))
    <details class="nav-group-019" @if(request()->routeIs('operations.*','reclamations.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Service et opérations</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\TicketService::class)
                <a href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>SAV · Interventions · Maintenance</span></a>
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                <a href="{{ route('reclamations.index') }}" @if(request()->routeIs('reclamations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'alert'])<span>Réclamations clients</span></a>
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\TacheOperationnelle::class)
    <details class="nav-group-019" @if(request()->routeIs('travail018.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'tasks'])<span>Mon travail</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('travail018.index') }}" @if(request()->routeIs('travail018.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Tâches · Notifications</span></a>
        </div>
    </details>
@endcan
```

### FILE: tests/Unit/PerformanceCommerciale021KUnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\IndicateursCommerciaux021K as I;
use PHPUnit\Framework\TestCase;

final class PerformanceCommerciale021KUnitTest extends TestCase
{
    private function lire(string $chemin): string { return (string)file_get_contents(dirname(__DIR__,2).'/'.$chemin); }

    public function test_calculs_ht_precis_et_arrondi(): void
    {
        self::assertSame('100000.01',I::somme('99999.99','0.02'));
        self::assertSame('33.33',I::equivalenceMensuelle('100.00','trimestriel'));
        self::assertSame('120.00',I::equivalenceMensuelle('120.00','mensuel'));
        self::assertSame('10.00',I::equivalenceMensuelle('120.00','annuel'));
    }

    public function test_taux_sans_objectif_ne_se_presente_pas_comme_zero(): void
    {
        self::assertNull(I::pourcentage('5','0'));
        self::assertSame(80.0,I::pourcentage('800','1000'));
        self::assertSame(125.0,I::pourcentage('1250','1000'));
    }

    public function test_periodes_inclusives_et_24_mois(): void
    {
        self::assertSame(['2026-01-01','2026-03-31'],I::dates('2026-01','2026-03'));
        self::assertSame(['2025-01-01','2026-12-31'],I::dates('2025-01','2026-12'));
        $this->expectException(\InvalidArgumentException::class);
        I::dates('2024-01','2026-12');
    }

    public function test_isolation_de_la_societe_et_source_attribuee(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('p.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('ct.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('r.societe_id',\$societe)",$s);
        self::assertStringContainsString('verifierCommercial',$s);
    }

    public function test_comptage_sans_double_comptabilisation_du_contrat(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString('p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht',$s);
        self::assertStringNotContainsString('SUM(ct.montant_ht_previsionnel)',$s);
        self::assertStringContainsString('contratVendeur',$s);
    }

    public function test_resiliations_uniquement_validees(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('r.nature','resiliation')",$s);
        self::assertStringContainsString("->whereIn('r.statut',['validee','cloturee'])",$s);
        self::assertStringContainsString("->whereBetween('r.date_effet'",$s);
    }

    public function test_permissions_ecriture_direction_seulement(): void
    {
        $s=$this->lire('app/Support/AccesPerformance021K.php');
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$s);
        self::assertStringContainsString("->where('role','direction')",$s);
        self::assertStringContainsString('AccesCommercial::voir',$s);
    }

    public function test_migration_additive_et_unicite(): void
    {
        $s=$this->lire('database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php');
        self::assertStringContainsString("Schema::create('objectifs_commerciaux_021k'",$s);
        self::assertStringContainsString("Schema::create('affectations_commerciales_021k'",$s);
        self::assertStringContainsString("Schema::create('journal_performance_021k'",$s);
        self::assertStringContainsString('uq_021k_objectif',$s);
        self::assertStringContainsString('uq_021k_attribution_source',$s);
        self::assertStringNotContainsString("Schema::table('proformas'",$s);
    }

    public function test_vues_sans_rubans_ni_obligation_javascript(): void
    {
        $v=$this->lire('resources/views/commercial021k/index.blade.php');
        $css=$this->lire('public/css/fortitude021k.css');
        self::assertSame(1,substr_count($v,'@section('));
        self::assertSame(1,substr_count($v,'@endsection'));
        self::assertStringContainsString('<details',$v);
        self::assertStringNotContainsString('border-left:5px',$css);
        self::assertStringContainsString('maxMois',$v);
    }
}
```

### FILE: tests/Feature/PerformanceCommerciale021KFeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PerformanceCommerciale021K;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PerformanceCommerciale021KFeatureTest extends TestCase
{
    private int $s;
    private int $commercial;
    private int $client;
    private int $proforma;
    private PerformanceCommerciale021K $service;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName() !== 'fortitude_test') {
            throw new \LogicException('ARRÊT : la suite 021-K s’exécute uniquement sur fortitude_test.');
        }
        DB::beginTransaction();
        $societe=DB::table('societes')->orderBy('id')->value('id');
        if ($societe===null) {
            for ($n=210;$n<=254;$n++) {
                if (!DB::table('societes')->where('id',$n)->exists()) {
                    DB::table('societes')->insert(['id'=>$n,'code'=>'TEST21K','nom'=>'Société de test 021K','actif'=>1]);
                    $societe=$n;break;
                }
            }
        }
        if ($societe===null) { throw new \LogicException('Aucun ID de société disponible dans fortitude_test.'); }
        $this->s=(int)$societe;
        $key='K'.substr(bin2hex(random_bytes(5)),0,10);
        $this->commercial=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Commercial test '.$key,'actif'=>1,
        ]);
        $this->client=(int)DB::table('clients')->insertGetId([
            'societe_id'=>$this->s,'code'=>$key,'nom'=>'Client temporaire 021K',
        ]);
        $this->proforma=(int)DB::table('proformas')->insertGetId([
            'societe_id'=>$this->s,'date_validation'=>'2026-06-15','client_id'=>$this->client,
            'commercial_id'=>$this->commercial,'vente_ht'=>'100000.00',
            'location_ht'=>'0.00','ponctuels_ht'=>'0.00','dispositif_humain_ht'=>'0.00',
        ]);
        $this->service=new PerformanceCommerciale021K();
    }

    protected function tearDown(): void
    {
        if(DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function ligne(): object
    {
        foreach($this->service->lire($this->s,'2026-06','2026-06',null)['rows'] as $r) {
            if ($r->id===$this->commercial) { return $r; }
        }
        throw new \LogicException('Commercial de test non trouvé.');
    }

    public function test_proforma_et_contrat_ne_doublent_pas_la_production_ht(): void
    {
        DB::table('contrats_clients')->insert([
            'societe_id'=>$this->s,'client_id'=>$this->client,'proforma_id'=>$this->proforma,
            'reference'=>'KCT'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Contrat test',
            'statut'=>'actif','date_debut'=>'2026-06-16','periodicite'=>'mensuel',
            'montant_ht_previsionnel'=>'100000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame('100000.00',$r->proformas_ht);
        self::assertSame(1,$r->proformas);
        self::assertSame(1,$r->contrats);
    }

    public function test_objectif_et_pourcentage_de_realisation(): void
    {
        $this->service->objectif($this->s,[
            'commercial_id'=>$this->commercial,'periode'=>'2026-06',
            'objectif_proformas_ht'=>'125000.00','objectif_contrats'=>2,'objectif_visites'=>4,
        ],null);
        $r=$this->ligne();
        self::assertSame('125000.00',$r->objectif_ht);
        self::assertSame(80.0,$r->taux_objectif);
        self::assertSame(4,$r->objectif_visites);
    }

    public function test_attribution_proforma_et_refus_de_transferer_une_proforma_v2(): void
    {
        $autre=(int)DB::table('proformas')->insertGetId([
            'societe_id'=>$this->s,'date_validation'=>'2026-06-18','client_id'=>$this->client,
            'commercial_id'=>null,'vente_ht'=>'50000.00',
        ]);
        $avant=$this->service->lire($this->s,'2026-06','2026-06',null);
        self::assertGreaterThanOrEqual(1,$avant['non_attribues']['proformas']);
        $this->service->affecter($this->s,'proforma',$autre,$this->commercial,null);
        self::assertSame('150000.00',$this->ligne()->proformas_ht);
        $commercial2=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Second test '.substr(bin2hex(random_bytes(5)),0,10),'actif'=>1,
        ]);
        $this->expectException(ValidationException::class);
        $this->service->affecter($this->s,'proforma',$this->proforma,$commercial2,null);
    }

    public function test_visite_attribuee_avec_prospect_et_opportunite(): void
    {
        $pr=(int)DB::table('prospects')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Prospect 021K','statut'=>'nouveau',
            'created_at'=>'2026-06-10 10:00:00','updated_at'=>'2026-06-10 10:00:00',
        ]);
        $op=(int)DB::table('opportunites')->insertGetId([
            'societe_id'=>$this->s,'prospect_id'=>$pr,'titre'=>'Projet 021K',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->service->affecter($this->s,'prospect',$pr,$this->commercial,null);
        DB::table('activites_commerciales')->insert([
            'societe_id'=>$this->s,'opportunite_id'=>$op,'type'=>'visite',
            'date_activite'=>'2026-06-19 10:00:00','compte_rendu'=>'Visite test',
            'created_by'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('contrats_clients')->insert([
            'societe_id'=>$this->s,'client_id'=>$this->client,'opportunite_id'=>$op,
            'reference'=>'KCONV'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Conversion cohorte',
            'statut'=>'actif','date_debut'=>'2026-07-01','periodicite'=>'mensuel',
            'montant_ht_previsionnel'=>'25000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame(1,$r->prospects);
        self::assertSame(1,$r->visites);
        self::assertSame(1,$r->prospects_convertis);
        self::assertSame(100.0,$r->taux_conversion);
    }

    public function test_resiliation_confirmee_mesure_le_revenu_recurrent_expose(): void
    {
        $contrat=(int)DB::table('contrats_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'proforma_id'=>$this->proforma,
            'reference'=>'KRES'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Contrat à résilier',
            'statut'=>'clos','date_debut'=>'2026-05-01','periodicite'=>'trimestriel',
            'montant_ht_previsionnel'=>'300000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $legacy=(int)DB::table('resiliations')->insertGetId([
            'societe_id'=>$this->s,'date_resiliation'=>'2026-06-20',
            'client_id'=>$this->client,'nature'=>'resiliation',
        ]);
        DB::table('dossiers_resiliation_021j')->insert([
            'societe_id'=>$this->s,'resiliation_id'=>$legacy,'contrat_id'=>$contrat,
            'client_id'=>$this->client,'nature'=>'resiliation','statut'=>'validee',
            'date_effet'=>'2026-06-20','motif'=>'Demande test',
            'reference_demande'=>'KR'.substr(bin2hex(random_bytes(5)),0,10),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame(1,$r->resiliations);
        self::assertSame('100000.00',$r->recurrent_perdu);
    }

    public function test_refuse_attribution_dun_document_hors_societe(): void
    {
        $autreSociete=DB::table('societes')->where('id','<>',$this->s)->value('id');
        if($autreSociete===null){
            for($n=200;$n<=254;$n++){
                if(!DB::table('societes')->where('id',$n)->exists()){
                    DB::table('societes')->insert(['id'=>$n,'code'=>'KSO'.$n,'nom'=>'Autre société de test','actif'=>1]);
                    $autreSociete=$n;break;
                }
            }
        }
        if($autreSociete===null){$this->markTestSkipped('Aucun deuxième identifiant de société dans la base de test.');}
        $commercial2=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$autreSociete,'nom'=>'Autre commercial '.substr(bin2hex(random_bytes(5)),0,10),'actif'=>1,
        ]);
        $this->expectException(ValidationException::class);
        $this->service->affecter((int)$autreSociete,'proforma',$this->proforma,$commercial2,null);
    }

    public function test_vue_blade_compile_en_php_valide(): void
    {
        $blade=(string)file_get_contents(resource_path('views/commercial021k/index.blade.php'));
        $php=Blade::compileString($blade);
        try { eval('if(false){ ?>'.$php.'<?php }'); }
        catch (\ParseError $e) { self::fail('La vue Blade ne compile pas : '.$e->getMessage()); }
        self::assertNotSame('',$php);
    }
}
```

### FILE: phpunit.fortitude021k.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-K — Objectifs et performance commerciale">
        <file>tests/Unit/PerformanceCommerciale021KUnitTest.php</file>
        <file>tests/Feature/PerformanceCommerciale021KFeatureTest.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

