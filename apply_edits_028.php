<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 028 (exploitation terrain).
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits028_<horodatage>/.
 * À lancer après « php artisan migrate ».
 */
$ancreTerminer = <<<'TXT'
<button type="submit">Terminer l'intervention</button></form>
TXT;
$lienCloture = <<<'TXT'
<button type="submit">Terminer l'intervention</button></form>
<p><a href="{{ route('operations.interventions.cloture', [$ticket, $intervention]) }}">Clôture détaillée : équipements, matériel, temps passé</a></p>
TXT;
$ancreNoteTicket = <<<'TXT'
Les interventions ne génèrent aucun mouvement de stock ni facture.
TXT;
$noteTicket = <<<'TXT'
La clôture simple ne génère aucun mouvement de stock ni facture ; la clôture détaillée enregistre dans le stock le matériel posé, consommé ou retiré.
TXT;
$ancreIndex = <<<'TXT'
Suivi opérationnel uniquement : aucun mouvement de stock, aucune facture ou SLA automatique n'est déclenché.
TXT;
$noteIndex = <<<'TXT'
Aucune facture ni SLA automatique n'est déclenché ; le stock n'est mouvementé que par une clôture détaillée d'intervention. <a href="{{ route('operations.parc.index') }}">Parc d'équipements</a> · <a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a>
TXT;

$edits = [
    ['bootstrap/providers.php', 'Exploitation028ServiceProvider', "    AppServiceProvider::class,",
        "    AppServiceProvider::class,\n    \\App\\Providers\\Exploitation028ServiceProvider::class,"],
    ['resources/views/operations/ticket.blade.php', 'operations.interventions.cloture', $ancreTerminer, $lienCloture],
    ['resources/views/operations/ticket.blade.php', 'La clôture simple ne génère aucun mouvement', $ancreNoteTicket, $noteTicket],
    ['resources/views/operations/index.blade.php', 'operations.parc.index', $ancreIndex, $noteIndex],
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
$dir = $racine.'/.fortitude_backups/edits028_'.date('Ymd_His');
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
