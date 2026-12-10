<?php
declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\DevisCommercial025;
use App\Models\User;
use App\Services\DevisCommerciaux025;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Fixtures communes des suites 026 : trois sociétés temporaires, comptes par rôle, devis acceptés. */
trait FixturesCommercial026
{
    private int $a;
    private int $b;
    private int $p;
    private User $admin;
    private User $direction;
    private User $commercial;
    private User $comptable;
    private User $lecteurGroupe;
    private User $directionB;
    private DevisCommerciaux025 $svc;

    protected function preparerBase(string $suite): void
    {
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite '.$suite.' exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'prospects', 'opportunites', 'clients', 'contrats_clients', 'factures',
            'devis_commerciaux_025', 'lignes_devis_commerciaux_025', 'facturations_devis_026', 'commerciaux', 'proformas', 'devis', 'agences'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T026'.$i, 'nom' => 'Société de test 026 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour '.$suite.'.');
        }
        [$this->a, $this->b, $this->p] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->direction = $this->membre('direction', $this->a);
        $this->commercial = $this->membre('commercial', $this->a);
        $this->comptable = $this->membre('comptable', $this->a);
        $this->directionB = $this->membre('direction', $this->b);
        $this->svc = app(DevisCommerciaux025::class);
    }

    protected function terminerBase(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
    }

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 026', 'email' => 'test026'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest026!', PASSWORD_BCRYPT, ['cost' => 4]),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function membre(string $role, int $societe, ?int $appartenance = null): User
    {
        $u = $this->utilisateur('aucun', $appartenance);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function connecter(User $u, int $societe): void
    {
        $this->actingAs($u);
        session()->put('societe_active_id', $societe);
    }

    private function http(User $u, int $societe): static
    {
        return $this->actingAs($u)->withSession(['societe_active_id' => $societe, 'fortitude_mfa_user_id' => $u->id]);
    }

    private function client(int $societe, string $code = 'CLI1', string $nom = 'Client de test', ?int $agence = null): int
    {
        return (int) DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => $code, 'nom' => $nom, 'agence_id' => $agence]);
    }

    private function prospect(int $societe, string $nom = 'Prospect de test', ?int $clientId = null): int
    {
        return (int) DB::table('prospects')->insertGetId(['societe_id' => $societe, 'nom' => $nom,
            'telephone' => '0340000000', 'email' => 'p@example.invalid', 'client_id' => $clientId]);
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['objet' => 'Installation et télésurveillance', 'prospect_id' => null, 'client_id' => null,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(30)->toDateString(),
            'conditions' => 'Paiement à 30 jours.'];
    }

    private function ligne(string $designation, string $frequence, string $qte, string $prix, string $remise = '0', string $tva = '0.2000'): array
    {
        return ['designation' => $designation, 'frequence' => $frequence, 'quantite' => $qte,
            'prix_unitaire_ht' => $prix, 'remise_pourcent' => $remise, 'tva_taux' => $tva];
    }

    /** Ponctuel : 180 000 + 50 000 HT (TVA 36 000 + 0) ; récurrent : 30 000 par mois. */
    private function lignesMixtes(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '2', '100000.00', '10'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'),
            $this->ligne('Câblage', 'ponctuel', '1', '50000.00', '0', '0')];
    }

    /** Devis créé par l'acteur, envoyé puis accepté aujourd'hui. */
    private function devisAccepte(User $acteur, int $societe, array $donnees, array $lignes): DevisCommercial025
    {
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $donnees, $lignes);
        $this->svc->envoyer($acteur, (int) $d->id);
        $this->svc->accepter($acteur, (int) $d->id, ['date_decision' => now()->toDateString(),
            'signataire_client' => 'M. Rakoto', 'reference_bon_commande' => 'BC-26']);
        return DevisCommercial025::query()->findOrFail($d->id);
    }

    private function refus(callable $action, string $cle, string $contexte = ''): void
    {
        try {
            $action();
            self::fail('Refus attendu : '.$contexte);
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cle, $e->errors(), $contexte.' — erreurs : '.json_encode(array_keys($e->errors())));
        }
    }
}
