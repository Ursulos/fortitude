# Livraison 029 — Planning des techniciens, délais d'intervention (SLA) et tableau de bord d'exploitation

Suite et fin du module « exploitation terrain » (Aegis, Argos, Sentinel). Prérequis : livraison 028.
Cette livraison **remplace 3 fichiers de la 028** (sauvegardés dans `.fortitude_backups`) et modifie deux vues existantes par script.

## 1. Planning des techniciens
- Page **Planning des techniciens** : une semaine (lundi → dimanche), une ligne par technicien et une ligne « Non affectées », les interventions
  de chaque jour avec heure de début et de fin, client, site, type, priorité. Navigation semaine précédente / suivante, filtre par technicien.
- **Déplacer** une intervention planifiée (date et heure, technicien, durée) depuis le planning ; audit à chaque replanification.
- **Règle : un technicien ne peut pas avoir deux interventions planifiées qui se chevauchent**, quel que soit l'écran utilisé (planification du ticket,
  génération de visites, planning) et **toutes sociétés confondues** (un prestataire sert plusieurs sociétés). Des plages qui se touchent sont admises.
  Le message ne révèle jamais le détail d'une intervention d'une autre société. La durée par défaut d'une intervention est de 60 minutes.
- Les chevauchements déjà présents dans les données sont **signalés en rouge** sans rien bloquer (terminer ou annuler reste possible).
- La génération groupée des visites préventives enchaîne désormais les visites d'un même technicien sur des **créneaux libres successifs**
  (dès 9 h, journée de 9 h à 18 h, jour suivant si la journée est pleine) ; une génération manuelle sur un créneau occupé est refusée.

## 2. Délais d'intervention (SLA)
- Deux délais par priorité, en **heures calendaires depuis la création du ticket** : **prise en charge** (première intervention planifiée ou réalisée,
  hors annulée) et **résolution** (passage du ticket à « résolu »).
- Valeurs par défaut : normale 24 h / 120 h, haute 8 h / 48 h, urgente 2 h / 24 h. La **direction** de la société les modifie (page « Délais (SLA) ») ;
  chaque société a les siens. Un délai de résolution ne peut pas être inférieur à celui de prise en charge.
- États : dans les délais, **à risque** (75 % du délai consommé), **en retard** ; pour un ticket traité : respecté, dépassé ; sans objet (clos sans intervention).
- L'état s'affiche sur la **fiche du ticket** et alimente le tableau de bord. Aucune alerte n'est envoyée.
- La **date de résolution** des tickets est désormais enregistrée automatiquement (première résolution ; effacée si le ticket est rouvert).
  Pour les tickets déjà résolus, elle est reconstituée à la migration à partir du journal d'audit, à défaut de la dernière modification.

## 3. Tableau de bord d'exploitation
- **À traiter maintenant** : tickets ouverts, en retard, à risque (les plus critiques listés), interventions du jour, de la semaine et dépassées,
  visites préventives à planifier (dont en retard), équipements en panne et garanties proches.
- **Résultats sur 30, 90, 180 ou 365 jours** : tickets créés et résolus, délai moyen de résolution, part des délais respectés, résolution au premier passage
  (un seul passage sur les tickets résolus avec intervention), part de préventif contre correctif, durée moyenne sur site et heures par technicien
  (d'après les heures d'arrivée et de départ de la clôture détaillée).

## Droits
Consultation : tout membre de la société. Déplacement d'intervention : direction, stock, prestataire `intervenant`, accès groupe complet.
Configuration des délais : direction de la société (rôle local) ou accès groupe complet.

## Installation
```cmd
php apply_patch.php livraison_029_planning_sla_tableau_de_bord.md
php artisan migrate
php apply_edits_029.php
php apply_nav_029.php
php artisan optimize:clear
```
`apply_edits_029.php` ajoute le bloc de délais à la fiche du ticket et les liens à la page Opérations ; `apply_nav_029.php` ajoute les liens au menu.
Les deux scripts sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les délais personnalisés et la date de résolution).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude029.xml
vendor\bin\phpunit -c phpunit.fortitude028.xml
vendor\bin\phpunit -c phpunit.fortitude022.xml tests\Feature\Operations015Test.php
```

## Recette manuelle
1. Planning : planifier deux interventions du même technicien qui se chevauchent depuis la fiche d'un ticket : la seconde est refusée avec l'heure et le ticket en conflit.
2. Planning : « Déplacer » une intervention vers un créneau libre ; elle change de case ; sur un créneau occupé, elle est refusée.
3. Maintenance préventive : plusieurs plans dus avec le même technicien par défaut : « Générer toutes » crée des visites à 9 h, 10 h 30, 12 h… sans chevauchement.
4. Délais (SLA) : avec la direction, passer l'urgente à 1 h / 8 h ; avec un autre rôle, la page est en lecture seule.
5. Créer un ticket urgent, attendre ou vieillir sa date : la fiche affiche « Prise en charge : En retard » ; planifier une intervention puis résoudre le ticket : « Respecté » ou « Dépassé ».
6. Tableau de bord : les chiffres du jour et de la période ; changer la période (30/90/180/365 jours).

## Limites connues
- Délais en **heures calendaires** : pas de jours ouvrés, d'heures de bureau ni de jours fériés.
- Pas d'alerte ni de notification : les retards sont affichés, pas envoyés. Pas de glisser-déposer sur le planning (formulaire « Déplacer »).
- La règle de chevauchement s'applique aux créations et aux modifications ; les chevauchements historiques ne sont que signalés.
- Les anciennes interventions ont une durée de 60 minutes par défaut ; les heures d'arrivée et de départ ne sont renseignées que par la clôture détaillée.
- Les dates de résolution reconstituées pour l'historique sont une approximation (première résolution du journal d'audit, sinon dernière modification).
- Module suivant prévu : Sentinel (rondes, agents, incidents).
