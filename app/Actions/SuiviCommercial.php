<?php
declare(strict_types=1);
namespace App\Actions;
use App\Models\ActiviteCommerciale;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
final class SuiviCommercial
{
    /** @param array<string, mixed> $donnees */
    public function prospect(array $donnees, ?Prospect $prospect = null): Prospect
    {
        return DB::transaction(function () use ($donnees, $prospect): Prospect {
            $nouveau = $prospect === null;
            $objet = $prospect ?? new Prospect();
            $avant = $nouveau ? null : $objet->getAttributes();
            $objet->fill($donnees);
            if ($nouveau) {
                $objet->created_by = Auth::id();
            }
            $objet->save();
            $this->auditer('prospects', $objet->id, $nouveau ? 'create' : 'update', $avant, $objet->getAttributes());
            return $objet;
        });
    }
    /** @param array<string, mixed> $donnees */
    public function opportunite(Prospect $prospect, array $donnees, ?Opportunite $opportunite = null): Opportunite
    {
        abort_unless((int) $prospect->societe_id === SocieteActive::id(Auth::user()), 404);
        return DB::transaction(function () use ($prospect, $donnees, $opportunite): Opportunite {
            $nouveau = $opportunite === null;
            $objet = $opportunite ?? new Opportunite();
            abort_unless($nouveau || ((int) $objet->prospect_id === (int) $prospect->id
                && (int) $objet->societe_id === (int) $prospect->societe_id), 404);
            $avant = $nouveau ? null : $objet->getAttributes();
            $objet->fill($donnees);
            if ($nouveau) {
                $objet->prospect_id = $prospect->id;
                $objet->created_by = Auth::id();
            }
            $objet->save();
            $this->auditer('opportunites', $objet->id, $nouveau ? 'create' : 'update', $avant, $objet->getAttributes());
            return $objet;
        });
    }
    /** @param array<string, mixed> $donnees */
    public function activite(Opportunite $opportunite, array $donnees): void
    {
        abort_unless((int) $opportunite->societe_id === SocieteActive::id(Auth::user()), 404);
        DB::transaction(function () use ($opportunite, $donnees): void {
            $objet = new ActiviteCommerciale();
            $objet->fill($donnees);
            $objet->opportunite_id = $opportunite->id;
            $objet->created_by = Auth::id();
            $objet->save();
            $this->auditer('activites_commerciales', $objet->id, 'create', null, $objet->getAttributes());
        });
    }
    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id(Auth::user()), 'user_id' => Auth::id(),
            'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
