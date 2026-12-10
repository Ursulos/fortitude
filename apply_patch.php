<?php
declare(strict_types=1);

/**
 * Application locale de fichiers Markdown de livraison Fortitude.
 * Utilisation : php apply_patch.php livraison_002_clients.md
 */
$racine = __DIR__;
$nomPatch = $argv[1] ?? 'livraison_002_clients.md';
if (basename($nomPatch) !== $nomPatch) {
    fwrite(STDERR, "Fichier Markdown attendu à la racine du projet.\n");
    exit(1);
}
$cheminPatch = $racine.DIRECTORY_SEPARATOR.$nomPatch;
$texte = is_file($cheminPatch) ? file_get_contents($cheminPatch) : false;
if ($texte === false) {
    fwrite(STDERR, "Fichier de livraison introuvable.\n");
    exit(1);
}

$modele = '/^### FILE: ([^\r\n|]+) \| MODE: (create|replace)\r?\n(`{3,4})[^\r\n]*\r?\n(.*?)\r?\n\3[ \t]*(?=\r?\n|\z)/ms';
preg_match_all($modele, $texte, $correspondances, PREG_SET_ORDER);
if (count($correspondances) === 0 || count($correspondances) !== substr_count($texte, '### FILE: ')) {
    fwrite(STDERR, "Format Markdown invalide : aucun bloc ou bloc incomplet.\n");
    exit(1);
}

$travaux = [];
$dejaVus = [];
foreach ($correspondances as $c) {
    $relatif = trim($c[1]);
    if (! preg_match('#^[a-zA-Z0-9_./-]+$#', $relatif)
        || str_starts_with($relatif, '/')
        || in_array('..', explode('/', $relatif), true)
        || isset($dejaVus[$relatif])) {
        fwrite(STDERR, "Chemin invalide ou doublon : {$relatif}\n");
        exit(1);
    }
    $dejaVus[$relatif] = true;
    $chemin = $racine.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relatif);
    $mode = $c[2];
    $existe = file_exists($chemin);
    if (($mode === 'create' && $existe) || ($mode === 'replace' && ! is_file($chemin))) {
        fwrite(STDERR, "Conflit sur {$relatif} : attendu {$mode}. Aucun changement appliqué.\n");
        exit(1);
    }
    $contenu = str_replace("\r\n", "\n", $c[4])."\n";
    $travaux[] = ['relatif' => $relatif, 'chemin' => $chemin,
        'mode' => $mode, 'contenu' => $contenu];
}

$idSauvegarde = date('Ymd_His').'_'.bin2hex(random_bytes(3));
$dossierSauvegarde = $racine.DIRECTORY_SEPARATOR.'.fortitude_backups'.DIRECTORY_SEPARATOR.$idSauvegarde;
if (! mkdir($dossierSauvegarde, 0700, true) && ! is_dir($dossierSauvegarde)) {
    throw new RuntimeException('Impossible de créer les sauvegardes.');
}
foreach ($travaux as $t) {
    if ($t['mode'] !== 'replace') {
        continue;
    }
    $destination = $dossierSauvegarde.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $t['relatif']);
    if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0700, true) && ! is_dir(dirname($destination))) {
        throw new RuntimeException('Impossible de créer un sous-dossier de sauvegarde.');
    }
    if (! copy($t['chemin'], $destination)) {
        throw new RuntimeException('Sauvegarde impossible : '.$t['relatif']);
    }
}

$effectues = [];
try {
    foreach ($travaux as $t) {
        if (! is_dir(dirname($t['chemin'])) && ! mkdir(dirname($t['chemin']), 0750, true) && ! is_dir(dirname($t['chemin']))) {
            throw new RuntimeException('Impossible de créer le dossier : '.$t['relatif']);
        }
        $temp = tempnam(dirname($t['chemin']), '.fortitude_');
        if ($temp === false || file_put_contents($temp, $t['contenu'], LOCK_EX) === false) {
            throw new RuntimeException('Impossible d\'écrire : '.$t['relatif']);
        }
        if (! rename($temp, $t['chemin'])) {
            @unlink($temp);
            throw new RuntimeException('Impossible de remplacer : '.$t['relatif']);
        }
        $effectues[] = $t;
        echo "OK : {$t['relatif']}\n";
    }
} catch (Throwable $e) {
    foreach (array_reverse($effectues) as $t) {
        if ($t['mode'] === 'create') {
            @unlink($t['chemin']);
        } else {
            $backup = $dossierSauvegarde.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $t['relatif']);
            copy($backup, $t['chemin']);
        }
    }
    fwrite(STDERR, "Erreur, restauration tentée : {$e->getMessage()}\n");
    exit(1);
}
echo "Livraison appliquée. Sauvegarde : {$dossierSauvegarde}\n";
