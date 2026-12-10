# Guide d’installation — Fortitude 021-C

## Contenu

Nouvelle page **Pilotage financier avancé** : performance agence, Top 20 débiteurs, échéances à venir, à partir des vues financières V2 et sans créer de données. Sections repliables et style neutre.

## Prérequis

Fortitude 021-B et 020J-B validées. Sauvegarder le code, surtout `routes/web.php` et `resources/views/layouts/navigation019.blade.php`. Le correctif remplacera ces deux fichiers (version de référence : livraison 021). Si vous avez modifié ces fichiers manuellement après 021, effectuer une fusion préalable plutôt que les écraser.

## Installation Windows (une commande par ligne)

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021c_pilotage_financier_avance.md
php artisan optimize:clear
vendor\bin\phpunit -c phpunit.fortitude021c.xml
```

**Aucune migration SQL n'est nécessaire** (ni sur `fortitude_test`, ni sur `fortitude`). Ne pas lancer `migrate:fresh`.

## Recette sur http://127.0.0.1:8000/pilotage-financier

1. Vérifier qu'un compte pouvant consulter le recouvrement voit « Pilotage financier avancé » dans le menu Recouvrement.
2. Changer de société : aucun client, aucune agence ni aucune facture de la société précédente ne doit apparaître.
3. Choisir une année puis filtrer sur une agence ; vérifier les montants du portefeuille de l'année et les impayés toutes années.
4. Déplier Top 20 ; vérifier le montant dû sur quelques dossiers de recouvrement existants, et le classement par total dû.
5. Déplier Factures à échoir ; vérifier les quatre tranches, la pagination et les liens vers les dossiers clients. La date d'échéance du jour est dans 0–7 jours.
6. Vérifier sur un profil sans droit de consultation recouvrement : accès refusé (403). Le groupe lecture autorisé doit pouvoir consulter sans écrire.
7. Comparer les définitions, notamment **taux de couverture de portefeuille** vs **ratio des encaissements de la période** ; ne pas les confondre.
8. Contrôler avec F12 ou Laravel Debugbar la latence sur base réelle volumineuse. Les requêtes utilisent des vues calculées ; une optimisation ou un pré-agrégat sera pertinent si les temps de réponse deviennent élevés.

## Sécurité, données et limites

- Toutes les écritures de comptabilité restent inchangées ; interface exclusivement **GET** et lecture seule.
- Filtrage `societe_id` serveur sur toutes les requêtes ; filtre agence prévalidé dans la société active.
- Les taux sont arrondis uniquement pour affichage. Les données exactes persistent dans MySQL.
- Agences rattachées aux clients, **pas historiquement figées** lors de la facturation. Une mutation d'agence du client modifie sa ventilation rétrospective.
- « Taux de couverture » inclut le paiement éventuel reçu après l'année de facturation et les avoirs/crédits. Les règlements reçus pendant une période précise se trouvent dans « Statistiques par période » (livraison 021-D prévue).
- Aucune donnée du tableur confidentiel n'est incluse dans le correctif ; l'analyse du tableur ne sert qu'à exprimer les besoins métier.

## Prochaine étape

021-D : statistiques détaillées et comparaisons de périodes ; 021-E : matrice de complétude Excel ↔ Fortitude, définitions et tests de concordance (avec données synthétiques uniquement).
