<?php
declare(strict_types=1);
// Livraison 033 : ajoute au tableau Sentinel les boutons « Véhicules » et « Sorties » ainsi que le bloc « Véhicules »,
// et ajoute le lien « Exporter (CSV) » à la main courante. Idempotent, avec sauvegarde dans .fortitude_backups.
$tableau = __DIR__.'/resources/views/gardiennage030/tableau.blade.php';
$incidents = __DIR__.'/resources/views/gardiennage031/incidents.blade.php';
foreach ([$tableau, $incidents] as $f) {
    if (! is_file($f)) { fwrite(STDERR, "Fichier introuvable : $f (livraisons 030 et 031 requises)\n"); exit(1); }
}
$dir = __DIR__.'/.fortitude_backups/edits033_'.date('Ymd_His');
$sauve = static function () use ($dir, $tableau, $incidents): void {
    static $fait = false;
    if ($fait) { return; }
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
    copy($tableau, $dir.'/tableau.blade.php');
    copy($incidents, $dir.'/incidents.blade.php');
    $fait = true;
};
$modifie = 0;

$contenu = (string) file_get_contents($tableau);
if (! str_contains($contenu, 'operations.garde.vehicules')) {
    $ancreBouton = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.rapport') }}\">Heures prestées</a>";
    if (substr_count($contenu, $ancreBouton) !== 1) { fwrite(STDERR, "Ancre des boutons introuvable ou ambiguë : tableau non modifié.\n"); exit(1); }
    $contenu = str_replace($ancreBouton, $ancreBouton."\n            <a class=\"x28-bouton\" href=\"{{ route('operations.garde.vehicules') }}\">Véhicules</a>\n            <a class=\"x28-bouton\" href=\"{{ route('operations.garde.sorties') }}\">Sorties</a>", $contenu);
    $lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sortie = []; $insere = false;
    for ($i = 0; $i < count($lignes); $i += 2) {
        $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
        if (! $insere && str_contains($ligne, '<h2>Incidents</h2>') && $sortie !== [] && str_contains((string) end($sortie), '<section class="x28-panel">')) {
            $section = array_pop($sortie);
            $fin = $sep !== '' ? $sep : "\n";
            $sortie[] = "    @php \$f33 = app(\\App\\Services\\VehiculesGarde033::class)->indicateurs(); @endphp".$fin
                ."    <section class=\"x28-panel\">".$fin
                ."        <h2>Véhicules</h2>".$fin
                ."        <div class=\"x28-kpis\">".$fin
                ."            <div><span>Véhicules (hors retirés)</span><strong>{{ \$f33['total'] }}</strong></div>".$fin
                ."            <div><span>En sortie</span><strong>{{ \$f33['en_mission'] }}</strong></div>".$fin
                ."            <div><span>En maintenance</span><strong class=\"{{ \$f33['maintenance'] > 0 ? 'x30-note-alerte' : '' }}\">{{ \$f33['maintenance'] }}</strong></div>".$fin
                ."            <div><span>Échéances à traiter</span><strong class=\"{{ \$f33['alertes'] > 0 ? 'x30-alerte' : '' }}\">{{ \$f33['alertes'] }}</strong><small><a href=\"{{ route('operations.garde.vehicules') }}\">assurance, visite technique, entretien</a></small></div>".$fin
                ."            <div><span>Kilomètres ce mois</span><strong>{{ number_format(\$f33['km_mois'], 0, ',', ' ') }} km</strong></div>".$fin
                ."        </div>".$fin
                ."    </section>".$fin;
            $sortie[] = $section;
            $insere = true;
        }
        $sortie[] = $ligne.$sep;
    }
    if (! $insere) { fwrite(STDERR, "Ancre du bloc Incidents introuvable : tableau non modifié.\n"); exit(1); }
    $sauve();
    file_put_contents($tableau, implode('', $sortie));
    $modifie++;
}

$contenu = (string) file_get_contents($incidents);
if (! str_contains($contenu, 'operations.garde.incidents.export')) {
    $ancre = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.index') }}\">Gardiennage</a></p></div>";
    if (substr_count($contenu, $ancre) !== 1) { fwrite(STDERR, "Ancre de la main courante introuvable ou ambiguë : fichier non modifié.\n"); exit(1); }
    $lien = "<a class=\"x28-bouton\" href=\"{{ route('operations.garde.incidents.export', request()->except('page')) }}\">Exporter (CSV)</a> ";
    $sauve();
    file_put_contents($incidents, str_replace($ancre, $lien.$ancre, $contenu));
    $modifie++;
}
echo $modifie === 0 ? "Écrans déjà à jour.\n" : "Écrans mis à jour ($modifie fichier(s)). Sauvegarde : $dir\n";
