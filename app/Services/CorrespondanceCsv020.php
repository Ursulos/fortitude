<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Prépare un CSV canonique pour les importeurs V2, sans interpréter les montants. */
final class CorrespondanceCsv020
{
    private const COLONNES_CLIENTS = ['code', 'nom', 'agence_code', 'telephone', 'email', 'observations', 'actif'];
    private const MAX_LIGNES = 500;

    /** @return array<string, list<string>> */
    public static function schemas(): array
    {
        return ['clients' => self::COLONNES_CLIENTS] + ImporterEcrituresCsv::entetes();
    }

    /** @return list<string> */
    public static function colonnes(string $type): array
    {
        return self::schemas()[$type] ?? throw ValidationException::withMessages(['type' => 'Type inconnu.']);
    }

    /** @return list<string> */
    public function lireEntetes(string $chemin): array
    {
        [$flux, $separateur] = $this->ouvrir($chemin);
        try {
            $entetes = fgetcsv($flux, 0, $separateur, '"', '');
            if (! is_array($entetes) || count($entetes) === 0 || count($entetes) > 80) {
                throw ValidationException::withMessages(['fichier' => 'En-tête absent ou nombre de colonnes excessif.']);
            }
            $entetes[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $entetes[0]);
            $entetes = array_map(static fn (string $nom): string => trim($nom), $entetes);
            if (in_array('', $entetes, true) || count(array_unique(array_map('mb_strtolower', $entetes))) !== count($entetes)) {
                throw ValidationException::withMessages(['fichier' => 'En-têtes vides ou répétés.']);
            }
            if (! mb_check_encoding(implode('', $entetes), 'UTF-8')) {
                throw ValidationException::withMessages(['fichier' => 'Le fichier doit être encodé en UTF-8.']);
            }
            foreach ($entetes as $nom) {
                if (mb_strlen($nom) > 120) {
                    throw ValidationException::withMessages(['fichier' => 'Un nom de colonne est trop long.']);
                }
            }
            return $entetes;
        } finally {
            fclose($flux);
        }
    }

    /**
     * @param array<string,string> $mapping Associé champ canonique à en-tête original, ou chaîne vide
     * @return int nombre de lignes préparées
     */
    public function preparer(string $source, string $destination, string $type, array $mapping): int
    {
        $colonnes = self::colonnes($type);
        $entetes = $this->lireEntetes($source);
        if (array_diff(array_keys($mapping), $colonnes) !== []) {
            throw ValidationException::withMessages(['mapping' => 'Correspondance inattendue.']);
        }
        $choisies = [];
        foreach ($colonnes as $champ) {
            $entete = $mapping[$champ] ?? '';
            if (! is_string($entete) || ($entete !== '' && ! in_array($entete, $entetes, true))) {
                throw ValidationException::withMessages(['mapping' => 'Colonne source invalide pour '.$champ.'.']);
            }
            if ($entete !== '' && in_array($entete, $choisies, true)) {
                throw ValidationException::withMessages(['mapping' => 'Une colonne source ne peut être utilisée deux fois.']);
            }
            if ($entete !== '') {
                $choisies[] = $entete;
            }
            if (in_array($champ, self::obligatoires($type), true) && $entete === '') {
                throw ValidationException::withMessages(['mapping' => 'Colonne obligatoire non associée : '.$champ.'.']);
            }
        }
        [$flux, $separateur] = $this->ouvrir($source);
        $sortie = @fopen($destination, 'wb');
        if ($sortie === false) {
            fclose($flux);
            throw new RuntimeException('Création du fichier préparé impossible.');
        }
        try {
            fgetcsv($flux, 0, $separateur, '"', '');
            fputcsv($sortie, $colonnes, ';', '"', '');
            $nombre = 0;
            while (($ligne = fgetcsv($flux, 0, $separateur, '"', '')) !== false) {
                if (count($ligne) === 1 && trim((string) $ligne[0]) === '') {
                    continue;
                }
                $nombre++;
                if ($nombre > self::MAX_LIGNES) {
                    throw ValidationException::withMessages(['fichier' => 'Maximum 500 lignes par lot.']);
                }
                if (count($ligne) !== count($entetes) || ! mb_check_encoding(implode('', $ligne), 'UTF-8')) {
                    throw ValidationException::withMessages(['fichier' => 'Ligne '.$nombre.' : nombre de colonnes ou encodage invalide.']);
                }
                $parNom = array_combine($entetes, array_map('trim', $ligne));
                if (! is_array($parNom)) {
                    throw new RuntimeException('Correspondance impossible.');
                }
                $normalisee = array_map(static fn (string $champ): string => ($mapping[$champ] ?? '') === '' ? '' : $parNom[$mapping[$champ]], $colonnes);
                fputcsv($sortie, $normalisee, ';', '"', '');
            }
            if ($nombre === 0) {
                throw ValidationException::withMessages(['fichier' => 'Le fichier ne contient aucune ligne.']);
            }
            return $nombre;
        } catch (\Throwable $e) {
            fclose($sortie);
            fclose($flux);
            @unlink($destination);
            throw $e;
        } finally {
            if (is_resource($sortie)) {
                fclose($sortie);
            }
            if (is_resource($flux)) {
                fclose($flux);
            }
        }
    }

    /** @return list<string> */
    public static function obligatoires(string $type): array
    {
        return match ($type) {
            'clients' => ['code', 'nom', 'actif'],
            'factures' => ['numero', 'date_facture', 'code_client', 'montant_ht', 'origine'],
            'encaissements' => ['date_encaissement', 'reference', 'montant', 'statut'],
            'avoirs' => ['numero', 'date_avoir', 'montant'],
            default => throw ValidationException::withMessages(['type' => 'Type inconnu.']),
        };
    }

    /** @return array{0:resource,1:string} */
    private function ouvrir(string $chemin): array
    {
        $flux = @fopen($chemin, 'rb');
        if ($flux === false) {
            throw ValidationException::withMessages(['fichier' => 'Fichier illisible.']);
        }
        $premiere = fgets($flux);
        if ($premiere === false) {
            fclose($flux);
            throw ValidationException::withMessages(['fichier' => 'Fichier vide.']);
        }
        $separateur = substr_count($premiere, ';') >= substr_count($premiere, ',') ? ';' : ',';
        rewind($flux);
        return [$flux, $separateur];
    }
}
