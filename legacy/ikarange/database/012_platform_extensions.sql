-- 012: catalogues (actes, médicaments), ordonnances, téléconsultations, access audit (November 2026).
-- Additive only (CREATE TABLE IF NOT EXISTS): run by database/install_mobile_api.php.
-- New columns of existing tables (prises_en_charge, factures_*) are added by src/core/PlatformSchema.php.

-- Nomenclature of medical acts with their tariff (loaded by staff: Excel/CSV import or form).
CREATE TABLE IF NOT EXISTS actes_medicaux (
  id INT NOT NULL AUTO_INCREMENT,
  org_id INT NOT NULL,
  code VARCHAR(30) NOT NULL,
  libelle VARCHAR(255) NOT NULL,
  type_acte VARCHAR(40) NOT NULL COMMENT 'one of the prises_en_charge type_acte values',
  sous_type_acte VARCHAR(40) DEFAULT NULL COMMENT 'maternité sub-type when the act belongs to one',
  montant DECIMAL(12,0) NOT NULL DEFAULT 0 COMMENT 'tariff in XOF',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_actes_org_code (org_id, code),
  KEY idx_actes_org_type (org_id, type_acte, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Medication catalogue with prices (loaded by staff: Excel/CSV import or form).
CREATE TABLE IF NOT EXISTS medicaments (
  id INT NOT NULL AUTO_INCREMENT,
  org_id INT NOT NULL,
  code VARCHAR(40) NOT NULL,
  nom VARCHAR(255) NOT NULL,
  dci VARCHAR(255) DEFAULT NULL,
  forme VARCHAR(100) DEFAULT NULL,
  dosage VARCHAR(100) DEFAULT NULL,
  conditionnement VARCHAR(100) DEFAULT NULL,
  famille VARCHAR(60) DEFAULT NULL COMMENT 'product family of the insurer list, e.g. PPH - Pharmacie',
  prix DECIMAL(12,0) NOT NULL DEFAULT 0 COMMENT 'unit price in XOF',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_medicaments_org_code (org_id, code),
  KEY idx_medicaments_org_nom (org_id, is_active, nom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prescriptions written by a provider (clinic, hospital, dentist) in Tiers payant; the pharmacy dispenses by numero.
CREATE TABLE IF NOT EXISTS ordonnances (
  id INT NOT NULL AUTO_INCREMENT,
  org_id INT NOT NULL,
  numero VARCHAR(30) NOT NULL,
  adherent_id INT NOT NULL,
  prestataire_id INT NOT NULL COMMENT 'prescriber',
  utilisateur_prestataire_id INT DEFAULT NULL,
  prescripteur_nom VARCHAR(255) DEFAULT NULL COMMENT 'name of the prescribing doctor',
  teleconsultation_id INT DEFAULT NULL,
  date_prescription DATE NOT NULL,
  date_expiration DATE DEFAULT NULL,
  statut ENUM('emise','partiellement_delivree','delivree','annulee') NOT NULL DEFAULT 'emise',
  observations TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ordonnances_numero (numero),
  KEY idx_ordonnances_org_adherent (org_id, adherent_id),
  KEY idx_ordonnances_org_prestataire (org_id, prestataire_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ordonnance_lignes (
  id INT NOT NULL AUTO_INCREMENT,
  ordonnance_id INT NOT NULL,
  medicament_id INT DEFAULT NULL COMMENT 'NULL = written outside the catalogue',
  libelle VARCHAR(255) NOT NULL COMMENT 'snapshot of the medication name',
  posologie VARCHAR(255) DEFAULT NULL,
  quantite_prescrite INT NOT NULL DEFAULT 1,
  prix_unitaire DECIMAL(12,0) DEFAULT NULL COMMENT 'catalogue price when prescribed',
  quantite_delivree INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ordonnance_lignes_ordonnance (ordonnance_id),
  CONSTRAINT fk_ordonnance_lignes_ordonnance FOREIGN KEY (ordonnance_id) REFERENCES ordonnances (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per line dispensed by a pharmacy; each dispensing creates one prise en charge (type pharmacie).
CREATE TABLE IF NOT EXISTS ordonnance_delivrances (
  id INT NOT NULL AUTO_INCREMENT,
  ordonnance_id INT NOT NULL,
  ligne_id INT NOT NULL,
  pharmacie_id INT NOT NULL COMMENT 'prestataires.id of the pharmacy',
  utilisateur_prestataire_id INT DEFAULT NULL,
  pec_id INT DEFAULT NULL,
  quantite INT NOT NULL,
  prix_unitaire DECIMAL(12,0) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ordonnance_delivrances_ordonnance (ordonnance_id),
  KEY idx_ordonnance_delivrances_pec (pec_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Video consultations between a provider and a member (built-in peer-to-peer video, or an external link).
CREATE TABLE IF NOT EXISTS teleconsultations (
  id INT NOT NULL AUTO_INCREMENT,
  org_id INT NOT NULL,
  numero VARCHAR(30) NOT NULL,
  adherent_id INT NOT NULL,
  prestataire_id INT NOT NULL,
  utilisateur_prestataire_id INT DEFAULT NULL,
  medecin_nom VARCHAR(255) DEFAULT NULL,
  date_rdv DATETIME NOT NULL,
  duree_minutes SMALLINT NOT NULL DEFAULT 30,
  motif VARCHAR(500) DEFAULT NULL,
  statut ENUM('planifiee','en_cours','terminee','annulee','absent') NOT NULL DEFAULT 'planifiee',
  join_token CHAR(64) NOT NULL COMMENT 'member join link (random, hex)',
  room_id CHAR(32) NOT NULL,
  lien_externe VARCHAR(500) DEFAULT NULL COMMENT 'optional external meeting link instead of the built-in video',
  compte_rendu TEXT DEFAULT NULL,
  pec_id INT DEFAULT NULL,
  started_at DATETIME DEFAULT NULL,
  ended_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_teleconsultations_numero (numero),
  UNIQUE KEY uq_teleconsultations_token (join_token),
  KEY idx_teleconsultations_org_prestataire (org_id, prestataire_id, date_rdv),
  KEY idx_teleconsultations_org_adherent (org_id, adherent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WebRTC signalling and chat of a teleconsultation (polled by both sides).
CREATE TABLE IF NOT EXISTS teleconsultation_signaux (
  id BIGINT NOT NULL AUTO_INCREMENT,
  teleconsultation_id INT NOT NULL,
  sender ENUM('prestataire','adherent') NOT NULL,
  kind VARCHAR(20) NOT NULL COMMENT 'hello, offer, answer, candidate, bye, chat',
  payload MEDIUMTEXT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY idx_teleconsultation_signaux (teleconsultation_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who changed which staff account or access profile, and how.
CREATE TABLE IF NOT EXISTS access_audit (
  id INT NOT NULL AUTO_INCREMENT,
  org_id INT NOT NULL,
  actor_user_id INT DEFAULT NULL,
  target_type ENUM('user','profile') NOT NULL,
  target_id INT DEFAULT NULL,
  action VARCHAR(30) NOT NULL,
  changes JSON DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_access_audit_org (org_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Staff settings of the platform modules, per organization (e.g. tp_depassement_tarif: amount above the act's tariff).
CREATE TABLE IF NOT EXISTS platform_settings (
  org_id INT NOT NULL,
  setting_key VARCHAR(60) NOT NULL,
  value VARCHAR(255) NOT NULL,
  updated_by INT DEFAULT NULL COMMENT 'users.id of the last change',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
