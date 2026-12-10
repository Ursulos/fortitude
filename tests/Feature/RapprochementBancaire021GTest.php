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
