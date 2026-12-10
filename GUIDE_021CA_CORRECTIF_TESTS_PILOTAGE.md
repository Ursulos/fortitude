# Guide — Fortitude 021C-A

La livraison 021-C est déjà appliquée. Ne la réinstallez pas et ne lancez aucune migration.

1. Décompresser le ZIP et copier `livraison_021ca_correctif_tests_pilotage.md` dans `C:\xampp\htdocs\fortitude`.
2. Ouvrir un nouveau terminal CMD et exécuter **chaque ligne séparément** :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021ca_correctif_tests_pilotage.md
vendor\bin\phpunit -c phpunit.fortitude021c.xml
```

Objectif : **9 tests, 0 échec et 0 avertissement**. Aucune migration MySQL, aucun changement des données ni des calculs financiers.

Ensuite vérifier `http://127.0.0.1:8000/pilotage-financier`, la sélection de société, le Top 20 débiteurs et les échéances à venir. Les tests restent principalement structurels : valider séparément les montants sur les écrans financiers de Fortitude avant de déclarer le pilotage métier validé.
