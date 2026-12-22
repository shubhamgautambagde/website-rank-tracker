-- Website Rank Tracker — MySQL 8 / InnoDB / utf8mb4 production schema.
-- position NULL means "not found in the tracked results" — never stored as 0.
-- checked_on / scheduled_for are plain dates (the market-local check date the
-- user/provider reports); created_at/updated_at are UTC datetimes.
-- No SERP provider is connected by this schema alone: rank_records.source is
-- manual | csv_import | sample (a future provider adapter would add its name).
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','user') NOT NULL DEFAULT 'user',
  is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS projects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL, domain VARCHAR(190) NOT NULL,
  default_location VARCHAR(160) DEFAULT '', default_language VARCHAR(12) NOT NULL DEFAULT 'en',
  default_country CHAR(2) NOT NULL DEFAULT 'IN', timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
  check_frequency ENUM('manual','daily','weekly') NOT NULL DEFAULT 'weekly',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  INDEX idx_projects_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS tracked_keywords (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id BIGINT UNSIGNED NOT NULL,
  keyword VARCHAR(255) NOT NULL,
  device ENUM('desktop','mobile','tablet') NOT NULL DEFAULT 'desktop',
  location VARCHAR(160) NOT NULL DEFAULT '', country_code CHAR(2) NOT NULL DEFAULT 'IN',
  language_code VARCHAR(12) NOT NULL DEFAULT 'en',
  search_engine VARCHAR(30) NOT NULL DEFAULT 'google',
  target_url VARCHAR(500) DEFAULT '', tags VARCHAR(255) DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL,
  UNIQUE KEY uq_keyword_variant (project_id, keyword, device, location, language_code, search_engine),
  INDEX idx_kw_project (project_id),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS rank_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, keyword_id BIGINT UNSIGNED NOT NULL,
  checked_on DATE NOT NULL, position INT NULL,
  url_found VARCHAR(500) DEFAULT '',
  source ENUM('manual','csv_import','sample') NOT NULL DEFAULT 'manual',
  notes VARCHAR(500) DEFAULT '', created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_rank_day (keyword_id, checked_on),
  INDEX idx_rank_kw_date (keyword_id, checked_on),
  CONSTRAINT chk_position CHECK (position IS NULL OR (position >= 1 AND position <= 100)),
  FOREIGN KEY (keyword_id) REFERENCES tracked_keywords(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS competitors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL, domain VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL,
  UNIQUE KEY uq_competitor (project_id, domain),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS competitor_ranks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competitor_id BIGINT UNSIGNED NOT NULL,
  keyword_id BIGINT UNSIGNED NOT NULL, checked_on DATE NOT NULL, position INT NULL,
  url_found VARCHAR(500) DEFAULT '',
  source ENUM('manual','csv_import','sample') NOT NULL DEFAULT 'manual',
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_comp_rank_day (competitor_id, keyword_id, checked_on),
  CONSTRAINT chk_comp_position CHECK (position IS NULL OR (position >= 1 AND position <= 100)),
  FOREIGN KEY (competitor_id) REFERENCES competitors(id) ON DELETE CASCADE,
  FOREIGN KEY (keyword_id) REFERENCES tracked_keywords(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS alert_rules (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NULL, threshold INT NOT NULL DEFAULT 5,
  direction ENUM('both','gain','drop') NOT NULL DEFAULT 'both',
  is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL,
  UNIQUE KEY uq_alert_rule (user_id, project_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS check_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, keyword_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL, scheduled_for DATE NOT NULL,
  frequency ENUM('manual','daily','weekly') NOT NULL DEFAULT 'weekly',
  status ENUM('queued','blocked_not_connected','done','cancelled') NOT NULL DEFAULT 'queued',
  detail VARCHAR(500) DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_queue_day (keyword_id, scheduled_for),
  INDEX idx_queue_status (status, scheduled_for),
  FOREIGN KEY (keyword_id) REFERENCES tracked_keywords(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor VARCHAR(190) DEFAULT '',
  action VARCHAR(80) NOT NULL, detail VARCHAR(500) DEFAULT '', created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS rate_limits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bucket VARCHAR(40) NOT NULL,
  ip_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
  INDEX idx_rate (bucket, ip_hash, created_at)) ENGINE=InnoDB;
