# Fortitude — Livraison 021-H · Résultat de gestion provisoire

## Objectif
Le bilan compare **les factures clients HT de l’année** (hors reprises Sage), les **autres produits HT saisis**, les **réductions de ventes HT saisies** et les **charges HT saisies**. Il affiche un **solde de gestion partiel, non certifié**. Il n’est **ni un bénéfice net**, ni un résultat consolidé : les factures fournisseurs et les décaissements ne sont pas intégrés automatiquement comme charges. Les écritures manquantes, TVA, provisions, salaires, amortissements, retraitements et opérations intersociétés nécessitent une validation comptable.

## Installation Windows (une commande complète par ligne)

1. Sauvegarder le code, puis copier `livraison_021h_resultat_gestion_provisoire.md` dans `C:\xampp\htdocs\fortitude`.
2. Ouvrir CMD et exécuter :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021h_resultat_gestion_provisoire.md
php artisan optimize:clear
```

3. **Sur fortitude_test uniquement** :

```cmd
php artisan --env=testing fortitude:verifier-base-test
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php --pretend
php artisan --env=testing migrate --path=database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php
vendor\bin\phpunit -c phpunit.fortitude021h.xml
php artisan view:clear
php artisan view:cache
```

Objectif : **15 tests réussis** (12 unitaires et 3 d’intégration, dont compilation Blade), et compilation Blade sans erreur. Ces tests ne remplacent pas une recette fonctionnelle avec MySQL et navigateur. La compilation `view:cache` concerne toutes les vues : si elle échoue, arrêter et analyser avant de déployer.

4. Faire une **sauvegarde intégrale de `fortitude`** (base principale). Vérifier la connexion avec `php artisan migrate:status`. Prévisualiser :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php --pretend
```

Si et seulement si la migration crée uniquement la nouvelle table et que la sauvegarde est disponible :

```cmd
php artisan migrate --path=database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php
php artisan optimize:clear
php artisan view:cache
```

5. Ouvrir `http://127.0.0.1:8000/resultats`, puis (utilisateurs de groupe autorisés) `http://127.0.0.1:8000/resultats/groupe`.

## Vérifications fonctionnelles

- Les ventes HT excluent les soldes repris de Sage et suivent la date de facture.
- Saisir une charge HT datée (par exemple, un salaire constaté), puis confirmer la diminution du **solde partiel** dans l’exercice correspondant ; **la trésorerie ne change pas**.
- Saisir un autre produit HT puis une réduction HT ; confirmer le calcul et la ventilation par mois.
- Pour une facture fournisseur ou un avoir, saisir son **ID exact**, vérifier la société et la catégorie : une même pièce active ne peut être classée deux fois.
- Annuler l’écriture avec un motif, vérifier que la ligne annulée reste dans l’historique et n’est plus comptée.
- Tester un utilisateur en lecture seule : aucun formulaire ni action d’écriture disponible, refus HTTP 403 côté serveur.
- Comparer les sociétés dans le rapport de groupe : aucune somme présentée comme un résultat consolidé, aucune écriture intersociétés automatiquement éliminée.

## Important

- **Ne pas utiliser** `migrate:fresh`, `migrate:reset` ou `db:wipe`.
- Cette livraison ajoute une table et n’altère pas les écritures financières V2/021F/021G.
- `routes/web.php` et `resources/views/layouts/navigation019.blade.php` sont remplacés : si ces fichiers ont été personnalisés après la 021G, fusionner leurs modifications avant application.
- Aucun montant ni donnée du classeur confidentiel n’est intégré à cette livraison.
- La certification du bénéfice net nécessitera la complétude des charges, produits, TVA, amortissements, provisions, écritures de régularisation, taxes, et la validation de la comptabilité générale.
