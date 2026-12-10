<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\CreerPieceComptable;
use App\Models\Client;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Models\LigneDevisCommercial025;
use App\Models\User;
use App\Support\CalculTranche027;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Facturation des lignes PONCTUELLES d'un devis accepté, en une fois (solde) ou par tranches : acompte (en % du total ou en montant),
 * tranches intermédiaires, solde. La comptabilité émet des factures ordinaires (même action que la saisie manuelle) ; les lignes récurrentes
 * relèvent du contrat. Le HT cumulé facturé ne dépasse jamais le total ponctuel ; la TVA est répartie sur le cumul (voir CalculTranche027),
 * de sorte que la somme des factures égale exactement le total du devis.
 */
final class FacturationDevis026
{
    public const MODES = ['solde', 'pourcentage', 'montant'];

    /**
     * Devis acceptés ayant au moins une ligne ponctuelle de montant positif, avec leur situation de facturation.
     * Statuts : a_facturer (reste à facturer), partiel (déjà facturé en partie), solde (entièrement facturé), facture (au moins une facture).
     */
    public function requete(?string $statut = null): Builder
    {
        $ponctuel = DB::table('lignes_devis_commerciaux_025')->where('frequence', 'ponctuel')->groupBy('devis_id')
            ->havingRaw('SUM(total_ht) > 0')->selectRaw('devis_id, SUM(total_ht) AS ponctuel_ht, SUM(total_tva) AS ponctuel_tva');
        $factures = DB::table('facturations_devis_026')->groupBy('devis_id')
            ->selectRaw('devis_id, SUM(montant_ht) AS facture_ht, SUM(montant_tva) AS facture_tva, COUNT(*) AS nb_tranches, MAX(facture_id) AS derniere_facture_id');
        $q = DevisCommercial025::query()
            ->joinSub($ponctuel, 'lp', 'lp.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoinSub($factures, 'lf', 'lf.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoin('factures as fa', 'fa.id', '=', 'lf.derniere_facture_id')
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', 'devis_commerciaux_025.client_id')->on('c.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', 'devis_commerciaux_025.prospect_id')->on('p.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->where('devis_commerciaux_025.statut', 'accepte')
            ->select('devis_commerciaux_025.*', 'lp.ponctuel_ht', 'lp.ponctuel_tva',
                DB::raw('COALESCE(lf.facture_ht, 0) AS facture_ht'), DB::raw('COALESCE(lf.nb_tranches, 0) AS nb_tranches'),
                DB::raw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) AS reste_ht'),
                'lf.derniere_facture_id as facture_id', 'fa.numero as facture_numero',
                'c.nom as client_nom', 'p.nom as prospect_nom');
        match ($statut) {
            'a_facturer' => $q->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0'),
            'partiel' => $q->whereNotNull('lf.devis_id')->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0'),
            'solde' => $q->whereNotNull('lf.devis_id')->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) <= 0'),
            'facture' => $q->whereNotNull('lf.devis_id'),
            default => null,
        };
        return $q->orderByRaw('(lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0) DESC')->orderByDesc('devis_commerciaux_025.id');
    }

    /** @return array{lignes: list<array<string, mixed>>, ht: string, tva: string} */
    public function ponctuel(int $devisId): array
    {
        $lignes = LigneDevisCommercial025::query()->where('devis_id', $devisId)->where('frequence', 'ponctuel')
            ->orderBy('ordre')->get()->map(static fn (LigneDevisCommercial025 $l): array => $l->getAttributes())->all();
        $ht = BigDecimal::zero()->toScale(2);
        $tva = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            $ht = $ht->plus($l['total_ht']);
            $tva = $tva->plus($l['total_tva']);
        }
        return ['lignes' => $lignes, 'ht' => (string) $ht, 'tva' => (string) $tva];
    }

    /** @return array{total_ht: string, total_tva: string, facture_ht: string, facture_tva: string, reste_ht: string, reste_tva: string, nb: int} */
    public function situation(int $devisId): array
    {
        $p = $this->ponctuel($devisId);
        $f = DB::table('facturations_devis_026')->where('devis_id', $devisId)
            ->selectRaw('COALESCE(SUM(montant_ht), 0) AS ht, COALESCE(SUM(montant_tva), 0) AS tva, COUNT(*) AS nb')->first();
        $ht = BigDecimal::of((string) $f->ht)->toScale(2);
        $tva = BigDecimal::of((string) $f->tva)->toScale(2);
        return ['total_ht' => $p['ht'], 'total_tva' => $p['tva'], 'facture_ht' => (string) $ht, 'facture_tva' => (string) $tva,
            'reste_ht' => (string) BigDecimal::of($p['ht'])->minus($ht)->toScale(2),
            'reste_tva' => (string) BigDecimal::of($p['tva'])->minus($tva)->toScale(2), 'nb' => (int) $f->nb];
    }

    /** @return list<object> tranches facturées, dans l'ordre */
    public function tranches(int $devisId): array
    {
        return DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->where('f.devis_id', $devisId)->orderBy('f.rang')
            ->get(['f.rang', 'f.nature', 'fa.id as facture_id', 'fa.numero', 'fa.date_facture', 'f.montant_ht', 'f.montant_tva'])->all();
    }

    /** Dernière facture liée à un devis, si elle existe. */
    public function factureDe(int $devisId): ?object
    {
        return DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->where('f.devis_id', $devisId)->orderByDesc('f.rang')->first(['fa.id', 'fa.numero', 'fa.date_facture', 'f.montant_ht', 'f.montant_tva']);
    }

    /**
     * @param array{numero?: string, date_facture?: string, delai_jours?: mixed, mode?: string, pourcentage?: mixed, montant?: mixed,
     *              client_id?: mixed, creer_client?: bool, client_code?: string, client_nom?: ?string} $d
     */
    public function facturer(User $acteur, int $devisId, array $d): Facture
    {
        abort_unless(Gate::forUser($acteur)->allows('create', Facture::class), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        abort_unless(ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'facturation', true), 403);

        $numero = trim((string) ($d['numero'] ?? ''));
        if ($numero === '' || mb_strlen($numero) > 50) {
            throw ValidationException::withMessages(['numero' => 'Numéro de facture obligatoire (50 caractères maximum).']);
        }
        $date = (string) ($d['date_facture'] ?? '');
        $objet = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($objet === false || $objet->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date_facture' => 'Date invalide (AAAA-MM-JJ).']);
        }
        $delai = ($d['delai_jours'] ?? null) === null || $d['delai_jours'] === '' ? null : (int) $d['delai_jours'];
        if ($delai !== null && ($delai < 0 || $delai > 3650)) {
            throw ValidationException::withMessages(['delai_jours' => 'Délai de paiement entre 0 et 3650 jours.']);
        }
        $mode = (string) ($d['mode'] ?? 'solde');
        if (! in_array($mode, self::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Mode de facturation inconnu.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $devisId, $numero, $date, $delai, $mode, $d): Facture {
            $devis = DevisCommercial025::query()->whereKey($devisId)->lockForUpdate()->firstOrFail();
            if ($devis->statut !== 'accepte') {
                throw ValidationException::withMessages(['devis' => 'Seul un devis accepté peut être facturé.']);
            }
            $sit = $this->situation((int) $devis->id);
            if (BigDecimal::of($sit['total_ht'])->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Ce devis n’a aucune ligne ponctuelle à facturer.']);
            }
            if (BigDecimal::of($sit['reste_ht'])->isLessThanOrEqualTo(0)) {
                $derniere = $this->factureDe((int) $devis->id);
                throw ValidationException::withMessages(['devis' => 'Ce devis est déjà entièrement facturé'.($derniere ? ' (dernière facture '.$derniere->numero.')' : '').'.']);
            }
            if ($sit['nb'] >= CalculTranche027::MAX_TRANCHES) {
                throw ValidationException::withMessages(['devis' => 'Nombre maximal de tranches atteint ('.CalculTranche027::MAX_TRANCHES.').']);
            }
            $trancheHt = $this->montantTranche($mode, $d, $sit);

            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas être datée dans le futur.']);
            }
            if ($date < (string) $devis->date_decision) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas précéder l’acceptation du devis ('.$devis->date_decision.').']);
            }
            $derniereDate = DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
                ->where('f.devis_id', $devis->id)->max('fa.date_facture');
            if ($derniereDate !== null && $date < (string) $derniereDate) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas précéder la tranche précédente ('.$derniereDate.').']);
            }
            if (Facture::query()->where('numero', $numero)->exists()) {
                throw ValidationException::withMessages(['numero' => 'Ce numéro de facture existe déjà.']);
            }

            $clientId = $devis->client_id === null ? null : (int) $devis->client_id;
            if ($clientId === null && ($d['client_id'] ?? null) !== null && $d['client_id'] !== '') {
                $trouve = Client::query()->whereKey((int) $d['client_id'])->value('id');
                if ($trouve === null) {
                    throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
                }
                $clientId = (int) $trouve;
            }
            if ($clientId === null) {
                $clientId = app(DevisCommerciaux025::class)->creerClientDepuisProspect($acteur, $societe, $devis, $d);
            }

            $rang = $sit['nb'] + 1;
            $nature = CalculTranche027::nature($sit['reste_ht'], $trancheHt, $rang);
            $trancheTva = CalculTranche027::tva($sit['total_ht'], $sit['total_tva'],
                (string) BigDecimal::of($sit['facture_ht'])->plus($trancheHt)->toScale(2), $sit['facture_tva']);
            $libelle = ['acompte' => 'Acompte', 'intermediaire' => 'Facture intermédiaire', 'solde' => $sit['nb'] === 0 ? 'Facture' : 'Solde'][$nature];

            $facture = app(CreerPieceComptable::class)->facture([
                'numero' => $numero, 'date_facture' => $date, 'client_id' => $clientId,
                'type_service' => mb_substr($libelle.' — devis '.$devis->numero.' — '.$devis->objet, 0, 100),
                'periode_facturee' => null, 'montant_ht' => $trancheHt, 'tva' => $trancheTva,
                'delai_jours' => $delai, 'origine' => 'facture',
                'observations' => $this->observations($devis, $libelle, $rang, $sit, $trancheHt, $trancheTva, $this->ponctuel((int) $devis->id)['lignes']),
            ]);
            DB::table('facturations_devis_026')->insert([
                'societe_id' => $societe, 'devis_id' => $devis->id, 'facture_id' => $facture->id,
                'montant_ht' => $trancheHt, 'montant_tva' => $trancheTva, 'nature' => $nature, 'rang' => $rang, 'created_by' => $acteur->id,
            ]);
            if ($devis->client_id === null) {
                $devis->client_id = $clientId;
                $devis->save();
            }
            DB::table('audit_log')->insert([
                'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'facturations_devis_026',
                'row_id' => (int) $devis->id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['devis' => $devis->numero, 'facture' => $facture->numero, 'rang' => $rang, 'nature' => $nature,
                    'montant_ht' => $trancheHt, 'montant_tva' => $trancheTva], JSON_THROW_ON_ERROR),
            ]);
            return $facture;
        });
    }

    /** Montant HT de la tranche demandée, validé contre le reste à facturer. */
    private function montantTranche(string $mode, array $d, array $sit): string
    {
        $reste = BigDecimal::of($sit['reste_ht']);
        if ($mode === 'solde') {
            return $sit['reste_ht'];
        }
        $champ = $mode === 'pourcentage' ? 'pourcentage' : 'montant';
        try {
            $saisie = BigDecimal::of(str_replace(',', '.', trim((string) ($d[$champ] ?? ''))));
            $saisie = $saisie->toScale(2);
        } catch (MathException) {
            throw ValidationException::withMessages([$champ => $mode === 'pourcentage' ? 'Pourcentage invalide (2 décimales maximum).' : 'Montant invalide (2 décimales maximum).']);
        }
        if ($mode === 'pourcentage') {
            if ($saisie->isLessThanOrEqualTo(0) || $saisie->isGreaterThanOrEqualTo(100)) {
                throw ValidationException::withMessages(['pourcentage' => 'Le pourcentage doit être compris entre 0 et 100 exclus (utilisez « solde » pour facturer le reste).']);
            }
            $tranche = BigDecimal::of(CalculTranche027::htDepuisPourcentage($sit['total_ht'], (string) $saisie));
        } else {
            $tranche = $saisie;
        }
        if ($tranche->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([$champ => 'Le montant de la tranche doit être strictement positif.']);
        }
        if ($tranche->isGreaterThan($reste)) {
            throw ValidationException::withMessages([$champ => 'La tranche dépasse le reste à facturer ('.$sit['reste_ht'].' HT).']);
        }
        return (string) $tranche->toScale(2);
    }

    /** @param list<array<string, mixed>> $lignes */
    private function observations(DevisCommercial025 $devis, string $libelle, int $rang, array $sit, string $trancheHt, string $trancheTva, array $lignes): string
    {
        $apres = BigDecimal::of($sit['reste_ht'])->minus($trancheHt)->toScale(2);
        $texte = sprintf("%s n°%d sur le devis %s (révision %d), accepté le %s par %s%s.\nTranche : %s HT (TVA %s). Déjà facturé avant : %s HT. Reste à facturer après : %s HT.\nLignes ponctuelles du devis :",
            $libelle, $rang, $devis->numero, $devis->revision, $devis->date_decision, $devis->signataire_client,
            $devis->reference_bon_commande ? ' — bon de commande '.$devis->reference_bon_commande : '',
            $trancheHt, $trancheTva, $sit['facture_ht'], (string) $apres);
        foreach ($lignes as $l) {
            $texte .= sprintf("\n- %s : %s × %s, remise %s %% → %s HT (TVA %s)", $l['designation'], $l['quantite'],
                $l['prix_unitaire_ht'], $l['remise_pourcent'], $l['total_ht'], $l['total_tva']);
        }
        return mb_substr($texte, 0, 10000);
    }
}
