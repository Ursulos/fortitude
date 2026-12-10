<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DevisCommercial025;
use App\Services\RelancesDevis027;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class RelancesDevis027FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private RelancesDevis027 $rel;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('027');
        if (! Schema::hasTable('relances_devis_027')) {
            throw new \LogicException('Migration manquante dans fortitude_test : relances_devis_027');
        }
        $this->rel = app(RelancesDevis027::class);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Devis envoyé il y a $envoiIl jours, valable encore $validiteDans jours (négatif = expiré). */
    private function envoye(string $objet, int $envoiIl, int $validiteDans, ?int $societe = null, $acteur = null): DevisCommercial025
    {
        $societe ??= $this->a;
        $acteur ??= $this->commercial;
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $this->donnees(['client_id' => $societe === $this->a ? $this->client : $this->client($societe, 'CLB1'), 'objet' => $objet]),
            [$this->ligne('Prestation', 'ponctuel', '1', '10000.00')]);
        $this->svc->envoyer($acteur, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update([
            'date_devis' => now()->subDays($envoiIl + 1)->toDateString(), 'date_envoi' => now()->subDays($envoiIl)->toDateString(),
            'date_validite' => now()->addDays($validiteDans)->toDateString(), 'annee' => (int) now()->subDays($envoiIl + 1)->format('Y')]);
        return $d->fresh();
    }

    /** @return list<int> */
    private function ids(?string $categorie = null): array
    {
        return array_map(static fn ($d) => (int) $d->id, $this->rel->liste($categorie)->get()->all());
    }

    private function relancer(DevisCommercial025 $d, array $sur = []): void
    {
        $this->connecter($this->commercial, $this->a);
        $this->rel->enregistrer($this->commercial, (int) $d->id, $sur + ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Appel au client, à rappeler']);
    }

    // ---------------------------------------------------------------- la règle

    public function test_regle_de_selection_des_devis_a_relancer(): void
    {
        $recent = $this->envoye('Envoyé aujourd’hui', 0, 30);
        $silence = $this->envoye('Sans réponse depuis 5 jours', 5, 30);
        $quatreJours = $this->envoye('Envoyé il y a 4 jours', 4, 30);
        $proche = $this->envoye('Validité dans 7 jours', 2, 7);
        $pasEncore = $this->envoye('Validité dans 8 jours', 2, 8);
        $expire = $this->envoye('Expiré hier', 10, -1);
        $limite = $this->envoye('Expiré depuis 30 jours', 40, -30);
        $ancien = $this->envoye('Expiré depuis 31 jours', 40, -31);
        $this->connecter($this->commercial, $this->a);
        $accepte = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('X', 'ponctuel', '1', '100.00')]);
        $brouillon = $accepte;
        $refuse = $this->envoye('Refusé', 10, 20);
        $this->svc->refuser($this->commercial, (int) $refuse->id, 'Budget insuffisant', false);

        $attendus = [(int) $silence->id, (int) $proche->id, (int) $expire->id, (int) $limite->id];
        $ids = $this->ids();
        sort($ids);
        sort($attendus);
        self::assertSame($attendus, $ids, 'seuls les devis envoyés sans réponse, à échéance proche ou récemment expirés');
        foreach ([$recent, $quatreJours, $pasEncore, $ancien, $brouillon, $refuse] as $absent) {
            self::assertNotContains((int) $absent->id, $ids, $absent->objet);
        }
        $c = RelancesDevis027::comptesParSociete($this->a)[$this->a];
        self::assertSame([4, 1], [$c['a_relancer'], $c['a_cloturer']], 'le devis expiré depuis plus de 30 jours est à clôturer');
        $s = $this->svc->synthese((int) date('Y'));
        self::assertSame([4, 1], [$s['a_relancer'], $s['a_cloturer']]);
    }

    public function test_priorites_categories_et_filtres(): void
    {
        $silence = $this->envoye('Sans réponse', 6, 40);
        $proche = $this->envoye('Validité proche', 2, 3);
        $expire = $this->envoye('Expiré', 12, -4);
        $rappel = $this->envoye('Rappel prévu', 8, 40);
        $this->relancer($rappel, ['date_relance' => now()->subDays(4)->toDateString(), 'prochaine_relance' => now()->toDateString()]);
        self::assertSame([(int) $proche->id, (int) $rappel->id, (int) $expire->id, (int) $silence->id], $this->ids(), 'validité proche, rappel prévu, expiré, sans réponse');
        self::assertSame([(int) $proche->id], $this->ids('echeance'));
        self::assertSame([(int) $rappel->id], $this->ids('rappel'));
        self::assertSame([(int) $expire->id], $this->ids('expire'));
        self::assertSame([(int) $silence->id], $this->ids('sans_reponse'));
        $categories = array_map(static fn ($d) => RelancesDevis027::categorie($d), $this->rel->liste()->get()->all());
        self::assertSame(['echeance', 'rappel', 'expire', 'sans_reponse'], $categories);
    }

    public function test_apres_une_relance_le_devis_reapparait_a_la_date_prevue_ou_trois_jours_plus_tard(): void
    {
        $d = $this->envoye('Devis suivi', 6, 40);
        self::assertContains((int) $d->id, $this->ids());
        $this->relancer($d);
        self::assertNotContains((int) $d->id, $this->ids(), 'relancé aujourd’hui : en pause');
        $relance = fn (array $maj) => DB::table('relances_devis_027')->where('devis_id', $d->id)->update($maj);
        $relance(['date_relance' => now()->subDays(2)->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids(), 'relancé il y a 2 jours : encore en pause');
        $relance(['date_relance' => now()->subDays(3)->toDateString()]);
        self::assertContains((int) $d->id, $this->ids(), 'relancé il y a 3 jours : à relancer à nouveau');

        $relance(['date_relance' => now()->subDays(6)->toDateString(), 'prochaine_relance' => now()->addDays(4)->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids(), 'date de rappel dans 4 jours : masqué même après 6 jours');
        $relance(['prochaine_relance' => now()->addDay()->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids());
        $relance(['prochaine_relance' => now()->toDateString()]);
        self::assertSame([(int) $d->id], $this->ids('rappel'), 'rappel échu aujourd’hui');
    }

    public function test_un_devis_en_echeance_proche_suit_la_meme_pause(): void
    {
        $d = $this->envoye('Échéance proche', 2, 3);
        self::assertContains((int) $d->id, $this->ids());
        $this->relancer($d);
        self::assertNotContains((int) $d->id, $this->ids());
        DB::table('relances_devis_027')->where('devis_id', $d->id)->update(['date_relance' => now()->subDays(3)->toDateString()]);
        self::assertSame([(int) $d->id], $this->ids('echeance'));
    }

    public function test_une_decision_retire_le_devis_de_la_liste_et_lexpire_ancien_passe_a_cloturer(): void
    {
        $a = $this->envoye('À accepter', 6, 40);
        $b = $this->envoye('À refuser', 6, 40);
        $c = $this->envoye('À annuler', 6, 40);
        $this->connecter($this->commercial, $this->a);
        $this->svc->accepter($this->commercial, (int) $a->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        $this->svc->refuser($this->commercial, (int) $b->id, 'Choix d’un concurrent', false);
        $this->svc->annuler($this->commercial, (int) $c->id, 'Demande retirée');
        self::assertSame([], $this->ids());
        $vieux = $this->envoye('Oublié', 60, -45);
        self::assertSame([], $this->ids());
        self::assertSame(1, RelancesDevis027::comptesParSociete($this->a)[$this->a]['a_cloturer']);
        $this->svc->refuser($this->commercial, (int) $vieux->id, 'Sans suite, clôturé', false);
        self::assertSame(0, RelancesDevis027::comptesParSociete($this->a)[$this->a]['a_cloturer'] ?? 0);
    }

    // ---------------------------------------------------------------- enregistrement

    public function test_enregistrement_validations_audit_et_historique(): void
    {
        $d = $this->envoye('Devis relancé', 6, 40);
        $ok = ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Devis renvoyé par e-mail'];
        $enr = fn (array $sur) => fn () => $this->rel->enregistrer($this->commercial, (int) $d->id, $sur + $ok);
        $this->connecter($this->commercial, $this->a);
        $this->refus($enr(['canal' => 'pigeon']), 'canal', 'canal inconnu');
        $this->refus($enr(['note' => 'ok']), 'note', 'note trop courte');
        $this->refus($enr(['note' => str_repeat('x', 501)]), 'note', 'note trop longue');
        $this->refus($enr(['date_relance' => now()->addDay()->toDateString()]), 'date_relance', 'date future');
        $this->refus($enr(['date_relance' => '2026-02-31']), 'date_relance', 'date invalide');
        $this->refus($enr(['date_relance' => now()->subDays(7)->toDateString()]), 'date_relance', 'avant l’envoi');
        $this->refus($enr(['prochaine_relance' => now()->toDateString()]), 'prochaine_relance', 'prochaine = relance');
        $this->refus($enr(['prochaine_relance' => now()->subDay()->toDateString()]), 'prochaine_relance', 'prochaine avant la relance');
        $this->refus($enr(['prochaine_relance' => now()->addDays(366)->toDateString()]), 'prochaine_relance', 'prochaine trop lointaine');
        self::assertSame(0, DB::table('relances_devis_027')->count());

        $this->rel->enregistrer($this->commercial, (int) $d->id, $ok + ['prochaine_relance' => now()->addDays(5)->toDateString()]);
        $this->rel->enregistrer($this->commercial, (int) $d->id, ['date_relance' => now()->toDateString(), 'canal' => 'visite', 'note' => 'Visite sur site, décision attendue']);
        $h = $this->rel->historique((int) $d->id);
        self::assertSame(['visite', 'email'], array_map(static fn ($r) => $r->canal, $h), 'du plus récent au plus ancien');
        self::assertSame([$this->commercial->id ? 'Compte de test 026' : '', 'Compte de test 026'], array_map(static fn ($r) => $r->auteur, $h));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'relances_devis_027')->where('societe_id', $this->a)->count());

        foreach (['brouillon' => fn () => $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('B', 'ponctuel', '1', '100.00')]),
            'accepté' => fn () => $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $this->client]), [$this->ligne('A', 'ponctuel', '1', '100.00')])] as $nom => $fabrique) {
            $autre = $fabrique();
            $this->connecter($this->commercial, $this->a);
            $this->refus(fn () => $this->rel->enregistrer($this->commercial, (int) $autre->id, $ok), 'devis', 'devis '.$nom);
        }
    }

    public function test_droits_et_isolation(): void
    {
        $d = $this->envoye('Devis A', 6, 40);
        $ok = ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Appel au client'];
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->rel->enregistrer($interdit, (int) $d->id, $ok);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        self::assertSame([], $this->ids());
        self::assertSame([], $this->rel->historique((int) $d->id));
        try {
            $this->rel->enregistrer($this->directionB, (int) $d->id, $ok);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(0, DB::table('relances_devis_027')->count());
        $commercialB = $this->membre('commercial', $this->b);
        $this->envoye('Devis B', 6, 40, $this->b, $commercialB);
        self::assertSame([1, 1], [count($this->ids()), RelancesDevis027::comptesParSociete($this->b)[$this->b]['a_relancer']]);
        $tous = RelancesDevis027::comptesParSociete(null);
        self::assertSame([1, 1], [$tous[$this->a]['a_relancer'], $tous[$this->b]['a_relancer']]);
    }

    public function test_le_pipeline_du_groupe_compte_les_relances_quelle_que_soit_lannee_affichee(): void
    {
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'date_devis' => '2097-03-01', 'date_validite' => '2097-12-31']), [$this->ligne('Futur', 'ponctuel', '1', '1000.00')]);
        $this->svc->envoyer($this->commercial, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString()]);
        foreach ([2097, 2096] as $annee) {
            $g = $this->svc->syntheseGroupe($annee);
            self::assertSame(1, $g['total']['a_relancer'], 'liste de travail du moment, indépendante de l’année');
        }
        self::assertSame(1, array_column($this->svc->syntheseGroupe(2097)['lignes'], null, 'id')[$this->a]['a_relancer']);
        self::assertSame(0, array_column($this->svc->syntheseGroupe(2097)['lignes'], null, 'id')[$this->b]['a_relancer']);
    }

    public function test_contraintes_sql_du_journal_de_relances(): void
    {
        $d = $this->envoye('Devis', 6, 40);
        $base = ['societe_id' => $this->a, 'devis_id' => $d->id, 'date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'ok'];
        DB::table('relances_devis_027')->insert($base);
        foreach (['prochaine = relance' => array_merge($base, ['prochaine_relance' => now()->toDateString()]),
            'prochaine avant la relance' => array_merge($base, ['prochaine_relance' => now()->subDay()->toDateString()]),
            'canal hors liste' => array_merge($base, ['canal' => 'pigeon'])] as $cas => $ligne) {
            try {
                DB::table('relances_devis_027')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_des_relances(): void
    {
        $d = $this->envoye('Surveillance du dépôt', 6, 40);
        DB::table('clients')->where('id', $this->client)->update(['email' => 'client@example.invalid']);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk()->assertSee('Devis à relancer')->assertSee($d->numero)
            ->assertSee('Sans réponse')->assertSee('mailto:', false);
        $page = $this->http($this->commercial, $this->a)->get('/commercial/devis/relances?categorie=expire')->assertOk();
        $page->assertDontSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances?categorie=inconnue')->assertSessionHasErrors('categorie');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Enregistrer une relance');
        $this->http($this->commercial, $this->a)->get('/commercial/devis')->assertOk()->assertSee('À relancer')->assertSee(route('commercial.devis.relances'), false);

        $url = '/commercial/devis/'.$d->id.'/relancer';
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'pigeon', 'note' => 'Appel'])->assertSessionHasErrors('canal');
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->addDay()->toDateString(), 'canal' => 'email', 'note' => 'Appel'])->assertSessionHasErrors('date_relance');
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Appel', 'prochaine_relance' => now()->toDateString()])->assertSessionHasErrors('prochaine_relance');
        self::assertSame(0, DB::table('relances_devis_027')->count());
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Client absent, rappeler', 'retour' => 'liste'])
            ->assertRedirect(route('commercial.devis.relances'));
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk()->assertDontSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Client absent, rappeler')->assertSee('Téléphone');

        $this->http($this->comptable, $this->a)->get('/commercial/devis/relances')->assertOk();
        $this->http($this->comptable, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Tentative sans droit'])->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Tentative sans droit'])->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Autre société'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/commercial/devis/relances')->assertOk()->assertDontSee($d->numero);
    }

    public function test_la_page_echappe_le_contenu_et_chiffre_le_courriel(): void
    {
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'objet' => '<script>alert(1)</script> & "guillemets"']), [$this->ligne('P', 'ponctuel', '1', '1000.00')]);
        $this->svc->envoyer($this->commercial, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString(), 'date_devis' => now()->subDays(7)->toDateString()]);
        DB::table('clients')->where('id', $this->client)->update(['email' => 'client@example.invalid']);
        $page = $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk();
        $page->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $page->assertSee('mailto:client@example.invalid?subject=', false)->assertSee('%3Cscript%3E', false);
        $this->http($this->commercial, $this->a)->post('/commercial/devis/'.$d->id.'/relancer', ['date_relance' => now()->toDateString(), 'canal' => 'autre', 'note' => '<b>gras</b> & co'])->assertRedirect();
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('&lt;b&gt;gras&lt;/b&gt;', false)->assertDontSee('<b>gras</b>', false);
    }
}
