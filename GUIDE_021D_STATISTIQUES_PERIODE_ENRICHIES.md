# Guide d'installation — Fortitude 021-D

## Objectif

Statistiques « Du/Au » plus faciles à lire sans retirer les fonctions de l'ancien classeur et de la livraison 009 : synthèse, comparaison précédente à durée égale, graphique mensuel simple, délai facture/règlement, suivi hebdomadaire cumulé et tableaux détaillés repliables.

## Prérequis

Les livraisons 009 et 021C-B doivent être appliquées. Sauvegarder `app/Http/Controllers/StatistiquesPeriodeController.php` et `resources/views/statistiques/periode.blade.php` si elles ont été personnalisées manuellement. Ne pas mélanger les commandes Windows `cmd` sur plusieurs lignes.

## Commandes Windows

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021d_statistiques_periode_enrichies.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude021d.xml
```

Objectif : **10 tests unitaires/structurels réussis**. Ils ne couvrent pas une vérification d'intégration en base de données, à faire séparément.

Aucune migration SQL. Ne lancer ni `migrate:fresh` ni `db:wipe`.

## Recette métier

Ouvrir `http://127.0.0.1:8000/statistiques-periode`. Vérifier les deux dates, les quatre KPI, les valeurs sur les mois, les 5 catégories de délais de paiement, les répartitions des règlements, le cumul hebdomadaire et la cohérence des contrôles. Refaire sur une autre société et un compte lecture seule.

Vérifier sur une période donnée :
- Somme des cinq catégories de délais = montant encaissé hors rejets.
- Le facturé TTC ne comprend pas les reprises Sage.
- Comparaison antérieure sur le même nombre de jours, pas sur un mois arbitrairement décalé.
- Le montant reçu après la fin de l'exercice n'est pas attribué rétrospectivement au calendrier de la facture.
- Les regroupements mois/semaine changent correctement au passage de décembre à janvier.

## Sécurité et confidentialité

Le classeur transmis précédemment reste une référence privée pour l'analyse des besoins. Aucune donnée, aucun chiffre réel, aucune personne de ce classeur n'a été transféré dans le correctif. Aucun CDN, suivi ou bibliothèque externe.

## Suite

021-E : matrice de couverture exhaustive des besoins du classeur vs Fortitude, identifiant le statut implémenté/partiel/manquant et les scénarios de recette.
