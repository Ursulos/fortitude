# Guide 035 — Télésurveillance (Aegis) : abonnés, alarmes et levée de doute

Prérequis : livraisons 032, 033 et 034 appliquées.

## Ce que la livraison apporte
1. **Abonnés** (`Service et opérations › Télésurveillance (Aegis) › Abonnés`) : un site client déjà enregistré devient un abonné (numéro d'abonné unique, contrat facultatif, référence du transmetteur, consignes pour l'opérateur). Fiche avec contacts d'urgence (jusqu'à 10, ordre d'appel), historique des alarmes et compteur de fausses alarmes sur 30 jours.
2. **Mot de passe verbal de levée de doute** : stocké **chiffré** (clé de l'application), jamais écrit dans les journaux d'audit, les listes ni les exports. Chaque affichage est tracé dans le journal de sécurité. Il s'affiche une seule fois à l'écran.
3. **Traitement des alarmes** : enregistrement d'une alarme (type, zone, heure de réception), prise en charge par l'opérateur, journal des actions (appel d'un contact, appel du site, forces de l'ordre alertées, intervention demandée, intervenant sur place, note), clôture avec résultat. Le journal est un historique non modifiable.
4. **File de traitement** (tableau de bord) : alarmes ouvertes triées par priorité puis ancienneté, avec le délai d'attente et le dépassement du délai cible.
5. **Indicateurs sur 30 jours** : alarmes reçues, fausses alarmes et taux, délai moyen de prise en charge, part des prises en charge dans le délai cible, sites générant le plus de fausses alarmes (à partir de 3 : visite technique ou formation du client à prévoir).

## Règles appliquées
- **Priorités et délais cibles de prise en charge** : panique et incendie (priorité 1) 60 s ; intrusion et autoprotection (2) 120 s ; défaut technique et coupure (3) 15 min ; test cyclique (4) 1 h.
- Une **fausse alarme** ne se clôture qu'après un appel ayant joint le site ou un contact. Une **alarme confirmée** exige une intervention demandée au journal.
- Une alarme du même type pour le même site ne peut pas être ouverte deux fois en 10 minutes ; un abonnement suspendu ou résilié n'accepte pas d'alarme ; on ne suspend ni ne résilie un site qui a une alarme ouverte.
- **Droits** : *consulter* = direction, intervenant, lecteur (rôle local ou issu d'un mandat, par exemple l'équipe d'intervention d'une autre société du groupe) et accès groupe lecture ou complet. *Traiter une alarme* = direction et intervenant (et groupe complet). *Tenir les abonnés et les contacts* = direction (et groupe complet). *Définir le mot de passe verbal* = direction locale uniquement. *Afficher le mot de passe* = direction locale à tout moment ; intervenant local seulement pendant le traitement d'une alarme ouverte du site. Ni un accès groupe, ni un mandat de service ne permettent de le voir.
- Les routes sont sous `operations/alarmes` : elles suivent donc le module « Service et opérations » du commutateur de modules (022) et ses restrictions par rôle.

## Installation
```
php apply_patch.php livraison_035_telesurveillance.md
php apply_nav_035.php
php artisan migrate
```
Pour tester : créez un abonné à partir d'un site client de la société Aegis, ajoutez un contact et un mot de passe verbal, enregistrez une alarme, prenez-la en charge, appelez le contact, puis clôturez.

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude035.xml` — 16 tests (base `fortitude_test`, utilisateur `fortitude_test_user`, port 3307 ; `php artisan migrate --env=testing` d'abord).

## Attention : la clé de l'application
Le mot de passe verbal est chiffré avec `APP_KEY` (fichier `.env`). **Sauvegardez cette clé** : si elle change ou se perd, les mots de passe déjà enregistrés deviennent illisibles et doivent être redéfinis (l'application l'indique à l'écran).

## Pas encore fait
- **Pas de réception automatique des signaux** : les alarmes se saisissent à la main (la colonne `source` prévoit un futur import depuis le récepteur d'alarmes).
- Pas d'envoi automatique d'équipe : la demande d'intervention est inscrite au journal, mais ne crée pas de mission dans le module de gardiennage de Sentinel.
- Pas de notification sonore ou par SMS des alarmes en attente, pas de calendrier de surveillance (horaires d'ouverture, mises en service et arrêts du système).
- Les consignes de l'opérateur ne doivent contenir aucune donnée sensible : le mot de passe verbal a son champ dédié.
