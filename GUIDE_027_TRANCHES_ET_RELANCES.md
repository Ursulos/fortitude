# Livraison 027 — Facturation par tranches (acomptes) et relances de devis

Prérequis : livraisons 022, 024, 025 et 026 installées. Cette livraison **remplace 13 fichiers de la 025 et de la 026**
(sauvegardés dans `.fortitude_backups`) ; elle ne modifie aucun autre fichier du projet.

## 1. Facturation par tranches
Les lignes ponctuelles d'un devis accepté peuvent désormais être facturées **en plusieurs fois** :
- **Acompte** en pourcentage du total ponctuel (ex. 30 %) ou en montant HT, puis **tranches intermédiaires**, puis **solde**
  (« tout le reste »). Douze tranches au maximum.
- La nature de la tranche est déduite : « solde » si elle épuise le reste, « acompte » pour la première, « intermédiaire » ensuite.
- **TVA répartie sur le cumul facturé** (arrondi au centime sur le cumul) : la dernière tranche rétablit exactement le total de TVA du devis.
  Exemple : 230 000 HT dont 36 000 de TVA, acompte 30 % → 69 000 HT / 10 800 de TVA ; solde → 161 000 HT / 25 200.
- Une facture ne peut ni dépasser le reste à facturer, ni précéder l'acceptation du devis ou la tranche précédente.
- La fiche du devis liste les tranches (acompte, intermédiaire, solde) avec leurs factures et le reste à facturer ; l'écran « Devis à facturer »
  filtre : reste à facturer, facturés en partie, entièrement facturés, au moins une facture.
- L'indicateur « Ponctuel à facturer » (tableau de bord, pipeline du groupe) ne compte que le **reste** à facturer.
- Les liens créés par la livraison 026 (une facture pour tout le ponctuel) sont repris tels quels : ils valent « facture complète » (solde de rang 1).
- Droits inchangés : seule la comptabilité facture ; les restrictions par module (022) et les mandats (024) s'appliquent.

## 2. Relances de devis (sans tâche planifiée)
La liste **Devis à relancer** (Gestion commerciale) est **calculée à chaque consultation** : aucun traitement nocturne à installer.
Un devis **envoyé**, valable ou expiré depuis moins de 30 jours, y figure si :
- il n'a jamais été relancé et il est envoyé depuis 5 jours ou plus, **ou** sa validité expire dans 7 jours ou moins (ou a expiré) ;
- il a déjà été relancé et la **date de prochaine relance** prévue est atteinte ; à défaut de date, 3 jours se sont écoulés depuis la dernière relance.

Ordre de priorité : validité proche, rappel prévu, expiré récemment, sans réponse. Les devis envoyés **expirés depuis plus de 30 jours** sont
comptés « à clôturer » (à marquer refusés ou annulés).
- Enregistrement d'une relance : date, canal (téléphone, e-mail, visite, WhatsApp, autre), note obligatoire, prochaine relance facultative ;
  historique sur la fiche du devis, audit à chaque relance.
- Lien « Écrire » (e-mail pré-rempli avec le numéro et l'objet) quand le client ou le prospect a une adresse.
- Indicateurs « À relancer » et « à clôturer » sur le tableau de bord des devis ; colonne « À relancer » dans le pipeline du groupe
  (liste de travail du moment, indépendante de l'année affichée).
- Droits : lecture pour tout membre ; enregistrement pour direction, commercial et accès groupe complet.

## Installation
```cmd
php apply_patch.php livraison_027_tranches_et_relances.md
php artisan migrate
php apply_nav_027.php
php artisan optimize:clear
```
Le script de menu est sans danger si vous le relancez et sauvegarde le fichier modifié dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1`
(supprime le journal des relances et les liens des tranches au-delà de la première ; les factures restent intactes).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude027.xml
vendor\bin\phpunit -c phpunit.fortitude026.xml
vendor\bin\phpunit -c phpunit.fortitude025.xml
```

## Recette manuelle
1. Devis accepté avec lignes ponctuelles : Facturation > Devis à facturer > Facturer ; choisir « acompte en pourcentage » (30) ; la facture porte
   30 % du HT et la TVA proportionnelle ; la fiche du devis affiche l'acompte et le reste à facturer.
2. « Facturer la suite » : choisir « tout le reste » ; la facture de solde porte exactement le reste du HT et de la TVA ; le devis est « entièrement facturé ».
3. Envoyer un devis dont la validité tombe dans 5 jours : il apparaît dans Devis à relancer (« Validité proche »).
4. Enregistrer une relance avec une prochaine date : le devis disparaît de la liste, puis réapparaît (« Rappel prévu ») à cette date.
5. Cliquer « Écrire » : le courriel s'ouvre avec l'objet et un texte prêt à envoyer.
6. Tableau de bord des devis : « À relancer » renvoie à la liste ; « Ponctuel à facturer » ne compte que le reste.

## Limites connues
- Les relances ne sont pas envoyées automatiquement (pas de messagerie intégrée) : l'application indique quoi relancer, quand, et prépare le courriel.
- Pas de facturation ligne par ligne : les tranches portent sur le montant HT ; la TVA est répartie au prorata (taux moyen si les lignes ont des taux différents).
- Si une facture de tranche est annulée par un avoir, le lien avec le devis est conservé (historique) : le reste à facturer ne se rouvre pas automatiquement.
- Pendant la pause qui suit une relance, un devis reste masqué même si sa validité devient proche : indiquez une date de prochaine relance avant l'échéance.
