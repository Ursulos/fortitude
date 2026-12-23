<?php
declare(strict_types=1);
// Livraison 038 : ajoute au menu le lien « Demandes d'achat » (demandeurs, direction, comptable, accès groupe). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('achats.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "@can('viewAny', \\App\\Models\\TacheOperationnelle::class)";
if (substr_count($contenu, $ancre) < 1) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$bloc = <<<'BLADE'
@if(\App\Support\AccesAchats038::voir(auth()->user()))
    <a href="{{ route('achats.index') }}" @if(request()->routeIs('achats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Demandes d’achat</span></a>
@endif

BLADE;
$position = strpos($contenu, $ancre);
$debutLigne = strrpos(substr($contenu, 0, $position), "\n");
$debutLigne = $debutLigne === false ? 0 : $debutLigne + 1;
$dir = __DIR__.'/.fortitude_backups/nav038_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, substr($contenu, 0, $debutLigne).$bloc.substr($contenu, $debutLigne));
echo "Menu mis à jour. Sauvegarde : $dir\n";
