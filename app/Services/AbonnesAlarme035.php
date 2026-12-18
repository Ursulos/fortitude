<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AbonneAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\ContratClient;
use App\Models\SiteClient;
use App\Models\User;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use App\Support\SocieteActive;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Abonnés de la télésurveillance (un site client surveillé par abonné), contacts d'urgence ordonnés et mot de passe verbal.
 * Le mot de passe verbal est chiffré au repos, jamais écrit dans l'audit, les listes ou les exports ; chaque affichage est tracé.
 */
final class AbonnesAlarme035
{
    public const CONTACTS_MAX = 10;
    public const MOT_DE_PASSE_MIN = 4;
    public const MOT_DE_PASSE_MAX = 40;

    /** @param array{statut?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'abonnes_alarme_035';
        $q = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', $t.'.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->select($t.'.id', $t.'.numero_abonne', $t.'.statut', $t.'.transmetteur_reference', $t.'.consignes_operateur', $t.'.site_client_id', $t.'.contrat_id', 's.nom as site_nom', 's.adresse', 's.ville', 'c.nom as client_nom')
            ->selectRaw("($t.mot_de_passe_chiffre IS NOT NULL) AS mot_de_passe_defini")
            ->selectRaw("EXISTS(SELECT 1 FROM alarmes_035 al WHERE al.abonne_id = $t.id AND al.statut <> 'cloturee') AS alarme_ouverte");
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where($t.'.numero_abonne', 'like', $terme)->orWhere('s.nom', 'like', $terme)->orWhere('c.nom', 'like', $terme)->orWhere('s.ville', 'like', $terme));
        }

        return $q->orderByRaw("FIELD($t.statut, 'actif', 'suspendu', 'resilie')")->orderBy('c.nom')->orderBy('s.nom')->orderBy($t.'.id');
    }

    /** @param array<string, mixed> $d site_client_id, numero_abonne, contrat_id?, transmetteur_reference?, consignes_operateur? */
    public function creer(User $acteur, array $d): AbonneAlarme035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        $site = SiteClient::query()->whereKey((int) ($d['site_client_id'] ?? 0))->first();
        if ($site === null || ! (bool) $site->actif) {
            throw ValidationException::withMessages(['site_client_id' => 'Site client introuvable ou inactif dans cette société.']);
        }
        if (AbonneAlarme035::query()->where('site_client_id', $site->id)->exists()) {
            throw ValidationException::withMessages(['site_client_id' => 'Ce site est déjà un abonné de la télésurveillance.']);
        }
        $v = $this->normaliser($d, $societe, null, (int) $site->client_id);

        return DB::transaction(function () use ($acteur, $societe, $site, $v): AbonneAlarme035 {
            $a = AbonneAlarme035::query()->create($v + ['site_client_id' => $site->id, 'statut' => 'actif', 'created_by' => $acteur->id]);
            $a->refresh();
            $this->auditer($societe, (int) $a->id, 'create', null, $this->visible($a));

            return $a;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): AbonneAlarme035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): AbonneAlarme035 {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $clientId = (int) SiteClient::query()->whereKey($a->site_client_id)->value('client_id');
            $v = $this->normaliser($d, $societe, $a, $clientId);
            $avant = $this->visible($a);
            $a->fill($v);
            if ($a->isDirty()) {
                $a->save();
                $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
            }

            return $a;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut): void
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, CatalogueAlarmes035::STATUTS_ABONNE)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut): void {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($a->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’abonné est déjà dans cet état.']);
            }
            if ($statut !== 'actif' && Alarme035::query()->where('abonne_id', $a->id)->where('statut', '!=', 'cloturee')->exists()) {
                throw ValidationException::withMessages(['statut' => 'Clôturez d’abord les alarmes ouvertes de ce site.']);
            }
            $avant = $this->visible($a);
            $a->forceFill(['statut' => $statut])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
        });
    }

    public function definirMotDePasse(User $acteur, int $id, string $motDePasse): void
    {
        abort_unless(AccesAlarmes035::definirMotDePasse($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $motDePasse = trim($motDePasse);
        if (mb_strlen($motDePasse) < self::MOT_DE_PASSE_MIN || mb_strlen($motDePasse) > self::MOT_DE_PASSE_MAX) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Mot de passe verbal : '.self::MOT_DE_PASSE_MIN.' à '.self::MOT_DE_PASSE_MAX.' caractères.']);
        }
        DB::transaction(function () use ($acteur, $societe, $id, $motDePasse): void {
            $a = AbonneAlarme035::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $avant = $this->visible($a);
            $a->forceFill(['mot_de_passe_chiffre' => Crypt::encryptString($motDePasse)])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $this->visible($a));
            $this->evenement($acteur, $societe, 'telesurveillance.mot_de_passe_defini', (int) $a->id, null);
        });
    }

    /**
     * Affiche le mot de passe verbal : direction à tout moment, intervenant uniquement pendant une alarme ouverte du site.
     * Chaque affichage est tracé dans le journal de sécurité.
     */
    public function revelerMotDePasse(User $acteur, int $id, ?int $alarmeId = null): string
    {
        abort_unless(AccesAlarmes035::afficherMotDePasse($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $a = AbonneAlarme035::query()->whereKey($id)->firstOrFail();
        $direction = DB::table('user_societes')->where('user_id', $acteur->id)->where('societe_id', $societe)->whereNull('mandat_id')->where('role', 'direction')->exists();
        if (! $direction && ! Alarme035::query()->where('abonne_id', $a->id)->where('statut', '!=', 'cloturee')->exists()) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Le mot de passe ne s’affiche que pendant le traitement d’une alarme de ce site.']);
        }
        if ($a->mot_de_passe_chiffre === null) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Aucun mot de passe verbal défini pour ce site.']);
        }
        try {
            $clair = Crypt::decryptString((string) $a->mot_de_passe_chiffre);
        } catch (DecryptException) {
            throw ValidationException::withMessages(['mot_de_passe_verbal' => 'Mot de passe illisible : demandez à la direction de le redéfinir.']);
        }
        $this->evenement($acteur, $societe, 'telesurveillance.mot_de_passe_affiche', (int) $a->id, $alarmeId);

        return $clair;
    }

    /** @param array<string, mixed> $d nom, telephone, lien? */
    public function ajouterContact(User $acteur, int $abonneId, array $d): ContactUrgence035
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 100) {
            throw ValidationException::withMessages(['nom' => 'Nom obligatoire (100 caractères maximum).']);
        }
        $telephone = trim((string) ($d['telephone'] ?? ''));
        if (! preg_match('/^[0-9+ ().-]{6,40}$/', $telephone)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide.']);
        }
        $lien = (string) ($d['lien'] ?? 'responsable');
        if (! array_key_exists($lien, CatalogueAlarmes035::LIENS)) {
            throw ValidationException::withMessages(['lien' => 'Lien inconnu.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $abonneId, $nom, $telephone, $lien): ContactUrgence035 {
            $a = AbonneAlarme035::query()->whereKey($abonneId)->lockForUpdate()->firstOrFail();
            $ordre = (int) ContactUrgence035::query()->where('abonne_id', $a->id)->max('ordre') + 1;
            if ($ordre > self::CONTACTS_MAX) {
                throw ValidationException::withMessages(['nom' => 'Dix contacts au maximum par site : désactivez-en un avant d’en ajouter.']);
            }
            $c = ContactUrgence035::query()->create(['abonne_id' => $a->id, 'ordre' => $ordre, 'nom' => $nom, 'lien' => $lien, 'telephone' => $telephone, 'actif' => true, 'created_by' => $acteur->id]);
            $c->refresh();
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'contacts_urgence_035', 'row_id' => $c->id, 'action' => 'create',
                'avant' => null, 'apres' => json_encode($c->getAttributes(), JSON_THROW_ON_ERROR)]);

            return $c;
        });
    }

    public function changerEtatContact(User $acteur, int $abonneId, int $contactId, bool $actif): void
    {
        $this->exigerGestion($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $abonneId, $contactId, $actif): void {
            $c = ContactUrgence035::query()->where('abonne_id', $abonneId)->whereKey($contactId)->lockForUpdate()->firstOrFail();
            if ((bool) $c->actif === $actif) {
                return;
            }
            $avant = $c->getAttributes();
            $c->forceFill(['actif' => $actif ? 1 : 0])->save();
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'contacts_urgence_035', 'row_id' => $c->id, 'action' => 'update',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($c->getAttributes(), JSON_THROW_ON_ERROR)]);
        });
    }

    private function exigerGestion(User $acteur): void
    {
        abort_unless(AccesAlarmes035::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?AbonneAlarme035 $existant, int $clientId): array
    {
        $numero = mb_strtoupper(trim((string) ($d['numero_abonne'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9 \/-]{0,28}[A-Z0-9]$|^[A-Z0-9]$/', $numero)) {
            throw ValidationException::withMessages(['numero_abonne' => 'Numéro d’abonné obligatoire : 30 caractères maximum (lettres, chiffres, espace, tiret, barre oblique).']);
        }
        $doublon = AbonneAlarme035::query()->where('numero_abonne', $numero);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['numero_abonne' => 'Ce numéro d’abonné existe déjà.']);
        }
        $contrat = trim((string) ($d['contrat_id'] ?? ''));
        $contratId = null;
        if ($contrat !== '') {
            $contratId = (int) $contrat;
            if (! ContratClient::query()->whereKey($contratId)->where('client_id', $clientId)->exists()) {
                throw ValidationException::withMessages(['contrat_id' => 'Contrat introuvable pour le client de ce site.']);
            }
        }
        $transmetteur = trim((string) ($d['transmetteur_reference'] ?? ''));
        if (mb_strlen($transmetteur) > 80) {
            throw ValidationException::withMessages(['transmetteur_reference' => 'Référence du transmetteur : 80 caractères maximum.']);
        }
        $consignes = trim((string) ($d['consignes_operateur'] ?? ''));
        if (mb_strlen($consignes) > 1000) {
            throw ValidationException::withMessages(['consignes_operateur' => 'Consignes : 1000 caractères maximum.']);
        }

        return ['numero_abonne' => $numero, 'contrat_id' => $contratId, 'transmetteur_reference' => $transmetteur === '' ? null : $transmetteur,
            'consignes_operateur' => $consignes === '' ? null : $consignes];
    }

    /** @return array<string, mixed> attributs sans le secret (jamais dans l'audit) */
    private function visible(AbonneAlarme035 $a): array
    {
        $x = $a->getAttributes();
        $x['mot_de_passe_defini'] = $a->mot_de_passe_chiffre !== null ? 1 : 0;
        unset($x['mot_de_passe_chiffre']);

        return $x;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'abonnes_alarme_035', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }

    private function evenement(User $acteur, int $societe, string $type, int $abonneId, ?int $alarmeId): void
    {
        DB::table('security_events')->insert(['user_id' => $acteur->id, 'societe_id' => $societe, 'event_type' => $type, 'outcome' => 'ok', 'ip_fingerprint' => null,
            'metadata' => json_encode(['abonne_id' => $abonneId, 'alarme_id' => $alarmeId], JSON_THROW_ON_ERROR), 'happened_at' => now()]);
    }
}
