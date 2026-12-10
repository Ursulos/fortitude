<?php
declare(strict_types=1);
// Ajoute au menu Exploitation les liens « Planning techniciens » et « Tableau de bord exploitation ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'operations.planning.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('operations.preventif.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href=\"{{ route('operations.planning.index') }}\" @if(request()->routeIs('operations.planning.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Planning techniciens</span></a> @endif".$sepIns;
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href=\"{{ route('operations.tableau.index') }}\" @if(request()->routeIs('operations.tableau.*', 'operations.sla.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Tableau de bord exploitation</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (livraison 028 requise) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav029_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
