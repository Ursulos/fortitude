<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\CreerPieceComptable;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Services\FacturationDevis026;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class TranchesFacturation027FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private FacturationDevis026 $fact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('027');
        $this->fact = app(FacturationDevis026::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function saisie(array $sur = []): array
    {
        static $n = 0;
        return $sur + ['numero' => 'FA-T-'.(++$n).'-'.bin2hex(random_bytes(3)), 'date_facture' => now()->toDateString(), 'delai_jours' => 30];
    }

    /** Ponctuel : 230 000 HT dont 36 000 de TVA ; récurrent : 30 000 par mois. */
    private function devisMixte(): DevisCommercial025
    {
        $client = $this->client($this->a, 'C'.bin2hex(random_bytes(5)), 'Hôtel Soleil');
        return $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
    }

    private function link(int $facture): object
    {
        return DB::table('facturations_devis_026')->where('facture_id', $facture)->first();
    }

    private function somme(array $factures, string $champ): string
    {
        $t = BigDecimal::zero()->toScale(2);
        foreach ($factures as $f) {
            $t = $t->plus(Facture::query()->findOrFail($f->id)->{$champ});
        }
        return (string) $t;
    }

    // ---------------------------------------------------------------- acomptes et solde

    public function test_acompte_de_30_pour_cent_puis_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '30']));
        $f1 = Facture::query()->findOrFail($f1->id);
        self::assertSame(['69000.00', '10800.00'], [$f1->montant_ht, $f1->tva]);
        self::assertSame(['acompte', 1], [$this->link((int) $f1->id)->nature, (int) $this->link((int) $f1->id)->rang]);
        self::assertStringStartsWith('Acompte — devis '.$d->numero, (string) $f1->type_service);
        $sit = $this->fact->situation((int) $d->id);
        self::assertSame(['69000.00', '161000.00', 1], [$sit['facture_ht'], $sit['reste_ht'], $sit['nb']]);
        self::assertSame([1, 1, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(),
            $this->fact->requete('solde')->count(), $this->fact->requete('facture')->count()]);
        $s = $this->svc->synthese((int) date('Y'));
        self::assertSame([1, '161000.00'], [$s['a_facturer'], $s['a_facturer_ht']], 'l’indicateur ne compte que le reste à facturer');

        $f2 = Facture::query()->findOrFail($this->fact->facturer($this->comptable, (int) $d->id, $this->saisie())->id);
        self::assertSame(['161000.00', '25200.00'], [$f2->montant_ht, $f2->tva]);
        self::assertSame(['solde', 2], [$this->link((int) $f2->id)->nature, (int) $this->link((int) $f2->id)->rang]);
        self::assertStringStartsWith('Solde — devis '.$d->numero, (string) $f2->type_service);
        self::assertSame(['230000.00', '36000.00'], [$this->somme([$f1, $f2], 'montant_ht'), $this->somme([$f1, $f2], 'tva')], 'les factures égalent exactement le devis');
        self::assertSame([0, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(), $this->fact->requete('solde')->count()]);
        self::assertSame([0, '0.00'], [$this->svc->synthese((int) date('Y'))['a_facturer'], $this->svc->synthese((int) date('Y'))['a_facturer_ht']]);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'devis entièrement facturé');
        self::assertSame(2, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        self::assertSame((int) $f2->id, (int) $this->fact->factureDe((int) $d->id)->id, 'la « dernière facture » est le solde');
    }

    public function test_tranches_intermediaires_avec_tva_repartie_sur_le_cumul(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '50000.00']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '20']));
        $f3 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $lignes = array_map(fn ($f) => Facture::query()->findOrFail($f->id), [$f1, $f2, $f3]);
        self::assertSame(['50000.00', '46000.00', '134000.00'], array_map(static fn ($f) => $f->montant_ht, $lignes));
        self::assertSame(['7826.09', '7200.00', '20973.91'], array_map(static fn ($f) => $f->tva, $lignes), 'TVA arrondie sur le cumul, solde = reste exact');
        self::assertSame(['acompte', 'intermediaire', 'solde'], array_map(fn ($f) => $this->link((int) $f->id)->nature, $lignes));
        self::assertSame(['230000.00', '36000.00'], [$this->somme($lignes, 'montant_ht'), $this->somme($lignes, 'tva')]);
        self::assertStringContainsString('Reste à facturer après : 134000.00 HT', (string) $lignes[1]->observations);
        self::assertStringContainsString('Déjà facturé avant : 50000.00 HT', (string) $lignes[1]->observations);
        self::assertStringContainsString('Installation', (string) $lignes[0]->observations);
    }

    public function test_un_pourcentage_qui_epuise_le_reste_devient_le_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '30']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '70']));
        self::assertSame(['solde', '161000.00'], [$this->link((int) $f2->id)->nature, Facture::query()->findOrFail($f2->id)->montant_ht]);
        self::assertSame(1, $this->fact->requete('solde')->count());
    }

    public function test_validations_des_tranches(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f = fn (array $sur) => fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie($sur));
        foreach (['0', '100', '101', 'abc', '12.345', ''] as $mauvais) {
            $this->refus($f(['mode' => 'pourcentage', 'pourcentage' => $mauvais]), 'pourcentage', 'pourcentage « '.$mauvais.' »');
        }
        foreach (['0', '-5', 'abc', '10.005', '', '230000.01'] as $mauvais) {
            $this->refus($f(['mode' => 'montant', 'montant' => $mauvais]), 'montant', 'montant « '.$mauvais.' »');
        }
        $this->refus($f(['mode' => 'inconnu']), 'mode', 'mode inconnu');
        self::assertSame(0, Facture::query()->count(), 'aucune facture après les refus');

        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '69000.00']));
        $this->refus($f(['mode' => 'montant', 'montant' => '161000.01']), 'montant', 'au-delà du reste');
        $this->refus($f(['mode' => 'pourcentage', 'pourcentage' => '80']), 'pourcentage', '80 % du total dépasse le reste');
        self::assertSame(1, Facture::query()->count());
    }

    public function test_douze_tranches_au_maximum(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        for ($i = 1; $i <= 12; $i++) {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1.00']));
        }
        self::assertSame(12, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'treizième tranche');
        self::assertSame(12, Facture::query()->count());
    }

    public function test_une_tranche_ne_precede_ni_lacceptation_ni_la_tranche_precedente(): void
    {
        $d = $this->devisMixte();
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString(), 'date_decision' => now()->subDays(5)->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(6)->toDateString(), 'mode' => 'montant', 'montant' => '10.00'])), 'date_facture', 'avant l’acceptation');
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(2)->toDateString(), 'mode' => 'montant', 'montant' => '10.00']));
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(3)->toDateString(), 'mode' => 'montant', 'montant' => '10.00'])), 'date_facture', 'avant la tranche précédente');
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(2)->toDateString(), 'mode' => 'montant', 'montant' => '10.00']));
        self::assertSame(2, Facture::query()->count());
    }

    public function test_un_lien_de_la_livraison_026_vaut_facture_complete_et_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $facture = app(CreerPieceComptable::class)->facture(['numero' => 'FA-LEGACY', 'date_facture' => now()->toDateString(), 'client_id' => (int) $d->client_id,
            'type_service' => 'Devis '.$d->numero, 'montant_ht' => '230000.00', 'tva' => '36000.00', 'delai_jours' => 30, 'origine' => 'facture']);
        DB::table('facturations_devis_026')->insert(['societe_id' => $this->a, 'devis_id' => $d->id, 'facture_id' => $facture->id, 'montant_ht' => '230000.00', 'montant_tva' => '36000.00']);
        $lien = DB::table('facturations_devis_026')->where('devis_id', $d->id)->first();
        self::assertSame(['solde', 1], [$lien->nature, (int) $lien->rang], 'valeurs par défaut de la migration 027');
        self::assertSame([0, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(), $this->fact->requete('solde')->count()]);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'déjà entièrement facturé');
        self::assertSame('0.00', $this->fact->situation((int) $d->id)['reste_ht']);
    }

    public function test_contrat_et_tranches_se_partagent_le_devis_sans_chevauchement(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->commercial, $this->a);
        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $factures = [
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '40'])),
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()),
        ];
        self::assertSame('30000.00', ContratClient::query()->findOrFail($contrat->id)->montant_ht_previsionnel);
        self::assertSame($d->fresh()->total_ht, (string) BigDecimal::of($this->somme($factures, 'montant_ht'))->plus('30000.00')->toScale(2),
            'tranches (ponctuel) + une période mensuelle (récurrent) = total HT du devis');
    }

    public function test_contraintes_sql_des_tranches(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1000.00']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1000.00']));
        $f3 = app(CreerPieceComptable::class)->facture(['numero' => 'FA-X3', 'date_facture' => now()->toDateString(), 'client_id' => (int) $d->client_id,
            'type_service' => 'x', 'montant_ht' => '10.00', 'tva' => '2.00', 'delai_jours' => 30, 'origine' => 'facture']);
        $base = ['societe_id' => $this->a, 'devis_id' => $d->id, 'facture_id' => $f3->id, 'montant_ht' => '10.00', 'montant_tva' => '2.00', 'nature' => 'intermediaire'];
        foreach (['rang déjà pris pour ce devis' => array_merge($base, ['rang' => 2]), 'rang nul' => array_merge($base, ['rang' => 0])] as $cas => $ligne) {
            try {
                DB::table('facturations_devis_026')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        DB::table('facturations_devis_026')->insert(array_merge($base, ['rang' => 3]));
        self::assertSame(3, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        self::assertSame([(int) $f1->id, (int) $f2->id], DB::table('facturations_devis_026')->where('devis_id', $d->id)->whereIn('rang', [1, 2])->orderBy('rang')->pluck('facture_id')->map(fn ($v) => (int) $v)->all());
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_acompte_puis_solde(): void
    {
        $d = $this->devisMixte();
        $base = '/facturation/devis/'.$d->id;
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertOk()->assertSee('Que facturer')->assertSee('Déjà facturé')->assertSee('230');
        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-0', 'date_facture' => now()->toDateString(), 'mode' => 'pourcentage'])->assertSessionHasErrors('pourcentage');
        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-0', 'date_facture' => now()->toDateString(), 'mode' => 'montant', 'montant' => '999999999'])->assertSessionHasErrors('montant');
        self::assertSame(0, Facture::query()->count());

        $rep = $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-1', 'date_facture' => now()->toDateString(), 'mode' => 'pourcentage', 'pourcentage' => '30']);
        $f1 = Facture::query()->where('numero', 'FA-H-1')->firstOrFail();
        $rep->assertRedirect('/factures/'.$f1->id);
        self::assertSame(['69000.00', '10800.00'], [$f1->montant_ht, $f1->tva]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()
            ->assertSee('Acompte')->assertSee('facture FA-H-1')->assertSee('Reste à facturer')->assertSee('Facturer la suite');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=partiel')->assertOk()->assertSee($d->numero);
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=solde')->assertOk()->assertDontSee($d->numero);
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertOk()->assertSee('FA-H-1');

        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-2', 'date_facture' => now()->toDateString(), 'mode' => 'solde'])->assertRedirect();
        $f2 = Facture::query()->where('numero', 'FA-H-2')->firstOrFail();
        self::assertSame(['161000.00', '25200.00'], [$f2->montant_ht, $f2->tva]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Entièrement facturé')->assertSee('Solde')->assertDontSee('Facturer la suite');
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertRedirect('/facturation/devis');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=solde')->assertOk()->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->post($base, ['numero' => 'FA-H-3', 'date_facture' => now()->toDateString()])->assertForbidden();
    }
}
