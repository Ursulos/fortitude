# Livraison 026 — Facturation des devis et performance commerciale

Prérequis : livraisons 022, 024 et 025 installées. Cette livraison **remplace 7 fichiers de la 025** (sauvegardés dans
`.fortitude_backups`) et modifie 4 fichiers existants par script (021K, pilotage 021L).

## Ce que la livraison ajoute

### 1. Facturation des lignes ponctuelles d'un devis accepté
- Nouvel écran **Devis à facturer** (menu Facturation) : liste des devis acceptés qui comportent des lignes ponctuelles (installation, matériel,
  prestation unique), avec leur état (à facturer, déjà facturé).
- La comptabilité crée la **facture ordinaire** (même action que la saisie manuelle, même journalisation) : le montant HT et la TVA sont repris
  **à l'identique des lignes du devis**. Les lignes récurrentes ne sont pas facturées ici : elles relèvent du contrat.
  Facture (ponctuel) + une période de contrat (récurrent) = total du devis.
- Une seule facture par devis (contrainte d'unicité en base) ; la fiche du devis renvoie vers la facture, ou signale « à transmettre à la comptabilité ».
- Si le devis n'a pas encore de client : choix d'un client existant, ou création à partir du prospect (réservée à la direction, règle existante).
- Indicateur « Ponctuel à facturer » sur le tableau de bord des devis et dans le pipeline du groupe.
- Un collaborateur comptable d'une société prestataire (mandat « comptabilité », 024) peut facturer pour la société cliente ; il n'accède pas pour autant
  au module commercial. Les restrictions par module (022) restent applicables.

### 2. Devis natifs dans la performance commerciale (021K) et le pilotage direction (021L)
- **Cohorte « devis »** : les devis natifs émis (envoyé, accepté, refusé) datés de la période s'ajoutent aux devis historiques ; validés = acceptés.
- **Production** : le montant HT d'un devis accepté entre dans la production à sa **date d'acceptation**, comme une proforma validée ; il compte pour le
  taux de réalisation de l'objectif, le total attribué et la courbe mensuelle. Nouvelles colonnes : « dont devis natifs » et « Récurrent mensuel natif ».
- **Attribution** : le commercial du devis est celui indiqué, sinon celui lié au compte qui l'a créé. Un devis sans commercial est **non attribué**
  (jamais imputé par défaut). Le commercial se change à tout moment depuis la fiche du devis (audit).
- Filtre d'agence : agence du client ; un devis sans client est exclu d'un filtre d'agence.
- Le pilotage direction (classement et production des commerciaux) reprend les mêmes chiffres.

## Installation
```cmd
php apply_patch.php livraison_026_facturation_et_performance.md
php artisan migrate
php apply_edits_026.php
php apply_nav_026.php
php artisan optimize:clear
```
Les deux scripts sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les liens devis-facture ; les factures restent).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude026.xml
vendor\bin\phpunit -c phpunit.fortitude025.xml
vendor\bin\phpunit -c phpunit.fortitude021k.xml
vendor\bin\phpunit -c phpunit.fortitude021l.xml
```

## Recette manuelle
1. Créer un devis avec une ligne ponctuelle (installation) et une ligne mensuelle ; l'envoyer ; enregistrer l'acceptation.
2. Fiche du devis : « À facturer ». Compte comptable : Facturation > Devis à facturer > Facturer ; saisir le numéro ; la facture est créée avec
   le HT et la TVA des lignes ponctuelles, la fiche du devis affiche « Facturé : facture … ».
3. Convertir le même devis en contrat : le montant du contrat est celui de la ligne mensuelle seulement.
4. Commercial > Performance : la production et l'objectif tiennent compte du devis accepté ; la colonne « dont devis natifs » le détaille.
5. Fiche d'un devis sans commercial : l'attribuer ; il quitte les documents non attribués.
6. Direction > Pilotage : la production et le classement incluent le devis.

## Limites connues
- Facturation en une fois de **toutes** les lignes ponctuelles (pas de facturation partielle ni d'acompte).
- Si la facture est annulée par un avoir, le lien avec le devis est conservé (historique) : le devis reste « facturé ».
- La production native est comptée à l'acceptation du devis (équivalent d'une proforma validée), pas à l'encaissement.
- Les données historiques de la V2 ne sont pas modifiées ; leurs devis et proformas restent comptés comme avant.
- Pas de relance automatique des devis ni de moteur PDF serveur (impression du navigateur).
