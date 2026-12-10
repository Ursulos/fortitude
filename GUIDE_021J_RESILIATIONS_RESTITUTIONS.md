# Fortitude — Guide de la livraison 021-J

## Objectif

Le dossier de résiliation est lié à un contrat client 014, au registre historique des résiliations V2 et au journal de stock 021-I. La validation photographie les matériels encore installés chez le client (sur le site du contrat s’il est précisé). Une restitution est un mouvement physique réel et documenté, jamais une conséquence automatique de la décision administrative.

### Différences entre types
- **Résiliation** : fermeture du contrat lors de la validation à la date d’effet, échéances futures ou chevauchantes signalées, restitution du matériel suivie.
- **Suspension** : contrat suspendu, aucune restitution automatique ; réactivation à gérer séparément dans les contrats avec contrôle des échéances signalées.
- **Retrait** : matériel à restituer sans fermer le contrat.

## 1. Installer le code

Copier `livraison_021j_resiliations_restitutions.md` à `C:\xampp\htdocs\fortitude`. Dans un CMD neuf, chaque commande sur **une seule ligne** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021j_resiliations_restitutions.md
php artisan optimize:clear
```

Le correctif remplace `routes/web.php`, `resources/views/layouts/navigation019.blade.php`, `app/Services/StockMateriel021I.php` et `app/Http/Controllers/StockMateriel021IController.php`. Vérifier qu’aucune modification locale non intégrée ne serait écrasée ; l’utilitaire fait des sauvegardes `.fortitude_backups`.

## 2. Tester uniquement sur fortitude_test

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php --pretend
```

Lire la prévisualisation : création de 2 tables de dossiers, ajout de 2 colonnes non destructives aux échéances. Puis :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php
vendor\bin\phpunit -c phpunit.fortitude021j.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 13 tests (7 unitaires + 6 intégration), 0 échec, 0 erreur, 0 avertissement**. Les tests d’intégration n’ont pas été exécutés contre votre MySQL depuis cet environnement ; signaler toute erreur. Aucun appel externe ni donnée du classeur confidentiel dans les fixtures.

## 3. Déployer sur la base principale fortitude

**Seulement après réussite des tests ET sauvegarde complète de `fortitude`** :

```cmd
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php --pretend
```

Si seules les opérations prévues sont présentes :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php
php artisan optimize:clear
php artisan view:cache
```

**Ne jamais utiliser `migrate:fresh` ou `db:wipe`.** Si Laravel indique la migration comme déjà exécutée mais qu’une table manque, interrompre et examiner.

## 4. Recette manuelle

1. Ouvrir `http://127.0.0.1:8000/resiliations`, vérifier les permissions et le menu Stocks et équipements.
2. Sur un contrat de test actif avec du matériel installé via le stock 021-I, créer une demande et l’ouvrir. Tant qu’elle est en demande, le contrat n’est pas clos et le stock ne change pas.
3. Valider à la date d’effet ou après. Contrat clos (ou suspendu) ; échéances futures signalées, photographie du parc client/site.
4. Restituer une quantité partielle, avec bon et déclaration de contrôle. Vérifier le stock au dépôt et le solde du client.
5. Tenter une clôture avec du matériel manquant : refus. Restituer le reste, contrôler les impayés sans les effacer, puis clôturer.
6. Tester une suspension sans retour automatique et un retrait sans modification du statut contractuel.
7. Tester la lecture seule groupe et la séparation des sociétés.

## Limitations importantes et sécurité métier

- **Pas de suppression automatique de factures, avoirs ou impayés.** Les échéances de contrat chevauchantes sont *signalées* via `bloquee_021j` et le contrat est fermé ou suspendu. Les workflows de facturation futurs devront respecter ce drapeau ; la facturation déjà émise demeure à contrôler manuellement.
- **Matériel réutilisable uniquement :** la restitution contrôlée dans 021-J crédite immédiatement le dépôt via 021-I. Un matériel en panne ou en quarantaine ne doit pas passer par ce formulaire, car la quarantaine physique et la remise en état sont à développer séparément.
- **Attribution des matériels :** le stock 021-I est suivi par client et site, **pas encore individuellement par contrat**. Si plusieurs contrats partagent un site, le relevé est celui du site, à vérifier sur place. Les données historiques sans site ou numéro de série ne sont pas inventées.
- Une suspension se réactive via les fonctionnalités Contrats déjà existantes, mais la remise en circulation d’échéances signalées ne se fait pas automatiquement.
- Les dossiers de résiliation créés avant 021-J restent dans la table historique V2. Ils ne sont pas convertis automatiquement en nouveaux dossiers pour éviter toute hypothèse non fiable sur les contrats associés.

## Contenu

- 1 migration additive : `dossiers_resiliation_021j`, `materiel_resiliation_021j` et indicateurs d’échéances.
- 2 services (dont mise à jour du moteur de stock existant), 2 contrôleurs (dont contrôle de retour), 2 supports, 2 vues Blade, 1 CSS, routes/navigation, tests et configuration PHPUnit.
