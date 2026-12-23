<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Données de démonstration et de test : un compte par rôle, des comptes demandeurs (coursier, responsable d'agence), des comptes
 * d'accès groupe, des agences, des clients (avec sites, contacts et contrats) pour chaque société, et quelques exemples pour essayer
 * les modules (abonnés de télésurveillance, agents et véhicule de Sentinel, mandat d'intervention). Idempotent. À ne JAMAIS utiliser
 * en production : tous les comptes partagent le même mot de passe connu.
 */
final class DonneesTest038
{
    public const MOT_DE_PASSE = 'FortitudeTest#2026';
    public const MOT_DE_PASSE_VERBAL = 'Mot-De-Passe-Test-01';

    /** @var array<string, string> rôle => libellé */
    public const ROLES = ['direction' => 'Direction', 'comptable' => 'Comptable', 'recouvrement' => 'Recouvrement', 'commercial' => 'Commercial', 'stock' => 'Stock',
        'lecteur' => 'Lecteur', 'juridique' => 'Juridique et RH', 'intervenant' => 'Intervenant'];

    /** @var list<array{0:string,1:string,2:string,3:string}> nom, adresse, ville, téléphone */
    public const CLIENTS = [
        ['Hôtel Le Palmier', 'Lot IVG 12, Analakely', 'Antananarivo', '+261 20 22 100 01'],
        ['Pharmacie Centrale', '15 avenue de l’Indépendance', 'Antananarivo', '+261 20 22 100 02'],
        ['Banque Océan Indien', '3 rue Rainandriamampandry', 'Toamasina', '+261 20 53 100 03'],
        ['École Les Cèdres', 'Lot II M 45, Ivandry', 'Antananarivo', '+261 20 22 100 04'],
        ['Supermarché Mada Plus', 'Route des Hydrocarbures', 'Antananarivo', '+261 20 22 100 05'],
        ['Clinique Saint-Michel', '8 rue Dr Raseta', 'Mahajanga', '+261 20 62 100 06'],
    ];

    private const OBJETS = ['NEXORA' => 'Apport d’affaires et suivi commercial', 'ARGOS' => 'Vidéosurveillance 24/7', 'AEGIS24' => 'Télésurveillance et gestion des alarmes',
        'SENTINEL' => 'Gardiennage et intervention', 'ASTERIA' => 'Gestion RH et administrative', 'AURION' => 'Facturation et recouvrement'];

    /** @return array{societes: int, comptes: list<array{email:string,nom:string,profil:string}>, clients: int, exemples: bool} */
    public function installer(bool $exemples = true): array
    {
        return DB::transaction(function () use ($exemples): array {
            app(InstallationGroupe032::class)->installer(true);
            $societes = DB::table('societes')->whereIn('code', array_keys(CatalogueGroupe032::SOCIETES))->pluck('id', 'code')->map(fn ($i) => (int) $i)->all();
            $agences = $this->agences($societes);
            $comptes = $this->comptes($societes, $agences);
            $clients = $this->clients($societes, $agences);
            if ($exemples) {
                $this->exemples($societes, $comptes['complet']);
            }

            return ['societes' => count($societes), 'comptes' => $comptes['liste'], 'clients' => $clients, 'exemples' => $exemples];
        });
    }

    /** Désactive les comptes de test et leurs rôles de demandeur ; ne supprime rien. */
    public function desactiver(): int
    {
        return DB::transaction(function (): int {
            $ids = DB::table('users')->where('email', 'like', '%@'.config('fortitude.domaine_test', 'fortitude.test'))->pluck('id')->all();
            DB::table('demandeurs_achat_038')->whereIn('user_id', $ids)->update(['actif' => 0, 'updated_at' => now()]);

            return DB::table('users')->whereIn('id', $ids)->where('actif', 1)->update(['actif' => 0]);
        });
    }

    private function email(string $local): string
    {
        return $local.'.test@'.config('fortitude.domaine_test', 'fortitude.test');
    }

    /** @param array<string,int> $societes @return array<string, array{siege:int, toamasina:int}> */
    private function agences(array $societes): array
    {
        $r = [];
        foreach ($societes as $code => $id) {
            foreach (['SIEGE' => 'Siège — Antananarivo', 'TOAMASINA' => 'Agence Toamasina'] as $c => $nom) {
                $existe = DB::table('agences')->where('societe_id', $id)->where('code', $c)->value('id');
                $r[$code][strtolower($c)] = (int) ($existe ?? DB::table('agences')->insertGetId(['societe_id' => $id, 'code' => $c, 'nom' => $nom, 'actif' => 1]));
            }
        }

        return $r;
    }

    private function compte(string $local, string $nom, string $groupe = 'aucun'): int
    {
        $email = $this->email($local);
        $valeurs = ['nom' => $nom, 'password_hash' => Hash::make(self::MOT_DE_PASSE), 'acces_groupe' => $groupe, 'actif' => 1, 'doit_changer_mot_de_passe' => 0, 'mot_de_passe_change_le' => now()];
        $id = DB::table('users')->where('email', $email)->value('id');
        if ($id === null) {
            return (int) DB::table('users')->insertGetId(['email' => $email] + $valeurs);
        }
        DB::table('users')->where('id', $id)->update($valeurs);

        return (int) $id;
    }

    private function role(int $user, int $societe, string $role): void
    {
        if (! DB::table('user_societes')->where(['user_id' => $user, 'societe_id' => $societe, 'role' => $role])->whereNull('mandat_id')->exists()) {
            DB::table('user_societes')->insert(['user_id' => $user, 'societe_id' => $societe, 'role' => $role]);
        }
    }

    /** @param array<string,int> $societes @param array<string, array{siege:int, toamasina:int}> $agences @return array{liste: list<array{email:string,nom:string,profil:string}>, complet: int} */
    private function comptes(array $societes, array $agences): array
    {
        $liste = [];
        foreach (self::ROLES as $role => $libelle) {
            $id = $this->compte($role, 'Test '.$libelle);
            foreach ($societes as $societeId) {
                $this->role($id, $societeId, $role);
            }
            $liste[] = ['email' => $this->email($role), 'nom' => 'Test '.$libelle, 'profil' => 'Rôle « '.$role.' » dans les 6 sociétés'];
        }
        foreach (['coursier' => ['Test Coursier', 'siege'], 'responsable.agence' => ['Test Responsable d’agence', 'toamasina']] as $local => [$nom, $agence]) {
            $id = $this->compte($local, $nom);
            foreach ($societes as $code => $societeId) {
                $this->role($id, $societeId, 'lecteur');
                DB::table('demandeurs_achat_038')->updateOrInsert(['societe_id' => $societeId, 'user_id' => $id],
                    ['agence_id' => $agences[$code][$agence], 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            $liste[] = ['email' => $this->email($local), 'nom' => $nom, 'profil' => 'Demandeur d’achat (accès limité aux achats), agence '.($agence === 'siege' ? 'Siège' : 'Toamasina')];
        }
        $lecture = $this->compte('groupe.lecture', 'Test Groupe lecture', 'lecture');
        $complet = $this->compte('groupe.complet', 'Test Groupe complet', 'complet');
        $liste[] = ['email' => $this->email('groupe.lecture'), 'nom' => 'Test Groupe lecture', 'profil' => 'Accès groupe : lecture'];
        $liste[] = ['email' => $this->email('groupe.complet'), 'nom' => 'Test Groupe complet', 'profil' => 'Accès groupe : complet (holding)'];
        unset($lecture);

        return ['liste' => $liste, 'complet' => $complet];
    }

    /** @param array<string,int> $societes @param array<string, array{siege:int, toamasina:int}> $agences */
    private function clients(array $societes, array $agences): int
    {
        $n = 0;
        $i = 0;
        foreach ($societes as $code => $societeId) {
            foreach ([0, 1, 2] as $k) {
                [$nom, $adresse, $ville, $tel] = self::CLIENTS[($i + $k) % count(self::CLIENTS)];
                $numero = $k + 1;
                $codeClient = 'TEST-'.$code.'-'.$numero;
                $clientId = DB::table('clients')->where('societe_id', $societeId)->where('code', $codeClient)->value('id');
                if ($clientId === null) {
                    $clientId = DB::table('clients')->insertGetId(['societe_id' => $societeId, 'code' => $codeClient, 'nom' => $nom.' (TEST)', 'agence_id' => $agences[$code]['siege'], 'telephone' => $tel,
                        'email' => 'contact'.$numero.'@'.strtolower($code).'.client.'.config('fortitude.domaine_test', 'fortitude.test'), 'observations' => 'Client de test : peut être supprimé.', 'actif' => 1]);
                    $n++;
                }
                $sites = $k === 0 ? [['S1', 'Siège'], ['S2', 'Annexe']] : [['S1', 'Siège']];
                foreach ($sites as [$cs, $libelle]) {
                    $codeSite = $codeClient.'-'.$cs; // le code d'un site est unique dans la société
                    if (! DB::table('sites_clients')->where('societe_id', $societeId)->where('code', $codeSite)->exists()) {
                        DB::table('sites_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'code' => $codeSite, 'nom' => $nom.' — '.$libelle, 'adresse' => $adresse, 'ville' => $ville,
                            'consignes_non_sensibles' => 'Site de test.', 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                if (! DB::table('contacts_clients')->where('societe_id', $societeId)->where('client_id', $clientId)->exists()) {
                    DB::table('contacts_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'nom' => 'Responsable '.$nom, 'fonction' => 'Responsable', 'telephone' => $tel,
                        'email' => 'responsable'.$numero.'@'.strtolower($code).'.client.'.config('fortitude.domaine_test', 'fortitude.test'), 'est_principal' => 1, 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
                }
                if (! DB::table('contrats_clients')->where('societe_id', $societeId)->where('client_id', $clientId)->exists()) {
                    DB::table('contrats_clients')->insert(['societe_id' => $societeId, 'client_id' => $clientId, 'site_client_id' => DB::table('sites_clients')->where('client_id', $clientId)->orderBy('id')->value('id'),
                        'reference' => 'K-TEST-'.$code.'-'.$numero, 'objet' => self::OBJETS[$code], 'statut' => 'actif', 'date_debut' => now()->subMonths(2)->startOfMonth()->toDateString(),
                        'periodicite' => 'mensuel', 'montant_ht_previsionnel' => number_format(150000 * $numero, 2, '.', ''), 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $i++;
        }

        return $n;
    }

    /** @param array<string,int> $societes */
    private function exemples(array $societes, int $complet): void
    {
        // Aegis : deux abonnés de télésurveillance avec contacts d'urgence et mot de passe verbal
        $aegis = $societes['AEGIS24'];
        foreach ([1, 2] as $k) {
            $site = DB::table('sites_clients')->where('societe_id', $aegis)->where('code', 'TEST-AEGIS24-'.$k.'-S1')->value('id');
            if ($site === null || DB::table('abonnes_alarme_035')->where('site_client_id', $site)->exists()) {
                continue;
            }
            $abonne = DB::table('abonnes_alarme_035')->insertGetId(['societe_id' => $aegis, 'site_client_id' => $site, 'numero_abonne' => 'TEST-AB-00'.$k, 'statut' => 'actif',
                'transmetteur_reference' => 'GSM-TEST-'.$k, 'consignes_operateur' => 'Abonné de test.', 'mot_de_passe_chiffre' => Crypt::encryptString(self::MOT_DE_PASSE_VERBAL), 'created_at' => now(), 'updated_at' => now()]);
            foreach ([1 => ['Contact urgence 1', 'responsable'], 2 => ['Contact urgence 2', 'gardien']] as $ordre => [$nom, $lien]) {
                DB::table('contacts_urgence_035')->insert(['societe_id' => $aegis, 'abonne_id' => $abonne, 'ordre' => $ordre, 'nom' => $nom, 'lien' => $lien, 'telephone' => '+261 34 00 000 0'.$ordre, 'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Sentinel : deux agents et un véhicule d'intervention
        $sentinel = $societes['SENTINEL'];
        foreach ([1, 2] as $k) {
            if (! DB::table('agents_030')->where('societe_id', $sentinel)->where('matricule', 'TEST-AG-'.$k)->exists()) {
                DB::table('agents_030')->insert(['societe_id' => $sentinel, 'matricule' => 'TEST-AG-'.$k, 'nom' => 'Agent'.$k, 'prenom' => 'Test', 'statut' => 'actif', 'date_entree' => now()->subYear()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        if (! DB::table('vehicules_033')->where('societe_id', $sentinel)->where('immatriculation', '0000 TEST')->exists()) {
            DB::table('vehicules_033')->insert(['societe_id' => $sentinel, 'immatriculation' => '0000 TEST', 'libelle' => 'Pick-up d’intervention (test)', 'type' => 'intervention', 'statut' => 'actif', 'kilometrage' => 12000,
                'assurance_jusqu_au' => now()->addYear()->toDateString(), 'visite_technique_jusqu_au' => now()->addYear()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
        // Mandat d'intervention Sentinel → Aegis (nécessaire à la demande d'intervention entre sociétés)
        if (! DB::table('mandats_service_024')->where('societe_prestataire_id', $sentinel)->where('societe_cliente_id', $aegis)->where('service', 'intervention')->where('actif', 1)->exists()) {
            DB::table('mandats_service_024')->insert(['societe_prestataire_id' => $sentinel, 'societe_cliente_id' => $aegis, 'service' => 'intervention', 'actif' => 1, 'created_by' => $complet, 'created_at' => now(), 'updated_at' => now()]);
            if (MandatsService024::installe()) {
                app(MandatsService024::class)->synchroniser(null);
            }
        }
    }
}
