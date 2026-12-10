<?php
declare(strict_types=1);
// Ajoute au menu : « Devis commerciaux » (Gestion commerciale) et « Pipeline groupe » (Holding). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
$aDevis = str_contains($contenu, 'commercial.devis.index');
$aPipeline = str_contains($contenu, 'pipeline025.index');
if ($aDevis && $aPipeline) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
// Ancre du lien Pipeline : fin du bloc Mandats (024), sinon Refacturation (023), sinon Gouvernance groupe (017).
$ancrePipeline = str_contains($contenu, "route('mandats024.index')") ? 'mandats024' : (str_contains($contenu, "route('refact023.index')") ? 'refact023' : 'groupe017');
$sortie = []; $devisAjoute = $aDevis; $pipelineAjoute = $aPipeline; $dansBloc = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    if (! $aPipeline && str_contains($ligne, "routeIs('holding.*'") && ! str_contains($ligne, "'pipeline025.*'")) {
        $ligne = preg_replace("/'(mandats024|refact023|direction021l\.groupe)(\.\*)?'\)/", "'$1$2', 'pipeline025.*')", $ligne, 1) ?? $ligne;
    }
    $sortie[] = $ligne.$sep;
    if (! $devisAjoute && str_contains($ligne, "route('performance021k.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href=\"{{ route('commercial.devis.index') }}\" @if(request()->routeIs('commercial.devis.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Devis commerciaux</span></a> @endif".$sepIns;
        $devisAjoute = true;
    }
    if (! $pipelineAjoute) {
        if ($ancrePipeline === 'groupe017') { $fin = str_contains($ligne, "route('groupe017.index')"); }
        else {
            if (str_contains($ligne, "route('".$ancrePipeline.".index')")) { $dansBloc = true; }
            $fin = $dansBloc && trim($ligne) === '@endif';
        }
        if ($fin) {
            $sortie[] = "            @if(\\App\\Support\\AccesDevis025::consulterGroupe(auth()->user()))".$sepIns;
            $sortie[] = "                <a href=\"{{ route('pipeline025.index') }}\" @if(request()->routeIs('pipeline025.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pipeline commercial groupe</span></a>".$sepIns;
            $sortie[] = "            @endif".$sepIns;
            $pipelineAjoute = true;
        }
    }
}
if (! $devisAjoute || ! $pipelineAjoute) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav025_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
