-- =====================================================================================
-- FORTITUDE PARTNERS — Application de suivi comptable / recouvrement (multi-sociétés)
-- Schéma MySQL 8.0+ (InnoDB, utf8mb4). Montants en Ariary (MGA), TTC sauf mention.
-- Principe : UNE base, UNE application ; chaque ligne métier porte societe_id.
-- Vue v_factures_calc : logique validée contre les fichiers Sheets (3 jeux de test, 0 écart)
--   sous SQLite avec les mêmes requêtes (fonctions de date adaptées). À re-tester sous MySQL.
-- Vues v_recouvrement_clients (avec non_echu et total_du) / v_stock_articles : écrites mais NON testées (à valider).
-- =====================================================================================
SET NAMES utf8mb4;

CREATE TABLE societes (
  id TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  nom VARCHAR(100) NOT NULL,
  couleur CHAR(7) NULL,
  devise CHAR(3) NOT NULL DEFAULT 'MGA',
  tva_taux DECIMAL(5,4) NOT NULL DEFAULT 0.2000,
  delai_client_jours SMALLINT NOT NULL DEFAULT 30,
  delai_fournisseur_jours SMALLINT NOT NULL DEFAULT 30,
  alerte_fournisseur_jours SMALLINT NOT NULL DEFAULT 7,
  actif TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  acces_groupe ENUM('aucun','lecture','complet') NOT NULL DEFAULT 'aucun',  -- 'lecture' = toutes sociétés en lecture seule ; 'complet' = direction groupe
  actif TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE user_societes (
  user_id INT UNSIGNED NOT NULL,
  societe_id TINYINT UNSIGNED NOT NULL,
  role ENUM('direction','comptable','recouvrement','commercial','stock','lecteur') NOT NULL,
  PRIMARY KEY (user_id, societe_id, role),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (societe_id) REFERENCES societes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------- Listes paramétrables par société (équivalent de l'onglet Listes) ----------
CREATE TABLE agences (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  code VARCHAR(10) NOT NULL, nom VARCHAR(100) NULL, actif TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE (societe_id, code), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;
CREATE TABLE comptes (            -- banques, mobile money, caisses
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  libelle VARCHAR(100) NOT NULL, type ENUM('banque','mobile_money','caisse') NOT NULL DEFAULT 'banque', actif TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE (societe_id, libelle), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;
CREATE TABLE commerciaux (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  nom VARCHAR(100) NOT NULL, user_id INT UNSIGNED NULL,
  groupe_reporting VARCHAR(60) NULL,      -- regroupement dans les tableaux de bord (ex. plusieurs commerciaux comptés sous « Direction »)
  actif TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE (societe_id, nom), FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE listes (             -- modes de paiement, types de service, motifs d'avoir, catégories fournisseurs, produits, provenance, états de devis…
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL, libelle VARCHAR(150) NOT NULL, ordre SMALLINT NOT NULL DEFAULT 0, actif TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE (societe_id, type, libelle), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;

-- ---------- Clients ----------
CREATE TABLE clients (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  code VARCHAR(20) NOT NULL, nom VARCHAR(200) NOT NULL, agence_id INT UNSIGNED NULL,
  telephone VARCHAR(60) NULL, email VARCHAR(150) NULL, observations TEXT NULL, actif TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (societe_id, code), KEY (societe_id, nom(60)),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (agence_id) REFERENCES agences(id)
) ENGINE=InnoDB;

-- ---------- Facturation, encaissements, avoirs ----------
CREATE TABLE factures (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  numero VARCHAR(50) NOT NULL, date_facture DATE NOT NULL, client_id INT UNSIGNED NOT NULL,
  type_service VARCHAR(100) NULL, periode_facturee VARCHAR(60) NULL,
  montant_ht DECIMAL(15,2) NOT NULL, tva DECIMAL(15,2) NOT NULL,                 -- tva calculée par l'appli (ht × taux, arrondie 2 déc.) mais modifiable
  delai_jours SMALLINT NULL,                                                      -- NULL = délai par défaut de la société
  origine ENUM('facture','reprise_solde') NOT NULL DEFAULT 'facture',             -- 'reprise_solde' = solde repris de Sage (exclu des stats « facturé de l'année »)
  observations TEXT NULL, created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (societe_id, numero), KEY (societe_id, client_id, date_facture), KEY (societe_id, date_facture),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

CREATE TABLE encaissements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  date_encaissement DATE NOT NULL,
  numero_facture VARCHAR(50) NULL,       -- saisi tel quel ; peut précéder la création de la facture (→ liste « factures à créer »)
  mode_paiement VARCHAR(60) NULL, compte_id INT UNSIGNED NULL, reference VARCHAR(100) NULL,
  montant DECIMAL(15,2) NOT NULL,
  statut ENUM('recu_non_depose','depose','credite','rejete') NOT NULL DEFAULT 'recu_non_depose',   -- 'rejete' n'est jamais compté
  observations TEXT NULL, created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY (societe_id, numero_facture), KEY (societe_id, date_encaissement),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (compte_id) REFERENCES comptes(id)
) ENGINE=InnoDB;

CREATE TABLE avoirs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  numero VARCHAR(50) NOT NULL, date_avoir DATE NOT NULL,
  facture_numero VARCHAR(50) NULL,       -- renseigné = avoir « sur facture » ; NULL = avoir « global » (imputé sur les plus anciennes factures du client)
  client_id INT UNSIGNED NULL,           -- obligatoire pour un avoir global ; pour un avoir sur facture = client de la facture
  montant DECIMAL(15,2) NOT NULL CHECK (montant > 0), motif VARCHAR(150) NULL, observations TEXT NULL,
  created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CHECK (facture_numero IS NOT NULL OR client_id IS NOT NULL),
  UNIQUE (societe_id, numero), KEY (societe_id, facture_numero), KEY (societe_id, client_id),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

-- ---------- Recouvrement ----------
CREATE TABLE recouvrement_dossiers (       -- une ligne par client suivi
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
  statut_dossier VARCHAR(60) NULL, promesse_date DATE NULL, promesse_montant DECIMAL(15,2) NULL,
  prochaine_relance DATE NULL, observations TEXT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE (societe_id, client_id), FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;
CREATE TABLE actions_recouvrement (        -- remplace l'onglet « Historique des actions » (une ligne par action datée)
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
  date_action DATE NOT NULL, canal VARCHAR(40) NULL, commentaire TEXT NOT NULL, user_id INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY (societe_id, client_id, date_action), KEY (societe_id, date_action),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;
CREATE TABLE reclamations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
  date_reclamation DATE NOT NULL, facture_numero VARCHAR(50) NULL, motif VARCHAR(200) NULL, statut VARCHAR(40) NOT NULL DEFAULT 'ouverte',
  observations TEXT NULL, created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;
CREATE TABLE echanges_reclamations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL, reclamation_id BIGINT UNSIGNED NOT NULL,
  date_echange DATETIME NOT NULL, type_echange VARCHAR(40) NULL, contenu TEXT NOT NULL, agent_id INT UNSIGNED NULL,
  FOREIGN KEY (reclamation_id) REFERENCES reclamations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------- Fournisseurs ----------
CREATE TABLE fournisseurs_factures (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  reference VARCHAR(60) NOT NULL, fournisseur VARCHAR(150) NOT NULL, categorie VARCHAR(100) NULL, agence_id INT UNSIGNED NULL,
  date_facture DATE NOT NULL, delai_jours SMALLINT NULL, montant_ttc DECIMAL(15,2) NOT NULL,
  montant_paye DECIMAL(15,2) NOT NULL DEFAULT 0, date_paiement DATE NULL, observations TEXT NULL,
  KEY (societe_id, date_facture), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;

-- ---------- Commercial ----------
CREATE TABLE proformas (                   -- « Proformas validées » (toutes années ; l'année = YEAR(date_validation))
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  date_validation DATE NOT NULL, mois_realisation VARCHAR(20) NULL, client_id INT UNSIGNED NOT NULL,
  lieu_site VARCHAR(200) NULL, adresse_facturation VARCHAR(250) NULL, agence_id INT UNSIGNED NULL,
  date_proforma DATE NULL, numero_proforma VARCHAR(60) NULL, produit_categorie VARCHAR(100) NULL, produit_detail VARCHAR(100) NULL,
  commercial_id INT UNSIGNED NULL, commentaire TEXT NULL,
  vente_ht DECIMAL(15,2) NOT NULL DEFAULT 0, location_ht DECIMAL(15,2) NOT NULL DEFAULT 0, ponctuels_ht DECIMAL(15,2) NOT NULL DEFAULT 0, dispositif_humain_ht DECIMAL(15,2) NOT NULL DEFAULT 0,
  provenance VARCHAR(40) NULL, nb_sites SMALLINT NULL, rdv_installation DATE NULL, numero_fiche_install VARCHAR(40) NULL, date_installation DATE NULL,
  statut_contrat VARCHAR(40) NULL, extra JSON NULL,            -- colonnes secondaires de l'ancien fichier (prime, puce, etc.)
  created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY (societe_id, date_validation), KEY (societe_id, commercial_id),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;
CREATE TABLE devis (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  date_devis DATE NOT NULL, nom VARCHAR(200) NOT NULL, agence_id INT UNSIGNED NULL, produit VARCHAR(100) NULL, commercial_id INT UNSIGNED NULL,
  montant_ht DECIMAL(15,2) NULL, etat ENUM('en_cours','valide','perdu','en_attente_retour_client') NOT NULL DEFAULT 'en_cours', commentaire TEXT NULL,
  KEY (societe_id, etat), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;
CREATE TABLE resiliations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  date_resiliation DATE NOT NULL, client_id INT UNSIGNED NOT NULL, nature ENUM('resiliation','suspension','retrait') NOT NULL DEFAULT 'resiliation',
  affectation VARCHAR(200) NULL, produits VARCHAR(200) NULL, observations TEXT NULL,
  KEY (societe_id, date_resiliation), FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;
CREATE TABLE sav_gestes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
  date_validation DATE NULL, numero_proforma VARCHAR(60) NULL, produits VARCHAR(200) NULL, signataire VARCHAR(100) NULL,
  prix_achat DECIMAL(15,2) NULL, vente_ht DECIMAL(15,2) NULL, location_ht DECIMAL(15,2) NULL, numero_bc VARCHAR(60) NULL,
  numero_fiche_install VARCHAR(40) NULL, date_installation DATE NULL, observation TEXT NULL,
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

-- ---------- Stock ----------
CREATE TABLE articles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  reference VARCHAR(40) NOT NULL, designation VARCHAR(200) NOT NULL, categorie VARCHAR(100) NULL, unite VARCHAR(20) NULL,
  seuil_alerte INT NULL, prix_achat DECIMAL(15,2) NULL, actif TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE (societe_id, reference), FOREIGN KEY (societe_id) REFERENCES societes(id)
) ENGINE=InnoDB;
CREATE TABLE mouvements_stock (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NOT NULL,
  date_mouvement DATE NOT NULL, article_id INT UNSIGNED NOT NULL,
  type ENUM('entree_achat','sortie_installation','entree_retour_resiliation','sortie_sav','sortie_perte_casse','entree_ajustement','sortie_ajustement','entree_retour_sav') NOT NULL,
  quantite DECIMAL(12,2) NOT NULL CHECK (quantite > 0), client_id INT UNSIGNED NULL,       -- obligatoire pour sortie_installation et entree_retour_resiliation (contrôle applicatif)
  numero_serie VARCHAR(80) NULL, reference_document VARCHAR(80) NULL, observations TEXT NULL, created_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY (societe_id, article_id, date_mouvement), KEY (societe_id, client_id),
  FOREIGN KEY (societe_id) REFERENCES societes(id), FOREIGN KEY (article_id) REFERENCES articles(id), FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

-- ---------- PWA : notifications push et appareils ----------
CREATE TABLE push_subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL,
  endpoint VARCHAR(500) NOT NULL, p256dh VARCHAR(255) NOT NULL, auth VARCHAR(255) NOT NULL,
  user_agent VARCHAR(255) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_used_at TIMESTAMP NULL,
  UNIQUE (endpoint(255)), FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NULL, user_id INT UNSIGNED NOT NULL,
  type VARCHAR(60) NOT NULL, titre VARCHAR(150) NOT NULL, corps VARCHAR(300) NULL, lien VARCHAR(200) NULL,
  lue_at TIMESTAMP NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY (user_id, lue_at)
) ENGINE=InnoDB;

-- La table push_subscriptions est definie une seule fois plus haut.
CREATE TABLE notification_preferences (
  user_id INT UNSIGNED NOT NULL, type VARCHAR(40) NOT NULL,    -- relances_du_jour, promesses_echues, devis_a_relancer, stock_sous_seuil, ...
  canal ENUM('push','email','aucun') NOT NULL DEFAULT 'push', PRIMARY KEY (user_id, type),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE appareils_connectes (        -- sessions par appareil, pour la déconnexion à distance
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, libelle VARCHAR(120) NULL,
  derniere_activite TIMESTAMP NULL, revoque TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------- Traçabilité ----------
CREATE TABLE audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, societe_id TINYINT UNSIGNED NULL, user_id INT UNSIGNED NULL,
  table_name VARCHAR(60) NOT NULL, row_id BIGINT UNSIGNED NOT NULL, action ENUM('create','update','delete') NOT NULL,
  avant JSON NULL, apres JSON NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY (table_name, row_id)
) ENGINE=InnoDB;

-- =====================================================================================
-- VUE 1 : calcul de chaque facture (reste à payer, imputation du crédit client, statut, ancienneté, tranche)
-- Équivalent des colonnes M, V, X, Z, N, O, P, Q de l'onglet Facturation.
-- =====================================================================================
CREATE OR REPLACE VIEW v_factures_calc AS
WITH base AS (
  SELECT f.id, f.societe_id, f.numero, f.date_facture, f.client_id, f.origine, f.delai_jours,
         f.montant_ht, f.tva, ROUND(f.montant_ht + f.tva, 2) AS ttc,
         COALESCE((SELECT SUM(e.montant) FROM encaissements e
                    WHERE e.societe_id = f.societe_id AND e.numero_facture = f.numero AND e.statut <> 'rejete'), 0) AS encaisse,
         COALESCE((SELECT SUM(a.montant) FROM avoirs a
                    WHERE a.societe_id = f.societe_id AND a.facture_numero = f.numero), 0) AS avoirs_facture,
         DATE_ADD(f.date_facture, INTERVAL COALESCE(f.delai_jours, s.delai_client_jours) DAY) AS echeance
    FROM factures f
    JOIN societes s ON s.id = f.societe_id
), reste AS (
  SELECT base.*, ROUND(ttc - encaisse - avoirs_facture, 2) AS reste_avant_credit
    FROM base
), imput AS (
  SELECT reste.*,
         COALESCE((SELECT SUM(a.montant) FROM avoirs a
                    WHERE a.societe_id = reste.societe_id AND a.client_id = reste.client_id AND a.facture_numero IS NULL), 0) AS avoir_global,
         COALESCE(SUM(CASE WHEN reste_avant_credit < 0 THEN reste_avant_credit END)
                  OVER (PARTITION BY societe_id, client_id), 0) AS somme_trop_percu,
         COALESCE(SUM(CASE WHEN reste_avant_credit > 0 THEN reste_avant_credit END)
                  OVER (PARTITION BY societe_id, client_id ORDER BY date_facture, id
                        ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS positifs_precedents
    FROM reste
), calc AS (
  SELECT imput.*,
         CASE WHEN reste_avant_credit <= 0 THEN 0
              ELSE LEAST(reste_avant_credit, GREATEST(0, avoir_global - somme_trop_percu - positifs_precedents)) END AS credit_global_impute
    FROM imput
), fin AS (
  SELECT calc.*, ROUND(reste_avant_credit - credit_global_impute, 2) AS reste_net FROM calc
), st AS (
  SELECT fin.*,
         CASE WHEN reste_net < 0 THEN 'credit_client'
              WHEN reste_net = 0 THEN 'soldee'
              WHEN echeance IS NULL THEN 'a_verifier'
              WHEN CURDATE() > echeance THEN 'en_retard'
              WHEN origine = 'reprise_solde' THEN 'a_echoir'
              ELSE 'en_cours' END AS statut
    FROM fin
)
SELECT st.*,
       CASE WHEN reste_net > 0 AND statut <> 'en_cours' THEN DATEDIFF(CURDATE(), date_facture) END AS anciennete_jours,
       CASE WHEN reste_net > 0 AND statut <> 'en_cours'
            THEN CASE WHEN DATEDIFF(CURDATE(), date_facture) <= 30 THEN '0_30' WHEN DATEDIFF(CURDATE(), date_facture) <= 60 THEN '31_60' ELSE 'plus_60' END END AS tranche
  FROM st
;

-- =====================================================================================
-- VUE 2 : situation de recouvrement par client (équivalent de l'onglet Recouvrement)  [NON TESTÉE]
-- =====================================================================================
CREATE OR REPLACE VIEW v_recouvrement_clients AS
SELECT c.societe_id, c.id AS client_id, c.code, c.nom,
       COALESCE(f.impaye_echu, 0)  AS impaye_echu,         -- reste_net > 0 et statut <> en_cours
       COALESCE(f.t_0_30, 0) AS tranche_0_30, COALESCE(f.t_31_60, 0) AS tranche_31_60, COALESCE(f.t_plus_60, 0) AS tranche_plus_60,
       COALESCE(f.en_cours, 0) AS non_echu,                  -- factures en cours (échéance non atteinte)
       COALESCE(f.impaye_echu, 0) + COALESCE(f.en_cours, 0) AS total_du,   -- TOTAL DÛ = échu + en cours (les relances et le risque restent basés sur l'échu)
       COALESCE(f.nb_echu, 0) AS nb_factures_echues, COALESCE(f.nb_en_cours, 0) AS nb_factures_en_cours,
       GREATEST(0, COALESCE(g.avoir_global, 0) - COALESCE(f.somme_trop_percu, 0) - COALESCE(f.credit_impute, 0)) AS credit_client_disponible
  FROM clients c
  LEFT JOIN (SELECT societe_id, client_id,
                    SUM(CASE WHEN reste_net > 0 AND statut <> 'en_cours' THEN reste_net END) AS impaye_echu,
                    SUM(CASE WHEN tranche = '0_30' THEN reste_net END) AS t_0_30,
                    SUM(CASE WHEN tranche = '31_60' THEN reste_net END) AS t_31_60,
                    SUM(CASE WHEN tranche = 'plus_60' THEN reste_net END) AS t_plus_60,
                    SUM(CASE WHEN statut = 'en_cours' THEN reste_net END) AS en_cours,
                    SUM(CASE WHEN reste_net > 0 AND statut <> 'en_cours' THEN 1 END) AS nb_echu,
                    SUM(CASE WHEN statut = 'en_cours' AND reste_net > 0 THEN 1 END) AS nb_en_cours,
                    SUM(CASE WHEN reste_avant_credit < 0 THEN reste_avant_credit END) AS somme_trop_percu,
                    SUM(credit_global_impute) AS credit_impute
               FROM v_factures_calc GROUP BY societe_id, client_id) f ON f.societe_id = c.societe_id AND f.client_id = c.id
  LEFT JOIN (SELECT societe_id, client_id, SUM(montant) AS avoir_global FROM avoirs
              WHERE facture_numero IS NULL GROUP BY societe_id, client_id) g ON g.societe_id = c.societe_id AND g.client_id = c.id;

-- =====================================================================================
-- VUE 3 : stock par article  [NON TESTÉE]
-- =====================================================================================
CREATE OR REPLACE VIEW v_stock_articles AS
SELECT a.societe_id, a.id AS article_id, a.reference, a.designation, a.seuil_alerte, a.prix_achat,
       COALESCE(SUM(CASE WHEN m.type LIKE 'entree%' THEN m.quantite END), 0) AS entrees,
       COALESCE(SUM(CASE WHEN m.type LIKE 'sortie%' THEN m.quantite END), 0) AS sorties,
       COALESCE(SUM(CASE WHEN m.type LIKE 'entree%' THEN m.quantite END), 0) - COALESCE(SUM(CASE WHEN m.type LIKE 'sortie%' THEN m.quantite END), 0) AS stock_actuel,
       COALESCE(SUM(CASE WHEN m.type = 'sortie_installation' THEN m.quantite END), 0) - COALESCE(SUM(CASE WHEN m.type = 'entree_retour_resiliation' THEN m.quantite END), 0) AS installe_chez_clients
  FROM articles a LEFT JOIN mouvements_stock m ON m.article_id = a.id
 GROUP BY a.societe_id, a.id, a.reference, a.designation, a.seuil_alerte, a.prix_achat;
