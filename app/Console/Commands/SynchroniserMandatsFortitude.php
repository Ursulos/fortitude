<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MandatsService024;
use Illuminate\Console\Command;

final class SynchroniserMandatsFortitude extends Command
{
    protected $signature = 'fortitude:synchroniser-mandats {--simuler : Affiche les écarts sans rien modifier}';
    protected $description = 'Recalcule les accès dérivés des mandats de service entre sociétés du groupe.';

    public function handle(MandatsService024 $service): int
    {
        if (! MandatsService024::installe()) {
            $this->error('Migration 024 non appliquée.');
            return self::FAILURE;
        }
        if ($this->option('simuler')) {
            $n = $service->ecarts();
            $this->line($n === 0 ? 'Aucun écart : accès dérivés synchronisés.' : "Écarts détectés : $n (lancer sans --simuler pour corriger).");
            return $n === 0 ? self::SUCCESS : self::FAILURE;
        }
        $r = $service->synchroniser(null);
        $this->info(sprintf('Synchronisation : %d ajouté(s), %d retiré(s).', $r['ajoutes'], $r['retires']));
        return self::SUCCESS;
    }
}
