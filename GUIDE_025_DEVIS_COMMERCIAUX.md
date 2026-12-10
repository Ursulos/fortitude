# Livraison 025 — Devis commerciaux et conversion en contrat

Prérequis : livraisons 022 et 024 installées (le commutateur de modules et les mandats de service s'appliquent aux nouvelles routes).

## Ce que la livraison ajoute
Le cycle de vente complet d'une société : **prospect → opportunité → devis → envoi → acceptation (signature) → contrat**.

- Devis numérotés par société et par année (`DEV-2026-0001`), avec lignes (catalogue ou libres), remise, TVA, fréquence
  (ponctuel, mensuel, trimestriel, annuel), validité et conditions.
- Statuts : brouillon → envoyé → accepté ou refusé ; annulé ; **expiré** (déduit de la date de validité, sans traitement planifié).
- Révision : copie en brouillon avec lien vers le devis d'origine (négociation).
- Conversion d'un devis accepté en **contrat** (brouillon) : périodicité au choix, montant récurrent par période calculé
  exactement (une ligne mensuelle de 30 000 Ar donne 90 000 Ar sur un contrat trimestriel), lignes ponctuelles rappelées dans les notes.
- L'opportunité liée avance toute seule : proposition à l'envoi, gagnée à l'acceptation, perdue au refus si on le demande.
- Tableau de bord par société (devis émis, en cours, à relancer, taux de transformation, récurrent signé par mois)
  et **pipeline consolidé du groupe** (accès groupe).
- Page imprimable (impression ou enregistrement en PDF depuis le navigateur) avec zones de signature.

## Règles de gestion et de sécurité
- Chaque société ne voit que ses devis (scope global) ; une opportunité, un prospect, un client ou une référence d'une autre société est refusé.
- Montants en décimal exact, arrondis au centime ligne par ligne ; le total officiel est toujours recalculé côté serveur.
- Écriture : direction, commercial, accès groupe complet. Lecture : tout membre de la société.
- La conversion exige aussi les droits d'écriture du module Contrats, y compris pour un collaborateur d'une société prestataire (mandat) dont
  le profil est en lecture seule sur les contrats : il peut préparer et faire accepter un devis, pas créer le contrat.
- Créer un client à la conversion reste réservé à la direction (règle existante) ; sinon on choisit un client existant.
- Un devis accepté ne peut plus être annulé ni modifié ; un devis n'est converti qu'une seule fois (contrainte d'unicité en base).
- Les devis historiques de la V2 (table `devis`) ne sont jamais modifiés ; ils restent visibles dans le module Commercial.

## Installation
```cmd
php apply_patch.php livraison_025_devis_commerciaux.md
php artisan migrate
php apply_edits_025.php
php apply_nav_025.php
php artisan optimize:clear
```
`apply_edits_025.php` ajoute un panneau « Devis commerciaux » à la fiche opportunité ; `apply_nav_025.php` ajoute les liens au menu.
Les deux sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les devis natifs).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude025.xml
vendor\bin\phpunit -c phpunit.fortitude024.xml
```

## Recette manuelle
1. Compte commercial ou direction : Commercial > Devis commerciaux > Nouveau devis (ou depuis une opportunité).
2. Choisir des références du catalogue : la désignation, la fréquence, le prix et la TVA se remplissent ; ajouter une ligne ponctuelle et une ligne mensuelle.
3. Enregistrer, puis « Marquer comme envoyé » : l'opportunité passe en « proposition ».
4. Enregistrer l'acceptation (date, signataire) : l'opportunité passe en « gagné ».
5. Convertir en contrat : choisir la périodicité, vérifier le montant par période, créer ; le contrat apparaît en brouillon.
6. Créer une révision d'un devis refusé, la modifier, l'envoyer.
7. Imprimer : la page est propre à l'impression, avec le bloc « Bon pour accord ».
8. Compte groupe : Holding > Pipeline commercial groupe.

## Limites connues
- Les statistiques de performance des commerciaux (021K) lisent encore les devis historiques ; les devis natifs n'y sont pas intégrés.
- Pas de moteur PDF serveur : on utilise l'impression du navigateur.
- Les lignes ponctuelles ne génèrent pas encore de facture : elles sont rappelées dans les notes du contrat.
- Pas de circuit de validation des remises ; « à relancer » est un compteur (validité dans 7 jours), sans notification.
- Le modèle de TVA est un taux par ligne (20 % proposé par défaut).
