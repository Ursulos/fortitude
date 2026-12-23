<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DonneesTest038 as Service;
use Illuminate\Console\Command;

final class DonneesTest038 extends Command
{
    protected $signature = 'fortitude:donnees-test {--sans-exemples : Ne pas créer les exemples (abonnés Aegis, agents et véhicule Sentinel, mandat d\'intervention)} {--desactiver : Désactiver les comptes de test au lieu d\'en créer}';
    protected $description = 'Crée (ou met à jour) des comptes de test pour chaque rôle, des agences et des clients de test. Refuse de s\'exécuter en production.';

    public function handle(Service $service): int
    {
        if (app()->isProduction()) {
            $this->error('Refusé : cette commande crée des comptes à mot de passe connu et ne doit jamais s\'exécuter en production.');

            return self::FAILURE;
        }
        if ($this->option('desactiver')) {
            $this->info($service->desactiver().' compte(s) de test désactivé(s).');

            return self::SUCCESS;
        }
        $r = $service->installer(! $this->option('sans-exemples'));
        $this->info('Données de test prêtes : '.$r['societes'].' sociétés, '.count($r['comptes']).' comptes, '.$r['clients'].' nouveau(x) client(s) de test.');
        $this->table(['Identifiant (e-mail)', 'Nom', 'Profil'], array_map(static fn ($c) => [$c['email'], $c['nom'], $c['profil']], $r['comptes']));
        $this->line('Mot de passe commun de tous les comptes : '.Service::MOT_DE_PASSE);
        $this->line('Mot de passe verbal des abonnés de télésurveillance de test : '.Service::MOT_DE_PASSE_VERBAL);
        $this->newLine();
        $this->comment('Les rôles direction, comptable, juridique et les accès groupe exigent la double authentification. Pour les essayer sans elle, en local uniquement,');
        $this->comment('ajoutez FORTITUDE_TEST_SANS_MFA=true dans le fichier .env (APP_ENV=local), puis : php artisan config:clear');

        return self::SUCCESS;
    }
}
