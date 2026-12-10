# Livraison 021-G — Soldes bancaires, transferts internes et rapprochements (Fortitude V3)

Prérequis : livraisons 021-F et précédentes installées, y compris leurs migrations. Cette livraison crée **3 nouvelles tables**, sans changer les anciennes tables ou les valeurs V2.

**IMPORTANT :** tester uniquement dans `fortitude_test`, confirmer l'exécution PHPUnit et la compilation Blade, puis effectuer une sauvegarde complète de `fortitude` avant la migration principale. Les montants de référence du classeur Excel confidentiel ne sont jamais inclus.


### FILE: database/migrations/2026_11_01_021700_create_rapprochement_bancaire_021g.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('soldes_ouverture_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id'); $t->unsignedInteger('compte_id');
            $t->date('date_ouverture'); $t->decimal('solde', 17, 2);
            $t->unsignedInteger('created_by')->nullable(); $t->timestamps();
            $t->unique('compte_id', 'uq_021g_ouverture_compte');
            $t->index(['societe_id','compte_id']);
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
        });
        Schema::create('virements_internes_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('compte_source_id'); $t->unsignedInteger('compte_destination_id');
            $t->date('date_virement'); $t->decimal('montant', 15, 2);
            $t->string('reference', 80); $t->enum('statut',['actif','annule'])->default('actif');
            $t->unsignedInteger('created_by')->nullable(); $t->unsignedInteger('annule_par')->nullable();
            $t->timestamp('annule_le')->nullable(); $t->timestamps();
            $t->unique(['societe_id','reference'], 'uq_021g_virement_reference');
            $t->index(['societe_id','date_virement']);
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_source_id')->references('id')->on('comptes');
            $t->foreign('compte_destination_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('annule_par')->references('id')->on('users');
        });
        Schema::create('lignes_releve_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id'); $t->unsignedInteger('compte_id');
            $t->date('date_operation'); $t->enum('sens',['credit','debit']);
            $t->decimal('montant', 15, 2); $t->string('reference', 100);
            $t->string('libelle', 200); $t->decimal('solde_apres', 17, 2)->nullable();
            $t->enum('statut',['actif','annule'])->default('actif');
            $t->string('source_type', 24)->nullable(); $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedInteger('created_by')->nullable(); $t->timestamps();
            // Une écriture source ne peut être rapprochée qu'une seule fois, quel que soit le compte.
            $t->unique(['source_type','source_id'], 'uq_021g_source_rapprochee');
            $t->index(['societe_id','compte_id','date_operation'], 'ix_021g_releve_compte_date');
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_releve_021g');
        Schema::dropIfExists('virements_internes_021g');
        Schema::dropIfExists('soldes_ouverture_021g');
    }
};
```

### FILE: app/Services/RapprochementBancaire021G.php | MODE: create
```php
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
```

### FILE: app/Http/Controllers/RapprochementBancaire021GController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RapprochementBancaire021G;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class RapprochementBancaire021GController extends Controller
{
    private function contexte(Request $request): int
    {
        abort_unless(AccesTresorerie::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    private function ecriture(Request $request): int
    {
        abort_unless(AccesTresorerie::ecrire($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request,RapprochementBancaire021G $service): View
    {
        $s=$this->contexte($request);
        $comptes=DB::table('comptes')->where('societe_id',$s)->orderBy('libelle')->get(['id','libelle','type','actif']);
        $bilan=[];
        foreach($comptes as $compte) { $bilan[(int)$compte->id]=$service->bilan($s,(int)$compte->id); }
        $virements=DB::table('virements_internes_021g as v')
            ->join('comptes as cs',function ($j):void {
                $j->on('cs.id','=','v.compte_source_id')->on('cs.societe_id','=','v.societe_id');
            })->join('comptes as cd',function ($j):void {
                $j->on('cd.id','=','v.compte_destination_id')->on('cd.societe_id','=','v.societe_id');
            })->where('v.societe_id',$s)->select('v.*','cs.libelle as origine','cd.libelle as destination')
            ->orderByDesc('v.date_virement')->orderByDesc('v.id')->limit(20)->get();
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        return view('tresorerie.rapprochement021g.index',compact('comptes','bilan','virements','peutEcrire'));
    }

    public function voirCompte(Request $request,int $compte,RapprochementBancaire021G $service): View
    {
        $s=$this->contexte($request); $c=$service->compte($s,$compte);
        $bilan=$service->bilan($s,$compte);
        $lignes=DB::table('lignes_releve_021g')->where('societe_id',$s)->where('compte_id',$compte)
            ->orderByDesc('date_operation')->orderByDesc('id')->paginate(20);
        $propositions=$service->propositions($s,$compte);
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        return view('tresorerie.rapprochement021g.compte',compact('c','compte','bilan','lignes','propositions','peutEcrire'));
    }

    public function ouverture(Request $request,int $compte,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'date_ouverture'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'solde'=>['required','numeric','decimal:0,2','between:-999999999999999.99,999999999999999.99'],
        ]);
        $service->enregistrerOuverture($s,$compte,$data,$request->user()->id);
        return back()->with('succes','Solde d’ouverture enregistré. Il est désormais verrouillé pour protéger les rapprochements.');
    }

    public function virement(Request $request,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'compte_source_id'=>['required','integer',Rule::exists('comptes','id')->where('societe_id',$s)],
            'compte_destination_id'=>['required','integer','different:compte_source_id',Rule::exists('comptes','id')->where('societe_id',$s)],
            'date_virement'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'montant'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference'=>['required','string','max:80',Rule::unique('virements_internes_021g','reference')->where('societe_id',$s)],
        ]);
        $service->enregistrerVirement($s,$data,$request->user()->id);
        return back()->with('succes','Virement interne enregistré : mouvement neutre à l’échelle de la société.');
    }

    public function annulerVirement(Request $request,int $virement,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->annulerVirement($s,$virement,$request->user()->id);
        return back()->with('succes','Virement annulé, historique conservé.');
    }

    public function relever(Request $request,int $compte,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'date_operation'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'sens'=>['required',Rule::in(['debit','credit'])],
            'montant'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference'=>['required','string','max:100'],
            'libelle'=>['required','string','max:200'],
            'solde_apres'=>['nullable','numeric','decimal:0,2','between:-999999999999999.99,999999999999999.99'],
        ]);
        $service->ajouterLigne($s,$compte,$data,$request->user()->id);
        return back()->with('succes','Ligne de relevé enregistrée, sans effet sur le solde calculé.');
    }

    public function rapprocher(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'source_type'=>['required',Rule::in(['encaissement','decaissement','virement_entree','virement_sortie'])],
            'source_id'=>['required','integer','min:1'],
        ]);
        $service->rapprochement($s,$compte,$ligne,$data['source_type'],(int)$data['source_id'],$request->user()->id);
        return back()->with('succes','Ligne rapprochée et journalisée.');
    }

    public function dissocier(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->dissocier($s,$compte,$ligne,$request->user()->id);
        return back()->with('succes','Rapprochement dissocié, opération d’origine inchangée.');
    }

    public function annulerLigne(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->annulerLigne($s,$compte,$ligne,$request->user()->id);
        return back()->with('succes','Ligne annulée avec historique.');
    }
}
```

### FILE: resources/views/tresorerie/rapprochement021g/index.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021g.css') }}?v=1">
@php
    $montant = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<header class="g021-head"><div><p class="g021-eyebrow">FINANCE / RAPPROCHEMENT</p><h1>Trésorerie par compte</h1>
    <p>Soldes calculés, mouvements internes et vérification des relevés bancaires ou de caisse.</p></div>
    <a href="{{ route('tresorerie021f.index') }}">Journal des décaissements</a>
</header>
@if(session('succes')) <p class="g021-success" role="status">{{ session('succes') }}</p> @endif
@if($errors->any()) <div class="g021-error" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div> @endif
<p class="g021-info"><strong>À savoir :</strong> un solde calculé n'est pas un solde bancaire certifié. Il repose sur le solde d'ouverture et les encaissements déclarés « crédités », les décaissements affectés au compte et les virements internes. Les lignes de relevé permettent le rapprochement et ne sont jamais additionnées une seconde fois.</p>
<div class="g021-grid">
    @forelse($comptes as $c)
    @php
        $donnees = $bilan[$c->id];
    @endphp
    <article class="g021-card">
        <div class="g021-top"><span>{{ $c->libelle }}</span><small>{{ ucfirst(str_replace('_',' ',$c->type)) }} @unless($c->actif) · Inactif @endunless</small></div>
        @if($donnees['solde'])
            <strong class="g021-value">{{ $montant($donnees['solde']['calcule']) }} <small>Ar</small></strong>
            <p>Calcul depuis le {{ \Illuminate\Support\Carbon::parse($donnees['solde']['date_ouverture'])->format('d/m/Y') }}</p>
            <div class="g021-meta"><span>{{ $donnees['rapproches'] }} rapprochée(s)</span><span>{{ $donnees['non_rapproches'] }} à vérifier</span></div>
            @if($donnees['ecart_indicatif']!==null)<p>Écart avec dernier solde de relevé : <strong>{{ $montant($donnees['ecart_indicatif']) }} Ar</strong></p>@endif
        @else
            <strong class="g021-value g021-pending">Ouverture à définir</strong>
            <p>Aucun solde calculé avant saisie du montant initial.</p>
        @endif
        <a class="g021-action" href="{{ route('tresorerie021g.compte',$c->id) }}">Consulter le compte</a>
    </article>
    @empty
    <p>Aucun compte bancaire, caisse ou mobile money configuré. Créer un compte depuis la gestion des référentiels avant de définir son solde initial.</p>
    @endforelse
</div>
<details class="g021-section">
    <summary><span>Virements internes</span><small>Déplacer des fonds entre deux comptes sans modifier le total de la société</small></summary>
    <div class="g021-body">
        <p class="g021-info">Un virement est enregistré une fois, sous forme d'une sortie sur le compte source et d'une entrée sur le compte destinataire. Il ne crée ni recette ni dépense nouvelle pour la société.</p>
        <div class="g021-table"><table><thead><tr><th>Date</th><th>Référence</th><th>Source</th><th>Destination</th><th>Montant</th><th>État</th><th></th></tr></thead>
        <tbody>@forelse($virements as $v)
        <tr><td>{{ $v->date_virement }}</td><td>{{ $v->reference }}</td><td>{{ $v->origine }}</td><td>{{ $v->destination }}</td><td class="g021-num">{{ $montant($v->montant) }}</td><td>{{ $v->statut }}</td><td>
            @if($peutEcrire && $v->statut==='actif')<form method="post" action="{{ route('tresorerie021g.virement.annuler',$v->id) }}" onsubmit="return confirm('Annuler ce virement non rapproché ?')">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Annuler</button></form>@endif
        </td></tr>
        @empty<tr><td colspan="7">Aucun virement enregistré.</td></tr>@endforelse</tbody></table></div>
        @if($peutEcrire)
        <details class="g021-sub"><summary>Enregistrer un virement</summary>
            <form class="g021-form" method="post" action="{{ route('tresorerie021g.virement') }}">@csrf
                <label>Compte source<select name="compte_source_id" required><option value="">Choisir…</option>@foreach($comptes as $c)@if($c->actif && $bilan[$c->id]['solde'])<option value="{{ $c->id }}">{{ $c->libelle }}</option>@endif @endforeach</select></label>
                <label>Compte destination<select name="compte_destination_id" required><option value="">Choisir…</option>@foreach($comptes as $c)@if($c->actif && $bilan[$c->id]['solde'])<option value="{{ $c->id }}">{{ $c->libelle }}</option>@endif @endforeach</select></label>
                <label>Date du virement<input name="date_virement" type="date" required max="{{ now()->toDateString() }}"></label>
                <label>Montant (Ar)<input name="montant" type="number" step="0.01" min="0.01" required></label>
                <label>Référence interne<input name="reference" maxlength="80" required></label>
                <div class="g021-wide"><button type="submit">Enregistrer le virement</button></div>
            </form>
        </details>
        @endif
    </div>
</details>
<details class="g021-section"><summary><span>Comment interpréter les soldes ?</span><small>Contrôles et limites</small></summary>
    <div class="g021-body"><p>Le solde d'ouverture est une référence manuelle fixée à une date. Les mouvements postérieurs à cette date sont intégrés au solde calculé ; les mouvements antérieurs sont exclus, car considérés intégrés dans l'ouverture.</p>
        <p>Les encaissements V2 ne disposent pas d'une date de valeur bancaire spécifique : le calcul utilise leur date enregistrée. Les sorties sans compte affecté sont exclues des soldes par compte.</p>
        <p>La saisie d'une ligne de relevé ne modifie pas le solde calculé. Un rapprochement confirme la correspondance d'une opération déjà saisie ; il ne crée pas de nouveau flux.</p>
        <p>Le rapprochement ligne à ligne est strict : même société, même compte, même sens et même montant. Les opérations partielles ou regroupées feront l'objet d'une extension dédiée, sans rapprochement automatique trompeur.</p>
        <p>Un écart à zéro ne suffit pas à certifier un relevé complet. Cette fonction ne représente pas un compte de résultat ni un bénéfice.</p>
    </div>
</details>
@endsection
```

### FILE: resources/views/tresorerie/rapprochement021g/compte.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021g.css') }}?v=1">
@php
    $montant = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<header class="g021-head"><div><p class="g021-eyebrow">FINANCE / COMPTE</p><h1>{{ $c->libelle }}</h1><p>Rapprochement des opérations, consultation par compte et gestion des écarts.</p></div>
    <a href="{{ route('tresorerie021g.index') }}">Tous les comptes</a></header>
@if(session('succes'))<p class="g021-success" role="status">{{ session('succes') }}</p>@endif
@if($errors->any())<div class="g021-error" role="alert"><strong>Vérifier la saisie :</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
@if(!$bilan['solde'])
    <div class="g021-card g021-solo"><h2>Définir le solde d'ouverture</h2>
        <p>Reporter un solde connu et sa date d'arrêté. Les opérations de cette date et les précédentes sont considérées intégrées à ce montant. La saisie sera verrouillée pour éviter les corrections invisibles.</p>
        @if($peutEcrire && $c->actif)
        <form class="g021-form" method="post" action="{{ route('tresorerie021g.ouverture',$compte) }}">@csrf
            <label>Date d'ouverture<input type="date" max="{{ now()->toDateString() }}" name="date_ouverture" required value="{{ old('date_ouverture') }}"></label>
            <label>Solde initial (Ar)<input name="solde" type="number" step="0.01" required value="{{ old('solde') }}"></label>
            <div class="g021-wide"><button type="submit">Fixer le solde d'ouverture</button></div>
        </form>
        @else<p>Aucune saisie autorisée pour ce compte.</p>@endif
    </div>
@else
<div class="g021-grid">
    <article class="g021-card"><span>Solde calculé au {{ now()->format('d/m/Y') }}</span><strong class="g021-value">{{ $montant($bilan['solde']['calcule']) }} Ar</strong><p>Départ : {{ $montant($bilan['solde']['ouverture']) }} Ar au {{ $bilan['solde']['date_ouverture'] }}</p></article>
    <article class="g021-card"><span>Entrées affectées (hors transferts)</span><strong class="g021-value">{{ $montant($bilan['solde']['entrees']) }} Ar</strong><p>Encaissements crédités affectés à ce compte.</p></article>
    <article class="g021-card"><span>Sorties affectées (hors transferts)</span><strong class="g021-value">{{ $montant($bilan['solde']['sorties']) }} Ar</strong><p>Décaissements 021-F actifs affectés à ce compte.</p></article>
    <article class="g021-card"><span>Rapprochement</span><strong class="g021-value">{{ $bilan['rapproches'] }} / {{ $bilan['nombre_releves'] }}</strong><p>{{ $bilan['non_rapproches'] }} ligne(s) de relevé à vérifier.</p></article>
</div>
<p class="g021-info"><strong>Attention :</strong> solde comptable indicatif, pas disponibilité bancaire certifiée. Transferts entrants : {{ $montant($bilan['solde']['transferts_entree']) }} Ar ; sortants : {{ $montant($bilan['solde']['transferts_sortie']) }} Ar. Les relevés ne sont jamais additionnés au livre.</p>
@if($bilan['dernier_releve'])
    <p class="g021-info">Dernier solde de relevé saisi : <strong>{{ $montant($bilan['dernier_releve']->solde_apres) }} Ar</strong> au {{ $bilan['dernier_releve']->date_operation }}.
        Écart indicatif avec le solde calculé à cette date : <strong>{{ $montant($bilan['ecart_indicatif']) }} Ar</strong>. Un solde de relevé à zéro d'écart ne certifie pas à lui seul l'intégralité des opérations.</p>
@endif
<details class="g021-section" open><summary><span>Lignes de relevé et rapprochements</span><small>Consulter, associer ou dissocier les écritures</small></summary>
<div class="g021-body"><div class="g021-table"><table><thead><tr><th>Date</th><th>Référence / libellé</th><th>Sens</th><th>Montant</th><th>Solde relevé</th><th>Rapprochement</th><th>Action</th></tr></thead>
<tbody>@forelse($lignes as $ligne)
<tr><td>{{ $ligne->date_operation }}</td><td>{{ $ligne->reference }}<small>{{ $ligne->libelle }}</small></td>
<td>{{ $ligne->sens==='credit'?'Crédit':'Débit' }}</td><td class="g021-num">{{ $montant($ligne->montant) }}</td>
<td class="g021-num">{{ $ligne->solde_apres===null?'—':$montant($ligne->solde_apres) }}</td>
<td>@if($ligne->statut==='annule') Annulée @elseif($ligne->source_type) Rapprochée : {{ $ligne->source_type }} #{{ $ligne->source_id }} @else À vérifier @endif</td>
<td>@if($peutEcrire && $ligne->statut==='actif')
    @if($ligne->source_type)
    <form method="post" action="{{ route('tresorerie021g.dissocier',[$compte,$ligne->id]) }}">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Dissocier</button></form>
    @else
    <details class="g021-sub"><summary>Rapprocher</summary>
        <form method="post" action="{{ route('tresorerie021g.rapprocher',[$compte,$ligne->id]) }}">@csrf
            <label>Écriture correspondante<select required name="source_id" id="source-{{ $ligne->id }}" onchange="this.form.elements['source_type'].value=this.selectedOptions[0]?.dataset.type||''">
                <option value="">Choisir…</option>
                @foreach($propositions as $p)@if($p['sens']===$ligne->sens && \App\Services\RapprochementBancaire021G::argent($p['montant'])->isEqualTo(\App\Services\RapprochementBancaire021G::argent($ligne->montant)))
                    <option value="{{ $p['id'] }}" data-type="{{ $p['type'] }}">{{ $p['reference'] }} · {{ $p['date'] }} · {{ $p['type'] }}</option>
                @endif @endforeach
            </select></label><input type="hidden" name="source_type" value=""><button type="submit">Associer</button>
        </form>
    </details>
    <form method="post" action="{{ route('tresorerie021g.ligne.annuler',[$compte,$ligne->id]) }}" onsubmit="return confirm('Annuler cette ligne de relevé ?')">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Annuler ligne</button></form>
    @endif @endif</td></tr>
@empty<tr><td colspan="7">Aucune ligne de relevé saisie pour ce compte.</td></tr>@endforelse</tbody></table></div>
<div>{{ $lignes->links() }}</div></div></details>
@if($peutEcrire && $c->actif)
<details class="g021-section" @if($errors->any()) open @endif><summary><span>Ajouter une ligne de relevé</span><small>Entrée manuelle depuis la banque ou la caisse</small></summary>
<div class="g021-body"><p class="g021-info">Ligne de relevé = constat externe. Elle ne crée pas d'encaissement ou de décaissement supplémentaire. Vérifier l'exactitude avant validation.</p>
<form class="g021-form" method="post" action="{{ route('tresorerie021g.releve',$compte) }}">@csrf
<label>Date d'opération<input type="date" max="{{ now()->toDateString() }}" name="date_operation" value="{{ old('date_operation') }}" required></label>
<label>Sens<select name="sens" required><option value="credit">Crédit (entrée)</option><option value="debit">Débit (sortie)</option></select></label>
<label>Montant (Ar)<input name="montant" type="number" min="0.01" step="0.01" required></label>
<label>Référence relevé<input name="reference" required maxlength="100"></label>
<label>Libellé relevé<input name="libelle" required maxlength="200"></label>
<label>Solde après opération (facultatif)<input name="solde_apres" type="number" step="0.01"></label>
<div class="g021-wide"><button type="submit">Enregistrer la ligne</button></div>
</form></div></details>
@endif
<details class="g021-section"><summary><span>Opérations non rapprochées</span><small>Suggestions limitées aux écritures affectées à ce compte</small></summary>
<div class="g021-body"><div class="g021-table"><table><thead><tr><th>Type</th><th>Date</th><th>Référence</th><th>Sens</th><th>Montant</th></tr></thead>
<tbody>@forelse($propositions as $p)<tr><td>{{ $p['type'] }}</td><td>{{ $p['date'] }}</td><td>{{ $p['reference'] }}</td><td>{{ $p['sens'] }}</td><td class="g021-num">{{ $montant($p['montant']) }}</td></tr>
@empty<tr><td colspan="5">Aucune écriture à proposer (ou ouverture non renseignée).</td></tr>@endforelse</tbody></table></div></div></details>
@endif
@endsection
```

### FILE: public/css/fortitude021g.css | MODE: create
```css
/* 021-G — sobriété, aucun ruban décoratif ni couleur d'angle. */
.g021-head{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;flex-wrap:wrap;margin-bottom:16px}
.g021-head h1{font-size:clamp(22px,2.3vw,30px);margin:2px 0 7px;color:#263441}.g021-head p{margin:3px 0;color:#64717b;font-size:13px}
.g021-eyebrow{font-size:11px!important;font-weight:700;letter-spacing:.08em}.g021-head a{color:#315068;font-size:13px;font-weight:600;text-decoration:none}
.g021-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin:16px 0 18px}
.g021-card,.g021-section{background:#fffefa;border:1px solid #e4dfd8;border-radius:10px;padding:17px;min-width:0;box-shadow:0 2px 8px rgba(30,40,50,.025)}
.g021-card{display:flex;flex-direction:column;gap:10px}.g021-card .g021-top{display:flex;align-items:start;justify-content:space-between;gap:8px}.g021-top span{font-weight:650;color:#253442}.g021-top small{font-size:11px;color:#697682}
.g021-card p{color:#66737d;font-size:12px;line-height:1.5;margin:0}.g021-value{font-size:clamp(18px,2vw,24px);font-variant-numeric:tabular-nums;color:#283844;overflow-wrap:anywhere}.g021-value small{font-size:12px}
.g021-pending{font-size:16px;color:#727c86}.g021-action{display:inline-block;align-self:flex-start;color:#31536b;font-weight:600;font-size:13px;margin-top:auto;text-decoration:none}.g021-action:hover{text-decoration:underline}
.g021-meta{display:flex;flex-wrap:wrap;gap:8px}.g021-meta span{font-size:11px;background:#f0f1f0;color:#53606a;padding:4px 8px;border-radius:5px}
.g021-section{padding:0;margin:12px 0;overflow:hidden}.g021-section>summary{list-style:none;cursor:pointer;padding:16px 18px;display:flex;gap:14px;justify-content:space-between;align-items:center;font-weight:650;color:#263441}
.g021-section>summary::-webkit-details-marker{display:none}.g021-section>summary:after{content:'⌄';font-size:20px;color:#7d8790}.g021-section[open]>summary:after{transform:rotate(180deg)}
.g021-section summary small{font-size:12px;color:#78818a;font-weight:400}.g021-body{padding:0 18px 18px}
.g021-info{background:#f6f5f2;border-radius:7px;padding:13px 15px;color:#596672;font-size:13px;line-height:1.6}.g021-success{background:#edf6ef;padding:11px 15px;color:#2f7047;border-radius:7px}.g021-error{background:#fff3f3;color:#994043;border-radius:7px;padding:12px 15px;font-size:13px}
.g021-table{overflow-x:auto}.g021-table table{width:100%;border-collapse:collapse;min-width:620px;font-size:12px}.g021-table th,.g021-table td{padding:10px 9px;border-bottom:1px solid #eae6e0;text-align:left;vertical-align:top}.g021-table th{font-weight:650;color:#53606a}.g021-table small{display:block;color:#78818a;margin-top:4px}.g021-num{text-align:right!important;white-space:nowrap;font-variant-numeric:tabular-nums}
.g021-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px;margin-top:15px}.g021-form label,.g021-sub label{font-size:12px;display:grid;gap:6px;color:#354551;font-weight:600}
.g021-form input,.g021-form select,.g021-sub select{width:100%;max-width:100%;background:white;border:1px solid #d8dedf;border-radius:7px;padding:10px;font:inherit;color:#243745}
.g021-wide{grid-column:1/-1}.g021-form button,.g021-sub button{background:#253849;color:white;font-weight:600;border:0;border-radius:7px;padding:10px 15px;cursor:pointer}
.g021-textbutton{border:none;background:transparent;font:inherit;color:#6a3b43;text-decoration:underline;cursor:pointer;padding:3px;margin-top:5px}.g021-sub{padding:10px 0;max-width:440px}.g021-sub>summary{cursor:pointer;font-weight:600;color:#31536b}.g021-sub form{margin-top:10px;display:grid;gap:8px}
.g021-solo{max-width:680px}.g021-solo h2{font-size:18px;margin:0}
@media(max-width:1150px){.g021-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:690px){.g021-grid,.g021-form{grid-template-columns:1fr}.g021-section>summary{align-items:flex-start;flex-direction:column}}
```

### FILE: tests/Feature/RapprochementBancaire021GTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\RapprochementBancaire021G;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class RapprochementBancaire021GTest extends TestCase
{
    private int $a;
    private int $b;
    private int $banque;
    private int $caisse;
    private int $autreBanque;
    private User $direction;
    private User $lecteur;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg=config('database.connections.mysql');
        if (config('app.env')!=='testing'||config('database.default')!=='mysql'
            ||($cfg['database']??'')!=='fortitude_test'||($cfg['username']??'')!=='fortitude_test_user'
            ||(string)($cfg['port']??'')!=='3307'||!in_array($cfg['host']??'', ['127.0.0.1','localhost'],true)) {
            throw new LogicException('ARRÊT : tests 021-G autorisés uniquement sur fortitude_test.');
        }
        $identite=DB::selectOne('SELECT DATABASE() as db, CURRENT_USER() as user');
        if (($identite->db??'')!=='fortitude_test'||!str_starts_with((string)($identite->user??''),'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : identité MySQL non conforme.');
        }
        foreach(['societes','comptes','encaissements','decaissements_021f','audit_log',
            'soldes_ouverture_021g','virements_internes_021g','lignes_releve_021g'] as $table) {
            if (!Schema::hasTable($table)) { throw new LogicException('Migration manquante : '.$table); }
        }
        DB::beginTransaction();
        try {
            $ids=array_fill_keys(DB::table('societes')->pluck('id')->map(fn($v)=>(int)$v)->all(),true);
            $libres=[];
            for($i=254;$i>=1 && count($libres)<2;$i--) { if(!isset($ids[$i])) { $libres[]=$i; } }
            if(count($libres)!==2) { throw new LogicException('Deux identifiants de sociétés libres nécessaires sur la base de test.'); }
            [$this->a,$this->b]=$libres;
            foreach($libres as $id) {
                DB::table('societes')->insert(['id'=>$id,'code'=>'G021'.$id,'nom'=>'Fixture 021G '.$id,'actif'=>1]);
            }
            $this->banque=$this->compte($this->a,'Banque A');
            $this->caisse=$this->compte($this->a,'Caisse A');
            $this->autreBanque=$this->compte($this->b,'Banque B');
            $this->direction=$this->utilisateur('dir','aucun');
            $this->lecteur=$this->utilisateur('lect','lecture');
            DB::table('user_societes')->insert(['user_id'=>$this->direction->id,'societe_id'=>$this->a,'role'=>'direction']);
        } catch(\Throwable $e) { DB::rollBack();throw $e; }
    }

    protected function tearDown(): void
    {
        try { while(DB::transactionLevel()>0) { DB::rollBack(); } }
        finally { parent::tearDown(); }
    }

    private function compte(int $societe,string $nom): int
    {
        return (int)DB::table('comptes')->insertGetId(['societe_id'=>$societe,'libelle'=>$nom,'type'=>'banque','actif'=>1]);
    }

    private function utilisateur(string $nom,string $groupe): User
    {
        $id=(int)DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.uniqid('',true).'@fixture.example.test',
            'password_hash'=>password_hash('Test021G!',PASSWORD_BCRYPT),'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $u): void
    {
        $this->actingAs($u)->withSession(['societe_active_id'=>$this->a,'fortitude_mfa_user_id'=>$u->id]);
    }

    private function ouverture(int $compte,string $solde='1000.00'): void
    {
        DB::table('soldes_ouverture_021g')->insert([
            'societe_id'=>$compte===$this->autreBanque?$this->b:$this->a,'compte_id'=>$compte,
            'date_ouverture'=>now()->subDays(3)->toDateString(),'solde'=>$solde,
        ]);
    }

    private function entree(int $compte,string $montant='250.25',string $statut='credite'): int
    {
        return (int)DB::table('encaissements')->insertGetId([
            'societe_id'=>$compte===$this->autreBanque?$this->b:$this->a,'compte_id'=>$compte,
            'date_encaissement'=>now()->subDay()->toDateString(), 'montant'=>$montant,'statut'=>$statut,
        ]);
    }

    private function sortie(int $compte,string $montant='90.15'): int
    {
        return (int)DB::table('decaissements_021f')->insertGetId([
            'societe_id'=>$compte===$this->autreBanque?$this->b:$this->a,
            'compte_id'=>$compte,'reference'=>uniqid('SORTIEG-'),'date_paiement'=>now()->subDay()->toDateString(),
            'beneficiaire'=>'Fixture','libelle'=>'Fixture','categorie'=>'exploitation','montant'=>$montant,
            'mode_paiement'=>'virement','statut'=>'actif',
        ]);
    }

    private function releve(int $compte,string $sens='credit',string $montant='250.25'): int
    {
        return (int)DB::table('lignes_releve_021g')->insertGetId([
            'societe_id'=>$compte===$this->autreBanque?$this->b:$this->a,'compte_id'=>$compte,
            'date_operation'=>now()->toDateString(),'sens'=>$sens,'montant'=>$montant,
            'reference'=>'RELEVE-TEST','libelle'=>'Virement test','statut'=>'actif',
        ]);
    }

    public function test_ouverture_et_affichage_page(): void
    {
        $this->connecter($this->direction);
        $this->get('/tresorerie/comptes')->assertOk()->assertSee('Banque A');
        $this->post('/tresorerie/comptes/'.$this->banque.'/ouverture',[
            'date_ouverture'=>now()->subDays(3)->toDateString(),'solde'=>'1000.00',
        ])->assertRedirect();
        $this->get('/tresorerie/comptes/'.$this->banque)->assertOk()->assertSee('Solde calculé');
        self::assertSame(1,DB::table('audit_log')->where('table_name','soldes_ouverture_021g')->count());
        $this->post('/tresorerie/comptes/'.$this->banque.'/ouverture',[
            'date_ouverture'=>now()->subDays(3)->toDateString(),'solde'=>'2000.00',
        ])->assertSessionHasErrors('compte');
    }

    public function test_solde_decimal_apres_entrees_sorties_et_statuts(): void
    {
        $this->ouverture($this->banque);
        $this->entree($this->banque,'250.25');
        $this->entree($this->banque,'300.00','recu_non_depose');
        $this->sortie($this->banque,'90.15');
        $s=app(RapprochementBancaire021G::class)->solde($this->a,$this->banque);
        self::assertSame('1160.10',$s['calcule']);
        self::assertSame('250.25',$s['entrees']);
        self::assertSame('90.15',$s['sorties']);
    }

    public function test_lignes_releve_ne_sont_pas_recomptees(): void
    {
        $this->ouverture($this->banque);
        $this->entree($this->banque);
        $avant=app(RapprochementBancaire021G::class)->solde($this->a,$this->banque)['calcule'];
        $this->connecter($this->direction);
        $this->post('/tresorerie/comptes/'.$this->banque.'/releves',[
            'date_operation'=>now()->toDateString(),'sens'=>'credit','montant'=>'250.25',
            'reference'=>'RV1','libelle'=>'Paiement client','solde_apres'=>'1250.25',
        ])->assertRedirect();
        self::assertSame($avant,app(RapprochementBancaire021G::class)->solde($this->a,$this->banque)['calcule']);
    }

    public function test_rapprochement_et_dissociation_auditables(): void
    {
        $this->ouverture($this->banque);
        $entree=$this->entree($this->banque);
        $releve=$this->releve($this->banque);
        $this->connecter($this->direction);
        $this->post('/tresorerie/comptes/'.$this->banque.'/lignes/'.$releve.'/rapprocher',[
            'source_type'=>'encaissement','source_id'=>$entree,
        ])->assertRedirect();
        self::assertSame('encaissement',DB::table('lignes_releve_021g')->where('id',$releve)->value('source_type'));
        $this->patch('/tresorerie/comptes/'.$this->banque.'/lignes/'.$releve.'/dissocier')->assertRedirect();
        self::assertNull(DB::table('lignes_releve_021g')->where('id',$releve)->value('source_id'));
        self::assertSame(2,DB::table('audit_log')->where('table_name','lignes_releve_021g')->count());
    }

    public function test_rejet_du_montant_sens_statut_et_autre_societe(): void
    {
        $this->ouverture($this->banque);
        $this->ouverture($this->autreBanque);
        $entree=$this->entree($this->banque,'250.25');
        $externe=$this->entree($this->autreBanque,'250.25');
        $r=$this->releve($this->banque,'debit','250.25');
        $this->connecter($this->direction);
        $url='/tresorerie/comptes/'.$this->banque.'/lignes/'.$r.'/rapprocher';
        $this->post($url,['source_type'=>'encaissement','source_id'=>$entree])->assertSessionHasErrors('source_id');
        $this->post($url,['source_type'=>'encaissement','source_id'=>$externe])->assertSessionHasErrors('source_id');
        $this->get('/tresorerie/comptes/'.$this->autreBanque)->assertNotFound();
        $this->patch('/tresorerie/comptes/'.$this->autreBanque.'/lignes/'.$r.'/dissocier')->assertNotFound();
    }

    public function test_une_ecriture_ne_peut_etre_rapprochee_deux_fois(): void
    {
        $this->ouverture($this->banque); $id=$this->entree($this->banque);
        $r1=$this->releve($this->banque); $r2=$this->releve($this->banque);
        $this->connecter($this->direction);
        $url='/tresorerie/comptes/'.$this->banque.'/lignes/';
        $data=['source_type'=>'encaissement','source_id'=>$id];
        $this->post($url.$r1.'/rapprocher',$data)->assertRedirect();
        $this->post($url.$r2.'/rapprocher',$data)->assertSessionHasErrors('source_id');
        self::assertSame(1,DB::table('lignes_releve_021g')->where('source_id',$id)->count());
    }

    public function test_transfert_interne_ne_change_pas_total_groupe(): void
    {
        $this->ouverture($this->banque,'1000.00'); $this->ouverture($this->caisse,'300.00');
        $this->connecter($this->direction);
        $this->post('/tresorerie/virements',[
            'compte_source_id'=>$this->banque,'compte_destination_id'=>$this->caisse,
            'date_virement'=>now()->toDateString(),'montant'=>'125.20','reference'=>'TR-021G',
        ])->assertRedirect();
        $s=app(RapprochementBancaire021G::class);
        self::assertSame('874.80',$s->solde($this->a,$this->banque)['calcule']);
        self::assertSame('425.20',$s->solde($this->a,$this->caisse)['calcule']);
        $v=(int)DB::table('virements_internes_021g')->where('societe_id',$this->a)->value('id');
        $this->patch('/tresorerie/virements/'.$v.'/annuler')->assertRedirect();
        self::assertSame('1000.00',$s->solde($this->a,$this->banque)['calcule']);
        self::assertSame('300.00',$s->solde($this->a,$this->caisse)['calcule']);
    }

    public function test_lecture_groupe_ne_peut_ni_creer_ni_rapprocher(): void
    {
        $this->ouverture($this->banque);
        $r=$this->releve($this->banque);
        $this->connecter($this->lecteur);
        $this->get('/tresorerie/comptes')->assertOk();
        $this->post('/tresorerie/comptes/'.$this->banque.'/releves',[
            'date_operation'=>now()->toDateString(),'sens'=>'credit','montant'=>'2.00',
            'reference'=>'X','libelle'=>'X',
        ])->assertForbidden();
        $this->post('/tresorerie/comptes/'.$this->banque.'/lignes/'.$r.'/rapprocher',[
            'source_type'=>'encaissement','source_id'=>12,
        ])->assertForbidden();
    }

    public function test_solde_as_of_et_ouverture_ignore_mouvements_anciens(): void
    {
        $this->ouverture($this->banque,'1000.00');
        DB::table('encaissements')->insert([
            'societe_id'=>$this->a,'compte_id'=>$this->banque,'date_encaissement'=>now()->subDays(3)->toDateString(),
            'montant'=>'200.00','statut'=>'credite',
        ]);
        $this->entree($this->banque,'15.00');
        $s=app(RapprochementBancaire021G::class);
        self::assertSame('1000.00',$s->solde($this->a,$this->banque,now()->subDays(2)->toDateString())['calcule']);
        self::assertSame('1015.00',$s->solde($this->a,$this->banque)['calcule']);
    }

    public function test_debit_rapprochement_avec_decaissement(): void
    {
        $this->ouverture($this->banque);$id=$this->sortie($this->banque,'50.30');
        $r=$this->releve($this->banque,'debit','50.30');
        $this->connecter($this->direction);
        $this->post('/tresorerie/comptes/'.$this->banque.'/lignes/'.$r.'/rapprocher',[
            'source_type'=>'decaissement','source_id'=>$id,
        ])->assertRedirect();
        self::assertSame('decaissement',DB::table('lignes_releve_021g')->where('id',$r)->value('source_type'));
    }
}
```

### FILE: phpunit.fortitude021g.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-G — Soldes et rapprochement"><file>tests/Feature/RapprochementBancaire021GTest.php</file></testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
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
```php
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
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a>
            <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a>
        </div>
    </details>
@endcan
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
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','fournisseurs.*')) open @endif>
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
