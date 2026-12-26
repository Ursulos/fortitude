<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\EnvoiNotifications039;
use Illuminate\Console\Command;

final class EnvoyerNotifications039 extends Command
{
    protected $signature = 'fortitude:notifications-envoyer';
    protected $description = 'Envoie par e-mail les nouvelles notifications aux utilisateurs qui l\'ont activé (planifiée chaque minute).';

    public function handle(EnvoiNotifications039 $envoi): int
    {
        $r = $envoi->envoyer();
        $this->info($r['courriels'].' e-mail(s) envoyé(s) pour '.$r['elements'].' notification(s) ; '.$r['ignores'].' adresse(s) ignorée(s) ; '.$r['echecs'].' échec(s).');

        return $r['echecs'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
