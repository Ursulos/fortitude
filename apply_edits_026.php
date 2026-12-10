<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 026.
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits026_<horodatage>/.
 * À lancer après « php apply_patch.php ».
 */
// Intégration des devis natifs au calcul de performance 021K (service) et à sa page (vue).
$edits = [
    ['app/Services/PerformanceCommerciale021K.php', 'natifs_acceptes', "'taux_devis'=>null,",
        "'taux_devis'=>null,'natifs_acceptes'=>0,'natifs_ht'=>'0.00','natifs_recurrent'=>'0.00',"],
    ['app/Services/PerformanceCommerciale021K.php', 'PerformanceDevisNatifs026::integrer', "\$goals=DB::table('objectifs_commerciaux_021k')",
        "\\App\\Support\\PerformanceDevisNatifs026::integrer(\$societe,\$debut,\$fin,\$agence,\$lignes,\$nonAttribues);\n        \$goals=DB::table('objectifs_commerciaux_021k')"],
    ['app/Services/PerformanceCommerciale021K.php', 'I::somme($r->proformas_ht,$r->natifs_ht),$r->objectif_ht', "\$r->taux_objectif=I::pourcentage(\$r->proformas_ht,\$r->objectif_ht);",
        "\$r->taux_objectif=I::pourcentage(I::somme(\$r->proformas_ht,\$r->natifs_ht),\$r->objectif_ht);"],
    ['app/Services/PerformanceCommerciale021K.php', 'I::somme($total,I::somme($r->proformas_ht,$r->natifs_ht))', "\$total=I::somme(\$total,\$r->proformas_ht);",
        "\$total=I::somme(\$total,I::somme(\$r->proformas_ht,\$r->natifs_ht));"],
    ['app/Services/PerformanceCommerciale021K.php', 'PerformanceDevisNatifs026::fusionnerMensuels', "\$months=[];",
        "\$mensuels=\\App\\Support\\PerformanceDevisNatifs026::fusionnerMensuels(\$mensuels,\$societe,\$debut,\$fin,\$agence);\n        \$months=[];"],
    ['app/Services/PilotageDirection021L.php', '(float)$b->natifs_ht', "usort(\$commerciaux,static fn(object \$a,object \$b): int => (float)\$b->proformas_ht <=> (float)\$a->proformas_ht);",
        "usort(\$commerciaux,static fn(object \$a,object \$b): int => (float)\$b->proformas_ht + (float)\$b->natifs_ht <=> (float)\$a->proformas_ht + (float)\$a->natifs_ht);"],
    ['resources/views/direction021l/index.blade.php', '(float)$c->natifs_ht', "<th>{{ \$c->nom }}</th><td>{{ number_format((float)\$c->proformas_ht,0,',',' ') }} Ar</td>",
        "<th>{{ \$c->nom }}</th><td>{{ number_format((float)\$c->proformas_ht + (float)\$c->natifs_ht,0,',',' ') }} Ar</td>"],
    ['resources/views/commercial021k/index.blade.php', 'Proformas validées et devis natifs acceptés', "<small>Proformas validées sur la période</small>",
        "<small>Proformas validées et devis natifs acceptés sur la période</small>"],
    ['resources/views/commercial021k/index.blade.php', 'dont devis natifs', "<th>Proformas validées</th><th>Production HT</th>",
        "<th>Proformas + devis natifs acceptés</th><th>Production HT</th><th>dont devis natifs</th><th>Récurrent mensuel natif</th>"],
    ['resources/views/commercial021k/index.blade.php', '$r->proformas + $r->natifs_acceptes', "<td>{{ \$r->proformas }}</td><td>{{ number_format((float)\$r->proformas_ht,0,',',' ') }}</td>",
        "<td>{{ \$r->proformas + \$r->natifs_acceptes }}</td><td>{{ number_format((float)\$r->proformas_ht + (float)\$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)\$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)\$r->natifs_recurrent,0,',',' ') }}</td>"],
    ['resources/views/commercial021k/index.blade.php', '<tr><td colspan="11">Aucun commercial', "<tr><td colspan=\"9\">Aucun commercial enregistré pour cette société.</td></tr>@endforelse\n        </tbody></table></div>\n    </section>",
        "<tr><td colspan=\"11\">Aucun commercial enregistré pour cette société.</td></tr>@endforelse\n        </tbody></table></div>\n    </section>"],
    ['resources/views/commercial021k/index.blade.php', 'Devis natifs :', "<p><strong>Devis validés :</strong>",
        "<p><strong>Devis natifs :</strong> les devis commerciaux de Fortitude sont comptés dans les devis datés (émis, acceptés, refusés) et leur montant accepté entre dans la production à la date d’acceptation, comme une proforma validée. Un devis sans commercial attribué figure parmi les documents non attribués.</p>\n        <p><strong>Devis validés :</strong>"],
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
$dir = $racine.'/.fortitude_backups/edits026_'.date('Ymd_His');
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
