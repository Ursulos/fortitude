# Guide d'installation — Fortitude 021C-B

## Problème traité

L'URL `/pilotage-financier` retournait 500 car `Brick\Math\RoundingMode::HALF_UP` n'existe pas dans la version installée. Le nom valide est `Brick\Math\RoundingMode::HalfUp`. L'algorithme d'arrondi est identique.

## Installation Windows CMD

1. Copier `livraison_021cb_correctif_arrondi_brick_math.md` dans `C:\xampp\htdocs\fortitude`.
2. Exécuter **une commande par ligne** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021cb_correctif_arrondi_brick_math.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude021c.xml
```

**Résultat attendu : 10 tests / 10**, dont un test qui exécute réellement la somme décimale et l'arrondi Brick\Math.

3. Rafraîchir `http://127.0.0.1:8000/pilotage-financier` avec Ctrl+F5. Contrôler ensuite les indicateurs financiers, les agences, les échéances et le Top 20 avec les autres écrans.

## Sécurité

Aucune migration ni changement de base MySQL. Ne pas relancer les anciennes migrations. Le correctif ne change que le support d'affichage et son fichier de tests. Il est recommandé de garder la sauvegarde automatique produite par `apply_patch.php`.

## Dépannage immédiat sans téléchargement

Dans `app\Support\Indicateurs021C.php` remplacer uniquement `RoundingMode::HALF_UP` par `RoundingMode::HalfUp`, puis faire `php artisan optimize:clear`. Cela répare la page, mais **n'ajoute pas le dixième test**. Pour la livraison complète, installer le Markdown.
