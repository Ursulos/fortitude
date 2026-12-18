<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;

/** Crée les sociétés opérationnelles du groupe qui manquent. Idempotent : une société existante n'est jamais modifiée. */
final class InstallationGroupe032
{
    /** @return array{crees: list<string>, existantes: list<string>} */
    public function installer(bool $actives = true): array
    {
        return DB::transaction(function () use ($actives): array {
            $crees = [];
            $existantes = [];
            foreach (CatalogueGroupe032::SOCIETES as $code => $fiche) {
                if (DB::table('societes')->where('code', $code)->exists()) {
                    $existantes[] = $code;
                    continue;
                }
                $id = (int) DB::table('societes')->insertGetId([
                    'code' => $code,
                    'nom' => $fiche['nom'],
                    'couleur' => $fiche['couleur'],
                    'devise' => 'MGA',
                    'tva_taux' => '0.2000',
                    'actif' => $actives ? 1 : 0,
                ]);
                DB::table('audit_log')->insert([
                    'societe_id' => $id, 'user_id' => null, 'table_name' => 'societes', 'row_id' => $id, 'action' => 'create',
                    'avant' => null,
                    'apres' => json_encode(['code' => $code, 'nom' => $fiche['nom'], 'actif' => $actives ? 1 : 0, 'origine' => 'installation groupe 032'], JSON_THROW_ON_ERROR),
                ]);
                $crees[] = $code;
            }

            return ['crees' => $crees, 'existantes' => $existantes];
        });
    }
}
