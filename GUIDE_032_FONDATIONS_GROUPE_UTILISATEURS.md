# Guide 032 — Fondations du groupe : sociétés, utilisateurs, mot de passe, garde-fou des tests

## Ce que la livraison apporte
1. **Les 6 sociétés du groupe** : `fortitude:groupe-installer` crée NEXORA, ARGOS, AEGIS24, SENTINEL, ASTERIA, AURION si elles manquent (idempotent, ne modifie jamais une société existante). La holding (Fortitude Partners Ltd, Île Maurice) n'est **pas** une société : elle est représentée par les comptes à accès groupe, pour ne pas fausser les consolidations.
2. **Gestion des utilisateurs** (`/groupe/utilisateurs`, direction groupe « complet ») : créer un compte avec mot de passe temporaire généré (affiché une seule fois), rôle local facultatif, société d'appartenance, désactiver/réactiver, réinitialiser un mot de passe. Audit dans `audit_log` et `security_events`, sans mot de passe ni condensat.
3. **Mot de passe temporaire** : un compte dont le mot de passe est temporaire est redirigé vers « Mon mot de passe » (après la double authentification si elle est requise) tant qu'il ne l'a pas changé. Lien « Mon mot de passe » dans l'en-tête pour tous.
4. **Amorçage de la holding** : `php artisan fortitude:utilisateur-creer EMAIL "NOM" --groupe=complet` (mot de passe saisi, ou `--genere`). C'est le seul moyen d'attribuer un accès groupe (lecture/complet) : jamais depuis l'interface.
5. **Garde-fou des tests** : `tests/TestCase.php` refuse de démarrer si la base n'est pas `fortitude_test`, et un `phpunit.xml` par défaut est ajouté. Raison : 16 fichiers de tests utilisent `RefreshDatabase`, qui **efface toutes les tables** de la base configurée. Lancés sans fichier de configuration dédié (`phpunit`, `php artisan test`), ils vident la base du `.env`. C'est une cause très probable de la base `fortitude` vide.

## Installation
```
php apply_patch.php livraison_032_fondations_groupe_utilisateurs.md
php apply_nav_032.php
php artisan migrate
php artisan fortitude:groupe-installer
php artisan fortitude:utilisateur-creer direction@exemple.mg "Direction Holding" --groupe=complet
```
Ajoutez ensuite `DB_COLLATION=utf8mb4_general_ci` à votre `.env` si ce n'est pas déjà fait (conflit de collation de la vue `v_factures_calc`).

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude032.xml` — 16 tests. Les tests exigent la base `fortitude_test`, l'utilisateur `fortitude_test_user` et le port 3307 (comme les livraisons précédentes). Avant de lancer les tests : `php artisan migrate --env=testing`.

## Points d'attention
- Le test `HoldingTest` échoue déjà (3 cas) sur le projet d'origine : il date d'avant l'exigence de double authentification. Non lié à cette livraison.
- Un compte « direction » ou « comptable », ou avec un accès groupe, doit configurer la double authentification à sa première connexion.
- Pas encore fait : mandats par défaut entre sociétés (Aurion → comptabilité, Nexora → commercial, Asteria → juridique), à créer depuis « Mandats de service ».
