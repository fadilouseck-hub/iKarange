-- 011 — Online subscription with underwriting approval (docs/subscription/DESIGN.md §4)
-- Adds new tables only; existing tables are not altered. Safe to run more than once.
-- Columns added to these tables after their first release (sub_formulas.family_limit, the claim schedule of
-- sub_formula_guarantees: type_acte, rate, ceiling, ceiling_period) are in the CREATE TABLE statements below for fresh
-- installs; installs that already ran 011 get them from SubscriptionSetup::upgradeSchema() (same definitions), run by
-- database/install_mobile_api.php and database/import_subscription_formulas.php.
-- Seeding (provisional formulas, settings defaults, the confidential matrix when present) is done in PHP by
-- src/core/Subscription/Setup.php, from database/install_mobile_api.php and lazily on first use.
-- Every table carries org_id where relevant: every query is scoped by organization.

-- ── Barèmes de cotation ─────────────────────────────────

CREATE TABLE IF NOT EXISTS `sub_formulas` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `code` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `tagline` varchar(255) DEFAULT NULL,
  `description` text,
  `coverage_rate` int NOT NULL DEFAULT 0,
  `territorialities` json DEFAULT NULL COMMENT '[{code, label}]',
  `annual_limit` int DEFAULT NULL COMMENT 'XOF, per member (adherents.plafond_annuel at activation)',
  `family_limit` int DEFAULT NULL COMMENT 'XOF per family (principal + dependants) per contract year, NULL = none',
  `fees_amount` int NOT NULL DEFAULT 0 COMMENT 'membership fees per application, XOF',
  `max_dependents` int NOT NULL DEFAULT 0,
  `exclusions` json DEFAULT NULL COMMENT 'general exclusions of the formula (strings)',
  `deductible_label` varchar(255) DEFAULT NULL,
  `highlight` tinyint(1) NOT NULL DEFAULT 0,
  `provisional` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 until staff enter the insurer barème',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_formulas_org_code` (`org_id`, `code`),
  KEY `idx_sub_formulas_org` (`org_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_formula_prices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `formula_id` int NOT NULL,
  `beneficiary` varchar(10) NOT NULL COMMENT 'principal | spouse | child',
  `age_min` int NOT NULL DEFAULT 0,
  `age_max` int NOT NULL DEFAULT 120 COMMENT 'inclusive',
  `amount` int NOT NULL COMMENT 'annual premium, XOF',
  PRIMARY KEY (`id`),
  KEY `idx_sub_formula_prices_formula` (`formula_id`),
  KEY `idx_sub_formula_prices_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_formula_guarantees` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `formula_id` int NOT NULL,
  `code` varchar(40) NOT NULL,
  `label` varchar(255) NOT NULL,
  `rate_label` varchar(60) DEFAULT NULL,
  `limit_label` varchar(255) DEFAULT NULL,
  `type_acte` varchar(50) DEFAULT NULL COMMENT 'prises_en_charge type_acte or sous_type_acte this line applies to (claims), NULL = display only',
  `rate` int DEFAULT NULL COMMENT 'reimbursement %, NULL = coverage rate of the formula',
  `ceiling` int DEFAULT NULL COMMENT 'XOF, NULL = frais réels (no ceiling)',
  `ceiling_period` varchar(20) DEFAULT NULL COMMENT 'par_evenement | par_an | par_2_ans, NULL when ceiling is NULL',
  `description` text,
  `sort_order` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_sub_formula_guarantees_formula` (`formula_id`),
  KEY `idx_sub_formula_guarantees_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rules per organization (defaults in config/subscription/defaults.php): ageRules, waitingPeriods, spAdjustment,
-- notifyEmails, paymentLinkDays, memberNumberPrefix.
CREATE TABLE IF NOT EXISTS `sub_settings` (
  `org_id` int NOT NULL,
  `setting` varchar(60) NOT NULL,
  `value` json NOT NULL,
  `updated_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`org_id`, `setting`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Confidential underwriting matrix (rates, levels, exclusions). Never committed: imported from
-- config/subscription/matrix.local.json (git-ignored) or edited in the back-office. One active version per org.
CREATE TABLE IF NOT EXISTS `sub_matrix` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `version` varchar(60) NOT NULL,
  `data` json NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `source` varchar(255) DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_matrix_org` (`org_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Applications ────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `sub_applications` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `number` varchar(20) DEFAULT NULL COMMENT 'DEM-YYYY-NNNNN',
  `adherent_id` int NOT NULL COMMENT 'the applicant (principal)',
  `status` varchar(20) NOT NULL DEFAULT 'draft' COMMENT 'draft, submitted, info_requested, approved, active, rejected, cancelled',
  `formula_id` int DEFAULT NULL,
  `coverage_rate` int DEFAULT NULL,
  `territoriality` varchar(20) DEFAULT NULL,
  `data` json NOT NULL COMMENT '{members:[…], general:[…]} as sent by the app',
  `estimate` json DEFAULT NULL COMMENT 'public Estimate (DESIGN §5.6)',
  `assessment` json DEFAULT NULL COMMENT 'staff view of the engine (levels, rates, flags, checks)',
  `decision` json DEFAULT NULL COMMENT 'staff decision overrides',
  `ai_review` json DEFAULT NULL,
  `message` json DEFAULT NULL COMMENT '{level, text}: info request, rejection reason or approval note',
  `questionnaire_version` varchar(30) DEFAULT NULL,
  `declaration_version` varchar(30) DEFAULT NULL,
  `declaration_accepted_at` datetime DEFAULT NULL,
  `matrix_version` varchar(60) DEFAULT NULL,
  `total_premium` int DEFAULT NULL,
  `policy_id` int DEFAULT NULL,
  `refund_amount` int DEFAULT NULL COMMENT 'XOF owed back to the applicant (manual refund)',
  `refund_due_at` datetime DEFAULT NULL,
  `refunded_at` datetime DEFAULT NULL,
  `refunded_by` int DEFAULT NULL,
  `refund_reference` varchar(60) DEFAULT NULL,
  `decided_by` int DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_applications_number` (`number`),
  KEY `idx_sub_applications_org_status` (`org_id`, `status`),
  KEY `idx_sub_applications_adherent` (`adherent_id`),
  KEY `idx_sub_applications_policy` (`policy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_application_documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `application_id` int NOT NULL,
  `adherent_id` int NOT NULL,
  `member_ref` varchar(20) NOT NULL,
  `kind` varchar(30) NOT NULL COMMENT 'photo, identity, birth_certificate, vaccination',
  `file_name` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `size` int NOT NULL,
  `path` varchar(500) NOT NULL COMMENT 'AES-256-GCM encrypted file, relative to storage/',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_documents_application` (`application_id`),
  KEY `idx_sub_documents_org` (`org_id`),
  KEY `idx_sub_documents_adherent` (`adherent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_application_events` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `application_id` int NOT NULL,
  `actor` varchar(20) NOT NULL COMMENT 'applicant, staff, system',
  `event` varchar(40) NOT NULL,
  `note` text,
  `user_id` int DEFAULT NULL COMMENT 'users.id when actor = staff',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_events_application` (`application_id`),
  KEY `idx_sub_events_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- E-mail payment links (public page /assurplus/paiement/{token}); only the SHA-256 of the token is stored.
CREATE TABLE IF NOT EXISTS `sub_payment_links` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `application_id` int NOT NULL,
  `policy_id` int NOT NULL,
  `token_hash` char(64) NOT NULL,
  `sent_to` varchar(255) DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_payment_links_token` (`token_hash`),
  KEY `idx_sub_payment_links_policy` (`policy_id`),
  KEY `idx_sub_payment_links_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_invoices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `number` varchar(20) DEFAULT NULL COMMENT 'FAC-YYYY-NNNNN',
  `policy_id` int NOT NULL,
  `application_id` int NOT NULL,
  `adherent_id` int NOT NULL,
  `payment_id` int DEFAULT NULL COMMENT 'mobile_payments.id (online or manual payment)',
  `amount` int NOT NULL,
  `paid_at` date NOT NULL,
  `payment_method` varchar(20) DEFAULT NULL,
  `payment_reference` varchar(60) DEFAULT NULL,
  `pdf_path` varchar(500) DEFAULT NULL COMMENT 'encrypted invoice PDF, relative to storage/',
  `contract_pdf_path` varchar(500) DEFAULT NULL COMMENT 'encrypted contract PDF issued at activation, relative to storage/',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_invoices_number` (`number`),
  KEY `idx_sub_invoices_policy` (`policy_id`),
  KEY `idx_sub_invoices_org` (`org_id`),
  KEY `idx_sub_invoices_adherent` (`adherent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- In-app notifications for online members (GET /api/mobile/v1/notifications).
CREATE TABLE IF NOT EXISTS `sub_notifications` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `adherent_id` int NOT NULL,
  `category` varchar(30) NOT NULL,
  `title` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `target_kind` varchar(30) DEFAULT NULL,
  `target_id` varchar(40) DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_notifications_adherent` (`adherent_id`, `read_at`),
  KEY `idx_sub_notifications_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every e-mail attempted (transport log or mail), with its outcome.
CREATE TABLE IF NOT EXISTS `sub_mail_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `application_id` int DEFAULT NULL,
  `adherent_id` int DEFAULT NULL,
  `event` varchar(50) NOT NULL,
  `recipient` varchar(255) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `status` varchar(20) NOT NULL COMMENT 'sent, logged, failed, skipped',
  `transport` varchar(10) DEFAULT NULL,
  `error` text,
  `file` varchar(255) DEFAULT NULL COMMENT '.eml written by the log transport (storage/mail/)',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_mail_log_org` (`org_id`, `status`),
  KEY `idx_sub_mail_log_application` (`application_id`),
  KEY `idx_sub_mail_log_adherent` (`adherent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Annual S/P adjustment decisions (back-office "Ajustement annuel").
CREATE TABLE IF NOT EXISTS `sub_adjustments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `org_id` int NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `premiums` bigint NOT NULL DEFAULT 0,
  `claims` bigint NOT NULL DEFAULT 0,
  `ratio` decimal(8,2) DEFAULT NULL COMMENT 'claims / premiums × 100',
  `bracket` varchar(80) DEFAULT NULL,
  `proposed_rate` int DEFAULT NULL COMMENT 'percent, NULL = révision tarifaire',
  `decided_rate` int DEFAULT NULL,
  `decision` varchar(30) NOT NULL,
  `note` text,
  `details` json DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_adjustments_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Members ─────────────────────────────────────────────

-- E-mail / address of members (no ALTER on adherents). Online applicants: e-mail = login (lower case).
CREATE TABLE IF NOT EXISTS `adherent_contacts` (
  `adherent_id` int NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `cgu_version` varchar(30) DEFAULT NULL,
  `cgu_accepted_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`adherent_id`),
  KEY `idx_adherent_contacts_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dependant → principal (online contracts: created at activation).
CREATE TABLE IF NOT EXISTS `adherent_links` (
  `dependent_id` int NOT NULL,
  `principal_id` int NOT NULL,
  `relation` varchar(20) NOT NULL COMMENT 'spouse | child',
  `policy_id` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dependent_id`),
  KEY `idx_adherent_links_principal` (`principal_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
