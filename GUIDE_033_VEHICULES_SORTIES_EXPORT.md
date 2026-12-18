# Guide 033 — Gardiennage (Sentinel) : véhicules, sorties et export de la main courante

## Ce que la livraison apporte
1. **Véhicules** (`Gardiennage › Véhicules`) : fiche par véhicule (immatriculation, libellé, type : patrouille, intervention rapide, transport sécurisé, assistance et remorquage, liaison), kilométrage, échéances (assurance, visite technique, entretien par date et par kilométrage), état (actif, en maintenance, retiré). Les échéances échues sont en rouge, celles des 30 prochains jours (ou des 1 000 prochains km) en orange.
2. **Sorties** (`Gardiennage › Sorties`) : journal de bord. On enregistre le départ (véhicule, conducteur, motif, objet, kilométrage, poste et incident liés si utile), puis le retour avec le kilométrage. Le kilométrage du véhicule se met à jour au retour. Une sortie en cours peut être annulée avec un motif.
3. **Export CSV de la main courante** : bouton « Exporter (CSV) » sur la page des incidents, avec les filtres affichés. Chaque export est tracé dans le journal de sécurité (qui, quand, combien de lignes). Les textes sont protégés contre l'injection de formules dans Excel. Limite : 10 000 lignes.
4. **Tableau Sentinel** : boutons « Véhicules » et « Sorties » et un bloc « Véhicules » (véhicules, en sortie, en maintenance, échéances à traiter, kilomètres du mois).

## Règles appliquées
- Un véhicule en maintenance, retiré, avec une **assurance ou une visite technique échue**, ne peut pas sortir.
- Un véhicule et un conducteur n'ont jamais **deux sorties ouvertes** en même temps (contrôlé par l'application et par la base de données).
- Le kilométrage de départ ne peut pas être inférieur au dernier relevé ; le retour ne peut pas être inférieur au départ ni dépasser 3 000 km pour une sortie (protection contre les fautes de frappe).
- Droits : **direction** gère la flotte ; **direction et stock** enregistrent les sorties ; tous les rôles qui voient le gardiennage consultent. Données isolées par société.
- Un véhicule en sortie ne peut être ni mis en maintenance ni voir son kilométrage corrigé avant le retour.

## Installation
```
php apply_patch.php livraison_033_vehicules_sorties_export.md
php apply_edits_033.php
php artisan migrate
```
`apply_edits_033.php` ajoute les boutons et le bloc au tableau Sentinel et le lien d'export à la main courante (sauvegarde dans `.fortitude_backups`, idempotent). Les routes sont chargées par `Gardiennage030ServiceProvider` (remplacé par cette livraison).

## Vérification
`php vendor/phpunit/phpunit/phpunit -c phpunit.fortitude033.xml` — 19 tests (base `fortitude_test`, utilisateur `fortitude_test_user`, port 3307 ; `php artisan migrate --env=testing` d'abord).

## Pas encore fait
- Pas de carburant, de coûts ni de pièces d'entretien par véhicule.
- Pas de géolocalisation ni de saisie depuis un téléphone (le conducteur ne se connecte pas lui-même).
- Pas d'alerte automatique par e-mail ou SMS : les échéances sont seulement affichées.
- L'export ne couvre que la main courante (pas les sorties ni les rondes).
