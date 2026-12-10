# FORTITUDE — GUIDE D'INSTALLATION 022

## Objet

La livraison 022 introduit 14 modules activables par société et des **restrictions par rôle local**. Elle ne change aucune donnée métier ni aucun rôle préexistant. Les nouveaux réglages sont **restrictifs uniquement** : ils ne donnent aucun droit que les Policies ou contrôleurs n'autorisaient pas déjà.

- **Module activé** : pages métier accessibles conformément aux droits historiques.
- **Module désactivé** : URL directe et opérations métier interdites (403), même avec accès groupe complet pour la société concernée.
- **Héritage** : droits historiques du rôle.
- **Lecture seule** : le rôle conserve ses droits historiques de lecture, mais toute écriture sur les routes du module est interdite.
- **Bloqué** : aucune lecture ou écriture sur ce module pour le rôle ; si plusieurs rôles sont attribués à la même personne, le plus favorable s'applique.
- **Accès groupe lecture** : lecture autorisée pour les modules actifs, jamais d'écriture.
- **Accès groupe complet** : administration des réglages ; reste soumis à l'activation des modules sur chaque société, et aux contrôles métiers existants.

La vue Holding et le pilotage transversal restent consultables : les réglages des modules locaux ne masquent pas les données historiques dans les agrégats de direction. Pour masquer certains KPI Holding selon un rôle, un paramétrage spécifique sera nécessaire ultérieurement. Les raccourcis métier du tableau de bord initial peuvent rester visibles mais leurs destinations sont sécurisées par le middleware.

## 1. Compatibilité à vérifier

La livraison **remplace intégralement** `routes/web.php` et `resources/views/layouts/navigation019.blade.php` sur la base de la **021-L**. Toute personnalisation locale ultérieure doit être fusionnée avant application. Sauvegarder le projet et la base `fortitude`.

Copier `livraison_022_modules_habilitations_societes.md` à la racine du projet.

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_022_modules_habilitations_societes.md
php artisan optimize:clear
```

## 2. Base de test uniquement

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022200_create_modules_roles_022.php --pretend
```

Vérifier que la prévisualisation ne contient que la création des tables `modules_societes_022` et `restrictions_roles_modules_022` et de leurs index / contraintes. Ensuite :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_022200_create_modules_roles_022.php
vendor\bin\phpunit -c phpunit.fortitude022.xml
php artisan view:clear
php artisan view:cache
php artisan route:list --path=groupe/modules
```

**Objectif : 11 tests (5 unitaires, 6 intégration)**. Si une erreur apparaît, ne pas migrer la base principale. Les tests d'intégration imposent `APP_ENV=testing`, `fortitude_test`, `fortitude_test_user`, `port 3307` et `CURRENT_USER()` correspondant, et créent des fixtures temporaires sous transaction.

**Attention :** tant que la migration 022 n'existe pas sur une base, les routes métier protégées y répondent **503** par sécurité. Programmer la migration de production au même déploiement du correctif afin d'éviter une indisponibilité prolongée.

## 3. Base principale : sauvegarde et prévisualisation

Après **sauvegarde vérifiée de la base `fortitude`** et tests réussis :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_022200_create_modules_roles_022.php --pretend
```

La prévisualisation doit montrer uniquement les deux nouvelles tables. Puis :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_022200_create_modules_roles_022.php
php artisan optimize:clear
php artisan view:cache
```

Ne jamais utiliser `migrate:fresh`, `migrate:reset` ou `db:wipe`.

## 4. Recette fonctionnelle

Ouvrir, avec un compte **actif disposant de `acces_groupe=complet`** :

`http://127.0.0.1:8000/groupe/modules`

1. Sélectionner une société test/appropriée. Vérifier que les 14 modules sont **activés** par défaut et que toutes les restrictions sont en **Héritage**.
2. Désactiver **Stock** pour cette société : le lien disparaît du menu et `/stock` retourne 403 dans cette société. Les autres sociétés restent inchangées. Réactiver Stock.
3. Pour le rôle **stock**, placer **Stock** en **Lecture seule**. Vérifier que la consultation `/stock` reste possible pour un utilisateur du rôle selon ses droits historiques, tandis que `POST /stock/mouvements` renvoie 403. Remettre en Héritage.
4. Choisir **Bloqué** pour le rôle **stock** : le même utilisateur ne doit plus consulter `/stock`. Remettre en Héritage.
5. Un utilisateur `acces_groupe=lecture` ne peut jamais écrire ni accéder à l'administration. Le groupe complet peut consulter et administrer sans conférer de droits nouveaux aux rôles locaux.
6. Le journal `audit_log` doit tracer toute modification, avec la société concernée, l'acteur, l'avant et l'après.
7. Vérifier Stock 021-I, Résiliations 021-J, Performance 021-K, Direction 021-L, Finance et Recouvrement après retour à l'état Héritage.

## 5. Limitations volontaires

- Aucun droit par utilisateur individuel : les restrictions opèrent par **rôle local et société**.
- Pas de permissions champ par champ, ni de restrictions sur les exports existants au-delà des routes et Policies en place.
- Les opérations réalisées indirectement dans un autre module continuent de suivre le contrôle de leur route et leurs validations métier ; l'interdiction des écritures de données métier par API interne ne remplace pas un audit complet des Actions et Services existants.
- Il reste nécessaire de définir les profils métier de chaque société avant toute désactivation, en particulier lors d'installations et de résiliations où Stock et Résiliations travaillent ensemble.

La livraison ne contient aucune donnée confidentielle d'Excel et ne crée aucun utilisateur, société, facture ou équipement par défaut.
