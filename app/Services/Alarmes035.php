<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AbonneAlarme035;
use App\Models\ActionAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\User;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Traitement des alarmes : réception, prise en charge, levée de doute (appels), intervention, clôture.
 * Chaque étape est inscrite au journal de l'alarme (historique non modifiable). Une fausse alarme ne se clôture qu'après une
 * vérification établie (contact ou site joint) ; une alarme confirmée exige une intervention demandée.
 */
final class Alarmes035
{
    public const DOUBLON_MINUTES = 10;
    public const SAISIE_MAX_HEURES = 48;

    /** @param array{statut?: ?string, type?: ?string, resultat?: ?string, abonne_id?: mixed, du?: ?string, au?: ?string, ouvertes?: mixed} $f */
    public function liste(array $f): Builder
    {
        $t = 'alarmes_035';
        $q = Alarme035::query()->join('abonnes_alarme_035 as a', 'a.id', '=', $t.'.abonne_id')->join('sites_clients as s', 's.id', '=', 'a.site_client_id')
            ->join('clients as c', 'c.id', '=', 's.client_id')->leftJoin('users as u', 'u.id', '=', $t.'.operateur_id')
            ->select($t.'.*', 'a.numero_abonne', 's.nom as site_nom', 's.ville', 'c.nom as client_nom', 'u.nom as operateur_nom');
        foreach (['statut', 'type', 'resultat'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($t.'.'.$champ, $f[$champ]);
            }
        }
        if (! empty($f['abonne_id'])) {
            $q->where($t.'.abonne_id', (int) $f['abonne_id']);
        }
        if (! empty($f['ouvertes'])) {
            $q->where($t.'.statut', '!=', 'cloturee');
        }
        if (! empty($f['du'])) {
            $q->where($t.'.recu_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.recu_le', '<=', $f['au'].' 23:59:59');
        }

        return $q->orderByDesc($t.'.recu_le')->orderByDesc($t.'.id');
    }

    /** File de traitement : alarmes ouvertes, les plus urgentes puis les plus anciennes d'abord. */
    public function file(): Builder
    {
        return $this->liste(['ouvertes' => 1])->reorder()->orderBy('alarmes_035.priorite')->orderBy('alarmes_035.recu_le')->orderBy('alarmes_035.id');
    }

    /** @return array{alarme: object, journal: \Illuminate\Support\Collection, contacts: \Illuminate\Support\Collection} */
    public function detail(int $id): array
    {
        $alarme = $this->liste([])->where('alarmes_035.id', $id)->addSelect('a.consignes_operateur', 'a.transmetteur_reference', 's.adresse', 'a.id as abonne_ref')->first();
        abort_if($alarme === null, 404);
        $journal = ActionAlarme035::query()->leftJoin('users as u', 'u.id', '=', 'actions_alarme_035.user_id')->leftJoin('contacts_urgence_035 as ct', 'ct.id', '=', 'actions_alarme_035.contact_id')
            ->where('alarme_id', $id)->orderBy('horodatage')->orderBy('actions_alarme_035.id')
            ->get(['actions_alarme_035.*', 'u.nom as user_nom', 'ct.nom as contact_nom', 'ct.telephone as contact_telephone']);
        $contacts = ContactUrgence035::query()->where('abonne_id', $alarme->abonne_id)->where('actif', 1)->orderBy('ordre')->get();

        return ['alarme' => $alarme, 'journal' => $journal, 'contacts' => $contacts];
    }

    /** @param array<string, mixed> $d abonne_id, type, zone?, recu_le? */
    public function recevoir(User $acteur, array $d): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): Alarme035 {
            $a = AbonneAlarme035::query()->whereKey((int) ($d['abonne_id'] ?? 0))->lockForUpdate()->first();
            if ($a === null) {
                throw ValidationException::withMessages(['abonne_id' => 'Abonné introuvable dans cette société.']);
            }
            if ($a->statut !== 'actif') {
                throw ValidationException::withMessages(['abonne_id' => 'Abonnement '.mb_strtolower(CatalogueAlarmes035::STATUTS_ABONNE[$a->statut]).' : alarme non acceptée.']);
            }
            $type = (string) ($d['type'] ?? '');
            if (! array_key_exists($type, CatalogueAlarmes035::TYPES)) {
                throw ValidationException::withMessages(['type' => 'Type d’alarme inconnu.']);
            }
            $zone = trim((string) ($d['zone'] ?? ''));
            if (mb_strlen($zone) > 60) {
                throw ValidationException::withMessages(['zone' => 'Zone : 60 caractères maximum.']);
            }
            $maintenant = CarbonImmutable::now();
            $recu = $this->dateHeure($d['recu_le'] ?? null, 'recu_le') ?? $maintenant;
            if ($recu > $maintenant->addMinutes(5)) {
                throw ValidationException::withMessages(['recu_le' => 'La réception ne peut pas être dans le futur.']);
            }
            if ($recu < $maintenant->subHours(self::SAISIE_MAX_HEURES)) {
                throw ValidationException::withMessages(['recu_le' => 'Une alarme reçue il y a plus de '.self::SAISIE_MAX_HEURES.' heures ne se saisit plus.']);
            }
            $ouverte = Alarme035::query()->where('abonne_id', $a->id)->where('type', $type)->where('statut', '!=', 'cloturee')
                ->where('recu_le', '>=', $recu->subMinutes(self::DOUBLON_MINUTES)->format('Y-m-d H:i:s'))->value('id');
            if ($ouverte !== null) {
                throw ValidationException::withMessages(['type' => 'Une alarme du même type est déjà ouverte pour ce site (n° '.$ouverte.').']);
            }
            $priorite = CatalogueAlarmes035::PRIORITES[$type];
            $al = Alarme035::query()->create(['abonne_id' => $a->id, 'type' => $type, 'zone' => $zone === '' ? null : $zone, 'source' => 'manuelle', 'priorite' => $priorite,
                'delai_cible_secondes' => CatalogueAlarmes035::DELAIS_CIBLES[$priorite], 'recu_le' => $recu->format('Y-m-d H:i:s'), 'statut' => 'nouvelle', 'created_by' => $acteur->id]);
            $al->refresh();
            $this->auditer($societe, (int) $al->id, 'create', null, $al->getAttributes());

            return $al;
        });
    }

    public function prendreEnCharge(User $acteur, int $id): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $id): Alarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut !== 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est déjà prise en charge.']);
            }
            $maintenant = CarbonImmutable::now();
            $priseLe = $maintenant < CarbonImmutable::parse((string) $al->recu_le) ? CarbonImmutable::parse((string) $al->recu_le) : $maintenant;
            $avant = $al->getAttributes();
            $al->forceFill(['statut' => 'en_traitement', 'operateur_id' => $acteur->id, 'prise_en_charge_le' => $priseLe->format('Y-m-d H:i:s')])->save();
            $this->journal($societe, (int) $al->id, 'prise_en_charge', $acteur, null, null, null, $priseLe);
            $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());

            return $al;
        });
    }

    /** @param array<string, mixed> $d type, contact_id?, resultat?, commentaire? */
    public function journaliser(User $acteur, int $id, array $d): ActionAlarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $type = (string) ($d['type'] ?? '');
        if (! in_array($type, CatalogueAlarmes035::ACTIONS_SAISIES, true)) {
            throw ValidationException::withMessages(['type' => 'Action inconnue.']);
        }
        $commentaire = trim((string) ($d['commentaire'] ?? ''));
        if (mb_strlen($commentaire) > 500) {
            throw ValidationException::withMessages(['commentaire' => 'Commentaire : 500 caractères maximum.']);
        }
        $resultat = trim((string) ($d['resultat'] ?? ''));

        return DB::transaction(function () use ($acteur, $societe, $id, $type, $commentaire, $resultat, $d): ActionAlarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut === 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Prenez d’abord l’alarme en charge.']);
            }
            if ($al->statut === 'cloturee') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est clôturée.']);
            }
            $contactId = null;
            if (in_array($type, ['appel_contact', 'appel_site'], true)) {
                if (! array_key_exists($resultat, CatalogueAlarmes035::RESULTATS_APPEL)) {
                    throw ValidationException::withMessages(['resultat' => 'Résultat de l’appel obligatoire.']);
                }
                if ($type === 'appel_contact') {
                    $contactId = (int) ($d['contact_id'] ?? 0);
                    if (! ContactUrgence035::query()->whereKey($contactId)->where('abonne_id', $al->abonne_id)->where('actif', 1)->exists()) {
                        throw ValidationException::withMessages(['contact_id' => 'Contact actif introuvable pour ce site.']);
                    }
                }
            } else {
                $resultat = '';
                if ($commentaire === '' || mb_strlen($commentaire) < 3) {
                    throw ValidationException::withMessages(['commentaire' => 'Commentaire obligatoire pour cette action.']);
                }
            }
            $avant = $al->getAttributes();
            $maj = [];
            if ($type === 'intervention') {
                $maj = ['statut' => 'intervention', 'intervention_demandee_le' => $al->intervention_demandee_le ?? now()];
            } elseif (in_array($type, ['appel_contact', 'appel_site'], true) && $al->statut === 'en_traitement') {
                $maj = ['statut' => 'levee_doute'];
            }
            $action = $this->journal($societe, (int) $al->id, $type, $acteur, $contactId, $resultat === '' ? null : $resultat, $commentaire === '' ? null : $commentaire);
            if ($maj !== []) {
                $al->forceFill($maj)->save();
                $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());
            }

            return $action;
        });
    }

    public function cloturer(User $acteur, int $id, string $resultat, ?string $commentaire): Alarme035
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($resultat, CatalogueAlarmes035::RESULTATS)) {
            throw ValidationException::withMessages(['resultat' => 'Résultat de clôture inconnu.']);
        }
        $commentaire = trim((string) $commentaire);
        if (mb_strlen($commentaire) < 3 || mb_strlen($commentaire) > 500) {
            throw ValidationException::withMessages(['commentaire_cloture' => 'Commentaire de clôture obligatoire (3 à 500 caractères).']);
        }

        return DB::transaction(function () use ($acteur, $societe, $id, $resultat, $commentaire): Alarme035 {
            $al = Alarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($al->statut === 'nouvelle') {
                throw ValidationException::withMessages(['statut' => 'Prenez d’abord l’alarme en charge.']);
            }
            if ($al->statut === 'cloturee') {
                throw ValidationException::withMessages(['statut' => 'Cette alarme est déjà clôturée.']);
            }
            $actions = ActionAlarme035::query()->where('alarme_id', $al->id);
            if ($resultat === 'fausse_alarme' && ! (clone $actions)->whereIn('type', ['appel_contact', 'appel_site'])->whereIn('resultat', ['joint', 'mot_de_passe_correct'])->exists()) {
                throw ValidationException::withMessages(['resultat' => 'Une fausse alarme exige une vérification : un appel ayant joint le site ou un contact.']);
            }
            if ($resultat === 'alarme_confirmee' && ! (clone $actions)->where('type', 'intervention')->exists()) {
                throw ValidationException::withMessages(['resultat' => 'Une alarme confirmée exige une intervention demandée.']);
            }
            $maintenant = CarbonImmutable::now();
            $clotureLe = $maintenant < CarbonImmutable::parse((string) $al->prise_en_charge_le) ? CarbonImmutable::parse((string) $al->prise_en_charge_le) : $maintenant;
            $avant = $al->getAttributes();
            $al->forceFill(['statut' => 'cloturee', 'resultat' => $resultat, 'commentaire_cloture' => $commentaire, 'cloture_le' => $clotureLe->format('Y-m-d H:i:s')])->save();
            $this->journal($societe, (int) $al->id, 'cloture', $acteur, null, null, CatalogueAlarmes035::RESULTATS[$resultat].' — '.$commentaire, $clotureLe);
            $this->auditer($societe, (int) $al->id, 'update', $avant, $al->getAttributes());

            return $al;
        });
    }

    private function journal(int $societe, int $alarmeId, string $type, User $acteur, ?int $contactId, ?string $resultat, ?string $commentaire, ?CarbonImmutable $le = null): ActionAlarme035
    {
        return ActionAlarme035::query()->create(['alarme_id' => $alarmeId, 'horodatage' => ($le ?? CarbonImmutable::now())->format('Y-m-d H:i:s'), 'type' => $type,
            'contact_id' => $contactId, 'resultat' => $resultat, 'commentaire' => $commentaire === null ? null : mb_substr($commentaire, 0, 500), 'user_id' => $acteur->id]);
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesAlarmes035::traiter($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function dateHeure(mixed $v, string $champ): ?CarbonImmutable
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            try {
                $d = CarbonImmutable::createFromFormat('!'.$format, $s);
            } catch (\Throwable) {
                continue;
            }
            if ($d instanceof CarbonImmutable && $d->format($format) === $s) {
                return $d;
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'alarmes_035', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
