# Guide de livraison 021K-A — Graphique commercial sans données

## Correction

Le graphique sur `/commercial/performance` appelait `max(1, ...array_map(...))`. Avec un tableau vide, cette expression appelle `max(1)`, qui déclenche une exception PHP. Le correctif utilise `max(array_merge([1.0], ...))`, qui garantit une liste non vide et un dénominateur au moins égal à 1.

## Installer dans Windows CMD

Copier `livraison_021ka_correctif_graphique_vide.md` dans `C:\xampp\htdocs\fortitude`, puis exécuter **une commande par ligne** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021ka_correctif_graphique_vide.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude021k.xml
php artisan view:clear
php artisan view:cache
```

**Objectif : 17 tests réussis** (les 16 précédents + 1 test de régression). Ce résultat doit encore être confirmé sur la machine Windows.

## Validation manuelle

Ouvrir `http://127.0.0.1:8000/commercial/performance`. Vérifier les périodes sans proformas validées : la page s'affiche, l'état vide est visible et aucun calcul du graphique ne divise par zéro. Vérifier une période avec plusieurs mois pour retrouver les barres habituelles.

**Aucune migration MySQL nécessaire.** Le correctif remplace deux fichiers. Les sauvegardes sont effectuées par `apply_patch.php` avant remplacement. Ne réappliquer le patch qu'une fois.
