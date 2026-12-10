# Livraison 023 — Refacturation interne de gestion

## Principe
Refacturation de gestion entre sociétés du groupe : une ligne unique porte les deux côtés
(produit interne chez l'émettrice, charge interne chez la bénéficiaire). Ce n'est ni une facture,
ni un client, ni de la TVA, ni un flux bancaire. L'écart de groupe est nul par construction.
Ne PAS saisir ces opérations comme des factures clients : elles gonfleraient le CA externe.

## Droits
- Consultation : accès groupe `lecture` ou `complet`.
- Création et annulation : accès groupe `complet` uniquement (l'opération touche deux sociétés).
- Annulation : motif obligatoire, aucune suppression ; audit écrit dans les deux sociétés.

## Ce que la livraison ne modifie pas
Factures, clients, encaissements, `ecritures_resultat_021h` et la vue Holding restent inchangés.
L'indicateur « avant / après » est calculé à l'affichage à partir du résultat 021H.

## Installation
```cmd
php apply_patch.php livraison_023_refacturation_interne.md
php apply_nav_023.php
php artisan migrate
php artisan optimize:clear
```

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude023.xml
```

## Recette manuelle
1. Compte accès groupe `complet` : menu Holding et gouvernance > Refacturation interne.
2. Créer A → B 1 000,00 : la référence RI-AAAA-00001 apparaît, A a +1 000 émis, B a 1 000 reçus.
3. Ligne « Groupe » : écart 0,00 et indicateurs avant/après identiques.
4. Annuler avec un motif : la ligne est barrée et sort de la synthèse.
5. Compte accès groupe `lecture` : la page s'affiche, sans formulaire ni bouton d'annulation.
6. Compte sans accès groupe : la page répond 403 et le menu n'affiche pas le lien.
