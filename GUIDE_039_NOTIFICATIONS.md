# Guide 039 — Notifications : cloche, alerte sonore et e-mails

Prérequis : livraisons 032 à 038 appliquées.

## Ce que la livraison apporte
1. **Une cloche 🔔 dans l'en-tête** de toutes les pages, avec le nombre d'éléments qui demandent votre attention (rouge s'il y a des urgences). Elle se met à jour toute seule toutes les 30 secondes, affiche le nombre dans l'onglet du navigateur « (3) Fortitude… » et émet un **bip** quand une nouvelle urgence arrive.
2. **Une page « Notifications »** : la liste détaillée, les urgents d'abord, avec un bouton « Ouvrir » vers la bonne page.
3. **Des e-mails facultatifs** : chaque utilisateur peut activer (page « Préférences ») un e-mail récapitulatif, avec le niveau minimal voulu (urgent seulement, important et urgent, ou tout).

## Principe : jamais de notification « fantôme »
Les notifications ne sont **pas enregistrées à chaque événement** : elles sont **calculées à partir de l'état réel des données**. Une demande d'achat « à valider » apparaît tant qu'elle n'est pas traitée, et disparaît dès qu'elle l'est, sans rien à nettoyer ni oublier. Les éléments « à traiter » restent donc affichés tant que la situation n'est pas réglée. Les informations (« votre demande a été refusée ») disparaissent quand vous cliquez sur « Marquer comme lu », ou après 14 jours.

## Qui est averti de quoi
| Situation | Destinataires | Niveau |
|---|---|---|
| Demande d'achat à valider | Direction | Important, urgent si la demande est urgente |
| Achat autorisé, prêt à acheter | Le demandeur | Information, important à 2 jours de l'expiration |
| Demande d'achat refusée ou annulée | Le demandeur | Important / information |
| Justificatif d'achat à vérifier | Direction, comptable (le comptable ne voit pas les dépassements) | Information / important |
| Alarme à prendre en charge (« HORS DÉLAI » si le délai cible est dépassé) | Direction, intervenants | Urgent |
| Intervention demandée par une société du groupe | Direction et stock de la société prestataire (Sentinel) | Urgent (priorité 1 ou 2), sinon important |
| Réponse à une demande d'intervention (acceptée, sur place, terminée, refusée) | L'opérateur qui l'a demandée | Information, **urgent si refusée** |
| Demande de congé à décider | Direction | Important |
| Contrat à durée limitée à échéance sous 30 jours | Direction, juridique (RH) | Important, urgent à 7 jours ou échu |
| Assurance, visite technique ou entretien d'un véhicule à renouveler | Direction, stock | Information, important à 7 jours, urgent si échu |
| Commissions d'apporteurs à payer | Direction, comptable | Information |

Seuls les **membres directs** d'une société reçoivent ses notifications (pas les accès par mandat de service, ni les accès groupe). Les comptes « demandeurs » (coursiers) ont leur cloche et ne voient que leurs notifications d'achat.

## Activer les e-mails (facultatif)
1. Dans `.env`, renseignez le serveur d'envoi (exemple avec un compte SMTP) :
```
MAIL_MAILER=smtp
MAIL_HOST=smtp.votre-fournisseur.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS="notifications@votre-domaine.mg"
MAIL_FROM_NAME="Fortitude"
```
En développement, `MAIL_MAILER=log` (valeur par défaut) écrit les e-mails dans `storage/logs/laravel.log` au lieu de les envoyer.
2. **Planifier l'envoi chaque minute** (les e-mails partent par la commande `php artisan fortitude:notifications-envoyer`, déclenchée par le planificateur de Laravel). Sous Windows : soit ouvrir un terminal et lancer `php artisan schedule:work` (à laisser ouvert), soit créer dans le *Planificateur de tâches* une tâche répétée chaque minute qui exécute `php C:\xampp\htdocs\fortitude\artisan schedule:run`.
3. Chaque utilisateur coche « Recevoir les notifications par e-mail » dans **Notifications › Préférences (e-mail)**.

Règles d'envoi : un **seul e-mail regroupé** par passage (20 éléments au maximum), **jamais deux fois la même notification**, au niveau minimal choisi. Un échec d'envoi (serveur indisponible) ne perd rien : l'envoi est retenté à la minute suivante. Les adresses de test (`.test`, `.invalid`) ne reçoivent rien ; les accès groupe non plus. La cloche et la page fonctionnent sans aucun réglage d'e-mail.

## Installation
```
php apply_patch.php livraison_039_notifications.md
php apply_layout_039.php
php artisan migrate
```
`apply_layout_039.php` place la cloche dans l'en-tête (sauvegarde dans `.fortitude_backups`, idempotent). Essai rapide : connectez-vous avec `coursier.test@fortitude.test`, faites une demande d'achat ; ouvrez ailleurs `direction.test@fortitude.test` : la cloche indique « 1 » dans les 30 secondes.

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude039.xml` — 17 tests (base `fortitude_test`, utilisateur `fortitude_test_user`, port 3307 ; `php artisan migrate --env=testing` d'abord).

## Limites
- **Pas de SMS ni de WhatsApp** : il faut un contrat avec un opérateur (Orange, Telma, Airtel…) ou une passerelle d'envoi. L'envoi est isolé dans `EnvoiNotifications039` : un canal SMS s'y ajoutera sans toucher aux modules.
- Le **bip** exige que la page soit ouverte dans le navigateur et qu'on ait cliqué au moins une fois dessus (règle des navigateurs). Une alarme ne remplace pas un poste de supervision dédié : prévoir l'appel téléphonique ou l'e-mail pour les astreintes.
- Rafraîchissement de la cloche toutes les 30 secondes (pas de temps réel instantané).
- Les réglages sont globaux par utilisateur : pas de choix par type d'événement.
- Les e-mails contiennent le titre et le résumé de l'élément (par exemple le nom d'un site ou d'un demandeur) : n'activez-les que sur des adresses professionnelles de confiance. Aucun mot de passe, code d'accès ni mot de passe verbal n'y figure jamais.
