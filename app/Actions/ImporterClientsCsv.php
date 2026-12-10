<?php
declare(strict_types=1);

namespace App\Actions;

use App\Data\ResultatImportClients;
use App\Support\SocieteActive;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ImporterClientsCsv
{
    private const COLONNES = ['code', 'nom', 'agence_code', 'telephone', 'email', 'observations', 'actif'];
    private const LIMITE_LIGNES = 1000;

    public function __construct(private readonly GererClient $gestion)
    {
    }

    public function executer(UploadedFile $fichier): ResultatImportClients
    {
        $utilisateur = Auth::user();
        abort_if($utilisateur === null, 403);
        $societeId = SocieteActive::id($utilisateur);
        $chemin = $fichier->getRealPath();
        if ($chemin === false) {
            throw ValidationException::withMessages(['fichier' => 'Impossible de lire le fichier.']);
        }

        $flux = fopen($chemin, 'rb');
        if ($flux === false) {
            throw ValidationException::withMessages(['fichier' => 'Impossible de lire le fichier.']);
        }

        try {
            $debut = fgets($flux);
            if ($debut === false) {
                throw ValidationException::withMessages(['fichier' => 'Le fichier est vide.']);
            }
            $delimiteur = substr_count($debut, ';') > substr_count($debut, ',') ? ';' : ',';
            rewind($flux);
            $colonnes = fgetcsv($flux, 0, $delimiteur, '"', '');
            if (! is_array($colonnes)) {
                throw ValidationException::withMessages(['fichier' => 'En-tête CSV introuvable.']);
            }
            $colonnes[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($colonnes[0] ?? ''));
            $colonnes = array_map(static fn (string $valeur): string => strtolower(trim($valeur)), $colonnes);
            if ($colonnes !== self::COLONNES) {
                throw ValidationException::withMessages([
                    'fichier' => 'En-tête attendu : '.implode($delimiteur, self::COLONNES),
                ]);
            }

            // Précontrôle de volume : aucun enregistrement écrit si la limite est dépassée.
            $total = 0;
            while (($controle = fgetcsv($flux, 0, $delimiteur, '"', '')) !== false) {
                if (count($controle) === 1 && trim((string) $controle[0]) === '') {
                    continue;
                }
                $total++;
                if ($total > self::LIMITE_LIGNES) {
                    throw ValidationException::withMessages([
                        'fichier' => 'Le fichier dépasse '.self::LIMITE_LIGNES.' enregistrements. Aucun client importé.',
                    ]);
                }
            }
            rewind($flux);
            fgetcsv($flux, 0, $delimiteur, '"', '');

            $importes = 0;
            $rejets = [];
            $codesRencontres = [];
            $numero = 1;
            $agences = DB::table('agences')
                ->where('societe_id', $societeId)
                ->pluck('id', 'code')
                ->all();

            while (($ligne = fgetcsv($flux, 0, $delimiteur, '"', '')) !== false) {
                $numero++;
                if (count($ligne) === 1 && trim((string) $ligne[0]) === '') {
                    continue;
                }
                $codeBrut = trim((string) ($ligne[0] ?? ''));
                if (count($ligne) !== count(self::COLONNES)) {
                    $rejets[] = ['ligne' => $numero, 'code' => $codeBrut, 'motif' => 'Nombre de colonnes incorrect.'];
                    continue;
                }
                $valeurs = array_map(static fn (string $valeur): string => trim($valeur), $ligne);
                if (! mb_check_encoding(implode('', $valeurs), 'UTF-8')) {
                    $rejets[] = ['ligne' => $numero, 'code' => $codeBrut, 'motif' => 'Le fichier doit être encodé en UTF-8.'];
                    continue;
                }
                $enregistrement = array_combine(self::COLONNES, $valeurs);
                if ($enregistrement === false) {
                    throw new RuntimeException('Colonnes CSV non conformes.');
                }
                $code = $enregistrement['code'];
                $cleCode = mb_strtolower($code, 'UTF-8');
                if (isset($codesRencontres[$cleCode])) {
                    $rejets[] = ['ligne' => $numero, 'code' => $code, 'motif' => 'Code répété dans le CSV.'];
                    continue;
                }
                $codesRencontres[$cleCode] = true;

                $agenceCode = $enregistrement['agence_code'];
                if ($agenceCode !== '' && ! array_key_exists($agenceCode, $agences)) {
                    $rejets[] = ['ligne' => $numero, 'code' => $code, 'motif' => 'Code agence inconnu dans cette société.'];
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
                    $rejets[] = ['ligne' => $numero, 'code' => $code, 'motif' => $validation->errors()->first()];
                    continue;
                }

                try {
                    $this->gestion->creer($validation->validated());
                    $importes++;
                } catch (QueryException) {
                    $rejets[] = ['ligne' => $numero, 'code' => $code, 'motif' => 'Doublon ou contrainte de base de données.'];
                }
            }

            return new ResultatImportClients($importes, count($rejets), $rejets);
        } finally {
            fclose($flux);
        }
    }
}
