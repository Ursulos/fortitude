<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\JournalDecaissements021F;
use App\Services\SyntheseTresorerie021F;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Decaissements021FTest extends TestCase
{
    private int $societeA;
    private int $societeB;
    private User $direction;
    private User $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307'
            || ! in_array($cfg['host'] ?? '', ['127.0.0.1','localhost'], true)) {
            throw new LogicException('ARRÊT : tests 021-F sur fortitude_test uniquement.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string)($reel->compte ?? ''),'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : identité SQL de test inattendue.');
        }
        foreach (['societes','user_societes','users','comptes','fournisseurs_factures',
            'encaissements','audit_log','decaissements_021f'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration absente : '.$table);
            }
        }
        DB::beginTransaction();
        try {
            $utilises = array_fill_keys(DB::table('societes')->pluck('id')->map('intval')->all(), true);
            $libres=[];
            for ($i=254;$i>=1 && count($libres)<2;$i--) {
                if (! isset($utilises[$i])) { $libres[]=$i; }
            }
            if (count($libres)<2) { throw new LogicException('Deux identifiants sociétés de test libres requis.'); }
            [$this->societeA,$this->societeB]=$libres;
            foreach ($libres as $id) {
                DB::table('societes')->insert(['id'=>$id,'code'=>'TF021'.$id,'nom'=>'Fixture 021F '.$id,'actif'=>1]);
            }
            $this->direction=$this->nouvelUtilisateur('direction021f','aucun');
            $this->lecture=$this->nouvelUtilisateur('lecture021f','lecture');
            DB::table('user_societes')->insert([
                'user_id'=>$this->direction->id,'societe_id'=>$this->societeA,'role'=>'direction',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();throw $e;
        }
    }

    protected function tearDown(): void
    {
        try { while(DB::transactionLevel()>0) { DB::rollBack(); } }
        finally { parent::tearDown(); }
    }

    private function nouvelUtilisateur(string $nom,string $groupe): User
    {
        $id=(int)DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTests021F!',PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$this->societeA,'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    private function donnees(array $autres=[]): array
    {
        return array_merge([
            'reference'=>'SORTIE-021F-001', 'date_paiement'=>now()->toDateString(),
            'beneficiaire'=>'Prestataire test','libelle'=>'Frais test',
            'categorie'=>'exploitation','montant'=>'150.25',
            'mode_paiement'=>'virement',
        ],$autres);
    }

    private function injecter(int $societe, string $reference, string $montant='30.00'): int
    {
        return (int) DB::table('decaissements_021f')->insertGetId([
            'societe_id'=>$societe,'reference'=>$reference,
            'date_paiement'=>now()->toDateString(),
            'beneficiaire'=>'Test','libelle'=>'Essai','categorie'=>'autre',
            'montant'=>$montant,'mode_paiement'=>'especes','statut'=>'actif',
        ]);
    }

    public function test_presentation_et_synthese_sans_donnees(): void
    {
        $this->connecter($this->direction);
        $this->get('/tresorerie/decaissements')->assertOk()->assertSee('Décaissements');
    }

    public function test_creation_et_audit_sans_modifier_v2(): void
    {
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees())->assertRedirect();
        self::assertSame('150.25',(string)DB::table('decaissements_021f')->where('societe_id',$this->societeA)->value('montant'));
        self::assertSame(1,DB::table('audit_log')->where('table_name','decaissements_021f')->count());
        self::assertSame(0,DB::table('fournisseurs_factures')->where('societe_id',$this->societeA)->count());
    }

    public function test_annulation_auditee_exclue_du_total(): void
    {
        $id=$this->injecter($this->societeA,'ANN-021F','250.00');
        $this->connecter($this->direction);
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertRedirect();
        self::assertSame('annule',DB::table('decaissements_021f')->where('id',$id)->value('statut'));
        self::assertSame(1,DB::table('audit_log')->where('table_name','decaissements_021f')->where('action','update')->count());
        $rapport=app(SyntheseTresorerie021F::class)->lire($this->societeA,now()->toDateString(),now()->toDateString());
        self::assertSame('0.00',JournalDecaissements021F::netIndicatif((string)$rapport['sorties'],'0.00'));
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertSessionHasErrors('statut');
    }

    public function test_autre_societe_ni_visible_ni_annulable(): void
    {
        $id=$this->injecter($this->societeB,'EXTERNE-021F','999.00');
        $this->connecter($this->direction);
        $this->get('/tresorerie/decaissements')->assertDontSee('EXTERNE-021F');
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertNotFound();
        self::assertSame('actif',DB::table('decaissements_021f')->where('id',$id)->value('statut'));
    }

    public function test_lecture_groupe_consulte_mais_ne_modifie_pas(): void
    {
        $this->connecter($this->lecture);
        $this->get('/tresorerie/decaissements')->assertOk();
        $this->post('/tresorerie/decaissements',$this->donnees())->assertForbidden();
    }

    public function test_validation_compte_autre_societe_et_montant(): void
    {
        $compte=(int)DB::table('comptes')->insertGetId([
            'societe_id'=>$this->societeB,'libelle'=>'Banque externe 021F','type'=>'banque','actif'=>1,
        ]);
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees(['compte_id'=>$compte]))
            ->assertSessionHasErrors('compte_id');
        $this->post('/tresorerie/decaissements',$this->donnees(['montant'=>'0']))
            ->assertSessionHasErrors('montant');
        $this->post('/tresorerie/decaissements',$this->donnees(['date_paiement'=>now()->addDay()->toDateString()]))
            ->assertSessionHasErrors('date_paiement');
    }

    public function test_reference_unique_dans_societe_seulement(): void
    {
        $this->injecter($this->societeB,'SORTIE-021F-001');
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees())->assertRedirect();
        $this->post('/tresorerie/decaissements',$this->donnees())->assertSessionHasErrors('reference');
    }

    public function test_credites_seulement_et_sans_double_compte(): void
    {
        DB::table('encaissements')->insert([
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'900.00','statut'=>'credite'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'500.00','statut'=>'recu_non_depose'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'300.00','statut'=>'depose'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'100.00','statut'=>'rejete'],
            ['societe_id'=>$this->societeB,'date_encaissement'=>now()->toDateString(),'montant'=>'5000.00','statut'=>'credite'],
        ]);
        $this->injecter($this->societeA,'SORTIE-A','100.15');
        $this->injecter($this->societeB,'SORTIE-B','9000.00');
        $resultat=app(SyntheseTresorerie021F::class)->lire($this->societeA,now()->toDateString(),now()->toDateString());
        self::assertSame('900.00',number_format((float)$resultat['entrees_creditees'],2,'.',''));
        self::assertSame('800.00',number_format((float)$resultat['encaissements_non_deposes']+$resultat['encaissements_deposes'],2,'.',''));
        self::assertSame('799.85',$resultat['net_indicatif']);
    }

    public function test_somme_decimal_exacte_en_centimes(): void
    {
        self::assertSame('0.30',JournalDecaissements021F::netIndicatif('0.40','0.10'));
        self::assertSame('-0.01',JournalDecaissements021F::netIndicatif('0.00','0.01'));
    }
}
