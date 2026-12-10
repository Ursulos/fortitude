<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\SuiviOperations;
use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\AccesOperations;
use App\Support\CalculRondes031;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Main courante des incidents de gardiennage. Déclarer, compléter et suivre : direction et stock ; clore un incident majeur ou critique : direction.
 * Un incident peut ouvrir un ticket d'intervention (priorité selon la gravité), une seule fois. Aucune donnée de santé ni d'identité dans les textes.
 */
final class IncidentsGarde031
{
    public const TYPES = ['intrusion' => 'Intrusion', 'alarme' => 'Déclenchement d’alarme', 'incendie' => 'Incendie', 'agression' => 'Agression', 'degradation' => 'Dégradation',
        'vol' => 'Vol', 'malaise' => 'Malaise / secours', 'autre' => 'Autre'];
    public const GRAVITES = ['mineure' => 'Mineure', 'majeure' => 'Majeure', 'critique' => 'Critique'];
    public const STATUTS = ['ouvert' => 'Ouvert', 'suivi' => 'En suivi', 'clos' => 'Clos'];
    public const ANCIENNETE_MAX_JOURS = 60;
    public const TOLERANCE_VACATION_HEURES = 2;

    /** @param array{statut?: ?string, gravite?: ?string, type?: ?string, poste_id?: mixed, du?: ?string, au?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'incidents_031';
        $q = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')->leftJoin('tickets_services as tk', 'tk.id', '=', $t.'.ticket_id')
            ->select($t.'.*', 'p.nom as poste_nom', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'tk.reference as ticket_reference');
        foreach (['statut', 'gravite', 'type'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($t.'.'.$champ, $f[$champ]);
            }
        }
        if (! empty($f['poste_id'])) {
            $q->where($t.'.poste_id', (int) $f['poste_id']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.survenu_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.survenu_le', '<=', $f['au'].' 23:59:59');
        }
        return $q->orderByRaw("($t.statut = 'clos') ASC")->orderByRaw("FIELD($t.gravite, 'critique', 'majeure', 'mineure')")->orderByDesc($t.'.survenu_le')->orderByDesc($t.'.id');
    }

    public function detail(int $id): object
    {
        return $this->liste([])->where('incidents_031.id', $id)->firstOrFail();
    }

    /** @param array<string, mixed> $d poste_id, survenu_le, type, gravite, description, mesures_prises?, vacation_id?, agent_id?, execution_id? */
    public function declarer(User $acteur, array $d): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = PosteGarde030::query()->find((int) ($d['poste_id'] ?? 0));
        if ($poste === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        $survenu = $this->dateHeure((string) ($d['survenu_le'] ?? ''), 'survenu_le');
        if ($survenu > CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['survenu_le' => 'Un incident ne peut pas survenir dans le futur.']);
        }
        if ($survenu < CarbonImmutable::now()->subDays(self::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['survenu_le' => 'Un incident de plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se déclare plus.']);
        }
        $type = (string) ($d['type'] ?? '');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type d’incident inconnu.']);
        }
        $gravite = (string) ($d['gravite'] ?? '');
        if (! array_key_exists($gravite, self::GRAVITES)) {
            throw ValidationException::withMessages(['gravite' => 'Gravité inconnue.']);
        }
        $description = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($description) < 5 || mb_strlen($description) > 2000) {
            throw ValidationException::withMessages(['description' => 'Description obligatoire (5 à 2000 caractères).']);
        }
        $mesures = $this->texte($d['mesures_prises'] ?? null, 2000, 'mesures_prises');
        $vacationId = ($d['vacation_id'] ?? null) === null || $d['vacation_id'] === '' ? null : (int) $d['vacation_id'];
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];
        $executionId = ($d['execution_id'] ?? null) === null || $d['execution_id'] === '' ? null : (int) $d['execution_id'];
        if ($vacationId !== null) {
            $v = Vacation030::query()->find($vacationId);
            if ($v === null || (int) $v->poste_id !== (int) $poste->id) {
                throw ValidationException::withMessages(['vacation_id' => 'Vacation introuvable ou rattachée à un autre poste.']);
            }
            $marge = self::TOLERANCE_VACATION_HEURES;
            $debut = CarbonImmutable::parse((string) $v->debut)->subHours($marge)->format('Y-m-d H:i:s');
            $fin = CarbonImmutable::parse((string) ($v->depart_le ?? $v->fin))->addHours($marge)->format('Y-m-d H:i:s');
            if ($survenu < $debut || $survenu > $fin) {
                throw ValidationException::withMessages(['survenu_le' => 'L’incident doit se situer pendant la vacation (à '.$marge.' h près).']);
            }
            $agentId = $v->agent_id === null ? $agentId : (int) $v->agent_id;
        }
        if ($agentId !== null && Agent030::query()->find($agentId) === null) {
            throw ValidationException::withMessages(['agent_id' => 'Agent introuvable dans cette société.']);
        }
        if ($executionId !== null) {
            $e = ExecutionRonde031::query()->join('rondes_031 as r', 'r.id', '=', 'executions_ronde_031.ronde_id')->where('executions_ronde_031.id', $executionId)->first(['r.poste_id']);
            if ($e === null || (int) $e->poste_id !== (int) $poste->id) {
                throw ValidationException::withMessages(['execution_id' => 'Ronde introuvable ou rattachée à un autre poste.']);
            }
        }
        return DB::transaction(function () use ($acteur, $societe, $poste, $survenu, $type, $gravite, $description, $mesures, $vacationId, $agentId, $executionId): Incident031 {
            $i = Incident031::query()->create(['poste_id' => $poste->id, 'vacation_id' => $vacationId, 'agent_id' => $agentId, 'execution_id' => $executionId, 'survenu_le' => $survenu,
                'type' => $type, 'gravite' => $gravite, 'description' => $description, 'mesures_prises' => $mesures, 'statut' => 'ouvert', 'declare_par' => $acteur->id]);
            $i->refresh();
            $this->auditer($societe, (int) $i->id, 'create', null, $i->getAttributes());
            return $i;
        });
    }

    /** Ajoute une mesure à l'historique de l'incident (horodatée, jamais écrasée). */
    public function ajouterMesure(User $acteur, int $id, string $texte): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $texte = trim($texte);
        if (mb_strlen($texte) < 3 || mb_strlen($texte) > 1000) {
            throw ValidationException::withMessages(['mesure' => 'Mesure obligatoire (3 à 1000 caractères).']);
        }
        return DB::transaction(function () use ($acteur, $societe, $id, $texte): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->statut === 'clos') {
                throw ValidationException::withMessages(['statut' => 'Un incident clos ne reçoit plus de mesure : rouvrez-le d’abord.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['mesures_prises' => $this->annoter($i->mesures_prises, $texte, $acteur)])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut, ?string $mesure = null): Incident031
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        return DB::transaction(function () use ($acteur, $societe, $id, $statut, $mesure): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’incident est déjà dans cet état.']);
            }
            if (($statut === 'clos' || $i->statut === 'clos') && $i->gravite !== 'mineure') {
                abort_unless(AccesGardiennage030::gerer($acteur), 403); // clore ou rouvrir un incident majeur ou critique : direction
            }
            $mesures = $i->mesures_prises;
            if ($mesure !== null && trim($mesure) !== '') {
                if (mb_strlen(trim($mesure)) < 3 || mb_strlen(trim($mesure)) > 1000) {
                    throw ValidationException::withMessages(['mesure' => 'Mesure : 3 à 1000 caractères.']);
                }
                $mesures = $this->annoter($mesures, trim($mesure), $acteur);
            }
            if ($statut === 'clos' && ($mesures === null || mb_strlen(trim((string) $mesures)) < 3)) {
                throw ValidationException::withMessages(['mesure' => 'Indiquez les mesures prises avant de clore l’incident.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['statut' => $statut, 'mesures_prises' => $mesures, 'clos_le' => $statut === 'clos' ? now()->format('Y-m-d H:i:s') : null])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    /** Ouvre un ticket d'intervention pour cet incident (une seule fois) ; l'incident passe « en suivi ». */
    public function ouvrirTicket(User $acteur, int $id): Incident031
    {
        $this->exiger($acteur);
        abort_unless(AccesOperations::ecrire($acteur), 403);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($acteur, $societe, $id): Incident031 {
            $i = Incident031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($i->ticket_id !== null) {
                throw ValidationException::withMessages(['ticket' => 'Un ticket est déjà ouvert pour cet incident.']);
            }
            if ($i->statut === 'clos') {
                throw ValidationException::withMessages(['ticket' => 'Un incident clos n’ouvre plus de ticket : rouvrez-le d’abord.']);
            }
            $poste = PosteGarde030::query()->findOrFail($i->poste_id);
            $reference = 'INC-'.$i->id;
            if (DB::table('tickets_services')->where('societe_id', $societe)->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['ticket' => 'La référence '.$reference.' est déjà utilisée par un autre ticket.']);
            }
            $ticket = app(SuiviOperations::class)->creerTicket([
                'client_id' => (int) $poste->client_id, 'site_client_id' => $poste->site_client_id === null ? null : (int) $poste->site_client_id,
                'contrat_id' => $poste->contrat_id === null ? null : (int) $poste->contrat_id, 'reference' => $reference, 'type' => 'autre',
                'priorite' => CalculRondes031::prioriteTicket((string) $i->gravite),
                'objet' => mb_substr('Incident gardiennage — '.self::TYPES[$i->type].' — '.$poste->nom, 0, 200),
                'description' => mb_substr('Incident du '.substr((string) $i->survenu_le, 0, 16).' (gravité '.$i->gravite.').'."\n".$i->description, 0, 5000),
                'date_demande' => now()->toDateString(),
            ]);
            $avant = $i->getAttributes();
            $i->forceFill(['ticket_id' => $ticket->id, 'statut' => $i->statut === 'ouvert' ? 'suivi' : $i->statut])->save();
            $this->auditer($societe, (int) $i->id, 'update', $avant, $i->getAttributes());
            return $i;
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function annoter(?string $existant, string $texte, User $acteur): string
    {
        $ligne = '['.now()->format('Y-m-d H:i').' '.mb_substr((string) (DB::table('users')->where('id', $acteur->id)->value('nom') ?? 'Utilisateur'), 0, 40).'] '.$texte;
        return mb_substr($existant === null || trim($existant) === '' ? $ligne : $existant."\n".$ligne, 0, 20000);
    }

    private function dateHeure(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($valeur));
            if ($d !== false && $d->format($format) === trim($valeur)) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function texte(mixed $v, int $max, string $champ): ?string
    {
        $t = trim((string) ($v ?? ''));
        if (mb_strlen($t) > $max) {
            throw ValidationException::withMessages([$champ => $max.' caractères maximum.']);
        }
        return $t === '' ? null : $t;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'incidents_031', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
