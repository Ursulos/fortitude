<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\TicketService;
use App\Services\SlaOperations029;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class SlaOperations029FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private SlaOperations029 $sla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('029');
        $this->sla = app(SlaOperations029::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Ticket créé il y a $minutes minutes (priorité donnée), sans intervention. */
    private function ticket(string $priorite, int $minutes, ?int $societe = null, string $type = 'panne'): int
    {
        $societe ??= $this->a;
        $acteur = $societe === $this->a ? $this->direction : $this->directionB;
        $client = $societe === $this->a ? $this->client : $this->nouveauClient($this->b);
        $this->connecter($acteur, $societe);
        $t = app(SuiviOperations::class)->creerTicket(['client_id' => $client, 'site_client_id' => null, 'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => $type,
            'priorite' => $priorite, 'objet' => 'Ticket de test', 'description' => 'Test', 'date_demande' => now()->toDateString()]);
        DB::table('tickets_services')->where('id', $t->id)->update(['created_at' => now()->subMinutes($minutes)->format('Y-m-d H:i:s')]);
        return (int) $t->id;
    }

    /** Ajoute une intervention créée $minutesApresCreation minutes après la création du ticket. */
    private function intervention(int $ticketId, int $minutesApresCreation, string $statut = 'planifiee'): int
    {
        static $heure = 0;
        $ticket = DB::table('tickets_services')->where('id', $ticketId)->first();
        $this->connecter($this->direction, (int) $ticket->societe_id);
        $i = app(SuiviOperations::class)->planifierIntervention(TicketService::query()->findOrFail($ticketId), ['technicien_id' => null, 'date_prevue' => now()->addDays(20)->setTime(8 + (++$heure % 9), 0)->format('Y-m-d H:i:s')]);
        DB::table('interventions_services')->where('id', $i->id)->update(['statut' => $statut, 'created_at' => CarbonImmutable::parse((string) $ticket->created_at)->addMinutes($minutesApresCreation)->format('Y-m-d H:i:s')]);
        return (int) $i->id;
    }

    private function etat(int $ticketId): array
    {
        $this->connecter($this->direction, $this->a);
        return $this->sla->etatTicket($ticketId, CarbonImmutable::now());
    }

    // ---------------------------------------------------------------- cibles et configuration

    public function test_cibles_par_defaut_puis_personnalisees_par_societe(): void
    {
        self::assertSame(['normale' => [24, 120, false], 'haute' => [8, 48, false], 'urgente' => [2, 24, false]],
            array_map(static fn ($c) => [$c['prise_en_charge'], $c['resolution'], $c['personnalise']], $this->sla->cibles($this->a)));
        $this->connecter($this->direction, $this->a);
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 48, 'resolution' => 240], 'haute' => ['prise_en_charge' => 4, 'resolution' => 24], 'urgente' => ['prise_en_charge' => 1, 'resolution' => 8]]);
        self::assertSame(['normale' => [48, 240, true], 'haute' => [4, 24, true], 'urgente' => [1, 8, true]],
            array_map(static fn ($c) => [$c['prise_en_charge'], $c['resolution'], $c['personnalise']], $this->sla->cibles($this->a)));
        self::assertFalse($this->sla->cibles($this->b)['urgente']['personnalise'], 'la société B garde les valeurs par défaut');
        $audit = DB::table('audit_log')->where('table_name', 'sla_operations_029')->where('societe_id', $this->a)->first();
        self::assertSame(24, json_decode((string) $audit->avant, true)['haute']['resolution'] / 2, 'avant : 48 h par défaut');
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]]);
        self::assertSame(3, DB::table('sla_operations_029')->where('societe_id', $this->a)->count(), 'mise à jour sur place, pas de doublon');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'sla_operations_029')->count());
    }

    public function test_configuration_refusee_pour_des_valeurs_incoherentes(): void
    {
        $ok = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];
        $this->connecter($this->direction, $this->a);
        $cas = [
            'prise en charge nulle' => [['haute' => ['prise_en_charge' => 0, 'resolution' => 48]], 'haute.prise_en_charge'],
            'prise en charge > 720' => [['haute' => ['prise_en_charge' => 721, 'resolution' => 800]], 'haute.prise_en_charge'],
            'résolution > 8760' => [['normale' => ['prise_en_charge' => 24, 'resolution' => 8761]], 'normale.resolution'],
            'résolution < prise en charge' => [['urgente' => ['prise_en_charge' => 10, 'resolution' => 5]], 'urgente.resolution'],
            'décimal' => [['urgente' => ['prise_en_charge' => 1.5, 'resolution' => 24]], 'urgente.prise_en_charge'],
            'texte' => [['normale' => ['prise_en_charge' => 'vite', 'resolution' => 24]], 'normale.prise_en_charge'],
        ];
        foreach ($cas as $nom => [$sur, $cle]) {
            $this->refus(fn () => $this->sla->enregistrer($this->direction, array_merge($ok, $sur)), $cle, $nom);
        }
        $manquante = $ok;
        unset($manquante['haute']);
        $this->refus(fn () => $this->sla->enregistrer($this->direction, $manquante), 'haute.prise_en_charge', 'priorité manquante');
        self::assertSame(0, DB::table('sla_operations_029')->count(), 'aucune écriture partielle');
    }

    public function test_seule_la_direction_configure(): void
    {
        $ok = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            self::assertFalse(SlaOperations029::peutConfigurer($interdit));
            try {
                $this->sla->enregistrer($interdit, $ok);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->direction, $this->a);
        self::assertTrue(SlaOperations029::peutConfigurer($this->direction));
        $this->connecter($this->admin, $this->a);
        self::assertTrue(SlaOperations029::peutConfigurer($this->admin));
        self::assertFalse(SlaOperations029::peutConfigurer(null));
        $this->connecter($this->directionB, $this->b);
        self::assertTrue(SlaOperations029::peutConfigurer($this->directionB), 'direction de B pour B');
        $this->connecter($this->directionB, $this->a === $this->b ? $this->a : $this->b);
        $this->sla->enregistrer($this->directionB, ['normale' => ['prise_en_charge' => 5, 'resolution' => 6], 'haute' => ['prise_en_charge' => 3, 'resolution' => 4], 'urgente' => ['prise_en_charge' => 1, 'resolution' => 2]]);
        self::assertSame(0, DB::table('sla_operations_029')->where('societe_id', $this->a)->count(), 'jamais d’écriture dans une autre société');
    }

    // ---------------------------------------------------------------- date de résolution

    public function test_date_de_resolution_posee_une_fois_et_effacee_a_la_reouverture(): void
    {
        $id = $this->ticket('normale', 60);
        $t = fn () => TicketService::query()->findOrFail($id);
        $statut = function (string $s) use ($t): TicketService {
            $x = $t();
            $x->forceFill(['statut' => $s])->save();
            return $t();
        };
        self::assertNull($statut('en_cours')->resolu_le);
        $r = $statut('resolu');
        self::assertNotNull($r->resolu_le);
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => '2026-01-02 10:00:00']);
        self::assertSame('2026-01-02 10:00:00', (string) $statut('ferme')->resolu_le, 'la fermeture ne réécrit pas la date de première résolution');
        self::assertNull($statut('en_cours')->resolu_le, 'réouverture : date effacée');
        $re = $statut('resolu');
        self::assertNotSame('2026-01-02 10:00:00', (string) $re->resolu_le);
        $t()->forceFill(['objet' => 'Objet modifié'])->save();
        self::assertNotNull($t()->resolu_le, 'une modification sans changement de statut n’efface rien');
    }

    // ---------------------------------------------------------------- état d'un ticket

    public function test_ticket_ouvert_sans_intervention(): void
    {
        $e = $this->etat($this->ticket('urgente', 60));
        self::assertSame(['ok', 'ok', 'ok', false, 2, 24], [$e['prise_en_charge']['etat'], $e['resolution']['etat'], $e['pire'], $e['clos'], $e['prise_en_charge']['cible_h'], $e['resolution']['cible_h']]);
        self::assertEqualsWithDelta(1.0, $e['prise_en_charge']['ecoule_h'], 0.1);
        self::assertSame('a_risque', $this->etat($this->ticket('urgente', 100))['prise_en_charge']['etat'], '1,7 h sur 2 h');
        $retard = $this->etat($this->ticket('urgente', 200));
        self::assertSame(['en_retard', 'ok', 'en_retard'], [$retard['prise_en_charge']['etat'], $retard['resolution']['etat'], $retard['pire']]);
        $normale = $this->etat($this->ticket('normale', 100 * 60));
        self::assertSame(['en_retard', 'a_risque', 'en_retard'], [$normale['prise_en_charge']['etat'], $normale['resolution']['etat'], $normale['pire']], '100 h : prise en charge très en retard, résolution à 83 % de 120 h');
        self::assertSame('en_retard', $this->etat($this->ticket('haute', 50 * 60))['resolution']['etat'], '50 h > 48 h');
        $limite = $this->etat($this->ticket('urgente', 60))['prise_en_charge']['limite'];
        self::assertSame(CarbonImmutable::now()->subMinutes(60)->addHours(2)->format('Y-m-d H:i'), substr($limite, 0, 16));
    }

    public function test_priorite_inconnue_retombe_sur_la_normale_et_cibles_personnalisees_sappliquent(): void
    {
        $id = $this->ticket('normale', 30 * 60);
        $this->connecter($this->direction, $this->a);
        self::assertSame('en_retard', $this->etat($id)['prise_en_charge']['etat'], '30 h > 24 h');
        $this->sla->enregistrer($this->direction, ['normale' => ['prise_en_charge' => 72, 'resolution' => 240], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]]);
        self::assertSame(['ok', 72], [$this->etat($id)['prise_en_charge']['etat'], $this->etat($id)['prise_en_charge']['cible_h']]);
    }

    public function test_prise_en_charge_mesuree_sur_la_premiere_intervention_non_annulee(): void
    {
        $dans = $this->ticket('urgente', 300);
        $this->intervention($dans, 60);
        $e = $this->etat($dans);
        self::assertSame(['respecte', 1.0], [$e['prise_en_charge']['etat'], $e['prise_en_charge']['ecoule_h']]);
        $hors = $this->ticket('urgente', 600);
        $this->intervention($hors, 180);
        self::assertSame(['depasse', 3.0], [$this->etat($hors)['prise_en_charge']['etat'], $this->etat($hors)['prise_en_charge']['ecoule_h']]);
        $this->intervention($hors, 30); // une intervention plus précoce change la première prise en charge
        self::assertSame(['respecte', 0.5], [$this->etat($hors)['prise_en_charge']['etat'], $this->etat($hors)['prise_en_charge']['ecoule_h']]);
        $annulee = $this->ticket('urgente', 600);
        $this->intervention($annulee, 30, 'annulee');
        self::assertSame('en_retard', $this->etat($annulee)['prise_en_charge']['etat'], 'une intervention annulée ne vaut pas prise en charge');
        $terminee = $this->ticket('urgente', 600);
        $this->intervention($terminee, 90, 'terminee');
        self::assertSame('respecte', $this->etat($terminee)['prise_en_charge']['etat']);
    }

    public function test_ticket_resolu_ou_ferme(): void
    {
        $id = $this->ticket('urgente', 30 * 60);
        $this->connecter($this->direction, $this->a);
        $ticket = TicketService::query()->findOrFail($id);
        $ticket->forceFill(['statut' => 'resolu'])->save();
        $cree = (string) DB::table('tickets_services')->where('id', $id)->value('created_at');
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => CarbonImmutable::parse($cree)->addHours(20)->format('Y-m-d H:i:s')]);
        $e = $this->etat($id);
        self::assertSame([true, 'respecte', 20.0, 'sans_objet', null], [$e['clos'], $e['resolution']['etat'], $e['resolution']['ecoule_h'], $e['prise_en_charge']['etat'], $e['prise_en_charge']['ecoule_h']]);
        DB::table('tickets_services')->where('id', $id)->update(['resolu_le' => CarbonImmutable::parse($cree)->addHours(26)->format('Y-m-d H:i:s')]);
        self::assertSame(['depasse', 26.0, 'ok'], [$this->etat($id)['resolution']['etat'], $this->etat($id)['resolution']['ecoule_h'], $this->etat($id)['pire']], 'un ticket clos n’est plus « en retard »');
        $ticket = TicketService::query()->findOrFail($id);
        $ticket->forceFill(['statut' => 'ferme'])->save();
        self::assertSame(['ferme', 26.0], [$ticket->fresh()->statut, $this->etat($id)['resolution']['ecoule_h']], 'fermé : même date de résolution, même état');
        self::assertNull($this->sla->etatTicket(999999999), 'ticket inconnu');
    }

    public function test_tickets_ouverts_tries_et_isoles(): void
    {
        $ok = $this->ticket('normale', 60);
        $risque = $this->ticket('haute', 7 * 60);
        $retard = $this->ticket('urgente', 5 * 60);
        $clos = $this->ticket('urgente', 9 * 60);
        $this->connecter($this->direction, $this->a);
        TicketService::query()->findOrFail($clos)->forceFill(['statut' => 'resolu'])->save();
        $this->ticket('urgente', 10 * 60, $this->b);
        $this->connecter($this->direction, $this->a);
        $liste = $this->sla->ouverts(CarbonImmutable::now());
        self::assertSame([$retard, $risque, $ok], array_column($liste, 'ticket_id'), 'en retard, puis à risque, puis dans les délais ; ni résolu ni autre société');
        self::assertSame(['en_retard', 'a_risque', 'ok'], array_column($liste, 'pire'));
        self::assertCount(1, $this->sla->ouverts(CarbonImmutable::now(), 1), 'limite appliquée');
        $this->connecter($this->directionB, $this->b);
        self::assertCount(1, $this->sla->ouverts(CarbonImmutable::now()));
    }

    // ---------------------------------------------------------------- HTTP

    public function test_fiche_ticket_et_page_des_delais(): void
    {
        $id = $this->ticket('urgente', 5 * 60);
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$id)->assertOk()->assertSee('Délais d’intervention')
            ->assertSee('Prise en charge : En retard', false)->assertSee('Résolution : Dans les délais', false);
        $this->http($this->comptable, $this->a)->get('/operations/sla')->assertOk()->assertSee('Délais d’intervention (SLA)')->assertSee('Par défaut (2 h / 24 h)')
            ->assertSee('Seule la direction de la société modifie ces délais.')->assertDontSee('name="sla[urgente][resolution]"', false);
        $this->http($this->direction, $this->a)->get('/operations/sla')->assertOk()->assertSee('name="sla[urgente][resolution]"', false);
        $corps = ['sla' => ['normale' => ['prise_en_charge' => 48, 'resolution' => 240], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48], 'urgente' => ['prise_en_charge' => 8, 'resolution' => 30]]];
        $this->http($this->direction, $this->a)->put('/operations/sla', ['sla' => ['urgente' => ['prise_en_charge' => 50, 'resolution' => 30]] + $corps['sla']])->assertSessionHasErrors();
        $this->http($this->direction, $this->a)->put('/operations/sla', ['sla' => ['normale' => ['prise_en_charge' => 'x', 'resolution' => 5]] + $corps['sla']])->assertSessionHasErrors('sla.normale.prise_en_charge');
        self::assertSame(0, DB::table('sla_operations_029')->count());
        $this->http($this->direction, $this->a)->put('/operations/sla', $corps)->assertRedirect('/operations/sla')->assertSessionHas('succes');
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$id)->assertOk()->assertSee('Prise en charge : Dans les délais', false);
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->http($interdit, $this->a)->put('/operations/sla', $corps)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/sla')->assertOk()->assertSee('Par défaut (2 h / 24 h)');
        $this->http($this->directionB, $this->b)->get('/operations/tickets/'.$id)->assertNotFound();
    }
}
