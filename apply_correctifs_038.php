<?php
declare(strict_types=1);
// Livraison 038 — correctif : limiteurs de débit. Les anciennes routes partageaient un même compteur « throttle » : après une dizaine de
// pages consultées en une minute, des pages sensibles (changement de mot de passe, export, calcul des commissions...) répondaient
// « trop de requêtes ». Chaque limiteur reçoit désormais son propre compteur. Ne modifie que les fichiers présents, idempotent,
// avec sauvegarde dans .fortitude_backups.
$remplacements = [
    'routes/groupe032.php' => [["'throttle:30,1'])", "'throttle:30,1,groupe032'])"], ["'throttle:10,1'])", "'throttle:10,1,mdp032'])"]],
    'routes/gardiennage033.php' => [["'throttle:60,1'])", "'throttle:60,1,garde033'])"], ["->middleware('throttle:10,1')->name('incidents.export')", "->middleware('throttle:10,1,export033')->name('incidents.export')"]],
    'routes/rh034.php' => [["'throttle:60,1'])", "'throttle:60,1,rh034'])"]],
    'routes/alarmes035.php' => [["'throttle:120,1'])", "'throttle:120,1,alarmes035'])"], ["->middleware('throttle:10,1')->name('abonnes.mot-de-passe')", "->middleware('throttle:10,1,mdp035')->name('abonnes.mot-de-passe')"],
        ["->middleware('throttle:20,1')->name('abonnes.mot-de-passe.afficher')", "->middleware('throttle:20,1,mdp035afficher')->name('abonnes.mot-de-passe.afficher')"]],
    'routes/apporteurs036.php' => [["'throttle:60,1'])", "'throttle:60,1,apporteurs036'])"], ["->middleware('throttle:10,1')->name('commissions.calculer')", "->middleware('throttle:10,1,calcul036')->name('commissions.calculer')"]],
    'routes/interventions037.php' => [["'throttle:60,1'])", "'throttle:60,1,interventions037'])"]],
];
$dir = __DIR__.'/.fortitude_backups/correctifs038_'.date('Ymd_His');
$modifies = 0;
foreach ($remplacements as $fichier => $paires) {
    $chemin = __DIR__.'/'.$fichier;
    if (! is_file($chemin)) {
        echo "Ignoré (livraison non appliquée) : $fichier\n";
        continue;
    }
    $contenu = (string) file_get_contents($chemin);
    $nouveau = $contenu;
    foreach ($paires as [$cherche, $remplace]) {
        if (str_contains($nouveau, $remplace)) {
            continue; // déjà corrigé
        }
        if (substr_count($nouveau, $cherche) !== 1) {
            fwrite(STDERR, "Motif introuvable ou ambigu dans $fichier : $cherche (fichier non modifié)\n");
            $nouveau = $contenu;
            break;
        }
        $nouveau = str_replace($cherche, $remplace, $nouveau);
    }
    if ($nouveau !== $contenu) {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
        copy($chemin, $dir.'/'.str_replace('/', '_', $fichier));
        file_put_contents($chemin, $nouveau);
        echo "Corrigé : $fichier\n";
        $modifies++;
    }
}
echo $modifies === 0 ? "Aucune modification nécessaire.\n" : "Terminé ($modifies fichier(s)). Sauvegarde : $dir\n";
