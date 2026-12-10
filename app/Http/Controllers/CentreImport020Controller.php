<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreerPieceComptable;
use App\Actions\ImporterClientsCsv;
use App\Models\Client;
use App\Services\CorrespondanceCsv020;
use App\Services\ImporterEcrituresCsv;
use App\Services\PrecontroleClients020;
use App\Support\AccesComptable;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Circuit unifié sans réécriture des importeurs comptables existants. */
final class CentreImport020Controller extends Controller
{
    private const SESSION = 'import_centre_020';
    private const DOSSIER = 'imports-centre-020';
    private const DUREE = 900;

    public function index(Request $request): View
    {
        [$clients, $finance] = $this->acces($request);
        // La consultation du centre et de son historique est distincte des droits d'import.
        // Aucun droit d'écriture supplémentaire n'est accordé ici.
        $lecture = Gate::allows('viewAny', Client::class)
            || Gate::allows('viewAny', \App\Models\Facture::class);
        abort_unless($clients || $finance || $lecture, 403);
        $societe = SocieteActive::id($request->user());
        $historique = DB::table('historique_imports_020')->where('societe_id', $societe)
            ->orderByDesc('id')->limit(15)->get();
        return view('imports020.index', compact('clients', 'finance', 'historique'));
    }

    public function charger(Request $request, CorrespondanceCsv020 $csv): RedirectResponse
    {
        $types = array_keys(CorrespondanceCsv020::schemas());
        $donnees = $request->validate([
            'type' => ['required', 'string', Rule::in($types)],
            'fichier' => ['required', 'file', 'max:2048', 'extensions:csv', 'mimes:csv,txt'],
        ]);
        $type = $donnees['type'];
        $this->autoriser($request, $type);
        $this->nettoyer($request);
        $jeton = bin2hex(random_bytes(32));
        $fichier = $request->file('fichier');
        $chemin = $fichier->storeAs(self::DOSSIER, $jeton.'.csv', 'local');
        if ($chemin === false) {
            throw ValidationException::withMessages(['fichier' => 'Stockage privé impossible.']);
        }
        try {
            $csv->lireEntetes(Storage::disk('local')->path($chemin));
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($chemin);
            throw $e;
        }
        $empreinte = hash_file('sha256', Storage::disk('local')->path($chemin));
        $request->session()->put(self::SESSION, [
            'jeton' => $jeton, 'type' => $type,
            'user_id' => (int) $request->user()->id,
            'societe_id' => SocieteActive::id($request->user()),
            'expire' => time() + self::DUREE,
            'empreinte' => $empreinte,
            'etape' => 'correspondance',
        ]);
        return redirect()->route('imports020.correspondance');
    }

    public function correspondance(Request $request, CorrespondanceCsv020 $csv): View
    {
        $attente = $this->attente($request, ['correspondance', 'apercu']);
        $entetes = $csv->lireEntetes($this->fichierSource($attente));
        $colonnes = CorrespondanceCsv020::colonnes($attente['type']);
        $obligatoires = CorrespondanceCsv020::obligatoires($attente['type']);
        return view('imports020.correspondance', compact('attente', 'entetes', 'colonnes', 'obligatoires'));
    }

    public function preparer(
        Request $request,
        CorrespondanceCsv020 $csv,
        PrecontroleClients020 $clients,
        ImporterEcrituresCsv $finance,
    ): RedirectResponse {
        $attente = $this->attente($request, ['correspondance', 'apercu']);
        $donnees = $request->validate(['mapping' => ['required', 'array']]);
        $mapping = $donnees['mapping'];
        $jeton = $attente['jeton'];
        $chemin = self::DOSSIER.'/'.$jeton.'_normalise.csv';
        Storage::disk('local')->delete($chemin);
        $cheminAbsolu = Storage::disk('local')->path($chemin);
        $nombre = $csv->preparer($this->fichierSource($attente), $cheminAbsolu, $attente['type'], $mapping);
        try {
            $rapport = $this->analyser($cheminAbsolu, $attente['type'], (int) $attente['societe_id'], $clients, $finance);
            $empreinte = hash_file('sha256', $cheminAbsolu);
            if ($empreinte === false) {
                throw ValidationException::withMessages(['fichier' => 'Empreinte du fichier impossible.']);
            }
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($chemin);
            throw $e;
        }
        $attente['nombre'] = $nombre;
        $attente['empreinte_prepare'] = $empreinte;
        $attente['etape'] = 'apercu';
        $request->session()->put(self::SESSION, $attente);
        return redirect()->route('imports020.apercu');
    }

    public function apercu(Request $request, PrecontroleClients020 $clients, ImporterEcrituresCsv $finance): View
    {
        $attente = $this->attente($request, ['apercu']);
        $this->fichierSource($attente);
        $chemin = $this->fichierPrepare($attente);
        $rapport = $this->analyser($chemin, $attente['type'], (int) $attente['societe_id'], $clients, $finance);
        return view('imports020.apercu', compact('attente', 'rapport'));
    }

    public function confirmer(
        Request $request,
        PrecontroleClients020 $clients,
        ImporterEcrituresCsv $finance,
        ImporterClientsCsv $importClients,
        CreerPieceComptable $gestion,
    ): RedirectResponse {
        $donnees = $request->validate([
            'jeton' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'confirmation' => ['required', 'accepted'],
        ]);
        $attente = $this->attente($request, ['apercu']);
        if (! hash_equals($attente['jeton'], $donnees['jeton'])) {
            throw ValidationException::withMessages(['confirmation' => 'Session d’import différente.']);
        }
        $this->fichierSource($attente);
        $chemin = $this->fichierPrepare($attente);
        $societe = (int) $attente['societe_id'];
        $type = $attente['type'];
        try {
            $nombre = DB::transaction(function () use ($chemin, $societe, $type, $clients, $finance, $importClients, $gestion, $attente, $request): int {
                DB::table('societes')->where('id', $societe)->lockForUpdate()->first();
                $rapport = $this->analyser($chemin, $type, $societe, $clients, $finance);
                if ($rapport['erreurs'] !== [] || $rapport['total'] !== (int) $attente['nombre']) {
                    throw ValidationException::withMessages(['import' => 'Prévisualisation obsolète : import annulé. Reprenez la correspondance.']);
                }
                if ($type === 'clients') {
                    $televerse = new UploadedFile($chemin, 'import_clients.csv', 'text/csv', null, true);
                    $resultat = $importClients->executer($televerse);
                    if ($resultat->rejetes !== 0 || $resultat->importes !== $rapport['total']) {
                        throw ValidationException::withMessages(['import' => 'Un client est devenu invalide : import annulé entièrement.']);
                    }
                    $nombre = $resultat->importes;
                } else {
                    $nombre = $finance->executer($chemin, $type, $societe, $gestion);
                }
                DB::table('historique_imports_020')->insert([
                    'societe_id' => $societe,
                    'user_id' => (int) $request->user()->id,
                    'type' => $type,
                    'nombre' => $nombre,
                    'empreinte_sha256' => $attente['empreinte_prepare'],
                    'created_at' => now(),
                ]);
                return $nombre;
            }, 2);
        } catch (QueryException $e) {
            report($e);
            throw ValidationException::withMessages(['import' => 'Conflit en base : import annulé. Aucun enregistrement conservé.']);
        }
        $this->nettoyer($request);
        return redirect()->route('imports020.index')->with('succes', $nombre.' enregistrement(s) importé(s).');
    }

    /** @return array{total:int,lignes:array,erreurs:array} */
    private function analyser(string $chemin, string $type, int $societe, PrecontroleClients020 $clients, ImporterEcrituresCsv $finance): array
    {
        return $type === 'clients' ? $clients->analyser($chemin, $societe) : $finance->analyser($chemin, $type, $societe);
    }

    /** @return array{0:bool,1:bool} */
    private function acces(Request $request): array
    {
        return [Gate::allows('import', Client::class), AccesComptable::ecrire($request->user())];
    }

    private function autoriser(Request $request, string $type): void
    {
        if ($type === 'clients') {
            Gate::authorize('import', Client::class);
        } else {
            abort_unless(AccesComptable::ecrire($request->user()), 403);
        }
    }

    /** @param list<string> $etapes @return array<string,mixed> */
    private function attente(Request $request, array $etapes): array
    {
        $attente = $request->session()->get(self::SESSION);
        abort_unless(is_array($attente) && in_array($attente['etape'] ?? null, $etapes, true), 404);
        abort_unless(is_string($attente['jeton'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/', $attente['jeton']) === 1
            && (int) ($attente['societe_id'] ?? -1) === SocieteActive::id($request->user())
            && (int) ($attente['user_id'] ?? -1) === (int) $request->user()->id
            && (int) ($attente['expire'] ?? 0) >= time()
            && in_array($attente['type'] ?? null, array_keys(CorrespondanceCsv020::schemas()), true), 404);
        $this->autoriser($request, $attente['type']);
        return $attente;
    }

    /** @param array<string,mixed> $attente */
    private function fichierSource(array $attente): string
    {
        return $this->verifierFichier(self::DOSSIER.'/'.$attente['jeton'].'.csv', $attente['empreinte']);
    }

    /** @param array<string,mixed> $attente */
    private function fichierPrepare(array $attente): string
    {
        return $this->verifierFichier(self::DOSSIER.'/'.$attente['jeton'].'_normalise.csv', $attente['empreinte_prepare'] ?? '');
    }

    private function verifierFichier(string $relatif, string $empreinte): string
    {
        abort_unless(Storage::disk('local')->exists($relatif), 404);
        $chemin = Storage::disk('local')->path($relatif);
        $actuel = hash_file('sha256', $chemin);
        abort_unless($actuel !== false && hash_equals($empreinte, $actuel), 404);
        return $chemin;
    }

    private function nettoyer(Request $request): void
    {
        $ancien = $request->session()->get(self::SESSION);
        if (is_array($ancien) && is_string($ancien['jeton'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/', $ancien['jeton']) === 1) {
            Storage::disk('local')->delete([
                self::DOSSIER.'/'.$ancien['jeton'].'.csv',
                self::DOSSIER.'/'.$ancien['jeton'].'_normalise.csv',
            ]);
        }
        $request->session()->forget(self::SESSION);
    }
}
