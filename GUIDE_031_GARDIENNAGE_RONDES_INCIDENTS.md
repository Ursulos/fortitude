# Livraison 031 — Gardiennage (Sentinel) : rondes, incidents et tableau de bord

Seconde partie du module Sentinel. Prérequis : livraison 030.
Cette livraison **remplace 4 fichiers de la 030** (sauvegardés dans `.fortitude_backups`) : la page d'accueil du gardiennage (contrôleur et vue), le fournisseur de routes
et le test des agents et postes (titre de la page d'accueil). Elle ne nécessite ni script d'édition ni modification du menu.

## 1. Rondes
- Une **ronde** = un parcours rattaché à un poste, avec des **points de contrôle** (un par ligne, « libellé | repère », le repère — étiquette, QR, NFC — étant facultatif)
  et une **fréquence attendue** (15 à 720 minutes ; vide pour une ronde ponctuelle). Maximum 50 points.
- Un point retiré qui a déjà été contrôlé est **désactivé** (l'historique reste lisible) ; un point retiré puis rajouté est réactivé ; l'identité des points est conservée
  quand on les réordonne ou qu'on échange leurs repères.
- **Saisie d'une ronde réalisée** (direction, stock) : début, fin, agent, résultat de chaque point (conforme, anomalie, non visité), note obligatoire en cas d'anomalie,
  heure facultative par contrôle. **La ronde doit se situer pendant la présence pointée de l'agent** (vacation en cours ou terminée du même poste) : on ne peut pas
  déclarer une ronde faite par un agent absent. Un point non renseigné est compté « non visité ».
- Une ronde est **complète** si tous ses points ont été contrôlés (conformes ou en anomalie), **incomplète** sinon. Doublons sur une même plage refusés ;
  une ronde ne se saisit ni dans le futur, ni au-delà de 45 jours, ni sur plus de 8 heures.
- **Taux de réalisation** par mois, poste et ronde : une ronde est attendue par période complète de sa fréquence pendant la présence pointée (vacations terminées du mois) ;
  sont comptées les rondes complètes rattachées à ces vacations ; incomplètes et anomalies sont listées à part. Historique filtrable (poste, ronde, état, période, avec anomalie).

## 2. Incidents (main courante)
- Déclaration : poste, date et heure, **type** (intrusion, alarme, incendie, agression, dégradation, vol, malaise / secours, autre), **gravité** (mineure, majeure, critique),
  description factuelle, mesures prises ; rattachement facultatif à une vacation (l'incident doit tomber pendant la vacation, à 2 h près) ou à une ronde du même poste.
- Suivi : **mesures horodatées et jamais écrasées**, états ouvert → en suivi → clos. **Clore exige des mesures** ; clore ou rouvrir un incident **majeur ou critique est réservé à la direction**
  (un incident mineur peut être clos par la direction ou le stock).
- **Ticket d'intervention** : un clic ouvre, une seule fois, un ticket d'exploitation (référence `INC-n`, priorité urgente / haute / normale selon la gravité) rattaché au client, au site
  et au contrat du poste ; l'incident passe « en suivi ». Les délais d'intervention (SLA) de la livraison 029 s'appliquent alors au ticket.
- Liste filtrable (état, gravité, type, poste, période), les incidents ouverts les plus graves d'abord.

## 3. Tableau de bord Sentinel
La page « Gardiennage (Sentinel) » regroupe : la **présence** (agents en service, vacations du jour, à pourvoir, non pointées, habilitations, heures prestées), les **rondes du mois**
(taux de réalisation, rondes incomplètes, anomalies avec lien vers les rondes concernées) et les **incidents** (ouverts par gravité, déclarés ce mois, délai moyen de clôture sur 90 jours,
incidents critiques ouverts, postes les plus concernés sur 90 jours).

## Droits et protection des données
Mêmes droits que la 030 : consultation par les membres **directs** de la société ; gestion des rondes : direction ; saisie des rondes, déclaration et suivi des incidents : direction et stock ;
ouverture d'un ticket : droits d'écriture sur l'exploitation en plus. **Un prestataire en mandat n'a jamais accès** aux rondes ni aux incidents. Les textes de la main courante ne doivent
contenir ni donnée de santé, ni identité de tiers, ni code d'accès (rappel affiché sur la page).

## Installation
```cmd
php apply_patch.php livraison_031_gardiennage_rondes_incidents.md
php artisan migrate
php artisan optimize:clear
```
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (**supprime rondes, exécutions et incidents** ; les tickets déjà ouverts depuis des incidents restent).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude031.xml
vendor\bin\phpunit -c phpunit.fortitude030.xml
```

## Recette manuelle
1. Gardiennage > Rondes > Nouvelle ronde (poste, toutes les 2 h, quelques points « libellé | repère »).
2. Avoir une vacation terminée sur ce poste (030) ; « Saisir une ronde » en choisissant cette vacation et une plage pendant la présence : enregistrée « complète ».
3. Saisir une seconde ronde en laissant un point non renseigné : « incomplète » ; mettre une anomalie sans note : refus.
4. Essayer une ronde avant l'arrivée de l'agent : refus avec les heures de présence. Rondes > « Taux de réalisation » : attendues, complètes, taux du mois.
5. Gardiennage > Incidents > Déclarer un incident critique ; « Ouvrir un ticket d'intervention » : un ticket `INC-n` en priorité urgente apparaît dans les opérations.
6. Avec un compte stock : ajouter une mesure, passer en suivi, essayer de clore l'incident critique : refusé ; avec la direction : clôture possible après saisie d'une mesure.
7. La page d'accueil du gardiennage affiche le taux de rondes, les incidents ouverts et le délai moyen de clôture.

## Limites connues
- La saisie des rondes est faite par la direction ou le stock (compte rendu de l'agent) : pas de scan QR/NFC ni de géolocalisation, pas de saisie par l'agent lui-même.
- Le taux ne compte que les rondes **rattachées à une vacation** ; une ronde saisie sans vacation reste dans l'historique mais pas dans le taux.
- Pas encore de **véhicules** (patrouilles, interventions rapides) ni d'export de la main courante ; pas de notification automatique d'un incident critique (il est mis en évidence sur le tableau de bord).
- La fréquence est une moyenne : elle ne tient pas compte d'horaires de rondes imposés (ex. 22 h, 0 h, 2 h).
- Le garde-fou « droits d'écriture sur l'exploitation » à l'ouverture d'un ticket double aujourd'hui celui de la planification (tout rôle autorisé à planifier peut écrire) ; il est conservé au cas où les rôles évolueraient.
