<?php
declare(strict_types=1);
// Ajoute le lien « Mandats de service » dans le menu Holding. Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'mandats024.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
// Ancre : fin du bloc « Refacturation interne » (023) si présent, sinon le lien Gouvernance groupe (017).
$ancreFin = str_contains($contenu, "route('refact023.index')") ? 'refact023' : 'groupe017';
$sortie = []; $insere = false; $dansBloc = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    if (str_contains($ligne, "routeIs('holding.*'")) {
        if (str_contains($ligne, "'refact023.*')")) { $ligne = str_replace("'refact023.*')", "'refact023.*', 'mandats024.*')", $ligne); }
        elseif (str_contains($ligne, "'direction021l.groupe')")) { $ligne = str_replace("'direction021l.groupe')", "'direction021l.groupe', 'mandats024.*')", $ligne); }
    }
    $sortie[] = $ligne.$sep;
    if ($insere) { continue; }
    if ($ancreFin === 'refact023') {
        if (str_contains($ligne, "route('refact023.index')")) { $dansBloc = true; }
        if ($dansBloc && trim($ligne) === '@endif') { $apres = true; } else { $apres = false; }
    } else {
        $apres = str_contains($ligne, "route('groupe017.index')");
    }
    if ($apres) {
        $sortie[] = "            @if(\\App\\Support\\AccesMandats024::consulter(auth()->user()))".$sep;
        $sortie[] = "                <a href=\"{{ route('mandats024.index') }}\" @if(request()->routeIs('mandats024.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Mandats de service</span></a>".$sepIns;
        $sortie[] = "            @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav024_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
