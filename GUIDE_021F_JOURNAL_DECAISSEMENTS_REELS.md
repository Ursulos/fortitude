# FORTITUDE V3 — Guide 021-F : Journal des décaissements constatés

## Périmètre

Cette étape constitue la **phase 1 de la trésorerie réelle**. Elle ajoute un journal manuel des **sorties effectivement payées** (fournisseurs, rémunérations, charges sociales, taxes, loyers, achats, investissements et autres sorties), une analyse par catégorie et une comparaison **indicative** avec les encaissements V2 déclarés « crédités » sur la même période.

Les encaissements V2 « reçu non déposé », « déposé » et « rejeté » ne sont **pas** additionnés aux crédits dans le calcul de la différence. La date d'encaissement V2 n'est pas une date de valeur bancaire certifiée. Aucun solde initial bancaire n'étant géré ici, **la différence indicative n'est ni un solde bancaire, ni un bénéfice net, ni un compte de résultat**. Le module n'ajoute pas automatiquement le journal aux prévisions 016 et ne modifie ni `encaissements`, ni `fournisseurs_factures.montant_paye`, ni les factures.

**Confidentialité :** aucune donnée, nom, valeur ou contenu du classeur privé n'entre dans cette livraison ; les chiffres de l'application sont calculés localement depuis Fortitude. Aucun service distant, script externe ou télémétrie.

## 1 — Installation du code

Sauvegardez les éventuelles personnalisations de `routes/web.php` et `resources/views/layouts/navigation019.blade.php` : ces deux fichiers sont **remplacés** par le patch sur la base de la référence 021-C, avec les nouvelles routes et le menu. Le correctif comporte aussi une nouvelle migration, un contrôleur, deux services, une validation, une vue, des styles et neuf tests de fonctionnalités.

Copiez **uniquement** `livraison_021f_journal_decaissements_reels.md` dans `C:\xampp\htdocs\fortitude` ; ouvrez une nouvelle fenêtre CMD et exécutez chaque ligne entière :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021f_journal_decaissements_reels.md
php artisan optimize:clear
```

En cas de conflit de fichiers « create » ou « replace », ne forcez pas le patch : conservez le message exact pour diagnostic.

## 2 — Migration uniquement sur fortitude_test

**Attention : la migration 021-F crée la table `decaissements_021f`.** Ne consultez pas `/tresorerie/decaissements` sur la base principale avant sa migration : la table y serait absente.

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate:status
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021600_create_decaissements_021f.php --pretend
```

Après avoir vérifié que la connexion cible réellement `fortitude_test` et que la migration affiche seulement la création de la nouvelle table, exécutez :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021600_create_decaissements_021f.php
vendor\bin\phpunit -c phpunit.fortitude021f.xml
```

**Objectif : 9 tests réussis**, comprenant : accès authentifié, création/audit, annulation sans suppression, isolation multi-sociétés, groupe lecture, validation d'un compte d'une autre société, référence unique par société, exclusion des statuts non crédités et calcul décimal exact. Les tests vérifient l'identité de connexion réelle à `fortitude_test` et utilisent une transaction annulée. **Ils n'ont pas été exécutés dans votre environnement Windows/MySQL au moment de la livraison** ; il faut impérativement contrôler le résultat.

En complément, validez la compilation des vues (erreur Blade déjà rencontrée sur une précédente livraison) :

```cmd
php artisan view:clear
php artisan view:cache
```

## 3 — Base principale fortitude : uniquement après tests OK

Sauvegardez **la base `fortitude` entière**, et vérifiez que le fichier de sauvegarde est lisible et complet. Conservez la sauvegarde à l'extérieur du projet Laravel. Vérifiez ensuite que vous êtes **environnement normal, sans `--env=testing`** :

```cmd
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_11_01_021600_create_decaissements_021f.php --pretend
```

Ne poursuivez que si seule la création de `decaissements_021f` est prévue. Appliquez alors :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021600_create_decaissements_021f.php
php artisan optimize:clear
php artisan view:cache
```

**Ne pas exécuter** `migrate:fresh`, `migrate:refresh` ou `db:wipe`.

## 4 — Recette navigateur

Ouvrir **http://127.0.0.1:8000/tresorerie/decaissements** ; le sous-menu **Finance et trésorerie > Décaissements réalisés** est également ajouté.

1. Sur l'onglet de la société active, sélectionner une période « Du / Au » (par défaut mois en cours, maximum 366 jours).
2. Contrôler les quatre KPI : entrées déclarées créditées V2, sorties enregistrées, différence indicative, montants reçus mais non crédités.
3. Ouvrir **Répartition des sorties**, **Journal**, et **Contrôles et limites** ; les tableaux détaillés sont repliés pour garder la page lisible.
4. Avec un compte `direction` ou `comptable` autorisé, saisir une sortie **déjà payée**, avec montant, bénéficiaire, mode et catégorie ; affecter un compte actif de la bonne société si disponible.
5. Vérifier que la création ne modifie pas le montant payé cumulé des factures fournisseurs V2. Si une facture fournisseur est liée, ce lien est **indicatif** pour l'instant et n'opère pas d'imputation.
6. Tester l'annulation : la ligne reste visible, les totaux sont recalculés, l'audit est conservé.
7. Changer de société : les sorties de la société précédente ne doivent pas être affichées. Tester un utilisateur groupe `lecture` : consultation oui, saisie non.

## 5 — Suite du projet

- **021-G :** soldes d'ouverture par compte, rapprochement bancaire, dates de valeur et mouvements internes (transferts deux contreparties) ; ne pas certifier les soldes avant ce rapprochement.
- **021-H :** compte de résultat séparé (produits, charges, investissements et amortissements, provisions, fiscalité), validé avec les règles comptables ; **un décaissement n'est pas forcément une charge**, notamment pour les immobilisations ou les emprunts.
- **021-E audit de couverture Excel ↔ Fortitude** : maintenir le suivi des indicateurs métier, sans importer les données du classeur dans les fichiers de livraison.
