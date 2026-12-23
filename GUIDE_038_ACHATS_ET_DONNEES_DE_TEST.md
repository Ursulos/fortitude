# Guide 038 — Demandes d'achat, comptes demandeurs, données de test, correctif des limiteurs de débit

Prérequis : livraisons 032 à 037 appliquées.

## 1. Demandes d'achat (menu « Demandes d'achat »)
Circuit court, en quelques clics :
1. **Le coursier ou le responsable d'agence** clique sur « + Nouvelle demande » : que veut-il acheter, combien environ, urgence (normale ou urgente), type d'achat, agence, où acheter et pourquoi (facultatifs). Seuls l'objet et le montant sont obligatoires. Clic sur « Envoyer la demande ».
2. **La direction** voit la liste « À valider » (les urgentes en premier). Un clic sur **Approuver** (le montant demandé est préchargé ; on peut en autoriser moins) ou sur **Refuser** (avec un motif court).
3. **Le demandeur** voit « Approuvée : achat autorisé » avec la date limite de validité. Après son achat, il clique sur « J'ai acheté », indique le **montant payé** et le **numéro de facture ou de reçu** (ou « sans reçu » et la raison).
4. **La direction ou le comptable** clique sur « Justificatif vérifié ».

Règles :
- **Seuil d'approbation automatique** (Achats › Réglages, par la direction) : les demandes jusqu'à ce montant sont approuvées immédiatement, sans attente. 0 = désactivé (valeur par défaut). Ces approbations sont marquées « automatique » et tracées.
- **Validité** : une autorisation expire au bout de 14 jours par défaut (réglable de 1 à 60). Après expiration, il faut refaire une demande.
- **Dépassement** : si le montant payé dépasse le montant autorisé, l'écart est signalé en rouge et **seule la direction** peut vérifier ce justificatif.
- Le demandeur peut annuler sa demande tant qu'elle n'est pas traitée. La direction peut retirer une autorisation non utilisée (avec un motif).
- **Qui voit quoi** : le demandeur ne voit que ses demandes ; la direction, le comptable et l'accès groupe voient toutes celles de la société. Valider ou refuser : direction (et groupe complet). Vérifier : direction et comptable. Les autres rôles de gestion (stock, commercial…) peuvent faire leurs propres demandes.
- Toutes les étapes sont tracées dans `audit_log`.

## 2. Comptes « demandeurs » à accès limité
Un demandeur (coursier, responsable d'agence) **ne voit rien d'autre que les demandes d'achat** : toute autre page le renvoie vers « Demandes d'achat ». Le blocage est central (il s'applique à toutes les pages, présentes et futures).
- Pour en créer un : la direction groupe crée le compte (Groupe › Utilisateurs) et lui donne, dans Gouvernance groupe, le **seul rôle « lecteur »** dans la société ; puis la direction de la société l'ajoute dans **Achats › Réglages › Demandeurs** avec son agence. Un compte qui a un rôle de gestion ne peut pas être demandeur.
- Désactiver un demandeur dans Réglages lui redonne l'accès normal d'un lecteur.

## 3. Comptes et clients de test (`php artisan fortitude:donnees-test`)
**À utiliser uniquement sur ton PC de développement. La commande refuse de s'exécuter en production.** Tous les comptes ont le **même mot de passe connu : `FortitudeTest#2026`**, et la commande le rétablit à chaque exécution. Elle peut être relancée sans risque (aucun doublon).

| Identifiant | Profil |
|---|---|
| direction.test@fortitude.test | Rôle direction dans les 6 sociétés |
| comptable.test@fortitude.test | Rôle comptable |
| recouvrement.test@fortitude.test | Rôle recouvrement |
| commercial.test@fortitude.test | Rôle commercial |
| stock.test@fortitude.test | Rôle stock |
| lecteur.test@fortitude.test | Rôle lecteur (lecture seule) |
| juridique.test@fortitude.test | Rôle juridique (service RH) |
| intervenant.test@fortitude.test | Rôle intervenant (équipe d'intervention, télésurveillance) |
| coursier.test@fortitude.test | Demandeur d'achat, agence Siège |
| responsable.agence.test@fortitude.test | Demandeur d'achat, agence Toamasina |
| groupe.lecture.test@fortitude.test | Accès groupe en lecture |
| groupe.complet.test@fortitude.test | Accès groupe complet (holding) |

Chaque compte de rôle a ce rôle dans **les 6 sociétés** : on change de société avec le sélecteur.

**Données créées** : les 6 sociétés du groupe si elles manquent ; 2 agences par société (Siège, Toamasina) ; **3 clients de test par société** (noms terminés par « (TEST) », codes `TEST-…`), avec sites, contact et contrat ; et, sauf option `--sans-exemples` : 2 abonnés de télésurveillance chez Aegis (mot de passe verbal `Mot-De-Passe-Test-01`, 2 contacts d'urgence chacun), 2 agents et 1 véhicule chez Sentinel, et le mandat d'intervention Sentinel → Aegis.

**Double authentification** : direction, comptable, juridique et les accès groupe l'exigent. Pour les essayer sans configurer une application par compte, ajoutez dans `.env` (et seulement si `APP_ENV=local`) : `FORTITUDE_TEST_SANS_MFA=true`, puis `php artisan config:clear`. Cette dispense ne s'applique qu'aux adresses `@fortitude.test`, jamais en production ni aux comptes réels.

**Avant la mise en service** : `php artisan fortitude:donnees-test --desactiver` désactive tous les comptes de test (rien n'est supprimé). Les clients de test se reconnaissent à « (TEST) » et au code `TEST-`.

## 4. Correctif : limiteurs de débit
Les routes des livraisons 032 à 037 partageaient un même compteur « trop de requêtes » : après une dizaine de pages consultées en une minute, des pages sensibles (changement de mot de passe, export, calcul des commissions, mot de passe verbal) pouvaient répondre « 429 ». `apply_correctifs_038.php` donne à chaque limiteur son propre compteur ; il ne modifie que les fichiers présents et peut être relancé.
Autres changements : `bootstrap/providers.php` ignore désormais un module dont la livraison n'est pas appliquée ; `app/Support/AccesMfa.php` contient la dispense limitée aux comptes de test ; nouveau fichier `config/fortitude.php`.

## Installation
```
php apply_patch.php livraison_038_achats_et_donnees_de_test.md
php apply_nav_038.php
php apply_correctifs_038.php
php artisan migrate
php artisan fortitude:donnees-test
```
(MySQL doit être démarré dans XAMPP.) Pour essayer : connectez-vous avec `coursier.test@fortitude.test`, faites une demande, puis avec `direction.test@fortitude.test` pour l'approuver, puis revenez comme coursier pour déclarer l'achat.

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude038.xml` — 23 tests (base `fortitude_test`, utilisateur `fortitude_test_user`, port 3307 ; `php artisan migrate --env=testing` d'abord).

## Pas encore fait
- Aucune notification automatique (SMS, e-mail) : la direction voit les demandes en ouvrant « Demandes d'achat » (le compteur « À valider » est affiché en haut de la page).
- Pas de photo ni de scan du reçu : seul le numéro de pièce est enregistré.
- Pas de lien automatique avec le journal des décaissements ni la trésorerie : la vérification du justificatif reste une étape de contrôle.
- Un seul niveau de validation (la direction). Pas de plafond par agence ni de budget mensuel.
