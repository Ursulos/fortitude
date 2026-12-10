<?php
declare(strict_types=1);
// Ajoute au menu Gestion commerciale le lien « Relances de devis ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'commercial.devis.relances')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('commercial.devis.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href=\"{{ route('commercial.devis.relances') }}\" @if(request()->routeIs('commercial.devis.relances')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Relances de devis</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (livraison 025 requise) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav027_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
