# Fortitude — Guide de livraison 021

## Objet

Catalogue autonome de produits, services et prestations pour chaque société : référence unique **par société**, prix HT MGA, TVA paramétrable, unité, type, fréquence, statut, recherche et historique d'audit. Aucun tarif d'exemple préchargé. Les factures V2, contrats, devis, reprises Sage et calculs financiers ne sont pas modifiés.

## 0. Prérequis et sauvegarde

- Projet Laravel à `C:\xampp\htdocs\fortitude`, livraison **020J-B** fonctionnelle.
- MySQL 8 sur `127.0.0.1:3307`, comptes `fortitude_app` / `fortitude_test_user` séparés.
- Faire une sauvegarde du dossier de l'application et de la base **fortitude** avant toute migration sur la base principale.
- Le patch **remplace** `routes/web.php` (base livraison 020) et `resources/views/layouts/navigation019.blade.php` (base livraison 020-C). Ne pas appliquer sans fusion si ces fichiers ont été personnalisés manuellement.
- Les autres fichiers sont **créés** ; si l'un existe déjà, `apply_patch.php` peut refuser l'opération pour éviter d'écraser le travail.
- Ne jamais utiliser `migrate:fresh` ni `migrate:refresh` sur Fortitude.

## 1. Copier et appliquer les fichiers

Copier **uniquement** `livraison_021_catalogue_produits_services.md` à la racine :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021_catalogue_produits_services.md
php artisan optimize:clear
```

Si `apply_patch.php` indique un conflit, **arrêter** et fournir le message précis ; ne pas forcer l'écrasement.

## 2. Commencer exclusivement par la base TEST

Vérifier au préalable `.env.testing` (sans communiquer les identifiants). Le contrôle doit annoncer explicitement **fortitude_test / fortitude_test_user** :

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate:status
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021000_create_catalogue_references_021.php --pretend
```

**Vérifier** que la migration projetée concerne seulement `catalogue_references_021`. Ensuite seulement :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021000_create_catalogue_references_021.php
php artisan --env=testing fortitude:verifier-base-test
vendor\bin\phpunit -c phpunit.fortitude021.xml
```

**Objectif : 12 tests (6 unitaires + 6 d'intégration), sans échec.** Ces tests d'intégration écrivent uniquement dans des transactions annulées ; ils échouent si la base réelle ou l'utilisateur SQL n'est pas conforme. Ne pas exécuter en connexion de production.

## 3. Après 12/12 tests réussis : base principale

1. Sauvegarder impérativement la base `fortitude` (export vérifié) et le dossier de l'application.
2. Vérifier avec `php artisan migrate:status` l'état des migrations et que l'application pointe bien vers `fortitude`.
3. Lire la simulation :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021000_create_catalogue_references_021.php --pretend
```

4. Confirmer que la **seule nouvelle table** est `catalogue_references_021`, puis :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021000_create_catalogue_references_021.php
php artisan optimize:clear
```

5. Aller à **http://127.0.0.1:8000/catalogue** et actualiser par Ctrl + F5.

**Attention** : ne pas ouvrir `/catalogue` sur la base principale tant que la migration correspondante n'y est pas appliquée. Cela produirait une erreur 500 de type "table doesn't exist".

## 4. Recette fonctionnelle

1. Choisir la société **Aegis Alarm 24**, ouvrir « Catalogue commercial », créer une prestation de test avec code `ESSAI-001`, prix HT `125000.00`, TVA `0.2000`, fréquence mensuelle.
2. Ouvrir la fiche, changer le prix, vérifier l'historique d'audit, puis désactiver et réactiver la référence.
3. Passer à **Argos Vision 24** : `ESSAI-001` d'Aegis doit être absent ; une référence de même code peut être créée indépendamment.
4. Avec un profil `acces_groupe=lecture`, vérifier que le catalogue est consultable, mais la création, la modification et le changement de statut interdits.
5. Vérifier qu'un `id` de référence d'une autre société renvoie 404 en consultation et modification (en gardant les mêmes permissions).
6. Confirmer qu'aucune pièce financière, contrat ou écriture comptable n'a changé.

## Règles métier et limites de la première version

- Le montant est un **prix catalogue** et ne constitue pas un chiffre d'affaires, une créance, une commande ni une facture.
- Le taux de TVA se saisit sous forme décimale (`0.2000` = 20 %, `0.0000` = exonéré le cas échéant). Le taux applicable doit être confirmé par l'entreprise.
- La création de produit est **ponctuelle** dans cette première version ; les services peuvent être mensuels, trimestriels ou annuels. Aucun moteur automatique d'abonnement.
- Aucune gestion de stock dans 021 ; une référence "produit" n'est pas un article de stock comptabilisé.
- Les anciennes factures ne sont jamais recalculées lorsque le tarif catalogue change.
- L'historique affiche les 15 dernières actions, et l'intégralité des changements reste dans `audit_log`.
- La livraison 023 pourra connecter ces références aux devis/contrats/factures après validation des règles métier et des historiques de prix.

## En cas d'erreur

Ne pas relancer aveuglément les migrations ou les patches. Recopier **uniquement** le texte d'erreur et les noms des fichiers concernés ; ne pas partager `.env`, secrets, jetons ou données de clients.
