<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\InterventionService;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\CalculPlanning029 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning des techniciens. Règle : un technicien ne peut pas avoir deux interventions PLANIFIÉES qui se chevauchent,
 * toutes sociétés confondues (un prestataire sert plusieurs sociétés) ; le détail d'une autre société n'est jamais révélé.
 */
final class PlanningTechniciens029
{
    public const DEBUT_JOURNEE = '09:00:00';
    public const FIN_JOURNEE = '18:00:00';

    /** Première intervention planifiée du technicien qui chevauche [début, début + durée), hors $exclure. */
    public function conflit(?int $technicien, string $debut, int $dureeMin, ?int $exclure = null): ?object
    {
        if ($technicien === null) {
            return null;
        }
        $debut = CarbonImmutable::parse($debut)->format('Y-m-d H:i:s');
        $q = DB::table('interventions_services as i')->join('tickets_services as t', 't.id', '=', 'i.ticket_id')
            ->where('i.technicien_id', $technicien)->where('i.statut', 'planifiee')
            ->where('i.date_prevue', '<', Calcul::fin($debut, $dureeMin))
            ->whereRaw('DATE_ADD(i.date_prevue, INTERVAL i.duree_prevue_min MINUTE) > ?', [$debut]);
        if ($exclure !== null) {
            $q->where('i.id', '!=', $exclure);
        }
        return $q->orderBy('i.date_prevue')->first(['i.id', 'i.societe_id', 'i.date_prevue', 'i.duree_prevue_min', 't.reference']);
    }

    public function messageConflit(int $societe, object $c): string
    {
        $plage = CarbonImmutable::parse((string) $c->date_prevue)->format('H:i').' à '.CarbonImmutable::parse(Calcul::fin((string) $c->date_prevue, (int) $c->duree_prevue_min))->format('H:i');
        $jour = CarbonImmutable::parse((string) $c->date_prevue)->format('d/m/Y');
        return (int) $c->societe_id === $societe
            ? 'Le technicien est déjà planifié sur le ticket '.$c->reference.' le '.$jour.' de '.$plage.'.'
            : 'Le technicien est déjà planifié sur une intervention d’une autre société le '.$jour.' de '.$plage.'.';
    }

    /** Premier créneau libre à partir de 9 h le jour demandé (puis les jours suivants), dans la journée de 9 h à 18 h. */
    public function prochainCreneauLibre(?int $technicien, string $jour, int $dureeMin): string
    {
        $candidat = CarbonImmutable::parse($jour.' '.self::DEBUT_JOURNEE);
        if ($technicien === null) {
            return $candidat->format('Y-m-d H:i:s');
        }
        for ($essai = 0; $essai < 300; $essai++) {
            $finJournee = CarbonImmutable::parse($candidat->toDateString().' '.self::FIN_JOURNEE);
            if ($dureeMin <= 540 && $candidat->addMinutes($dureeMin) > $finJournee) {
                $candidat = CarbonImmutable::parse($candidat->addDay()->toDateString().' '.self::DEBUT_JOURNEE);
                continue;
            }
            $c = $this->conflit($technicien, $candidat->format('Y-m-d H:i:s'), $dureeMin);
            if ($c === null) {
                return $candidat->format('Y-m-d H:i:s');
            }
            $candidat = Calcul::arrondirQuartHeure(CarbonImmutable::parse(Calcul::fin((string) $c->date_prevue, (int) $c->duree_prevue_min)));
        }
        throw ValidationException::withMessages(['date_prevue' => 'Aucun créneau libre trouvé pour ce technicien.']);
    }

    /** @return \Illuminate\Support\Collection<int, object> membres de la société active */
    public function techniciens()
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id(Auth::user()))
            ->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }

    /** @param array{date_prevue?: string, technicien_id?: mixed, duree_prevue_min?: mixed} $d */
    public function deplacer(User $acteur, int $interventionId, array $d): InterventionService
    {
        abort_unless(AccesOperations::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        InterventionService::query()->findOrFail($interventionId); // 404 d'abord : une intervention d'une autre société n'existe pas
        $date = $this->dateHeure((string) ($d['date_prevue'] ?? ''));
        if (substr($date, 0, 10) < now()->toDateString()) {
            throw ValidationException::withMessages(['date_prevue' => 'Une intervention ne se déplace pas dans le passé.']);
        }
        $tech = ($d['technicien_id'] ?? null) === null || $d['technicien_id'] === '' ? null : (int) $d['technicien_id'];
        if ($tech !== null && ! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $tech)->exists()) {
            throw ValidationException::withMessages(['technicien_id' => 'Technicien introuvable dans cette société.']);
        }
        $duree = (int) ($d['duree_prevue_min'] ?? 60);
        if ($duree < 15 || $duree > 720) {
            throw ValidationException::withMessages(['duree_prevue_min' => 'Durée entre 15 et 720 minutes.']);
        }
        return DB::transaction(function () use ($societe, $interventionId, $date, $tech, $duree): InterventionService {
            $i = InterventionService::query()->whereKey($interventionId)->lockForUpdate()->firstOrFail();
            if ($i->statut !== 'planifiee') {
                throw ValidationException::withMessages(['intervention' => 'Seule une intervention planifiée se déplace.']);
            }
            $avant = $i->getAttributes();
            $i->forceFill(['date_prevue' => $date, 'technicien_id' => $tech, 'duree_prevue_min' => $duree]);
            if ($i->isDirty()) {
                $i->save(); // l'observateur de planning refuse tout chevauchement
                DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'interventions_services', 'row_id' => (int) $i->id,
                    'action' => 'update', 'avant' => json_encode(['date_prevue' => $avant['date_prevue'], 'technicien_id' => $avant['technicien_id'], 'duree_prevue_min' => $avant['duree_prevue_min']], JSON_THROW_ON_ERROR),
                    'apres' => json_encode(['date_prevue' => $date, 'technicien_id' => $tech, 'duree_prevue_min' => $duree, 'replanifiee' => true], JSON_THROW_ON_ERROR)]);
            }
            return $i;
        });
    }

    /**
     * Semaine de planning de la société active : une ligne par technicien (et « non affectées »), une colonne par jour.
     *
     * @return array{semaine: array<string, mixed>, lignes: list<array<string, mixed>>, conflits: int, total: int}
     */
    public function semaine(string $date, ?int $technicienId = null): array
    {
        $semaine = Calcul::semaine($date);
        $t = 'interventions_services';
        $q = InterventionService::query()
            ->join('tickets_services as tk', 'tk.id', '=', $t.'.ticket_id')
            ->join('clients as c', 'c.id', '=', 'tk.client_id')
            ->leftJoin('sites_clients as s', 's.id', '=', 'tk.site_client_id')
            ->whereIn($t.'.statut', ['planifiee', 'terminee'])
            ->whereBetween($t.'.date_prevue', [$semaine['debut'].' 00:00:00', $semaine['fin'].' 23:59:59'])
            ->select($t.'.id', $t.'.ticket_id', $t.'.technicien_id', $t.'.date_prevue', $t.'.duree_prevue_min', $t.'.statut',
                'tk.reference', 'tk.objet', 'tk.type', 'tk.priorite', 'c.nom as client_nom', 's.nom as site_nom')
            ->orderBy($t.'.date_prevue')->orderBy($t.'.id');
        if ($technicienId !== null) {
            $q->where($t.'.technicien_id', $technicienId);
        }
        $parTech = [];
        foreach ($q->get() as $r) {
            $debut = CarbonImmutable::parse((string) $r->date_prevue);
            $parTech[$r->technicien_id === null ? 0 : (int) $r->technicien_id][] = [
                'id' => (int) $r->id, 'ticket_id' => (int) $r->ticket_id, 'reference' => $r->reference, 'objet' => $r->objet, 'type' => $r->type,
                'priorite' => $r->priorite, 'client' => $r->client_nom, 'site' => $r->site_nom, 'statut' => $r->statut,
                'jour' => $debut->toDateString(), 'debut' => $debut->format('Y-m-d H:i:s'), 'duree' => (int) $r->duree_prevue_min,
                'heure_debut' => $debut->format('H:i'), 'heure_fin' => $debut->addMinutes((int) $r->duree_prevue_min)->format('H:i'), 'conflit' => false];
        }
        $conflits = 0;
        foreach ($parTech as $id => &$cellules) {
            if ($id === 0) {
                continue;
            }
            foreach ($cellules as $i => $a) {
                foreach ($cellules as $j => $b) {
                    if ($i < $j && $a['statut'] === 'planifiee' && $b['statut'] === 'planifiee' && Calcul::chevauche($a['debut'], $a['duree'], $b['debut'], $b['duree'])) {
                        $cellules[$i]['conflit'] = $cellules[$j]['conflit'] = true;
                    }
                }
            }
            $conflits += count(array_filter($cellules, static fn (array $c): bool => $c['conflit']));
        }
        unset($cellules);
        $lignes = [];
        $total = 0;
        foreach ($this->techniciens() as $tech) {
            if ($technicienId !== null && (int) $tech->id !== $technicienId) {
                continue;
            }
            $lignes[] = $this->ligne((int) $tech->id, (string) $tech->nom, $parTech[(int) $tech->id] ?? [], $semaine['jours']);
            $total += count($parTech[(int) $tech->id] ?? []);
        }
        if ($technicienId === null && isset($parTech[0])) {
            $lignes[] = $this->ligne(0, 'Non affectées', $parTech[0], $semaine['jours']);
            $total += count($parTech[0]);
        }
        return ['semaine' => $semaine, 'lignes' => $lignes, 'conflits' => $conflits, 'total' => $total];
    }

    /** @param list<array<string, mixed>> $cellules @param list<string> $jours @return array<string, mixed> */
    private function ligne(int $id, string $nom, array $cellules, array $jours): array
    {
        $parJour = array_fill_keys($jours, []);
        foreach ($cellules as $c) {
            $parJour[$c['jour']][] = $c;
        }
        return ['technicien_id' => $id === 0 ? null : $id, 'nom' => $nom, 'jours' => $parJour, 'nombre' => count($cellules)];
    }

    private function dateHeure(string $valeur): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, $valeur);
            if ($d !== false && $d->format($format) === $valeur) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages(['date_prevue' => 'Date et heure invalides.']);
    }
}
