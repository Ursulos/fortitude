<?php
declare(strict_types=1);
// Livraison 039 : place la cloche de notifications dans l'en-tête de l'application. Idempotent, avec sauvegarde dans .fortitude_backups.
$fichier = __DIR__.'/resources/views/layouts/app.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Fichier introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "notifications039.cloche")) { echo "En-tête déjà à jour.\n"; exit(0); }
$ancres = ["<a class=\"button-link\" href=\"{{ route('compte032.mot-de-passe') }}\">Mon mot de passe</a>", "<form method=\"post\" action=\"{{ route('deconnexion') }}\">"];
$ancre = null;
foreach ($ancres as $candidate) {
    if (substr_count($contenu, $candidate) === 1) { $ancre = $candidate; break; }
}
if ($ancre === null) { fwrite(STDERR, "Ancre de l'en-tête introuvable ou ambiguë : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/layout039_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/app.blade.php');
file_put_contents($fichier, str_replace($ancre, "@include('notifications039.cloche')\n                ".$ancre, $contenu));
echo "En-tête mis à jour. Sauvegarde : $dir\n";
