<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Précontrôle des clients, sans création ni modification. Le contrôle final reste à l'importeur 002. */
final class PrecontroleClients020
{
    /** @return array{total:int,lignes:list<array<string,string>>,erreurs:list<array{ligne:int,motif:string}>} */
    public function analyser(string $chemin, int $societeId): array
    {
        $flux = @fopen($chemin, 'rb');
        if ($flux === false) {
            throw ValidationException::withMessages(['fichier' => 'CSV illisible.']);
        }
        try {
            $entetes = fgetcsv($flux, 0, ';', '"', '');
            if ($entetes !== CorrespondanceCsv020::colonnes('clients')) {
                throw ValidationException::withMessages(['fichier' => 'Colonnes clients incorrectes.']);
            }
            $agences = DB::table('agences')->where('societe_id', $societeId)->pluck('id', 'code')->all();
            $resultat = ['total' => 0, 'lignes' => [], 'erreurs' => []];
            $vus = [];
            $numero = 1;
            while (($valeurs = fgetcsv($flux, 0, ';', '"', '')) !== false) {
                $numero++;
                if (count($valeurs) === 1 && trim((string) $valeurs[0]) === '') {
                    continue;
                }
                $resultat['total']++;
                if (count($valeurs) !== count($entetes)) {
                    $resultat['erreurs'][] = ['ligne' => $numero, 'motif' => 'Nombre de colonnes incorrect.'];
                    continue;
                }
                $enregistrement = array_combine($entetes, array_map('trim', $valeurs));
                if (! is_array($enregistrement)) {
                    $resultat['erreurs'][] = ['ligne' => $numero, 'motif' => 'Ligne incorrecte.'];
                    continue;
                }
                $code = $enregistrement['code'];
                $cle = mb_strtolower($code);
                if (isset($vus[$cle])) {
                    $resultat['erreurs'][] = ['ligne' => $numero, 'motif' => 'Code répété dans le fichier.'];
                    continue;
                }
                $vus[$cle] = true;
                $agenceCode = $enregistrement['agence_code'];
                if ($agenceCode !== '' && ! isset($agences[$agenceCode])) {
                    $resultat['erreurs'][] = ['ligne' => $numero, 'motif' => 'Code agence inconnu dans cette société.'];
                    continue;
                }
                $donnees = [
                    'code' => $code,
                    'nom' => $enregistrement['nom'],
                    'agence_id' => $agenceCode === '' ? null : (int) $agences[$agenceCode],
                    'telephone' => $enregistrement['telephone'] ?: null,
                    'email' => $enregistrement['email'] ?: null,
                    'observations' => $enregistrement['observations'] ?: null,
                    'actif' => $enregistrement['actif'],
                ];
                $validation = Validator::make($donnees, [
                    'code' => ['required', 'string', 'max:20', Rule::unique('clients', 'code')->where('societe_id', $societeId)],
                    'nom' => ['required', 'string', 'max:200'],
                    'agence_id' => ['nullable', 'integer', Rule::exists('agences', 'id')->where('societe_id', $societeId)],
                    'telephone' => ['nullable', 'string', 'max:60'],
                    'email' => ['nullable', 'email', 'max:150'],
                    'observations' => ['nullable', 'string', 'max:10000'],
                    'actif' => ['required', 'in:0,1'],
                ]);
                if ($validation->fails()) {
                    $resultat['erreurs'][] = ['ligne' => $numero, 'motif' => (string) $validation->errors()->first()];
                } elseif (count($resultat['lignes']) < 8) {
                    $resultat['lignes'][] = $enregistrement;
                }
            }
            return $resultat;
        } finally {
            fclose($flux);
        }
    }
}
