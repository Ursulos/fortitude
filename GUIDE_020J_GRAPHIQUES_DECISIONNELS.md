# Guide — Fortitude 020-J : graphiques décisionnels

## But
- Holding : graphique facturé N/N-1 visible, contribution des sociétés et ancienneté des créances en sections repliables. Les 5 sections 020-I et les calculs existants restent inchangés.
- Tableau de bord société : courbe de facturation N/N-1, encaissements dans un accordéon fermé, tableau des montants réels en déroulant.
- Graphiques en SVG sans Chart.js ni CDN, sans données fictives, dessinés seulement lorsque la section est ouverte.

## Prérequis
Fortitude à jour avec les livraisons 020-H et 020-I (et le design 020-G). Le correctif remplace le layout et les deux vues : conserver vos personnalisations locales. Aucune migration MySQL et aucune modification de schéma.

## Installation
1. Sauvegardez votre projet (et idéalement la base MySQL), puis copiez le seul fichier `livraison_020j_graphiques_decisionnels.md` dans `C:\xampp\htdocs\fortitude`.
2. Exécutez dans CMD :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_020j_graphiques_decisionnels.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude020j.xml
```

3. Actualisez le navigateur avec Ctrl + F5. Vérifiez `/holding` puis le tableau de bord. Développez les graphiques secondaires et les tables.
4. Vérifiez le résultat sous un profil **sans droit financier** : aucun graphique financier de société ne doit apparaître. Vérifiez également le rôle groupe lecture sur `/holding`.

## Performance
- Holding utilise les données déjà calculées par `ConsolidationHolding` : aucune nouvelle requête.
- Sur le tableau de bord société, `Graphiques020J` exécute **deux requêtes groupées sur 24 mois** (12 mois N + 12 mois N-1), filtrées par la société active.
- Le navigateur reçoit au maximum 12 points par courbe et un point par société enregistrée. Les sections fermées ne créent pas de SVG. Le JavaScript est local et autonome.
- Les séries sont numériques uniquement pour le *tracé* : les valeurs monétaires exactes continuent d'être présentées via `Montant::afficher()`.

## Recette et limites
- Comparez plusieurs mois avec les tableaux existants (factures TTC hors reprises Sage, encaissements hors rejets).
- Les « créances échues par ancienneté » sont actuelles et non historiques ; ne pas confondre avec la comparaison annuelle.
- Les valeurs faibles et très importantes peuvent être abrégées sur les axes (k, M, Md). Le survol d'un point donne le chiffre en ariary arrondi à deux décimales. Le tableau donne le montant exact.
- Les tests sont **structurels** et ne remplacent pas un test web des droits ni un benchmark SQL. Si vous avez une volumétrie de factures importante, examinez `EXPLAIN` et les index de date/société avant déploiement à grande échelle.
