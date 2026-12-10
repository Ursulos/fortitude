# GUIDE FORTITUDE — LIVRAISON 021-L

## Objectif

Cette livraison **sans migration SQL** ajoute deux pages de pilotage :

- `http://127.0.0.1:8000/direction/pilotage` : direction de la société active ;
- `http://127.0.0.1:8000/direction/groupe` : accès groupe lecture/complet uniquement.

Les pages rassemblent 021-F (décaissements TTC), 021-H (résultat provisoire HT), 021-I (stock et équipement clients), 021-J (résiliations), 021-K (performance commerciale), V2 factures et encaissements, créances, opérations SAV. Aucun chiffre du classeur confidentiel n'est embarqué.

## Pré-requis et précautions

1. Faire une sauvegarde des fichiers `routes/web.php` et `resources/views/layouts/navigation019.blade.php`, car le patch les **remplace**. Il se base sur la version de 021-K.
2. Installer 021-F, H, I, J, K et le correctif 021K-A ; leurs tables doivent être présentes dans `fortitude` et `fortitude_test`.
3. Le tableau de bord de direction n'enregistre, ne modifie et ne supprime aucune donnée. Il n'y a **aucune migration MySQL** à lancer.

## Installation

Copier `livraison_021l_pilotage_direction_holding.md` dans `C:\xampp\htdocs\fortitude` puis dans CMD :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021l_pilotage_direction_holding.md
php artisan optimize:clear
php artisan --env=testing fortitude:verifier-base-test
vendor\bin\phpunit -c phpunit.fortitude021l.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 9 tests (6 unitaires et 3 d'intégration)**, à confirmer dans votre environnement. Les tests d'intégration imposent `APP_ENV=testing`, `fortitude_test`, `fortitude_test_user`, MySQL sur port 3307. Ils créent et annulent leurs sociétés temporaires dans des transactions ; ils n'ont aucune raison de toucher la production.

## Recette manuelle

1. Direction de la société A : `/direction/pilotage`, année 2026. Comparer le montant facturé HT au registre de facturation (hors reprise Sage), les crédits TTC au journal des encaissements, les créances échues à la situation actuelle et le résultat provisoire à `/resultats`.
2. Passer à la société B : confirmer qu'aucun chiffre, commercial, matériel ou retour de A n'apparaît dans sa vue.
3. Accès Holding `lecture` : `/direction/groupe` lisible, sans bouton d'écriture, comparaison par société.
4. Accès utilisateur non membre du groupe : `/direction/groupe` doit retourner HTTP 403.
5. Accès non-direction d'une société : `/direction/pilotage` doit retourner HTTP 403 sauf droit groupe.
6. Vérifier une année sans facture : les 12 mois s'affichent avec barres à zéro, sans erreur `max()`.
7. Vérifier les panneaux repliés Trésorerie, Stock, Commerce, Fiabilité ; contrôler les renvois aux dossiers sources.

## Avertissements comptables

- Facturation HT et encaissements crédités TTC mesurent des choses différentes.
- Encaissements crédités moins décaissements TTC ne constitue pas un solde bancaire certifié.
- Résultat 021-H provisoire ; les pièces fournisseurs/avoirs non classées sont signalées.
- La vue Holding additionne les entités sans éliminer les opérations intragroupe : ce **n'est pas une consolidation comptable**.
- Les créances, le parc matériel et les tickets SAV sont des états à date, contrairement aux flux de l'exercice.
- Valeur de stock indicative uniquement pour les articles avec prix d'achat, et pas la valeur comptable.
- Un dossier de résiliation validé ne prouve pas qu'un matériel a été physiquement restitué.

## Assistance

En cas d'erreur après le patch, joindre la première exception Laravel et le résultat de `vendor\bin\phpunit -c phpunit.fortitude021l.xml`. Ne jamais exécuter `migrate:fresh` ou `db:wipe`.
