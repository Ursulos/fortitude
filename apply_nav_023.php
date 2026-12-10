<?php
declare(strict_types=1);
// Ajoute le lien « Refacturation interne » dans le menu Holding. Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'refact023.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "route('groupe017.index')";
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
    if (str_contains($ligne, "routeIs('holding.*', 'groupe017.*', 'direction021l.groupe')")) {
        $ligne = str_replace("'direction021l.groupe')", "'direction021l.groupe', 'refact023.*')", $ligne);
    }
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, $ancre)) {
        $sortie[] = "            @if(\\App\\Support\\AccesRefacturation023::consulter(auth()->user()))".($sep ?: "\n");
        $sortie[] = "                <a href=\"{{ route('refact023.index') }}\" @if(request()->routeIs('refact023.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Refacturation interne</span></a>".($sep ?: "\n");
        $sortie[] = "            @endif".($sep ?: "\n");
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav023_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
