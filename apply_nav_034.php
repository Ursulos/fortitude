<?php
declare(strict_types=1);
// Livraison 034 : ajoute au menu le groupe « Ressources humaines » (direction et RH de la société, direction groupe complète). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "route('rh.index')")) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "@can('viewAny', \\App\\Models\\TacheOperationnelle::class)";
if (substr_count($contenu, $ancre) < 1) { fwrite(STDERR, "Ancre du menu introuvable (groupe des tâches) : aucune modification.\n"); exit(1); }
$bloc = <<<'BLADE'
@if(\App\Support\AccesRh034::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('rh.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Ressources humaines</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('rh.index') }}" @if(request()->routeIs('rh.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau RH</span></a>
            <a href="{{ route('rh.salaries') }}" @if(request()->routeIs('rh.salaries*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Dossiers du personnel</span></a>
            <a href="{{ route('rh.conges') }}" @if(request()->routeIs('rh.conges*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Congés</span></a>
        </div>
    </details>
@endif

BLADE;
$position = strpos($contenu, $ancre);
$debutLigne = strrpos(substr($contenu, 0, $position), "\n");
$debutLigne = $debutLigne === false ? 0 : $debutLigne + 1;
$dir = __DIR__.'/.fortitude_backups/nav034_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, substr($contenu, 0, $debutLigne).$bloc.substr($contenu, $debutLigne));
echo "Menu mis à jour. Sauvegarde : $dir\n";
