# Guide — Fortitude 020J-A : échec PHPUnit 6/7

## Origine
Échec `GraphiquesDecisionnels020JTest::test_requetes_filtrees_par_societe_et_droits` (0 au lieu de 2) : le test PHP interprète `$id` comme une variable dans la chaîne utilisée par `substr_count()`. La variable étant indéfinie, PHPUnit produit aussi un avertissement.

## Portée
Le correctif remplace uniquement `tests/Unit/GraphiquesDecisionnels020JTest.php` et protège le caractère `$` dans la chaîne recherchée. L'application, les graphiques, les filtrages des sociétés, les droits et la base MySQL ne changent pas.

## Installation (Windows / XAMPP)
1. Décompresser l'archive et copier `livraison_020ja_correctif_test_graphique.md` dans `C:\xampp\htdocs\fortitude`.
2. Ouvrir CMD et exécuter :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_020ja_correctif_test_graphique.md
vendor\bin\phpunit -c phpunit.fortitude020j.xml
```

**Résultat attendu :** 7 tests, 0 échec et disparition de l'avertissement lié à `$id`. S'il subsiste un autre avertissement, envoyer la sortie complète en lançant `vendor\bin\phpunit -c phpunit.fortitude020j.xml --display-warnings`.

Aucun `migrate`, aucune modification de données et aucun redémarrage XAMPP ne sont nécessaires. Les tests de cette livraison sont structurels et ne remplacent pas les contrôles fonctionnels d'accès inter-sociétés.
