<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\CreerPieceComptable;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Lecture stricte, simulation sans effet et import atomique sur la société active. */
final class ImporterEcrituresCsv
{
    private const MAX_LIGNES = 500;
    private const ENTETES = [
        'factures' => ['numero', 'date_facture', 'code_client', 'montant_ht', 'tva', 'delai_jours', 'origine', 'type_service', 'periode_facturee', 'observations'],
        'encaissements' => ['date_encaissement', 'numero_facture', 'reference', 'montant', 'statut', 'mode_paiement', 'observations'],
        'avoirs' => ['numero', 'date_avoir', 'facture_numero', 'code_client', 'montant', 'motif', 'observations'],
    ];

    /** @return array<string, list<string>> */
    public static function entetes(): array
    {
        return self::ENTETES;
    }

    /**
     * @return array{total:int, lignes:list<array<string,mixed>>, erreurs:list<array{ligne:int,motif:string}>}
     */
    public function analyser(string $fichier, string $type, int $societeId): array
    {
        if (! array_key_exists($type, self::ENTETES)) {
            throw ValidationException::withMessages(['type' => 'Type de données inconnu.']);
        }
        $flux = @fopen($fichier, 'rb');
        if ($flux === false) {
            throw ValidationException::withMessages(['fichier' => 'Fichier CSV illisible.']);
        }

        try {
            $premiere = fgets($flux);
            if ($premiere === false) {
                throw ValidationException::withMessages(['fichier' => 'Fichier vide.']);
            }
            $separateur = substr_count($premiere, ';') >= substr_count($premiere, ',') ? ';' : ',';
            rewind($flux);
            $entete = fgetcsv($flux, 0, $separateur, '"', '');
            if (! is_array($entete)) {
                throw ValidationException::withMessages(['fichier' => 'En-tête introuvable.']);
            }
            $entete[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($entete[0] ?? ''));
            $entete = array_map(static fn (string $texte): string => mb_strtolower(trim($texte)), $entete);
            if ($entete !== self::ENTETES[$type]) {
                throw ValidationException::withMessages([
                    'fichier' => 'Colonnes attendues, dans cet ordre : '.implode(';', self::ENTETES[$type]),
                ]);
            }

            $clients = DB::table('clients')->where('societe_id', $societeId)->pluck('id', 'code')->all();
            $factures = DB::table('factures')->where('societe_id', $societeId)->get(['numero', 'client_id'])
                ->keyBy('numero')->all();
            $numerosAvoir = DB::table('avoirs')->where('societe_id', $societeId)->pluck('numero')->all();
            // L'import exige une référence de paiement unique pour éviter les réimportations.
            $refsPaiements = DB::table('encaissements')->where('societe_id', $societeId)
                ->whereNotNull('reference')->pluck('reference')->all();
            $deja = array_fill_keys(match ($type) {
                'factures' => array_keys($factures),
                'avoirs' => $numerosAvoir,
                'encaissements' => $refsPaiements,
            }, true);
            $taux = (string) DB::table('societes')->where('id', $societeId)->value('tva_taux');
            $resultat = ['total' => 0, 'lignes' => [], 'erreurs' => []];
            $numeroLigne = 1;
            while (($colonnes = fgetcsv($flux, 0, $separateur, '"', '')) !== false) {
                $numeroLigne++;
                if (count($colonnes) === 1 && trim((string) $colonnes[0]) === '') {
                    continue;
                }
                $resultat['total']++;
                if ($resultat['total'] > self::MAX_LIGNES) {
                    throw ValidationException::withMessages(['fichier' => 'Maximum '.self::MAX_LIGNES.' lignes par import.']);
                }
                if (count($colonnes) !== count($entete)) {
                    $resultat['erreurs'][] = ['ligne' => $numeroLigne, 'motif' => 'Nombre de colonnes incorrect.'];
                    continue;
                }
                $valeurs = array_map(static fn (string $val): string => trim($val), $colonnes);
                if (! mb_check_encoding(implode('', $valeurs), 'UTF-8')) {
                    $resultat['erreurs'][] = ['ligne' => $numeroLigne, 'motif' => 'Encodage UTF-8 requis.'];
                    continue;
                }
                $champs = array_combine($entete, $valeurs);
                if (! is_array($champs)) {
                    throw new RuntimeException('En-tête CSV incompatible.');
                }
                $motif = $this->verifierLigne($type, $champs, $clients, $factures, $deja);
                if ($motif !== null) {
                    $resultat['erreurs'][] = ['ligne' => $numeroLigne, 'motif' => $motif];
                    continue;
                }
                $cle = $type === 'encaissements' ? $champs['reference'] : $champs['numero'];
                $deja[$cle] = true;
                $resultat['lignes'][] = $this->normaliser($type, $champs, $clients, $factures, $taux);
            }
            if ($resultat['total'] === 0) {
                throw ValidationException::withMessages(['fichier' => 'Aucune ligne à importer.']);
            }
            return $resultat;
        } finally {
            fclose($flux);
        }
    }

    /**
     * @param array<string,string> $c
     * @param array<string,int> $clients
     * @param array<string,object> $factures
     * @param array<string,bool> $deja
     */
    private function verifierLigne(string $type, array $c, array $clients, array $factures, array $deja): ?string
    {
        foreach ($c as $champ => $valeur) {
            if (mb_strlen($valeur) > 3000) {
                return 'Champ trop long : '.$champ.'.';
            }
            if (in_array($champ, ['observations'], true)) {
                continue;
            }
            if (preg_match('/^[=+@]/u', $valeur)) {
                return 'Préfixe non autorisé pour le champ '.$champ.'.';
            }
        }
        $identifiant = $type === 'encaissements' ? $c['reference'] : $c['numero'];
        $max = $type === 'encaissements' ? 100 : 50;
        if ($identifiant === '' || mb_strlen($identifiant) > $max) {
            return 'Numéro ou référence obligatoire (max. '.$max.' caractères).';
        }
        if (isset($deja[$identifiant])) {
            return 'Numéro ou référence déjà présent dans cette société ou ce CSV.';
        }
        $dateChamp = match ($type) {
            'factures' => 'date_facture', 'encaissements' => 'date_encaissement', 'avoirs' => 'date_avoir',
        };
        if (! $this->dateValide($c[$dateChamp])) {
            return 'Date incorrecte : format YYYY-MM-DD attendu.';
        }
        $montantChamp = $type === 'factures' ? 'montant_ht' : 'montant';
        if (! $this->montantValide($c[$montantChamp], false)) {
            return 'Montant positif obligatoire, avec deux décimales et un point (ex. 1000.00).';
        }
        if ($type === 'factures') {
            if (! isset($clients[$c['code_client']])) {
                return 'Code client inexistant dans la société active.';
            }
            if ($c['tva'] !== '' && ! $this->montantValide($c['tva'], true)) {
                return 'TVA incorrecte (ex. 200.00) ou laisser vide pour le calcul automatique.';
            }
            if ($c['delai_jours'] !== '' && (! ctype_digit($c['delai_jours']) || (int) $c['delai_jours'] > 3650)) {
                return 'Délai invalide, entier entre 0 et 3650.';
            }
            if (! in_array($c['origine'], ['facture', 'reprise_solde'], true)) {
                return 'Origine attendue : facture ou reprise_solde.';
            }
            if (mb_strlen($c['code_client']) > 20 || mb_strlen($c['type_service']) > 100
                || mb_strlen($c['periode_facturee']) > 60) {
                return 'Code client, type de service ou période trop long.';
            }
        } elseif ($type === 'encaissements') {
            if ($c['numero_facture'] !== '' && mb_strlen($c['numero_facture']) > 50) {
                return 'Numéro de facture trop long.';
            }
            if (! in_array($c['statut'], ['recu_non_depose', 'depose', 'credite', 'rejete'], true)) {
                return 'Statut du paiement inconnu.';
            }
            if (mb_strlen($c['mode_paiement']) > 60) {
                return 'Mode de paiement trop long.';
            }
        } else {
            if ($c['facture_numero'] !== '') {
                if (mb_strlen($c['facture_numero']) > 50 || ! isset($factures[$c['facture_numero']])) {
                    return 'Facture liée introuvable dans la société active. Importez les factures avant les avoirs.';
                }
                if ($c['code_client'] !== '' && (! isset($clients[$c['code_client']])
                    || (int) $clients[$c['code_client']] !== (int) $factures[$c['facture_numero']]->client_id)) {
                    return 'Le code client ne correspond pas à la facture liée.';
                }
            } elseif (! isset($clients[$c['code_client']])) {
                return 'Avoir global : code client existant obligatoire.';
            }
            if (mb_strlen($c['motif']) > 150) {
                return 'Motif trop long.';
            }
        }
        return null;
    }

    private function dateValide(string $texte): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $texte);
        return $date !== false && $date->format('Y-m-d') === $texte;
    }

    private function montantValide(string $texte, bool $zeroPermis): bool
    {
        if (! preg_match('/^(0|[1-9][0-9]{0,12})\.[0-9]{2}$/D', $texte)) {
            return false;
        }
        return $zeroPermis || BigDecimal::of($texte)->isGreaterThan('0');
    }

    /** @param array<string,string> $c @param array<string,int> $clients @param array<string,object> $factures
     * @return array<string,mixed>
     */
    private function normaliser(string $type, array $c, array $clients, array $factures, string $taux): array
    {
        $nullable = static fn (string $s): ?string => $s === '' ? null : $s;
        return match ($type) {
            'factures' => [
                'numero' => $c['numero'], 'date_facture' => $c['date_facture'],
                'client_id' => (int) $clients[$c['code_client']],
                'montant_ht' => $c['montant_ht'],
                'tva' => $c['tva'] === '' ? (string) BigDecimal::of($c['montant_ht'])->multipliedBy($taux)
                    ->toScale(2, \Brick\Math\RoundingMode::HalfUp) : $c['tva'],
                'delai_jours' => $c['delai_jours'] === '' ? null : (int) $c['delai_jours'],
                'origine' => $c['origine'], 'type_service' => $nullable($c['type_service']),
                'periode_facturee' => $nullable($c['periode_facturee']),
                'observations' => $nullable($c['observations']),
            ],
            'encaissements' => [
                'date_encaissement' => $c['date_encaissement'],
                'numero_facture' => $nullable($c['numero_facture']),
                'reference' => $c['reference'], 'montant' => $c['montant'],
                'statut' => $c['statut'], 'mode_paiement' => $nullable($c['mode_paiement']),
                'observations' => $nullable($c['observations']),
            ],
            'avoirs' => [
                'numero' => $c['numero'], 'date_avoir' => $c['date_avoir'],
                'facture_numero' => $nullable($c['facture_numero']),
                'client_id' => $c['facture_numero'] === '' ? (int) $clients[$c['code_client']]
                    : (int) $factures[$c['facture_numero']]->client_id,
                'montant' => $c['montant'], 'motif' => $nullable($c['motif']),
                'observations' => $nullable($c['observations']),
            ],
        };
    }

    /**
     * @return int nombre de lignes importées ; toutes les écritures sont atomiques.
     */
    public function executer(string $fichier, string $type, int $societeId, CreerPieceComptable $gestion): int
    {
        $user = Auth::user();
        abort_if($user === null || SocieteActive::id($user) !== $societeId, 403);
        return DB::transaction(function () use ($fichier, $type, $societeId, $gestion): int {
            // Verrou partagé avec les autres imports de la même société.
            DB::table('societes')->where('id', $societeId)->lockForUpdate()->first();
            $rapport = $this->analyser($fichier, $type, $societeId);
            if ($rapport['erreurs'] !== []) {
                throw ValidationException::withMessages([
                    'import' => 'Le fichier a changé ou des références existent déjà. Aucune ligne importée ; relancez la prévisualisation.',
                ]);
            }
            foreach ($rapport['lignes'] as $ligne) {
                match ($type) {
                    'factures' => $gestion->facture($ligne),
                    'encaissements' => $gestion->encaissement($ligne),
                    'avoirs' => $gestion->avoir($ligne),
                };
            }
            return count($rapport['lignes']);
        });
    }
}
