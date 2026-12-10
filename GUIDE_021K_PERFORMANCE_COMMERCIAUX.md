# Fortitude V3 — Guide d'installation 021-K

## Portée

Pilotage de performance par commercial, société et agence, avec objectifs mensuels et attributions contrôlées. Cette livraison **n'affecte pas les factures, les encaissements ou les contrats** : elle construit des indicateurs à partir des sources existantes et ajoute trois tables dédiées.

La performance est basée sur les **proformas validées HT** (montants vente + location + ponctuels + dispositif humain). Les contrats liés à ces proformas sont comptés comme contrats démarrés mais **leur montant n'est pas ajouté une deuxième fois**. Les encaissements ne sont pas attribués faute de clé de liaison suffisamment sûre.

Les résiliations validées/clôturées utilisent la date d'effet et produisent une estimation mensuelle du montant récurrent concerné, pas un bénéfice ou une perte de trésorerie. Les conversions de prospects utilisent uniquement des contrats explicitement reliés à une opportunité.

## 1. Installation du code (toutes les commandes sur une seule ligne)

Copier `livraison_021k_performance_commerciaux.md` dans `C:\xampp\htdocs\fortitude`, puis ouvrir un nouveau CMD :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021k_performance_commerciaux.md
php artisan optimize:clear
```

**Attention :** `routes/web.php` et `resources/views/layouts/navigation019.blade.php` sont remplacés dans leur état de référence 021-J. Si ces fichiers ont été personnalisés depuis 021-J, fusionner les ajouts avant de lancer `apply_patch.php`. Le script sauvegarde les fichiers remplacés dans `.fortitude_backups`.

## 2. Vérifier la migration sur `fortitude_test`

La migration crée `objectifs_commerciaux_021k`, `affectations_commerciales_021k` et `journal_performance_021k`. Elle ne modifie pas les documents comptables historiques.

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php --pretend
```

Si la prévisualisation ne montre que les trois nouvelles tables, effectuer :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php
vendor\bin\phpunit -c phpunit.fortitude021k.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 16 tests** (9 unitaires/structurels, 7 tests d'intégration), tous réussis. Tester les cas de société sans données, proforma non attribuée, attribution manuelle, conservation des objectifs, contrat lié, conversion et résiliation.

**Limite de validation :** la syntaxe PHP et la structure du patch ont été contrôlées dans l'environnement de préparation ; le PHPUnit réel avec MySQL et la compilation Blade doivent être confirmés sur ton installation.

## 3. Base principale `fortitude`

**Uniquement après les tests réussis :** sauvegarde complète de la base `fortitude`.

```cmd
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php --pretend
```

Si la migration est `Pending`, la sauvegarde est vérifiée et le SQL est purement additif :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php
php artisan optimize:clear
php artisan view:cache
```

Ne jamais lancer `migrate:fresh`, `db:wipe`, `migrate:reset`. Si `migrate:status` annonce `Ran` alors qu'une table manque, arrêter et examiner la situation.

## 4. Vérification métier

Ouvrir `http://127.0.0.1:8000/commercial/performance`. Dans « Gestion commerciale », le menu « Performance des commerciaux » doit apparaître aux profils autorisés.

1. Créer un commercial si aucun n'existe, dans la société active.
2. Enregistrer un objectif HT, de contrats et de visites pour le mois sélectionné.
3. Vérifier une proforma validée attribuée : le chiffre doit être dans la production HT du bon commercial, une seule fois même si un contrat lui est lié.
4. Affecter explicitement une proforma auparavant non attribuée et vérifier le déplacement depuis « Documents à attribuer ».
5. Vérifier la période et l'agence. Les documents sans agence fiable n'apparaissent pas dans les résultats d'une agence précise.
6. Vérifier les résiliations : seules les résiliations **confirmées**, datées de la période, comptent.
7. Avec un compte `lecture`, confirmer l'impossibilité de poster des objectifs/attributions ; avec une direction autorisée, confirmer l'accès aux formulaires et à l'historique.

### Points de doctrine

- `Proformas validées HT` n'est pas le **chiffre d'affaires facturé** ni le **cash encaissé**. Ces derniers restent dans les modules de finance.
- `Contrats démarrés` correspond à leur **date de début**, pas nécessairement à leur date de signature.
- `Devis validés` correspond à leur **état actuel**, parmi les devis datés de la période.
- `Conversion` est une mesure de **cohorte observée à ce jour** : prospect créé sur la période, relié à un contrat par opportunité. Un prospect non lié ne sera pas présumé converti.
- `Revenu récurrent exposé` est une **estimation contractuelle mensuelle HT** associée aux résiliations, pas une facture annulée ni une écriture comptable.
- Aucun enregistrement Excel confidentiel n'est copié vers la base ni les livrables.

## 5. Étape suivante

Après validation : 021-L — Synthèse direction/holding des performances, puis revue du rapprochement des sources commerciales et indicateurs financiers.
