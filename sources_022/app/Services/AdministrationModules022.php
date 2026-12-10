<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Modifications atomiques et journalisées ; ne touche pas aux données métier. */
final class AdministrationModules022
{
    public function module(User $acteur, int $societe, string $module, bool $actif): void
    {
        DB::transaction(function () use ($acteur, $societe, $module, $actif): void {
            $this->verifierSociete($societe);
            $avant = DB::table('modules_societes_022')->where('societe_id', $societe)
                ->where('module', $module)->lockForUpdate()->first();
            DB::table('modules_societes_022')->updateOrInsert(
                ['societe_id' => $societe, 'module' => $module],
                ['actif' => $actif ? 1 : 0, 'updated_by' => $acteur->id,
                    'updated_at' => now(), 'created_at' => $avant?->created_at ?? now()]
            );
            $apres = ['module' => $module, 'actif' => $actif];
            $this->auditer($acteur, $societe, 'modules_societes_022',
                ['module' => $module, 'actif' => $avant === null ? true : (bool) $avant->actif], $apres);
        });
    }

    public function restriction(User $acteur, int $societe, string $module, string $role, string $restriction): void
    {
        DB::transaction(function () use ($acteur, $societe, $module, $role, $restriction): void {
            $this->verifierSociete($societe);
            $avant = DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
                ->where('module', $module)->where('role', $role)->lockForUpdate()->first();
            if ($restriction === 'heritage') {
                DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
                    ->where('module', $module)->where('role', $role)->delete();
            } else {
                DB::table('restrictions_roles_modules_022')->updateOrInsert(
                    ['societe_id' => $societe, 'module' => $module, 'role' => $role],
                    ['restriction' => $restriction, 'updated_by' => $acteur->id,
                        'updated_at' => now(), 'created_at' => $avant?->created_at ?? now()]
                );
            }
            $this->auditer($acteur, $societe, 'restrictions_roles_modules_022',
                ['role' => $role, 'module' => $module, 'restriction' => $avant?->restriction ?? 'heritage'],
                ['role' => $role, 'module' => $module, 'restriction' => $restriction]);
        });
    }

    private function verifierSociete(int $societe): void
    {
        abort_unless(DB::table('societes')->where('id', $societe)->lockForUpdate()->exists(), 404);
    }

    private function auditer(User $acteur, int $societe, string $table, array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => $table,
            'row_id' => $societe, 'action' => 'update',
            'avant' => json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
