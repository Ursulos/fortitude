<?php
declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class DiagnostiquerFortitude extends Command
{
    protected $signature = 'fortitude:diagnostic';
    protected $description = 'Contrôle non destructif des prérequis de sécurité Fortitude 011';

    public function handle(): int
    {
        $this->info('Diagnostic Fortitude : aucune donnée personnelle affichée.');
        $this->line('Application : '.$this->laravel->version());
        $this->line('PHP : '.PHP_VERSION);
        $this->line('Pilote : '.(string) config('database.default'));
        $this->line('Debug : '.(config('app.debug') ? 'ACTIF - local uniquement' : 'désactivé'));
        $this->line('Hash : '.(string) config('hashing.driver'));
        $this->line('Cache : '.(string) config('cache.default'));
        $this->line('Sessions : '.(string) config('session.driver'));
        try {
            $this->line('MySQL : '.(string) DB::selectOne('SELECT VERSION() AS v')->v);
            foreach (['societes', 'users', 'user_societes', 'clients', 'factures',
                'user_mfa_credentials', 'user_mfa_recovery_codes', 'security_events', 'backup_verifications'] as $table) {
                $this->line($table.' : '.(Schema::hasTable($table) ? 'OK' : 'ABSENT'));
            }
            foreach (['v_factures_calc', 'v_recouvrement_clients', 'v_stock_articles'] as $vue) {
                $valeur = DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.views WHERE table_schema = DATABASE() AND table_name = ?', [$vue]);
                $this->line($vue.' : '.((int) $valeur->n === 1 ? 'OK' : 'ABSENTE'));
            }
        } catch (Throwable $e) {
            $this->error('Connexion ou interrogation SQL impossible.');
            return self::FAILURE;
        }
        $this->warn('Ce diagnostic ne valide pas les calculs V2, les sauvegardes ni la sécurité de production.');
        return self::SUCCESS;
    }
}
