# Guide d'installation — Fortitude 021-I : Stock & matériel chez les clients

## 1. Fonctionnalités

Le système réutilise `articles`, `mouvements_stock` et la vue V2 `v_stock_articles` : **aucun stock parallèle**.

- **Achat** : une entrée en dépôt.
- **Installation** : une sortie du dépôt, avec affectation au client, au site si connu, et au numéro de série si l'article l'exige.
- **Retour après résiliation ou retrait** : une entrée au dépôt et une diminution exacte du matériel installé chez le même client et site. Le dossier de résiliation peut être rattaché au retour.
- **SAV, pertes et inventaire** : autres mouvements du même journal.
- **Fiche parc client** : articles, quantités et séries encore installées ; historique des installations et retours.
- **Contrôles** : disponibilité, séries, quantités, appartenance du site au client, appartenance de la résiliation, droits et journal d'audit.

**Règle essentielle** : la résiliation administrative ne vaut **pas** restitution physique. Il ne faut pas augmenter artificiellement le stock à la date de résiliation si les équipements sont encore chez le client. Le mouvement « Retour après résiliation » est enregistré **lors de la réception vérifiée**. La livraison **021-J** reliera le dossier de résiliation aux restitutions attendues et aux restitutions effectives.

Les lignes historiques sans site ou numéro de série ne sont pas enrichies artificiellement ; une opération d'inventaire et de rapprochement terrain sera nécessaire pour garantir la précision de ces données anciennes.

## 2. Installation du patch

Copier **`livraison_021i_stock_materiel_clients.md`** dans `C:\xampp\htdocs\fortitude`. Les fichiers `routes/web.php` et `resources/views/layouts/navigation019.blade.php` seront **remplacés** sur la base de référence 021-H. Conserver les personnalisations locales éventuelles ; en cas de divergence, fusionner les modifications avant d'appliquer le patch.

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021i_stock_materiel_clients.md
php artisan optimize:clear
```

## 3. Tester la migration UNIQUEMENT sur `fortitude_test`

Exécuter les lignes **séparément** : ne pas fractionner `--path`, sinon CMD interprète `path=` comme une modification de la variable d'environnement Windows.

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate:status
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php --pretend
```

Vérifier que seules des colonnes et contraintes **additives** sont prévues pour les tables `articles` et `mouvements_stock`.

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php
vendor\bin\phpunit -c phpunit.fortitude021i.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 14 tests réussis (6 unitaires + 8 intégration).** Les tests d'intégration utilisent `fortitude_test` et leurs écritures sont annulées. Les tests PHP lint et vérifications de fichiers ont été réalisés avant livraison ; aucun environnement MySQL Laravel utilisateur n'est disponible dans le conteneur de préparation.

## 4. Déploiement sur `fortitude` (seulement après validation)

1. Sauvegarder **entièrement** MySQL `fortitude` et conserver une copie du projet.
2. Vérifier le statut de la migration : `php artisan migrate:status`.
3. Prévisualiser avec la commande complète :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php --pretend
```

4. Si la prévisualisation est conforme et la sauvegarde réalisée :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php
php artisan optimize:clear
php artisan view:cache
```

**Jamais** `migrate:fresh`, `migrate:reset` ni `db:wipe` sur les bases métier.

## 5. Recette terrain

Ouvrir `http://127.0.0.1:8000/stock`.

1. Créer un article fictif « Caméra test » (suivi de série activé) et entrer une unité au dépôt avec un numéro de série fictif.
2. Enregistrer une installation chez un client et un site corrects : **dépôt -1**, **parc client +1** ; contrôler la fiche `Stock / Matériel chez les clients`.
3. Vérifier qu'une seconde sortie du même numéro de série est refusée.
4. Enregistrer le retour avec le même client/site/série, bon de reprise et éventuellement numéro du dossier de résiliation : **dépôt +1**, **parc client -1**.
5. Contrôler que l'article peut alors être installé chez un autre client.
6. Vérifier les refus : sortie sans stock, retour excédentaire, site d'un autre client, résiliation d'un autre client, profil lecture seule.
7. Contrôler les mouvements historiques V2 et `v_stock_articles` : aucune quantité existante ne doit disparaître.
8. Vérifier l'isolement entre Aegis et Argos.

## 6. Limites connues et suite

- **021-I** : gestion d'un dépôt virtuel unique par société. Plusieurs entrepôts / véhicules ne sont pas encore gérés.
- Pas d'auto-sortie sur une intervention SAV existante : chaque mouvement doit être validé ; la liaison contrôlée aux interventions sera une extension.
- **021-J** : workflow des résiliations (demande, validation, liste du matériel à récupérer, restitutions partielles, reliquat, suspension/résiliation de contrat et impact éventuel sur la facturation selon règle métier validée).
- L'inventaire reste un journal V2 en quantité. Les numéros de série des anciennes opérations non renseignées ne peuvent pas être reconstruits automatiquement.
- L'accès au client, l'article et la société est contrôlé côté serveur. La confidentialité du dossier Excel est préservée : **aucune donnée du classeur** n'est copiée dans les livrables.
