# Guide Fortitude 021D-A — Erreur 500 Blade

## Diagnostic

La vue `statistiques/periode.blade.php` comporte des affectations `@php(...)` et plus loin des blocs `@php ... @endphp`. Ce mélange est susceptible de perturber le compilateur Blade sur les versions récentes de Laravel. Les tests unitaires de 021-D passent car ils ne compilent pas la vue complète.

## Installation

1. Décompresser le ZIP (ou utiliser directement le Markdown).
2. Copier `livraison_021da_correctif_compilation_blade.md` dans `C:\xampp\htdocs\fortitude`.
3. Dans un CMD neuf, exécuter **chaque ligne séparément** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021da_correctif_compilation_blade.md
php artisan view:clear
vendor\bin\phpunit -c phpunit.fortitude021d.xml
php artisan view:cache
```

Les tests doivent afficher **12 tests réussis** (10 anciens + 2 nouvelles régressions). `view:cache` doit se terminer sans erreur ; il compile l'ensemble des vues, ce qui peut exposer une anomalie distincte d'une autre page.

4. Recharger `http://127.0.0.1:8000/statistiques-periode` avec Ctrl+F5 ; ouvrir les analyses et confirmer les montants.

## Périmètre

- Deux lignes d'affectation Blade transformées en blocs explicites ; correction de la présentation d'un `@else`.
- Aucun calcul, route, contrôleur, service ni donnée modifiée.
- Pas de migration MySQL ; `fortitude` et `fortitude_test` inchangées.
- Aucun élément du classeur confidentiel n'a été reproduit ou intégré.

## Si le lien ZIP ne s'ouvre pas

Le Markdown seul permet l'installation ; aucun ZIP n'est nécessaire.
