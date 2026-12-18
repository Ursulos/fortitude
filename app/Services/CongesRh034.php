<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Conge034;
use App\Models\Salarie034;
use App\Models\User;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use App\Support\ValidationDates034;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Congés. Demander : direction et juridique (RH). Décider (approuver, refuser) : direction. Annuler : RH ou direction.
 * Jours comptés en jours ouvrables (lundi au samedi) ; les jours fériés ne sont pas déduits automatiquement : le nombre de jours
 * peut être réduit à la saisie (par pas d'un demi-jour). Un congé ne chevauche jamais deux années civiles. Aucun détail médical.
 */
final class CongesRh034
{
    public const TYPES = ['annuel' => 'Congé annuel', 'maladie' => 'Maladie', 'maternite' => 'Maternité', 'paternite' => 'Paternité', 'permission' => 'Permission exceptionnelle',
        'sans_solde' => 'Sans solde', 'autre' => 'Autre'];
    public const STATUTS = ['demande' => 'Demandé', 'approuve' => 'Approuvé', 'refuse' => 'Refusé', 'annule' => 'Annulé'];
    public const DUREE_MAX_JOURS = 180;
    public const ANCIENNETE_MAX_JOURS = 90;
    public const HORIZON_MAX_JOURS = 400;

    /** @param array{statut?: ?string, salarie_id?: mixed, annee?: mixed, type?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'conges_034';
        $q = Conge034::query()->join('salaries_034 as s', 's.id', '=', $t.'.salarie_id')
            ->leftJoin('users as u', 'u.id', '=', $t.'.decide_par')
            ->select($t.'.*', 's.matricule', 's.nom as salarie_nom', 's.prenom as salarie_prenom', 'u.nom as decideur_nom');
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['type'])) {
            $q->where($t.'.type', $f['type']);
        }
        if (! empty($f['salarie_id'])) {
            $q->where($t.'.salarie_id', (int) $f['salarie_id']);
        }
        if (! empty($f['annee'])) {
            $q->whereYear($t.'.debut', (int) $f['annee']);
        }

        return $q->orderByRaw("FIELD($t.statut, 'demande', 'approuve', 'refuse', 'annule')")->orderByDesc($t.'.debut')->orderByDesc($t.'.id');
    }

    public function joursOuvrables(CarbonImmutable $debut, CarbonImmutable $fin): int
    {
        $n = 0;
        for ($j = $debut; $j <= $fin; $j = $j->addDay()) {
            if ($j->dayOfWeekIso !== 7) {
                $n++;
            }
        }

        return $n;
    }

    /** Droit annuel de l'année civile, proratisé l'année d'entrée et l'année de sortie (arrondi au demi-jour inférieur). */
    public function droitAnnuel(Salarie034 $s, int $annee): float
    {
        $debutAnnee = CarbonImmutable::create($annee, 1, 1)->startOfDay();
        $finAnnee = CarbonImmutable::create($annee, 12, 31)->startOfDay();
        $entree = CarbonImmutable::parse((string) $s->date_entree)->startOfDay();
        $sortie = $s->date_sortie === null ? null : CarbonImmutable::parse((string) $s->date_sortie)->startOfDay();
        $debut = $entree > $debutAnnee ? $entree : $debutAnnee;
        $fin = ($sortie !== null && $sortie < $finAnnee) ? $sortie : $finAnnee;
        if ($debut > $fin) {
            return 0.0;
        }
        $joursAnnee = $debutAnnee->isLeapYear() ? 366 : 365;
        $jours = (int) $debut->diffInDays($fin) + 1;
        if ($jours >= $joursAnnee) {
            return (float) $s->conges_annuels_jours;
        }

        return floor(((int) $s->conges_annuels_jours) * $jours / $joursAnnee * 2) / 2;
    }

    /** @return array{droit: float, pris: float, en_attente: float, disponible: float} */
    public function solde(Salarie034 $s, int $annee, ?int $exclureId = null): array
    {
        $base = Conge034::query()->where('salarie_id', $s->id)->where('type', 'annuel')->whereYear('debut', $annee);
        if ($exclureId !== null) {
            $base->where('id', '!=', $exclureId);
        }
        $pris = (float) (clone $base)->where('statut', 'approuve')->sum('jours');
        $attente = (float) (clone $base)->where('statut', 'demande')->sum('jours');
        $droit = $this->droitAnnuel($s, $annee);

        return ['droit' => $droit, 'pris' => $pris, 'en_attente' => $attente, 'disponible' => $droit - $pris - $attente];
    }

    /** @param array<string, mixed> $d salarie_id, type, debut, fin, jours?, motif? */
    public function demander(User $acteur, array $d): Conge034
    {
        $this->exigerRh($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): Conge034 {
            $s = Salarie034::query()->whereKey((int) ($d['salarie_id'] ?? 0))->lockForUpdate()->first();
            if ($s === null) {
                throw ValidationException::withMessages(['salarie_id' => 'Salarié introuvable dans cette société.']);
            }
            if ($s->statut !== 'actif') {
                throw ValidationException::withMessages(['salarie_id' => 'Seul un salarié actif peut avoir une demande de congé.']);
            }
            $type = (string) ($d['type'] ?? '');
            if (! array_key_exists($type, self::TYPES)) {
                throw ValidationException::withMessages(['type' => 'Type de congé inconnu.']);
            }
            $debut = ValidationDates034::jour($d['debut'] ?? null, 'debut', true);
            $fin = ValidationDates034::jour($d['fin'] ?? null, 'fin', true);
            $aujourdhui = CarbonImmutable::now()->startOfDay();
            if ($fin < $debut) {
                throw ValidationException::withMessages(['fin' => 'La fin ne peut pas précéder le début.']);
            }
            if ($debut->year !== $fin->year) {
                throw ValidationException::withMessages(['fin' => 'Un congé ne peut pas chevaucher deux années : saisissez deux demandes.']);
            }
            if ($debut < $aujourdhui->subDays(self::ANCIENNETE_MAX_JOURS)) {
                throw ValidationException::withMessages(['debut' => 'Un congé commencé il y a plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se saisit plus.']);
            }
            if ($fin > $aujourdhui->addDays(self::HORIZON_MAX_JOURS)) {
                throw ValidationException::withMessages(['fin' => 'Congé trop lointain ('.self::HORIZON_MAX_JOURS.' jours maximum).']);
            }
            if ((int) $debut->diffInDays($fin) + 1 > self::DUREE_MAX_JOURS) {
                throw ValidationException::withMessages(['fin' => 'Durée maximale : '.self::DUREE_MAX_JOURS.' jours.']);
            }
            if ($debut < CarbonImmutable::parse((string) $s->date_entree)->startOfDay()) {
                throw ValidationException::withMessages(['debut' => 'Le congé ne peut pas précéder l’entrée du salarié.']);
            }
            $ouvrables = $this->joursOuvrables($debut, $fin);
            if ($ouvrables < 1) {
                throw ValidationException::withMessages(['debut' => 'La période ne contient aucun jour ouvrable (dimanches uniquement).']);
            }
            $jours = (float) $ouvrables;
            $saisi = trim((string) ($d['jours'] ?? ''));
            if ($saisi !== '') {
                $valeur = str_replace(',', '.', $saisi);
                if (! preg_match('/^\d{1,3}(\.[05])?$/', $valeur) || (float) $valeur <= 0 || (float) $valeur > $ouvrables) {
                    throw ValidationException::withMessages(['jours' => 'Nombre de jours invalide : entre 0,5 et '.$ouvrables.' (jours ouvrables de la période), par pas de 0,5.']);
                }
                $jours = (float) $valeur;
            }
            $motif = trim((string) ($d['motif'] ?? ''));
            if (mb_strlen($motif) > 300) {
                throw ValidationException::withMessages(['motif' => 'Motif : 300 caractères maximum.']);
            }
            $this->verifierChevauchement((int) $s->id, $debut, $fin, null);
            if ($type === 'annuel') {
                $solde = $this->solde($s, (int) $debut->year);
                if ($jours > $solde['disponible']) {
                    throw ValidationException::withMessages(['jours' => 'Solde insuffisant : '.$this->nombre($solde['disponible']).' jour(s) disponible(s) en '.$debut->year.'.']);
                }
            }
            $c = Conge034::query()->create(['salarie_id' => $s->id, 'type' => $type, 'debut' => $debut->format('Y-m-d'), 'fin' => $fin->format('Y-m-d'), 'jours' => $jours,
                'statut' => 'demande', 'motif' => $motif === '' ? null : $motif, 'created_by' => $acteur->id]);
            $c->refresh();
            $this->auditer($societe, (int) $c->id, 'create', null, $c->getAttributes());

            return $c;
        });
    }

    public function decider(User $acteur, int $id, string $decision, ?string $motif): Conge034
    {
        abort_unless(AccesRh034::decider($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        if (! in_array($decision, ['approuve', 'refuse'], true)) {
            throw ValidationException::withMessages(['decision' => 'Décision inconnue.']);
        }
        $motif = trim((string) $motif);
        if ($decision === 'refuse' && mb_strlen($motif) < 3) {
            throw ValidationException::withMessages(['motif_decision' => 'Le motif du refus est obligatoire (3 caractères minimum).']);
        }
        if (mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_decision' => 'Motif : 300 caractères maximum.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $id, $decision, $motif): Conge034 {
            $c = Conge034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($c->statut !== 'demande') {
                throw ValidationException::withMessages(['statut' => 'Cette demande a déjà été traitée.']);
            }
            $s = Salarie034::query()->whereKey($c->salarie_id)->lockForUpdate()->firstOrFail();
            if ($decision === 'approuve') {
                if ($s->statut !== 'actif') {
                    throw ValidationException::withMessages(['statut' => 'Le salarié n’est plus actif.']);
                }
                $debut = CarbonImmutable::parse((string) $c->debut);
                $fin = CarbonImmutable::parse((string) $c->fin);
                $this->verifierChevauchement((int) $s->id, $debut, $fin, (int) $c->id, true);
                if ($c->type === 'annuel') {
                    $solde = $this->solde($s, (int) $debut->year, (int) $c->id);
                    if ((float) $c->jours > $solde['disponible']) {
                        throw ValidationException::withMessages(['statut' => 'Solde insuffisant : '.$this->nombre($solde['disponible']).' jour(s) disponible(s).']);
                    }
                }
            }
            $avant = $c->getAttributes();
            $c->forceFill(['statut' => $decision, 'decide_par' => $acteur->id, 'decide_le' => now(), 'motif_decision' => $motif === '' ? null : $motif])->save();
            $this->auditer($societe, (int) $c->id, 'update', $avant, $c->getAttributes());

            return $c;
        });
    }

    public function annuler(User $acteur, int $id, ?string $motif): Conge034
    {
        $this->exigerRh($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_annulation' => 'Motif d’annulation obligatoire (3 à 300 caractères).']);
        }

        return DB::transaction(function () use ($societe, $id, $motif): Conge034 {
            $c = Conge034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! in_array($c->statut, ['demande', 'approuve'], true)) {
                throw ValidationException::withMessages(['statut' => 'Seule une demande ou un congé approuvé peut être annulé.']);
            }
            if ($c->statut === 'approuve' && (string) $c->debut <= now()->toDateString()) {
                throw ValidationException::withMessages(['statut' => 'Un congé approuvé déjà commencé ne s’annule plus.']);
            }
            $avant = $c->getAttributes();
            $c->forceFill(['statut' => 'annule', 'motif_decision' => $motif])->save();
            $this->auditer($societe, (int) $c->id, 'update', $avant, $c->getAttributes());

            return $c;
        });
    }

    private function verifierChevauchement(int $salarieId, CarbonImmutable $debut, CarbonImmutable $fin, ?int $exclureId, bool $approuvesSeulement = false): void
    {
        $q = Conge034::query()->where('salarie_id', $salarieId)->whereIn('statut', $approuvesSeulement ? ['approuve'] : ['demande', 'approuve'])
            ->where('debut', '<=', $fin->format('Y-m-d'))->where('fin', '>=', $debut->format('Y-m-d'));
        if ($exclureId !== null) {
            $q->where('id', '!=', $exclureId);
        }
        if ($q->exists()) {
            throw ValidationException::withMessages(['debut' => 'Cette période chevauche un autre congé de ce salarié.']);
        }
    }

    private function exigerRh(User $acteur): void
    {
        abort_unless(AccesRh034::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function nombre(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ' '), '0'), ',') ?: '0';
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'conges_034', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
