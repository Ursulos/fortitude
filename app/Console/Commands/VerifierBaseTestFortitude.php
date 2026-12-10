<?php
declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Vérifie la connexion EFFECTIVE avant toute commande de test/migration. */
final class VerifierBaseTestFortitude extends Command
{
    protected $signature = 'fortitude:verifier-base-test';
    protected $description = 'Contrôle en lecture seule la base isolée de tests Fortitude.';

    public function handle(): int
    {
        $environnement = (string) config('app.env');
        $pilote = (string) config('database.default');
        $configuration = config('database.connections.mysql');

        if (! is_array($configuration)) {
            $this->error('Configuration MySQL introuvable.');
            return self::FAILURE;
        }

        $baseConfiguree = (string) ($configuration['database'] ?? '');
        $compteConfigure = (string) ($configuration['username'] ?? '');
        $hote = (string) ($configuration['host'] ?? '');
        $port = (string) ($configuration['port'] ?? '');

        // Refus même si la base est 'fortitude_test' mais avec le compte applicatif principal.
        if ($environnement !== 'testing' || $pilote !== 'mysql'
            || $baseConfiguree !== 'fortitude_test'
            || $compteConfigure !== 'fortitude_test_user'
            || ! in_array($hote, ['127.0.0.1', 'localhost'], true)
            || $port !== '3307') {
            $this->error('ARRÊT : configuration différente de fortitude_test / fortitude_test_user / localhost:3307.');
            return self::FAILURE;
        }

        try {
            $resultat = DB::connection('mysql')->selectOne(
                'SELECT DATABASE() AS base_courante, CURRENT_USER() AS utilisateur_courant, VERSION() AS version_mysql'
            );
        } catch (Throwable $erreur) {
            $this->error('Connexion à fortitude_test impossible : '.get_class($erreur));
            return self::FAILURE;
        }

        $baseReelle = (string) ($resultat->base_courante ?? '');
        $utilisateurReel = (string) ($resultat->utilisateur_courant ?? '');
        if ($baseReelle !== 'fortitude_test'
            || ! str_starts_with($utilisateurReel, 'fortitude_test_user@')) {
            $this->error('ARRÊT : le serveur répond avec une autre base ou un autre compte.');
            return self::FAILURE;
        }

        $this->info('Environnement : testing');
        $this->info('Connexion réelle : '.$baseReelle.' / '.$utilisateurReel);
        $this->info('MySQL : '.(string) ($resultat->version_mysql ?? 'inconnue'));
        $tables = ['societes', 'users', 'user_societes', 'clients', 'factures',
            'user_mfa_credentials', 'security_events'];
        $manquantes = [];
        foreach ($tables as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                $manquantes[] = $table;
            }
        }
        if ($manquantes !== []) {
            $this->warn('Tables encore absentes : '.implode(', ', $manquantes));
            $this->warn('Préparer la base par une migration standard, jamais par migrate:fresh.');
        } else {
            $this->info('Tables nécessaires aux tests : présentes.');
        }
        $this->info('Pré-vérification réussie ; aucune donnée modifiée.');
        return self::SUCCESS;
    }
}
