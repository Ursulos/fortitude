<?php
declare(strict_types=1);
namespace App\Actions;
use App\Models\ContratClient;
use App\Models\EcheanceContrat;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
final class GestionContrats
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): ContratClient
    {
        return DB::transaction(function () use ($donnees): ContratClient {
            $contrat = new ContratClient();
            $contrat->fill($donnees);
            $contrat->created_by = Auth::id();
            $contrat->save();
            $this->audit('contrats_clients', (int)$contrat->id, 'create', null, $contrat->getAttributes());
            return $contrat;
        });
    }

    public function changerStatut(ContratClient $contrat, string $nouveau): void
    {
        DB::transaction(function () use ($contrat, $nouveau): void {
            $verrou = ContratClient::query()->whereKey($contrat->id)->lockForUpdate()->firstOrFail();
            $transitions = [
                'brouillon' => ['actif'], 'actif' => ['suspendu', 'clos'],
                'suspendu' => ['actif', 'clos'], 'clos' => [],
            ];
            if (!in_array($nouveau, $transitions[$verrou->statut] ?? [], true)) {
                throw ValidationException::withMessages(['statut' => 'Transition de contrat non autorisée.']);
            }
            $ancien = $verrou->getAttributes();
            $verrou->statut = $nouveau;
            $verrou->save();
            $this->audit('contrats_clients', (int)$verrou->id, 'update', $ancien, $verrou->getAttributes());
        });
    }

    public function planifier(ContratClient $contrat): int
    {
        return DB::transaction(function () use ($contrat): int {
            $verrou = ContratClient::query()->whereKey($contrat->id)->lockForUpdate()->firstOrFail();
            if ($verrou->statut !== 'actif') {
                throw ValidationException::withMessages(['contrat' => 'Le contrat doit être actif pour planifier des échéances.']);
            }
            $pas = match ($verrou->periodicite) {
                'mensuel' => 1, 'trimestriel' => 3, 'semestriel' => 6, 'annuel' => 12,
                default => throw new \LogicException('Périodicité non reconnue.'),
            };
            $debut = CarbonImmutable::parse((string)$verrou->date_debut);
            $fin = $verrou->date_fin === null ? null : CarbonImmutable::parse((string)$verrou->date_fin);
            $index = (int) EcheanceContrat::query()->where('contrat_id', $verrou->id)->max('numero_periode');
            $ajoutees = 0;
            for ($i = 0; $i < 12; $i++) {
                $numero = $index + $i + 1;
                $dateDebut = $debut->addMonthsNoOverflow(($numero - 1) * $pas);
                if ($fin !== null && $dateDebut->greaterThan($fin)) { break; }
                $dateFin = $debut->addMonthsNoOverflow($numero * $pas)->subDay();
                if ($fin !== null && $dateFin->greaterThan($fin)) { $dateFin = $fin; }
                $echeance = new EcheanceContrat();
                $echeance->societe_id = SocieteActive::id(Auth::user());
                $echeance->contrat_id = $verrou->id;
                $echeance->numero_periode = $numero;
                $echeance->date_debut_periode = $dateDebut->toDateString();
                $echeance->date_fin_periode = $dateFin->toDateString();
                $echeance->date_prevue = $dateDebut->toDateString();
                $echeance->montant_ht_previsionnel = $verrou->montant_ht_previsionnel;
                $echeance->created_by = Auth::id();
                $echeance->save();
                $this->audit('echeances_contrat', (int)$echeance->id, 'create', null, $echeance->getAttributes());
                $ajoutees++;
                if ($fin !== null && $dateFin->equalTo($fin)) { break; }
            }
            return $ajoutees;
        });
    }

    public function preparer(ContratClient $contrat, EcheanceContrat $echeance): void
    {
        DB::transaction(function () use ($contrat, $echeance): void {
            $verrouContrat = ContratClient::query()->whereKey($contrat->id)->lockForUpdate()->firstOrFail();
            $ligne = EcheanceContrat::query()->whereKey($echeance->id)
                ->where('contrat_id', $verrouContrat->id)->lockForUpdate()->firstOrFail();
            if ($verrouContrat->statut !== 'actif') {
                throw ValidationException::withMessages(['contrat' => 'Le contrat doit être actif.']);
            }
            if ($ligne->statut === 'prete_a_controler') { return; }
            $avant = $ligne->getAttributes();
            $ligne->statut = 'prete_a_controler';
            $ligne->save();
            $this->audit('echeances_contrat', (int)$ligne->id, 'update', $avant, $ligne->getAttributes());
        });
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function audit(string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id(Auth::user()), 'user_id' => Auth::id(),
            'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
