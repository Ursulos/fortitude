# Livraison 030 — Gardiennage (Sentinel) : effectifs et présence

Première partie du module Sentinel : agents, postes de garde chez les clients, planning des vacations, pointage et heures prestées.
La suite (rondes, incidents, tableau de bord Sentinel) fera l'objet de la livraison 031. Prérequis : livraison 029.
Cette livraison **ne remplace aucun fichier** : elle ajoute des fichiers et modifie deux fichiers existants par script (`bootstrap/providers.php` et le menu).

## 1. Agents de sécurité
- Fiche minimale : matricule (unique par société), nom, prénom, téléphone, compte utilisateur éventuel, qualification (ex. SSIAP 1, SST),
  **date de fin de validité de l'habilitation**, dates d'entrée et de sortie, état (actif, suspendu, sorti). Aucune pièce d'identité, aucune donnée de paie.
- Un agent suspendu ou sorti ne peut plus être affecté ; on ne peut pas suspendre ni faire sortir un agent qui a encore des vacations à venir ou en cours
  (il faut d'abord les réaffecter). La reprise efface la date de sortie.
- Le tableau de bord signale les **habilitations expirées ou à renouveler sous 30 jours**.

## 2. Postes de garde
- Un poste = un client, un site et un contrat éventuels, un type (gardiennage, accueil, sécurité incendie, rondes, autre), des consignes,
  un effectif requis (1 à 50). Un même client ne peut pas avoir deux postes de même nom ; le client d'un poste ne se modifie pas.
- On ne peut pas désactiver un poste qui a des vacations planifiées à venir.

## 3. Planning des vacations
- Vue **semaine** (lundi → dimanche) par poste ; création d'une vacation, **génération en série** de vacations « à pourvoir » (période de 62 jours maximum,
  jours de la semaine au choix, nombre d'agents par créneau, 500 vacations au plus par opération) — rejouable sans doublon : seul le manque est créé.
  Une fin plus tôt que le début signifie une vacation de nuit qui finit le lendemain.
- **Règles bloquantes** : un agent ne peut pas avoir deux vacations (planifiées ou en cours) qui se chevauchent ; il doit être actif, présent dans la société
  à la date de la vacation et titulaire d'une **habilitation valide jusqu'à la fin de la vacation**. Des vacations qui se touchent sont admises.
- **Alertes affichées (non bloquantes)** : vacation à pourvoir, agent affecté **non pointé** après 15 minutes, **retard** à l'arrivée, **repos de moins de 11 h** avant
  une vacation, agent à **plus de 48 h** dans la semaine.
- Affectation, remplacement et remise « à pourvoir » d'une vacation planifiée ; **absence avec remplaçant** (l'absence et l'affectation du remplaçant se font
  en une seule opération : si le remplaçant est refusé, rien n'est enregistré) ; annulation motivée d'une vacation non commencée.

## 4. Pointage et heures prestées
- Pointage de l'**arrivée** (de 2 h avant le début jusqu'à la fin de la vacation) puis du **départ** ; jamais dans le futur ; heure saisie ou heure courante.
- Page **Heures prestées** par mois, poste et agent : vacations, heures prévues (planning), **heures prestées (pointage)**, absences, retards (au-delà de 15 minutes) ;
  **export CSV** pour tableur français (séparateur « ; », UTF-8 avec BOM, décimales à la virgule, formules de tableur neutralisées) — base de contrôle et de facturation.

## Droits et protection des données
- Consultation : membres **directs** de la société. Gestion des agents et des postes : direction (et accès groupe complet). Planning et pointage : direction et stock.
- Les données des agents étant personnelles, **un prestataire en mandat (024) n'y a jamais accès**, quel que soit son profil de mandat.
- Chaque société ne voit que ses agents, ses postes et ses vacations ; toutes les modifications sont inscrites au journal d'audit.

## Installation
```cmd
php apply_patch.php livraison_030_gardiennage_effectifs_presence.md
php artisan migrate
php apply_edits_030.php
php apply_nav_030.php
php artisan optimize:clear
```
`apply_edits_030.php` enregistre le fournisseur de routes du module dans `bootstrap/providers.php` ; `apply_nav_030.php` ajoute le lien « Gardiennage (Sentinel) »
au menu. Les deux scripts sont sans danger si vous les relancez et sauvegardent le fichier modifié dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (**supprime agents, postes et vacations**).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude030.xml
```

## Recette manuelle
1. Gardiennage > Agents > Nouvel agent (avec une habilitation valable plusieurs mois) ; Postes de garde > Nouveau poste pour un client.
2. Planning : « Générer des vacations en série » (poste, semaine, 18:00 → 06:00, du lundi au vendredi) : des vacations « À POURVOIR » apparaissent.
3. Affecter un agent ; essayer de l'affecter à une vacation qui chevauche : refus avec les horaires en conflit.
4. Mettre une habilitation expirant demain, essayer une vacation après-demain : refus ; le tableau de bord signale l'habilitation.
5. Pointer l'arrivée puis le départ ; ouvrir « Heures prestées » : heures prévues et prestées du mois, retards éventuels ; exporter le CSV et l'ouvrir dans le tableur.
6. Déclarer une absence avec un remplaçant : la vacation passe en « Absence » et une vacation de remplacement apparaît.
7. Se connecter avec un compte comptable ou un prestataire en mandat : le planning est consultable pour le comptable direct, interdit au prestataire.

## Limites connues (suite : livraison 031)
- Pas de **rondes** (parcours, points de contrôle), de **main courante / incidents** ni de **véhicules** : livraison 031.
- Le pointage est saisi par la direction ou le stock ; il n'y a pas encore de pointage par l'agent lui-même (application mobile) ni de géolocalisation.
- Pas de calcul de paie, de majorations (nuit, dimanche, jours fériés) ni de génération automatique des factures de gardiennage ; le CSV d'heures prestées sert de base.
- Le repos de 11 h et le plafond de 48 h hebdomadaires sont des **alertes** : adaptez-les à votre convention collective et à la législation locale.
- Les vacations plus anciennes de 31 jours ou plus lointaines d'un an ne se créent pas depuis le formulaire.
