<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\InstallationGroupe032;
use Illuminate\Console\Command;

final class InstallerGroupeFortitude032 extends Command
{
    protected $signature = 'fortitude:groupe-installer {--inactives : Créer les sociétés manquantes en état inactif}';
    protected $description = 'Crée les sociétés opérationnelles du groupe qui manquent (Nexora, Argos, Aegis, Sentinel, Asteria, Aurion). Idempotent.';

    public function handle(InstallationGroupe032 $service): int
    {
        $r = $service->installer(! $this->option('inactives'));
        foreach ($r['crees'] as $code) {
            $this->info("Créée : $code");
        }
        foreach ($r['existantes'] as $code) {
            $this->line("Déjà présente (inchangée) : $code");
        }
        $this->line(sprintf('%d société(s) créée(s), %d déjà présente(s).', count($r['crees']), count($r['existantes'])));

        return self::SUCCESS;
    }
}
