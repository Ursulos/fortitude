<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 029 (planning, délais, tableau de bord d'exploitation).
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées. Sauvegarde dans .fortitude_backups/edits029_<horodatage>/.
 * À lancer après « php artisan migrate ».
 */
$ancreTitre = <<<'TXT'
<h1>Ticket {{ $ticket->reference }}</h1>
TXT;
$titreSla = <<<'TXT'
<h1>Ticket {{ $ticket->reference }}</h1>
@include('exploitation029.sla_ticket', ['ticket' => $ticket])
TXT;
$ancreLiens = <<<'TXT'
<a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a>
TXT;
$liensIndex = <<<'TXT'
<a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a> · <a href="{{ route('operations.planning.index') }}">Planning des techniciens</a> · <a href="{{ route('operations.tableau.index') }}">Tableau de bord</a> · <a href="{{ route('operations.sla.edit') }}">Délais (SLA)</a>
TXT;

$edits = [
    ['resources/views/operations/ticket.blade.php', 'exploitation029.sla_ticket', $ancreTitre, $titreSla],
    ['resources/views/operations/index.blade.php', 'operations.planning.index', $ancreLiens, $liensIndex],
];

$racine = __DIR__;
$plan = [];
$erreurs = [];
foreach (array_map(static fn (array $e): array => $e + [4 => false], $edits) as [$rel, $marqueur, $cherche, $remplace, $optionnel]) {
    $chemin = $racine.'/'.$rel;
    if (! is_file($chemin)) {
        if ($optionnel) { echo "Ignoré (fichier absent) : $rel\n"; continue; }
        $erreurs[] = "Fichier introuvable : $rel"; continue;
    }
    $contenu = $plan[$rel]['contenu'] ?? (string) file_get_contents($chemin);
    $plan[$rel]['origine'] ??= (string) file_get_contents($chemin);
    if (str_contains($contenu, $marqueur)) {
        echo "Déjà appliqué : $rel (".substr($marqueur, 0, 40).")\n";
        $plan[$rel]['contenu'] = $contenu;
        continue;
    }
    // Ancre tolérante aux fins de ligne mélangées (LF et CRLF dans un même fichier).
    $motif = '/'.implode('\r?\n', array_map(static fn (string $l): string => preg_quote($l, '/'), explode("\n", $cherche))).'/';
    $nb = preg_match_all($motif, $contenu, $trouve, PREG_OFFSET_CAPTURE);
    if ($nb !== 1) { $erreurs[] = "Ancre introuvable ou ambiguë ($nb occurrence(s)) dans $rel : ".substr($cherche, 0, 60); continue; }
    [$texte, $debut] = $trouve[0][0];
    $fin = $debut + strlen($texte);
    $eol = (str_contains($texte, "\r\n") || substr($contenu, $fin, 2) === "\r\n") ? "\r\n" : "\n";
    $nouveau = str_replace("\n", $eol, str_replace("\r\n", "\n", $remplace));
    $plan[$rel]['contenu'] = substr($contenu, 0, $debut).$nouveau.substr($contenu, $fin);
    echo "À modifier : $rel\n";
}
if ($erreurs !== []) {
    fwrite(STDERR, "ABANDON, aucun fichier modifié :\n- ".implode("\n- ", $erreurs)."\n");
    exit(1);
}
$dir = $racine.'/.fortitude_backups/edits029_'.date('Ymd_His');
$ecrits = 0;
foreach ($plan as $rel => $p) {
    if (($p['contenu'] ?? $p['origine']) === $p['origine']) { continue; }
    $dest = $dir.'/'.$rel;
    if (! is_dir(dirname($dest)) && ! mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) { fwrite(STDERR, "Sauvegarde impossible : $rel\n"); exit(1); }
    copy($racine.'/'.$rel, $dest);
    file_put_contents($racine.'/'.$rel, $p['contenu']);
    $ecrits++;
}
echo $ecrits === 0 ? "Rien à faire : toutes les modifications sont déjà en place.\n" : "$ecrits fichier(s) modifié(s). Sauvegarde : $dir\n";
