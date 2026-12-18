# Guide 034 — Ressources humaines (Asteria) : dossiers du personnel et congés

## Ce que la livraison apporte
1. **Dossiers du personnel** (`Ressources humaines › Dossiers du personnel`) : matricule, nom, prénom, fonction, type de contrat (CDI, CDD, période d'essai, stage, prestataire), date d'entrée, date de fin de contrat, coordonnées professionnelles, droit annuel de congés (30 jours ouvrables par défaut), lien facultatif avec un compte utilisateur et avec un agent de sécurité (Sentinel). État : actif, suspendu, sorti.
2. **Congés** (`Ressources humaines › Congés`) : demande, approbation ou refus (avec motif), annulation. Types : annuel, maladie, maternité, paternité, permission exceptionnelle, sans solde, autre. Le solde annuel est affiché par salarié.
3. **Tableau RH** : effectif actif par type de contrat, personnes en congé aujourd'hui, demandes en attente, contrats arrivant à échéance sous 30 jours (ou déjà échus), entrées et sorties du mois.
4. **Menu** : nouveau groupe « Ressources humaines » (`apply_nav_034.php`).

## Règles appliquées
- **Données minimales** : ni salaire, ni pièce d'identité, ni donnée de santé ou de famille. Pour un congé maladie, on enregistre le type et les dates, jamais le motif médical.
- **Droits** : *voir et tenir les dossiers, saisir et annuler des congés* = direction et juridique (service RH) de la société, plus la direction groupe complète. *Approuver ou refuser* = direction (ou groupe complet). Un accès groupe « lecture », un accès obtenu par mandat de service, le stock, le comptable et le lecteur n'ont **aucun** accès aux dossiers RH.
- **Double authentification** : le rôle `juridique` l'exige désormais (modification de `AccesMfa`), puisqu'il donne accès à des données personnelles. Les comptes juridique existants devront la configurer à leur prochaine connexion.
- **Congés** : jours ouvrables (lundi au samedi) ; les jours fériés ne sont pas déduits automatiquement : on peut réduire le nombre de jours à la saisie, par pas de 0,5. Un congé ne chevauche jamais deux années civiles (à scinder en deux demandes), ni un autre congé du même salarié. Durée maximale 180 jours ; saisie rétroactive limitée à 90 jours.
- **Solde annuel** = droit de l'année (au prorata l'année d'entrée et l'année de sortie, arrondi au demi-jour inférieur) − congés annuels approuvés − demandes annuelles en attente. L'approbation revérifie le solde et les chevauchements.
- Un salarié ne peut pas être déclaré « sorti » tant qu'il a un congé demandé ou approuvé en cours ou à venir.
- Toutes les modifications sont tracées dans `audit_log`.

## Installation
```
php apply_patch.php livraison_034_ressources_humaines.md
php apply_nav_034.php
php artisan migrate
```
Pour donner accès au service RH d'une société : dans « Gouvernance groupe », attribuez le rôle **juridique** à la personne dans cette société.

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude034.xml` — 16 tests (base `fortitude_test`, utilisateur `fortitude_test_user`, port 3307 ; `php artisan migrate --env=testing` d'abord).

## Choix à valider et limites
- **Le module n'est pas dans le commutateur de modules (022)** : l'accès se règle uniquement par rôle. L'y ajouter changerait le catalogue (14 modules) et ses tests existants ; à décider ensemble.
- **Asteria ne gère pas encore les dossiers des autres sociétés** : comme pour les agents de Sentinel, les données du personnel ne sont jamais accessibles par mandat de service. Chaque société tient ses dossiers (direction ou juridique locale). Un RH centralisé chez Asteria demanderait une décision explicite sur la confidentialité.
- Pas de paie, de salaires ni de contrats scannés ; pas de report de congés d'une année sur l'autre ; pas de calendrier de jours fériés ; pas de notification automatique (échéances et demandes sont seulement affichées).
