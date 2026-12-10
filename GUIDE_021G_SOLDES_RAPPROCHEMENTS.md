# Fortitude — Guide de la livraison 021-G

## Périmètre

- Soldes d'ouverture **par compte de la société active**, verrouillés après première saisie.
- Solde calculé = ouverture + encaissements V2 **crédités et affectés au compte** − décaissements 021-F **actifs et affectés** + virements internes entrants − virements internes sortants.
- Les opérations antérieures ou égales à la date d'ouverture sont exclues du calcul pour éviter les doubles comptages.
- Virements internes réversibles avant rapprochement, sans impact sur le total des comptes de la société.
- Lignes de relevé bancaires ou de caisse, avec solde après opération facultatif ; rapprochement 1 à 1, exact en sens et montant, réversible avec audit.
- Aucune modification de `encaissements`, `comptes`, `fournisseurs_factures`, `decaissements_021f`, ni des vues comptables V2.
- **Ce n'est pas un relevé bancaire certifié** : les encaissements V2 n'ont pas de date de valeur bancaire indépendante, les paiements non affectés à un compte ne figurent pas dans son solde, et un rapprochement exhaustif n'est pas garanti.
- Import CSV de relevés, paiements partiels et regroupés, correction d'ouverture sous procédure d'audit : non inclus dans cette phase.

## Installation sous Windows

Copier `livraison_021g_soldes_rapprochements.md` dans `C:\xampp\htdocs\fortitude`, puis exécuter :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021g_soldes_rapprochements.md
php artisan optimize:clear
```

**Attention :** le patch remplace `routes/web.php` et `resources/views/layouts/navigation019.blade.php` sur la base connue 021-F. Fusionner d'abord les ajouts locaux éventuels.

### Tester d'abord la base `fortitude_test`

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021700_create_rapprochement_bancaire_021g.php --pretend
```

Vérifier l'identité de la base de test et les 3 tables à créer. Puis :

```cmd
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021700_create_rapprochement_bancaire_021g.php
vendor\bin\phpunit -c phpunit.fortitude021g.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 10 tests d'intégration réussis et compilation Blade sans erreur.** Les tests doivent être exécutés sur l'installation Windows ; dans le conteneur de préparation, l'environnement complet Laravel/MySQL n'est pas accessible.

### Base principale après validation

1. Sauvegarder intégralement `fortitude` (pas seulement `fortitude_test`).
2. Vérifier `php artisan migrate:status` sur la base principale.
3. Prévisualiser sans modifier la base :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021700_create_rapprochement_bancaire_021g.php --pretend
```

4. Si les opérations sont conformes (création des 3 nouvelles tables uniquement) :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021700_create_rapprochement_bancaire_021g.php
php artisan optimize:clear
php artisan view:cache
```

Ne pas lancer `migrate:fresh`, `db:wipe` ni `migrate:reset`.

## Recette navigateur

- Ouvrir `http://127.0.0.1:8000/tresorerie/comptes`.
- Définir un solde initial et une date d'ouverture d'un compte de test volontairement contrôlé.
- Vérifier que seul un crédit V2 affecté à ce compte + les décaissements affectés 021-F modifient le solde calculé ; un reçu non déposé ne le modifie pas.
- Saisir une ligne de relevé, constater que le solde calculé **ne change pas**, la rapprocher avec un mouvement du même montant et sens ; vérifier l'annulation du rapprochement.
- Effectuer un virement entre deux comptes de la même société ; constater que le solde par compte change, mais pas la somme des deux comptes.
- Vérifier lecture groupe (accès sans édition) et cloisonnement des sociétés.

## Point d'attention direction

`solde calculé` = information de gestion **indicative**. `écart indicatif` = différence avec le dernier solde saisi sur relevé. Ni les soldes ni un écart nul ne constituent un bénéfice net, un rapprochement exhaustif ou une certification bancaire.

## Confidentialité

Ce correctif ne contient aucune ligne, aucun montant et aucun autre élément tiré du classeur Excel confidentiel. Il ne le téléverse vers aucun service externe.
