<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\TicketService;
use App\Models\User;
use App\Support\AccesGroupe017;
use App\Support\CalculPlanning029 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Délais d'intervention (SLA) par priorité, en heures calendaires depuis la création du ticket :
 *  - prise en charge = première intervention planifiée ou réalisée (hors annulée) ;
 *  - résolution = passage du ticket à « résolu » (ou fermé).
 * Cibles par défaut dans le code, modifiables par société (direction). Aucune notification : les retards sont affichés.
 */
final class SlaOperations029
{
    public const PRIORITES = ['normale' => 'Normale', 'haute' => 'Haute', 'urgente' => 'Urgente'];
    /** @var array<string, array{prise_en_charge: int, resolution: int}> heures */
    public const DEFAUTS = ['normale' => ['prise_en_charge' => 24, 'resolution' => 120], 'haute' => ['prise_en_charge' => 8, 'resolution' => 48],
        'urgente' => ['prise_en_charge' => 2, 'resolution' => 24]];

    public static function peutConfigurer(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (AccesGroupe017::administrer($user)) {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', SocieteActive::id($user))->where('role', 'direction')->whereNull('mandat_id')->exists();
    }

    /** @return array<string, array{prise_en_charge: int, resolution: int, personnalise: bool}> */
    public function cibles(int $societe): array
    {
        $cibles = [];
        foreach (self::DEFAUTS as $p => $d) {
            $cibles[$p] = $d + ['personnalise' => false];
        }
        foreach (DB::table('sla_operations_029')->where('societe_id', $societe)->get() as $l) {
            $cibles[$l->priorite] = ['prise_en_charge' => (int) $l->delai_prise_en_charge_h, 'resolution' => (int) $l->delai_resolution_h, 'personnalise' => true];
        }
        return $cibles;
    }

    /** @param array<string, array{prise_en_charge?: mixed, resolution?: mixed}> $d */
    public function enregistrer(User $acteur, array $d): void
    {
        abort_unless(self::peutConfigurer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $lignes = [];
        foreach (array_keys(self::PRIORITES) as $p) {
            $pec = $d[$p]['prise_en_charge'] ?? null;
            $res = $d[$p]['resolution'] ?? null;
            if (! is_numeric($pec) || (int) $pec != $pec || $pec < 1 || $pec > 720) {
                throw ValidationException::withMessages([$p.'.prise_en_charge' => 'Prise en charge : entre 1 et 720 heures.']);
            }
            if (! is_numeric($res) || (int) $res != $res || $res < 1 || $res > 8760) {
                throw ValidationException::withMessages([$p.'.resolution' => 'Résolution : entre 1 et 8760 heures.']);
            }
            if ((int) $pec > (int) $res) {
                throw ValidationException::withMessages([$p.'.resolution' => 'Le délai de résolution ne peut pas être inférieur à celui de prise en charge.']);
            }
            $lignes[$p] = ['prise_en_charge' => (int) $pec, 'resolution' => (int) $res];
        }
        DB::transaction(function () use ($acteur, $societe, $lignes): void {
            $avant = $this->cibles($societe);
            foreach ($lignes as $p => $l) {
                DB::table('sla_operations_029')->updateOrInsert(['societe_id' => $societe, 'priorite' => $p],
                    ['delai_prise_en_charge_h' => $l['prise_en_charge'], 'delai_resolution_h' => $l['resolution'], 'updated_by' => $acteur->id, 'updated_at' => now()]);
            }
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'sla_operations_029', 'row_id' => $societe, 'action' => 'update',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($lignes, JSON_THROW_ON_ERROR)]);
        });
    }

    /**
     * État SLA d'un ticket : { priorite, clos, prise_en_charge: {cible_h, ecoule_h, etat, limite}, resolution: {…} }.
     * États : ok, a_risque, en_retard (ticket ouvert) ; respecte, depasse (réalisé) ; sans_objet (clos sans intervention).
     *
     * @return array<string, mixed>|null
     */
    public function etatTicket(int $ticketId, ?CarbonImmutable $maintenant = null): ?array
    {
        $t = TicketService::query()->find($ticketId);
        if ($t === null) {
            return null;
        }
        $premiere = DB::table('interventions_services')->where('ticket_id', $t->id)->where('statut', '!=', 'annulee')->min('created_at');
        return $this->etat($t->getAttributes() + ['premiere_intervention' => $premiere], $this->cibles((int) $t->societe_id), $maintenant ?? CarbonImmutable::now());
    }

    /**
     * Tickets ouverts avec leur état SLA, les plus en retard d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function ouverts(?CarbonImmutable $maintenant = null, int $limite = 2000): array
    {
        $maintenant ??= CarbonImmutable::now();
        $societe = SocieteActive::id(Auth::user());
        $cibles = $this->cibles($societe);
        $lignes = TicketService::query()->whereIn('statut', ['ouvert', 'en_cours'])
            ->selectRaw('tickets_services.*, (SELECT MIN(i.created_at) FROM interventions_services i WHERE i.ticket_id = tickets_services.id AND i.statut <> \'annulee\') AS premiere_intervention')
            ->orderBy('created_at')->limit($limite)->get();
        $sortie = [];
        foreach ($lignes as $t) {
            $e = $this->etat($t->getAttributes(), $cibles, $maintenant);
            $sortie[] = $e + ['ticket_id' => (int) $t->id, 'reference' => $t->reference, 'objet' => $t->objet, 'type' => $t->type, 'cree_le' => (string) $t->created_at];
        }
        $poids = ['en_retard' => 0, 'a_risque' => 1, 'ok' => 2];
        usort($sortie, static fn (array $a, array $b): int => [$poids[$a['pire']], $a['cree_le']] <=> [$poids[$b['pire']], $b['cree_le']]);
        return $sortie;
    }

    /**
     * @param array<string, mixed> $t attributs du ticket + premiere_intervention
     * @param array<string, array{prise_en_charge: int, resolution: int, personnalise?: bool}> $cibles
     * @return array<string, mixed>
     */
    private function etat(array $t, array $cibles, CarbonImmutable $maintenant): array
    {
        $priorite = isset($cibles[$t['priorite']]) ? (string) $t['priorite'] : 'normale';
        $cible = $cibles[$priorite];
        $cree = (string) $t['created_at'];
        $clos = in_array($t['statut'], ['resolu', 'ferme'], true);
        $maintenantTexte = $maintenant->format('Y-m-d H:i:s');
        $limite = static fn (int $h): string => CarbonImmutable::parse($cree)->addHours($h)->format('Y-m-d H:i:s');

        $premiere = $t['premiere_intervention'] ?? null;
        if ($premiere !== null) {
            $ecoule = Calcul::heures($cree, (string) $premiere);
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => $ecoule, 'etat' => $ecoule <= $cible['prise_en_charge'] ? 'respecte' : 'depasse', 'limite' => $limite($cible['prise_en_charge'])];
        } elseif ($clos) {
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => null, 'etat' => 'sans_objet', 'limite' => $limite($cible['prise_en_charge'])];
        } else {
            $ecoule = Calcul::heures($cree, $maintenantTexte);
            $pec = ['cible_h' => $cible['prise_en_charge'], 'ecoule_h' => $ecoule, 'etat' => Calcul::classerSla($ecoule, $cible['prise_en_charge']), 'limite' => $limite($cible['prise_en_charge'])];
        }
        if ($clos) {
            $fin = (string) ($t['resolu_le'] ?? $t['updated_at'] ?? $maintenantTexte);
            $ecoule = Calcul::heures($cree, $fin);
            $res = ['cible_h' => $cible['resolution'], 'ecoule_h' => $ecoule, 'etat' => $ecoule <= $cible['resolution'] ? 'respecte' : 'depasse', 'limite' => $limite($cible['resolution'])];
        } else {
            $ecoule = Calcul::heures($cree, $maintenantTexte);
            $res = ['cible_h' => $cible['resolution'], 'ecoule_h' => $ecoule, 'etat' => Calcul::classerSla($ecoule, $cible['resolution']), 'limite' => $limite($cible['resolution'])];
        }
        $rang = ['en_retard' => 0, 'a_risque' => 1, 'ok' => 2];
        $pire = 'ok';
        foreach ([$pec['etat'], $res['etat']] as $e) {
            if (isset($rang[$e]) && $rang[$e] < $rang[$pire]) {
                $pire = $e;
            }
        }
        return ['priorite' => $priorite, 'clos' => $clos, 'prise_en_charge' => $pec, 'resolution' => $res, 'pire' => $pire];
    }
}
