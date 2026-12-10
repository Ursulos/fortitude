<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\SuiviOperations;
use App\Models\Equipement028;
use App\Models\InterventionService;
use App\Models\TicketService;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\AccesStock021I;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clôture détaillée d'une intervention : compte rendu, temps passé, constat sur chaque équipement (état + historique),
 * matériel posé, consommé ou retiré (écritures de stock), nom du signataire côté client — le tout en une seule transaction.
 * La clôture simple (écran du ticket) reste disponible et n'écrit ni stock ni historique d'équipement.
 */
final class InterventionsTerrain028
{
    public const TYPES_MATERIEL = ['installation' => 'Matériel posé chez le client', 'consommation' => 'Pièce consommée (dépôt)', 'retrait' => 'Matériel retiré (retour au dépôt)'];

    public static function peutSaisirMateriel(User $acteur, int $societe): bool
    {
        return AccesStock021I::ecrire($acteur) && ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'stock', true);
    }

    /**
     * @param array<string, mixed> $d date_realisation, compte_rendu, resultat, heure_arrivee, heure_depart, signataire_client,
     *                                 equipements: list<{equipement_id, constat, note}>, materiel: list<{type, article_id, quantite, numero_serie}>
     */
    public function cloturer(User $acteur, int $ticketId, int $interventionId, array $d): InterventionService
    {
        abort_unless(AccesOperations::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $ticket = TicketService::query()->findOrFail($ticketId);
        InterventionService::query()->where('ticket_id', $ticket->id)->findOrFail($interventionId);

        $realisation = $this->dateHeure((string) ($d['date_realisation'] ?? ''), 'date_realisation');
        if ($realisation > now()->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['date_realisation' => 'La date de réalisation ne peut pas être dans le futur.']);
        }
        $compteRendu = trim((string) ($d['compte_rendu'] ?? ''));
        if (mb_strlen($compteRendu) < 3 || mb_strlen($compteRendu) > 5000) {
            throw ValidationException::withMessages(['compte_rendu' => 'Compte rendu obligatoire (3 à 5000 caractères).']);
        }
        $resultat = (string) ($d['resultat'] ?? '');
        if (! in_array($resultat, ['resolu', 'a_suivre'], true)) {
            throw ValidationException::withMessages(['resultat' => 'Résultat inconnu.']);
        }
        $arrivee = $this->dateHeureFacultative($d['heure_arrivee'] ?? null, 'heure_arrivee');
        $depart = $this->dateHeureFacultative($d['heure_depart'] ?? null, 'heure_depart');
        if ($arrivee !== null && $depart !== null && $depart < $arrivee) {
            throw ValidationException::withMessages(['heure_depart' => 'Le départ ne peut pas précéder l’arrivée.']);
        }
        if ($depart !== null && $depart > now()->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['heure_depart' => 'Le départ ne peut pas être dans le futur.']);
        }
        $signataire = trim((string) ($d['signataire_client'] ?? ''));
        if (mb_strlen($signataire) > 150) {
            throw ValidationException::withMessages(['signataire_client' => '150 caractères maximum.']);
        }
        $constats = $this->normaliserConstats((array) ($d['equipements'] ?? []), $societe, (int) $ticket->client_id);
        $materiel = $this->normaliserMateriel((array) ($d['materiel'] ?? []), $societe);
        if ($materiel !== []) {
            abort_unless(self::peutSaisirMateriel($acteur, $societe), 403);
        }

        return DB::transaction(function () use ($acteur, $societe, $ticket, $interventionId, $realisation, $compteRendu, $resultat, $arrivee, $depart, $signataire, $constats, $materiel): InterventionService {
            app(SuiviOperations::class)->terminerIntervention($ticket, InterventionService::query()->findOrFail($interventionId),
                ['date_realisation' => $realisation, 'compte_rendu' => $compteRendu, 'resultat' => $resultat]);
            $ligne = InterventionService::query()->whereKey($interventionId)->lockForUpdate()->firstOrFail();
            $ligne->forceFill(['heure_arrivee' => $arrivee, 'heure_depart' => $depart, 'signataire_client' => $signataire === '' ? null : $signataire])->save();
            $jour = substr($realisation, 0, 10);
            $parc = app(ParcEquipements028::class);

            foreach ($constats as $c) {
                $equipement = Equipement028::query()->whereKey($c['equipement_id'])->lockForUpdate()->firstOrFail();
                $parc->appliquerConstat($societe, $acteur->id, $equipement, $c['constat'], $c['note'], (int) $ligne->id, $jour);
                DB::table('interventions_equipements_028')->insert(['societe_id' => $societe, 'intervention_id' => $ligne->id,
                    'equipement_id' => $equipement->id, 'constat' => $c['constat'], 'note' => $c['note']]);
            }
            foreach ($materiel as $i => $l) {
                $this->mouvement($acteur, $societe, $ticket, $ligne, $l, $i, $jour, $parc);
            }
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'interventions_services', 'row_id' => (int) $ligne->id,
                'action' => 'update', 'avant' => null, 'apres' => json_encode(['cloture_detaillee' => true, 'equipements' => count($constats),
                    'materiel' => count($materiel), 'arrivee' => $arrivee, 'depart' => $depart], JSON_THROW_ON_ERROR)]);
            return $ligne;
        });
    }

    /** @return list<object> constats enregistrés pour une intervention */
    public function constatsDe(int $interventionId): array
    {
        return DB::table('interventions_equipements_028 as ie')->join('equipements_028 as e', 'e.id', '=', 'ie.equipement_id')
            ->where('ie.intervention_id', $interventionId)->where('ie.societe_id', SocieteActive::id(Auth::user()))
            ->get(['e.id as equipement_id', 'e.designation', 'e.numero_serie', 'ie.constat', 'ie.note'])->all();
    }

    /** @return list<object> mouvements de stock liés à une intervention */
    public function materielDe(int $interventionId): array
    {
        return DB::table('mouvements_stock as m')->join('articles as a', 'a.id', '=', 'm.article_id')
            ->where('m.societe_id', SocieteActive::id(Auth::user()))->where('m.reference_document', 'INT-'.$interventionId)
            ->orderBy('m.id')->get(['m.type', 'a.designation', 'm.quantite', 'm.numero_serie'])->all();
    }

    // ------------------------------------------------------------------ interne

    /** @param array<string, mixed> $l */
    private function mouvement(User $acteur, int $societe, TicketService $ticket, InterventionService $ligne, array $l, int $i, string $jour, ParcEquipements028 $parc): void
    {
        $type = ['installation' => 'sortie_installation', 'consommation' => 'sortie_sav', 'retrait' => 'entree_retour_resiliation'][$l['type']];
        $d = ['article_id' => $l['article_id'], 'type' => $type, 'quantite' => $l['quantite'], 'date_mouvement' => $jour,
            'numero_serie' => $l['numero_serie'], 'reference_document' => 'INT-'.$ligne->id,
            'observations' => mb_substr('Ticket '.$ticket->reference.' — '.self::TYPES_MATERIEL[$l['type']], 0, 250),
            'operation_uuid_021i' => self::uuid('028-INT-'.$ligne->id.'-'.$i)];
        if ($l['type'] !== 'consommation') {
            $d['client_id'] = (int) $ticket->client_id;
            $d['site_client_id_021i'] = $ticket->site_client_id === null ? null : (int) $ticket->site_client_id;
        }
        try {
            $mouvementId = app(StockMateriel021I::class)->mouvement($societe, $d, $acteur->id);
        } catch (ValidationException $e) {
            $erreurs = [];
            foreach ($e->errors() as $champ => $messages) {
                $erreurs['materiel.'.$i.'.'.$champ] = $messages;
            }
            throw ValidationException::withMessages($erreurs);
        }
        $article = DB::table('articles')->where('societe_id', $societe)->where('id', $l['article_id'])->first(['id', 'designation']);
        if ($l['numero_serie'] !== null && $l['type'] === 'installation') {
            $parc->enregistrerInstallation($societe, $acteur->id, $ticket, $article, $l['numero_serie'], $mouvementId, (int) $ligne->id, $jour);
        } elseif ($l['numero_serie'] !== null && $l['type'] === 'retrait') {
            $parc->enregistrerRetrait($societe, $acteur->id, (int) $l['article_id'], $l['numero_serie'], (int) $ligne->id, $jour);
        }
    }

    /** UUID déterministe (version 5 simplifiée) : rejouer la même clôture ne peut jamais dupliquer un mouvement. */
    public static function uuid(string $graine): string
    {
        $h = md5('fortitude-028|'.$graine);
        return sprintf('%s-%s-5%s-a%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }

    /** @param array<int|string, mixed> $lignes @return list<array{equipement_id: int, constat: string, note: ?string}> */
    private function normaliserConstats(array $lignes, int $societe, int $clientId): array
    {
        $sorties = [];
        $vus = [];
        foreach ($lignes as $i => $l) {
            if (! is_array($l) || ($l['constat'] ?? '') === '' || ($l['constat'] ?? null) === null) {
                continue;
            }
            $cle = 'equipements.'.$i;
            $id = (int) ($l['equipement_id'] ?? 0);
            $constat = (string) $l['constat'];
            if (! array_key_exists($constat, ParcEquipements028::CONSTATS)) {
                throw ValidationException::withMessages([$cle.'.constat' => 'Constat inconnu.']);
            }
            if (! DB::table('equipements_028')->where('societe_id', $societe)->where('id', $id)->where('client_id', $clientId)->exists()) {
                throw ValidationException::withMessages([$cle.'.equipement_id' => 'Cet équipement n’appartient pas au client du ticket.']);
            }
            if (isset($vus[$id])) {
                throw ValidationException::withMessages([$cle.'.equipement_id' => 'Un seul constat par équipement.']);
            }
            $vus[$id] = true;
            $note = trim((string) ($l['note'] ?? ''));
            if (mb_strlen($note) > 300) {
                throw ValidationException::withMessages([$cle.'.note' => '300 caractères maximum.']);
            }
            $sorties[] = ['equipement_id' => $id, 'constat' => $constat, 'note' => $note === '' ? null : $note];
        }
        return $sorties;
    }

    /** @param array<int|string, mixed> $lignes @return list<array{type: string, article_id: int, quantite: string, numero_serie: ?string}> */
    private function normaliserMateriel(array $lignes, int $societe): array
    {
        $sorties = [];
        foreach ($lignes as $i => $l) {
            if (! is_array($l) || ($l['article_id'] ?? '') === '' || ($l['article_id'] ?? null) === null) {
                continue;
            }
            $cle = 'materiel.'.$i;
            $type = (string) ($l['type'] ?? '');
            if (! array_key_exists($type, self::TYPES_MATERIEL)) {
                throw ValidationException::withMessages([$cle.'.type' => 'Type de matériel inconnu.']);
            }
            $article = (int) $l['article_id'];
            if (! DB::table('articles')->where('societe_id', $societe)->where('id', $article)->where('actif', 1)->exists()) {
                throw ValidationException::withMessages([$cle.'.article_id' => 'Article introuvable ou inactif.']);
            }
            try {
                $quantite = BigDecimal::of(str_replace(',', '.', trim((string) ($l['quantite'] ?? '')))) ->toScale(2);
            } catch (MathException) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'Quantité invalide (2 décimales maximum).']);
            }
            if ($quantite->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'La quantité doit être strictement positive.']);
            }
            $serie = trim((string) ($l['numero_serie'] ?? ''));
            if (mb_strlen($serie) > 80) {
                throw ValidationException::withMessages([$cle.'.numero_serie' => '80 caractères maximum.']);
            }
            $sorties[] = ['type' => $type, 'article_id' => $article, 'quantite' => (string) $quantite, 'numero_serie' => $serie === '' ? null : $serie];
        }
        return $sorties;
    }

    private function dateHeure(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, $valeur);
            if ($d !== false && $d->format($format) === $valeur) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function dateHeureFacultative(mixed $valeur, string $champ): ?string
    {
        return $valeur === null || trim((string) $valeur) === '' ? null : $this->dateHeure(trim((string) $valeur), $champ);
    }
}
