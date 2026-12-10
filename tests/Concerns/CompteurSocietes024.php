<?php
declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Les tests qui créent des sociétés à identifiant fixe (201–254) font avancer le compteur AUTO_INCREMENT
 * de societes (TINYINT) jusqu'à 255 ; un test qui laisse la base choisir l'identifiant échoue ensuite.
 * À appeler APRÈS le rollback (un ALTER TABLE valide implicitement toute transaction ouverte).
 */
final class CompteurSocietes024
{
    public static function restaurer(): void
    {
        if (DB::transactionLevel() > 0) {
            return;
        }
        $suivant = (int) DB::table('societes')->max('id') + 1;
        DB::statement('ALTER TABLE societes AUTO_INCREMENT = '.$suivant);
    }
}
