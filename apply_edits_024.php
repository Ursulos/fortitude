<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 024.
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits024_<horodatage>/.
 * À lancer APRÈS « php artisan migrate ».
 */
$edits = [
    ['app/Support/ModulesSocietes022.php', "'lecteur','juridique'",
        "public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur'];",
        "public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'];"],
    ['app/Support/ModulesSocietes022.php', 'ProfilsServices024::decision',
        "        \$roles = DB::table('user_societes')->where('user_id', \$user->id)\n            ->where('societe_id', \$societe)->pluck('role')->all();\n        if (\$roles === []) {",
        "        // 024 : accès issus d'un mandat ou rôle de service seul = profil limité aux modules du catalogue.\n        \$profil = ProfilsServices024::decision(\$user, \$societe, \$module, \$ecriture);\n        if (\$profil !== null) {\n            return \$profil;\n        }\n        \$roles = DB::table('user_societes')->where('user_id', \$user->id)\n            ->where('societe_id', \$societe)->pluck('role')->all();\n        if (\$roles === []) {"],
    ['app/Http/Controllers/GouvernanceGroupe017Controller.php', "'lecteur', 'juridique'",
        "private const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur'];",
        "private const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur', 'juridique', 'intervenant'];"],
    ['resources/views/groupe017/index.blade.php', "'lecteur','juridique'",
        "@foreach(['direction','comptable','recouvrement','commercial','stock','lecteur'] as \$role)",
        "@foreach(['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'] as \$role)"],
    ['app/Support/AccesOperations.php', "'direction', 'stock', 'intervenant'",
        "->where('user_id', \$user->id)->whereIn('role', ['direction', 'stock'])->exists();",
        "->where('user_id', \$user->id)->whereIn('role', ['direction', 'stock', 'intervenant'])->exists();"],
    ['app/Support/AccesTravail018.php', "'stock', 'juridique', 'intervenant'",
        "|| self::roleLocal(\$user, ['direction', 'comptable', 'commercial', 'recouvrement', 'stock']);",
        "|| self::roleLocal(\$user, ['direction', 'comptable', 'commercial', 'recouvrement', 'stock', 'juridique', 'intervenant']);"],
    ['app/Support/AccesResiliation021J.php', "self::role(\$user, ['juridique'])",
        "return AccesStock021I::voir(\$user);",
        "return AccesStock021I::voir(\$user) || self::role(\$user, ['juridique']);"],
    ['app/Support/AccesMfa.php', 'MandatsService024::installe()',
        "        return DB::table('user_societes')\n            ->where('user_id', \$user->id)\n            ->whereIn('role', ['direction', 'comptable'])\n            ->exists();",
        "        // 024 : tout accès issu d'un mandat (accès à une autre société) exige la double authentification.\n        \$mandats = \\App\\Services\\MandatsService024::installe();\n\n        return DB::table('user_societes')\n            ->where('user_id', \$user->id)\n            ->where(static function (\$q) use (\$mandats): void {\n                \$q->whereIn('role', ['direction', 'comptable']);\n                if (\$mandats) {\n                    \$q->orWhereNotNull('mandat_id');\n                }\n            })\n            ->exists();"],
    ['tests/Unit/ModulesSocietes022UnitTest.php', 'assertCount(8, ModulesSocietes022::ROLES)',
        "self::assertCount(6, ModulesSocietes022::ROLES);",
        "self::assertCount(8, ModulesSocietes022::ROLES); // 024 : + juridique, intervenant"],
    // Optionnel : rend au compteur d'identifiants de societes sa valeur normale après la suite 022 (sinon le test 017 échoue ensuite).
    ['tests/Feature/ModulesSocietes022FeatureTest.php', 'CompteurSocietes024::restaurer',
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        parent::tearDown();",
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        \\Tests\\Concerns\\CompteurSocietes024::restaurer();\n        parent::tearDown();", true],
    // Optionnel (livraison 023 présente) : rend au compteur d'identifiants de societes sa valeur normale après les tests.
    ['tests/Feature/RefacturationInterne023FeatureTest.php', 'CompteurSocietes024::restaurer',
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        parent::tearDown();",
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        \\Tests\\Concerns\\CompteurSocietes024::restaurer();\n        parent::tearDown();", true],
];

$racine = __DIR__;
$plan = [];
$erreurs = [];
foreach (array_map(static fn (array $e): array => $e + [4 => false], $edits) as [$rel, $marqueur, $cherche, $remplace, $optionnel]) {
    $chemin = $racine.'/'.$rel;
    if (! is_file($chemin)) {
        if ($optionnel) { echo "Ignoré (fichier absent) : $rel\n"; continue; }
        $erreurs[] = "Fichier introuvable : $rel"; continue;
    }
    $contenu = $plan[$rel]['contenu'] ?? (string) file_get_contents($chemin);
    $plan[$rel]['origine'] ??= (string) file_get_contents($chemin);
    if (str_contains($contenu, $marqueur)) {
        echo "Déjà appliqué : $rel (".substr($marqueur, 0, 40).")\n";
        $plan[$rel]['contenu'] = $contenu;
        continue;
    }
    // Ancre tolérante aux fins de ligne mélangées (LF et CRLF dans un même fichier).
    $motif = '/'.implode('\r?\n', array_map(static fn (string $l): string => preg_quote($l, '/'), explode("\n", $cherche))).'/';
    $nb = preg_match_all($motif, $contenu, $trouve, PREG_OFFSET_CAPTURE);
    if ($nb !== 1) { $erreurs[] = "Ancre introuvable ou ambiguë ($nb occurrence(s)) dans $rel : ".substr($cherche, 0, 60); continue; }
    [$texte, $debut] = $trouve[0][0];
    $fin = $debut + strlen($texte);
    $eol = (str_contains($texte, "\r\n") || substr($contenu, $fin, 2) === "\r\n") ? "\r\n" : "\n";
    $nouveau = str_replace("\n", $eol, str_replace("\r\n", "\n", $remplace));
    $plan[$rel]['contenu'] = substr($contenu, 0, $debut).$nouveau.substr($contenu, $fin);
    echo "À modifier : $rel\n";
}
if ($erreurs !== []) {
    fwrite(STDERR, "ABANDON, aucun fichier modifié :\n- ".implode("\n- ", $erreurs)."\n");
    exit(1);
}
$dir = $racine.'/.fortitude_backups/edits024_'.date('Ymd_His');
$ecrits = 0;
foreach ($plan as $rel => $p) {
    if (($p['contenu'] ?? $p['origine']) === $p['origine']) { continue; }
    $dest = $dir.'/'.$rel;
    if (! is_dir(dirname($dest)) && ! mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) { fwrite(STDERR, "Sauvegarde impossible : $rel\n"); exit(1); }
    copy($racine.'/'.$rel, $dest);
    file_put_contents($racine.'/'.$rel, $p['contenu']);
    $ecrits++;
}
echo $ecrits === 0 ? "Rien à faire : toutes les modifications sont déjà en place.\n" : "$ecrits fichier(s) modifié(s). Sauvegarde : $dir\n";
