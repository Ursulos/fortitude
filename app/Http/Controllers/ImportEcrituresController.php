<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreerPieceComptable;
use App\Http\Requests\ConfirmerEcrituresRequest;
use App\Http\Requests\PrevisualiserEcrituresRequest;
use App\Services\ImporterEcrituresCsv;
use App\Support\AccesComptable;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ImportEcrituresController extends Controller
{
    private const SESSION = 'fortitude_import_006';
    private const DOSSIER = 'imports-financiers-006';

    public function index(Request $request): View
    {
        abort_unless($request->user() !== null && AccesComptable::ecrire($request->user()), 403);
        return view('imports-financiers.index', ['entetes' => ImporterEcrituresCsv::entetes()]);
    }

    public function charger(PrevisualiserEcrituresRequest $request, ImporterEcrituresCsv $import): RedirectResponse
    {
        $societeId = SocieteActive::id($request->user());
        $ancien = $request->session()->get(self::SESSION);
        if (is_array($ancien) && isset($ancien['jeton']) && preg_match('/^[a-f0-9]{64}$/', (string) $ancien['jeton'])) {
            Storage::disk('local')->delete(self::DOSSIER.'/'.$ancien['jeton'].'.csv');
        }
        $request->session()->forget(self::SESSION);

        $jeton = bin2hex(random_bytes(32));
        $fichier = $request->file('fichier');
        if ($fichier === null) {
            throw ValidationException::withMessages(['fichier' => 'Fichier requis.']);
        }
        $cheminRelatif = $fichier->storeAs(self::DOSSIER, $jeton.'.csv', 'local');
        if ($cheminRelatif === false) {
            throw ValidationException::withMessages(['fichier' => 'Stockage privé impossible.']);
        }
        $cheminAbsolu = Storage::disk('local')->path($cheminRelatif);
        try {
            $rapport = $import->analyser($cheminAbsolu, $request->string('type')->toString(), $societeId);
            $empreinte = hash_file('sha256', $cheminAbsolu);
            if ($empreinte === false) {
                throw ValidationException::withMessages(['fichier' => 'Lecture impossible.']);
            }
        } catch (\Throwable $erreur) {
            Storage::disk('local')->delete($cheminRelatif);
            throw $erreur;
        }
        $type = $request->string('type')->toString();
        $request->session()->put(self::SESSION, [
            'jeton' => $jeton, 'empreinte' => $empreinte, 'type' => $type,
            'societe_id' => $societeId, 'user_id' => (int) $request->user()->id,
            'expire' => time() + 900,
        ]);
        return redirect()->route('imports-financiers.apercu');
    }

    public function apercu(Request $request, ImporterEcrituresCsv $import): View
    {
        abort_unless($request->user() !== null && AccesComptable::ecrire($request->user()), 403);
        $attente = $request->session()->get(self::SESSION);
        $societeId = SocieteActive::id($request->user());
        if (! is_array($attente) || ! isset($attente['jeton'], $attente['expire'], $attente['type'])
            || (int) ($attente['societe_id'] ?? 0) !== $societeId
            || (int) ($attente['user_id'] ?? 0) !== (int) $request->user()->id
            || (int) $attente['expire'] < time()) {
            abort(404, 'Prévisualisation expirée.');
        }
        $jeton = (string) $attente['jeton'];
        $type = (string) $attente['type'];
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $jeton) === 1, 404);
        $chemin = self::DOSSIER.'/'.$jeton.'.csv';
        abort_unless(Storage::disk('local')->exists($chemin), 404);
        $empreinte = hash_file('sha256', Storage::disk('local')->path($chemin));
        abort_unless($empreinte !== false && hash_equals((string) ($attente['empreinte'] ?? ''), $empreinte), 404);
        $rapport = $import->analyser(Storage::disk('local')->path($chemin), $type, $societeId);
        return view('imports-financiers.apercu', compact('rapport', 'type', 'jeton'));
    }

    public function confirmer(
        ConfirmerEcrituresRequest $request,
        ImporterEcrituresCsv $import,
        CreerPieceComptable $gestion,
    ): RedirectResponse {
        $attente = $request->session()->get(self::SESSION);
        $societeId = SocieteActive::id($request->user());
        if (! is_array($attente) || ! isset($attente['jeton'], $attente['empreinte'], $attente['expire'])
            || ! hash_equals((string) $attente['jeton'], (string) $request->input('jeton'))
            || (int) ($attente['societe_id'] ?? 0) !== $societeId
            || (int) ($attente['user_id'] ?? 0) !== (int) $request->user()->id
            || (int) $attente['expire'] < time()) {
            throw ValidationException::withMessages(['import' => 'Prévisualisation expirée ou non autorisée.']);
        }
        $cheminRelatif = self::DOSSIER.'/'.$attente['jeton'].'.csv';
        if (! Storage::disk('local')->exists($cheminRelatif)) {
            throw ValidationException::withMessages(['import' => 'Fichier de prévisualisation introuvable.']);
        }
        $cheminAbsolu = Storage::disk('local')->path($cheminRelatif);
        $hash = hash_file('sha256', $cheminAbsolu);
        if ($hash === false || ! hash_equals((string) $attente['empreinte'], $hash)) {
            throw ValidationException::withMessages(['import' => 'Le contenu CSV a changé.']);
        }
        try {
            $nombre = $import->executer($cheminAbsolu, (string) $attente['type'], $societeId, $gestion);
        } catch (QueryException $erreur) {
            report($erreur);
            throw ValidationException::withMessages(['import' => 'Import annulé : conflit en base. Aucune ligne enregistrée.']);
        }
        Storage::disk('local')->delete($cheminRelatif);
        $request->session()->forget(self::SESSION);
        return redirect()->route('imports-financiers.index')
            ->with('succes', $nombre.' écriture(s) importée(s) dans la société active.');
    }
}
