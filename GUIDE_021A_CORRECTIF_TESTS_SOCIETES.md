# Fortitude — Guide 021-A : tests catalogue

## Diagnostic

Les 6 tests structurels 021 réussissent. Les 6 tests Feature échouent pendant `setUp()` à cause de la création de sociétés de test : `Duplicate entry '255' for key 'societes.PRIMARY'`. La clé `societes.id` est `TINYINT UNSIGNED` (maximum 255). Sous MySQL, les insertions `AUTO_INCREMENT` en transaction consomment des identifiants même après rollback.

La correction utilise deux sociétés actives existantes de `fortitude_test`, sans modifier leurs informations, puis effectue toutes les écritures métier dans une transaction annulée en fin de test. Les protections de connexion (base, utilisateur SQL, port) restent présentes. Si la base de test ne contient pas deux sociétés actives, les tests s'arrêtent explicitement.

## Installation

1. Extraire `livraison_021a_correctif_tests_societes.md` depuis le ZIP et le copier dans `C:\xampp\htdocs\fortitude`.
2. Dans un nouveau terminal CMD, exécuter les commandes **ligne par ligne** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021a_correctif_tests_societes.md
php artisan --env=testing fortitude:verifier-base-test
vendor\bin\phpunit -c phpunit.fortitude021.xml
```

**Attendu : 12 tests réussis, 0 erreur.** Le problème initial était bloquant pour 6 tests, dont les assertions n'ont pas encore été exercées, donc d'autres erreurs peuvent apparaître et devront être analysées.

## Attention

- **Ne pas relancer** la migration `2026_11_01_021000_create_catalogue_references_021` : elle est déjà marquée « Ran » dans la base de test.
- Ne pas utiliser `migrate:fresh`, `migrate:refresh`, `TRUNCATE societes`, `ALTER TABLE societes AUTO_INCREMENT` ou désactiver les contraintes étrangères.
- Aucun besoin de migrer `fortitude` (base principale) pour ce correctif : il ne modifie que `tests/Feature/Catalogue021Test.php`.
- Ce correctif ne prouve pas à lui seul le bon fonctionnement du catalogue : valider ensuite le parcours fonctionnel sur la base de test.
