<?php
declare(strict_types=1);
// Livraison 032 : ajoute au menu « Holding et gouvernance » le lien « Utilisateurs » (direction groupe complète)
// et, dans l'en-tête, le lien « Mon mot de passe ». Idempotent, avec sauvegarde dans .fortitude_backups.
$nav = __DIR__.'/resources/views/layouts/navigation019.blade.php';
$app = __DIR__.'/resources/views/layouts/app.blade.php';
foreach ([$nav, $app] as $f) {
    if (! is_file($f)) { fwrite(STDERR, "Fichier introuvable : $f\n"); exit(1); }
}
$dir = __DIR__.'/.fortitude_backups/nav032_'.date('Ymd_His');
$sauve = static function () use ($dir, $nav, $app): void {
    static $fait = false;
    if ($fait) { return; }
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
    copy($nav, $dir.'/navigation019.blade.php');
    copy($app, $dir.'/app.blade.php');
    $fait = true;
};
$modifie = 0;

$contenu = (string) file_get_contents($nav);
if (! str_contains($contenu, 'groupe032.utilisateurs')) {
    $ancre = "route('groupe017.index')";
    $lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sortie = []; $insere = false;
    for ($i = 0; $i < count($lignes); $i += 2) {
        $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
        $sortie[] = $ligne.$sep;
        if (! $insere && str_contains($ligne, $ancre) && str_contains($ligne, '<a ')) {
            $fin = $sep !== '' ? $sep : "\n";
            $sortie[] = "            @if((string)(auth()->user()->acces_groupe ?? '') === 'complet')".$fin
                ."                <a href=\"{{ route('groupe032.utilisateurs') }}\" @if(request()->routeIs('groupe032.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Utilisateurs</span></a>".$fin
                ."            @endif".$fin;
            $insere = true;
        }
    }
    if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (lien « Gouvernance groupe ») : aucune modification.\n"); exit(1); }
    $nouveau = implode('', $sortie);
    $nouveau = str_replace("'groupe017.*', 'direction021l.groupe'", "'groupe017.*', 'groupe032.*', 'direction021l.groupe'", $nouveau);
    $sauve();
    file_put_contents($nav, $nouveau);
    $modifie++;
}

$contenu = (string) file_get_contents($app);
if (! str_contains($contenu, 'compte032.mot-de-passe')) {
    $ancre = "<form method=\"post\" action=\"{{ route('deconnexion') }}\">";
    if (substr_count($contenu, $ancre) !== 1) { fwrite(STDERR, "Ancre de l'en-tête introuvable ou ambiguë : aucune modification de app.blade.php.\n"); exit(1); }
    $lien = "<a class=\"button-link\" href=\"{{ route('compte032.mot-de-passe') }}\">Mon mot de passe</a>\n                ";
    $sauve();
    file_put_contents($app, str_replace($ancre, $lien.$ancre, $contenu));
    $modifie++;
}
echo $modifie === 0 ? "Menus déjà à jour.\n" : "Menus mis à jour ($modifie fichier(s)). Sauvegarde : $dir\n";
