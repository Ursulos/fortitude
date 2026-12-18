<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\DB;

/**
 * Export CSV de la main courante (incidents de gardiennage) avec les mêmes filtres que l'écran. Chaque export est tracé
 * dans le journal de sécurité (qui, quand, combien de lignes, quels filtres). Texte protégé contre l'injection de formules.
 */
final class ExportMainCourante033
{
    public const LIGNES_MAX = 10000;

    /** @param array<string, mixed> $filtres @return array{contenu: string, lignes: int, tronque: bool} */
    public function csv(User $acteur, array $filtres): array
    {
        $societe = SocieteActive::id($acteur);
        $filtres = array_filter($filtres, static fn ($v) => $v !== null && $v !== '');
        $lignes = app(IncidentsGarde031::class)->liste($filtres)->limit(self::LIGNES_MAX + 1)->get();
        $tronque = $lignes->count() > self::LIGNES_MAX;
        if ($tronque) {
            $lignes = $lignes->take(self::LIGNES_MAX);
        }
        $texte = static function (?string $s): string {
            $s = preg_replace('/\s*[\r\n]+\s*/', ' / ', (string) $s) ?? '';
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $s = "'".$s;
            }

            return '"'.str_replace('"', '""', $s).'"';
        };
        $date = static fn (?string $s): string => $s === null || $s === '' ? '' : date('d/m/Y H:i', strtotime($s));
        $contenu = "\xEF\xBB\xBF".implode(';', ['N°', 'Survenu le', 'Poste', 'Client', 'Type', 'Gravité', 'Statut', 'Agent', 'Description', 'Mesures prises', 'Clos le', 'Ticket'])."\r\n";
        foreach ($lignes as $i) {
            $contenu .= implode(';', [
                (int) $i->id, $date((string) $i->survenu_le), $texte($i->poste_nom), $texte($i->client_nom),
                $texte(IncidentsGarde031::TYPES[$i->type] ?? $i->type), $texte(IncidentsGarde031::GRAVITES[$i->gravite] ?? $i->gravite),
                $texte(IncidentsGarde031::STATUTS[$i->statut] ?? $i->statut), $texte(trim(((string) $i->agent_prenom).' '.((string) $i->agent_nom))),
                $texte($i->description), $texte($i->mesures_prises), $date($i->clos_le === null ? null : (string) $i->clos_le), $texte($i->ticket_reference),
            ])."\r\n";
        }
        DB::table('security_events')->insert([
            'user_id' => $acteur->id, 'societe_id' => $societe, 'event_type' => 'export.main_courante', 'outcome' => 'ok', 'ip_fingerprint' => null,
            'metadata' => json_encode(['lignes' => $lignes->count(), 'tronque' => $tronque, 'filtres' => $filtres], JSON_THROW_ON_ERROR), 'happened_at' => now(),
        ]);

        return ['contenu' => $contenu, 'lignes' => $lignes->count(), 'tronque' => $tronque];
    }
}
