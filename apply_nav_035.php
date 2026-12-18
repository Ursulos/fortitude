<?php
declare(strict_types=1);
// Livraison 035 : ajoute au menu « Service et opérations » le lien « Télésurveillance (Aegis) ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('operations.alarmes.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('operations.garde.index')") && str_contains($ligne, '<a ')) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'operations') && \\App\\Support\\AccesAlarmes035::voir(auth()->user())) <a href=\"{{ route('operations.alarmes.index') }}\" @if(request()->routeIs('operations.alarmes.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Télésurveillance (Aegis)</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (lien Gardiennage, livraison 030) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav035_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
