# Fortitude 020J-B — Correctif de l'erreur 500 Vue Holding

## Symptôme

HTTP 500 sur `/holding` après la livraison 020-J, Blade indique « Variable non définie $mensuelHolding020j » à la ligne 71. Les deux autres séries sont concernées par le même risque.

## Modification

Le contrôleur `HoldingController` récupère exactement le même rapport consolidé que précédemment, le transforme avec `SeriesHolding020JB::depuisRapport()` (trois séries pour les graphiques) et les transmet explicitement à la vue. Le template ne construit plus les séries localement. Il conserve les quatre KPI, les trois graphiques, les cinq panneaux repliables, les deux tableaux et les règles d'accès existantes. Le correctif contient aussi la correction du test 020J-A. Aucune requête SQL nouvelle.

## Installation Windows

1. Faire une copie de sécurité si tu as personnalisé `HoldingController.php` ou `holding/index.blade.php` depuis la livraison 020-J.
2. Copier **`livraison_020jb_correctif_holding_500.md`** dans **`C:\xampp\htdocs\fortitude`**.
3. Exécuter :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_020jb_correctif_holding_500.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude020jb.xml
```

**Résultat attendu : 14 tests passants** (7 de 020-J, 7 nouveaux tests 020J-B). Ces tests couvrent les transformations et la structure, mais pas le rendu HTTP avec les données réelles.

4. Faire `Ctrl + F5` dans le navigateur sur `http://127.0.0.1:8000/holding`, vérifier que les trois graphiques s'affichent et ouvrir les panneaux secondaires.
5. Contrôler une année N et N-1 sur les tableaux et confirmer les montants.

## Si le message persiste

Exécuter `php artisan view:clear` puis réessayer. Si une nouvelle exception survient, transmettre son message et la ligne. Il n'est pas nécessaire de lancer `migrate` ou de modifier la base MySQL.

## Sans ZIP

Le fichier Markdown seul suffit ; il est compatible avec `apply_patch.php`. Si le transfert de fichiers continue d'échouer, les changements les plus importants concernent les données explicitement passées par `HoldingController` à la vue.
