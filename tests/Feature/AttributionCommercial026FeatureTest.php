<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DevisCommercial025;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class AttributionCommercial026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private int $c1;
    private int $c2;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->c1 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Un', 'user_id' => $this->commercial->id, 'actif' => 1]);
        $this->c2 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Deux', 'actif' => 1]);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function creer(\App\Models\User $acteur, array $sur = []): DevisCommercial025
    {
        $this->connecter($acteur, $this->a);
        return $this->svc->creer($acteur, $this->donnees(['client_id' => $this->client] + $sur), [$this->ligne('Prestation', 'ponctuel', '1', '1000.00')]);
    }

    public function test_commercial_par_defaut_est_celui_du_compte_connecte(): void
    {
        self::assertSame($this->c1, (int) $this->creer($this->commercial)->commercial_id, 'compte lié à un commercial');
        self::assertSame($this->c2, (int) $this->creer($this->commercial, ['commercial_id' => $this->c2])->commercial_id, 'choix explicite prioritaire');
        self::assertNull($this->creer($this->direction)->commercial_id, 'compte non lié : devis non attribué');
        DB::table('commerciaux')->where('id', $this->c1)->update(['actif' => 0]);
        self::assertNull($this->creer($this->commercial)->commercial_id, 'un commercial inactif n’est jamais attribué par défaut');
    }

    public function test_reattribution_a_tout_statut_avec_audit_et_sans_bruit(): void
    {
        $d = $this->creer($this->direction);
        $audits = fn () => DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $d->id)->where('action', 'update')->count();
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c2);
        self::assertSame([$this->c2, 1], [(int) $d->fresh()->commercial_id, $audits()]);
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c2);
        self::assertSame(1, $audits(), 'même valeur : aucune écriture ni audit');
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, null);
        self::assertNull($d->fresh()->commercial_id);
        self::assertSame(2, $audits());

        $this->svc->envoyer($this->direction, (int) $d->id);
        $this->svc->accepter($this->direction, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c1);
        $d->refresh();
        self::assertSame(['accepte', $this->c1], [$d->statut, (int) $d->commercial_id], 'attribuable même après acceptation, sans toucher au statut');
    }

    public function test_attribution_refusee_pour_un_commercial_inconnu_inactif_ou_dune_autre_societe(): void
    {
        $d = $this->creer($this->direction);
        $cB = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->b, 'nom' => 'Commercial B', 'actif' => 1]);
        $inactif = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Inactif', 'actif' => 0]);
        foreach ([$cB, $inactif, 999999] as $mauvais) {
            $this->refus(fn () => $this->svc->attribuerCommercial($this->direction, (int) $d->id, $mauvais), 'commercial_id', 'commercial '.$mauvais);
        }
        self::assertNull($d->fresh()->commercial_id);
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->attribuerCommercial($interdit, (int) $d->id, $this->c1);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_attribution_par_requetes_http(): void
    {
        $d = $this->creer($this->direction);
        $url = '/commercial/devis/'.$d->id.'/attribuer';
        $this->http($this->comptable, $this->a)->post($url, ['commercial_id' => $this->c1])->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, ['commercial_id' => $this->c1])->assertNotFound();
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => $this->c2])->assertRedirect('/commercial/devis/'.$d->id);
        self::assertSame($this->c2, (int) $d->fresh()->commercial_id);
        $this->http($this->direction, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Commercial Deux')->assertSee('Commercial en charge');
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => ''])->assertRedirect();
        self::assertNull($d->fresh()->commercial_id);
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => 'abc'])->assertSessionHasErrors('commercial_id');
        $this->http($this->direction, $this->a)->get('/commercial/devis/'.$d->id)->assertSee('Non attribué');
    }
}
