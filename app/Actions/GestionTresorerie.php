<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\PrevisionTresorerie;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GestionTresorerie
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): PrevisionTresorerie
    {
        return DB::transaction(function () use ($donnees): PrevisionTresorerie {
            $prevision = new PrevisionTresorerie();
            $prevision->fill($donnees);
            $prevision->created_by = Auth::id();
            $prevision->save();
            $this->auditer($prevision, 'create', null);
            return $prevision;
        });
    }

    public function annuler(PrevisionTresorerie $prevision): void
    {
        DB::transaction(function () use ($prevision): void {
            $verrou = PrevisionTresorerie::query()->whereKey($prevision->id)
                ->lockForUpdate()->firstOrFail();
            if ($verrou->statut !== 'active') {
                throw ValidationException::withMessages([
                    'statut' => 'Cette prévision a déjà été annulée.',
                ]);
            }
            $avant = $verrou->getAttributes();
            $verrou->statut = 'annulee';
            $verrou->annule_par = Auth::id();
            $verrou->annule_le = now();
            $verrou->save();
            $this->auditer($verrou, 'update', $avant);
        });
    }

    /** @param array<string, mixed>|null $avant */
    private function auditer(PrevisionTresorerie $prevision, string $action, ?array $avant): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id(Auth::user()),
            'user_id' => Auth::id(),
            'table_name' => 'previsions_tresorerie',
            'row_id' => $prevision->id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($prevision->getAttributes(), JSON_THROW_ON_ERROR),
        ]);
    }
}
