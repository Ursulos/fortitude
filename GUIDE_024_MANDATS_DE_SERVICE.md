# Livraison 024 — Mandats de service entre sociétés du groupe

Prérequis : livraison 022 installée (livraison 023 recommandée).

## Principe
Un mandat dit : la société prestataire P rend le service S à la société cliente C. Les collaborateurs de P
(société d'appartenance renseignée) reçoivent chez C le même rôle que leur rôle direct chez P, pour les rôles du
service, et seulement sur les modules du service. Ces accès sont des lignes dérivées de `user_societes`
(colonne `mandat_id`), recalculées en entier par un service unique.

| Service | Rôles donnés | Modules (L = lecture, E = écriture) |
|---|---|---|
| Comptabilité, facturation, recouvrement | comptable, recouvrement | factures, fournisseurs, trésorerie, résultats, recouvrement, imports (E) ; clients, contrats, catalogue (L) |
| Développement commercial | commercial | commercial (E) ; clients, contrats, catalogue (L) |
| Juridique et administratif | juridique | tâches (E) ; clients, contrats, résiliations (L) |
| Intervention et supervision | intervenant | SAV et réclamations, tâches (E) ; clients, contrats (L) |

Règles de sécurité :
- Jamais « direction », « lecteur » ni « stock » par mandat. Les responsables doivent recevoir explicitement le rôle de fonction.
- Aucune propagation en chaîne : seuls les rôles DIRECTS de la société d'appartenance sont dérivés.
- Révocation immédiate : le commutateur de modules ignore tout accès dont le mandat n'est plus actif, même avant la synchronisation.
- Tout accès issu d'un mandat exige la double authentification (MFA).
- Les rôles `juridique` et `intervenant` sont limités à leur profil de modules partout, y compris dans leur société d'origine.
- Les restrictions par rôle et les modules désactivés (022) restent applicables.

## Installation
```cmd
php apply_patch.php livraison_024_mandats_de_service.md
php artisan migrate
php apply_edits_024.php
php apply_nav_024.php
php artisan optimize:clear
```
Ordre important : `apply_edits_024.php` après `migrate` (le contrôle MFA lit la nouvelle colonne).
Retour arrière : restaurer les fichiers depuis `.fortitude_backups` puis `php artisan migrate:rollback --step=1`
(supprime les accès dérivés et les rôles juridique/intervenant).

## Mise en service
1. Page Holding et gouvernance > Mandats de service (direction groupe `complet`).
2. Renseigner la société d'appartenance de chaque collaborateur de service.
3. Créer les mandats (ex. Aurion → Aegis, service comptabilité) et contrôler « Accès dérivés effectifs ».
4. Après tout import ou création de rôles hors de l'application : `php artisan fortitude:synchroniser-mandats`
   (`--simuler` affiche les écarts sans rien modifier).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude024.xml
vendor\bin\phpunit -c phpunit.fortitude022.xml
```

## Recette manuelle
1. Compte `complet` : créer le mandat Aurion → Aegis (comptabilité) ; un comptable d'Aurion apparaît en accès dérivé chez Aegis.
2. Ce comptable (avec MFA) change de société active : factures, trésorerie et recouvrement s'ouvrent ; commercial, stock et SAV répondent 403.
3. Révoquer le mandat avec un motif : l'accès disparaît à la requête suivante.
4. Tenter de retirer l'accès dérivé depuis Gouvernance groupe : refus avec message « révoquez le mandat ».
5. Compte `lecture` : la page s'affiche sans formulaire ni boutons d'action.

## Limites connues
- La société d'appartenance se règle à la main (aucun écran de création d'utilisateur n'existe).
- Le tableau de bord affiche à tout membre d'une société le nombre de clients (les chiffres financiers restent réservés).
- Les rôles juridique et intervenant ne couvrent que les modules existants ; le RH n'a pas encore de module.
- Le test 017 laisse la base choisir l’identifiant des sociétés : il échouait après la suite 022, qui épuisait le compteur TINYINT de `societes`. Les tests 022, 023 et 024 le rétablissent désormais après exécution.
