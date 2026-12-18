-- MySQL 8.4. Run once: php bin/migrate.php  (swap for Phinx when migrations start to accumulate).
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  username CHAR(6) NULL UNIQUE,              -- app users: 6 digits
  email VARCHAR(255) NULL UNIQUE,            -- staff only
  password VARCHAR(255) NOT NULL,            -- argon2id hash of the 4-digit PIN (or staff password)
  role ENUM('admin','researcher','user') NOT NULL DEFAULT 'user',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  failed_logins TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Only the SHA-256 of the secret part is stored, so a DB leak does not leak usable tokens.
CREATE TABLE IF NOT EXISTS api_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Translatable columns are JSON objects keyed by locale: {"en": "...", "si": "..."}
CREATE TABLE IF NOT EXISTS topics (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(255) NOT NULL UNIQUE,
  title JSON NOT NULL,
  body JSON NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS faqs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  question JSON NOT NULL,
  answer JSON NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS app_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(255) NOT NULL UNIQUE,
  `group` VARCHAR(255) NOT NULL,
  title JSON NULL,
  text JSON NOT NULL,
  short_text JSON NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (`group`)
) ENGINE=InnoDB;

-- Healthy Eating: the "number of servings" table and the three sample plans for each dietary pattern and energy level.
-- pattern: nonveg | nomilk | vegan. Bodies are Markdown (same subset as topics); the app caches them as JSON.
CREATE TABLE IF NOT EXISTS diet_servings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pattern VARCHAR(16) NOT NULL,
  energy_kcal SMALLINT UNSIGNED NOT NULL,
  body JSON NOT NULL,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_servings (pattern, energy_kcal)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS diet_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pattern VARCHAR(16) NOT NULL,
  energy_kcal SMALLINT UNSIGNED NOT NULL,
  variant TINYINT UNSIGNED NOT NULL,
  title JSON NOT NULL,
  body JSON NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_plans (pattern, energy_kcal, variant)
) ENGINE=InnoDB;

-- Healthy Eating: the "Healthy menus" (recipes). `key` is a slug; the app shows the picture bundled under the same name
-- (res/drawable menu_<key with _>), so a menu added here without a picture is shown as text only.
CREATE TABLE IF NOT EXISTS menus (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(255) NOT NULL UNIQUE,
  title JSON NOT NULL,
  body JSON NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Ranges are stored per unit as printed in the guideline; never convert one to the other.
CREATE TABLE IF NOT EXISTS sugar_targets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(255) NOT NULL UNIQUE,
  label JSON NOT NULL,
  min_mgdl SMALLINT UNSIGNED NOT NULL,
  max_mgdl SMALLINT UNSIGNED NOT NULL,
  min_mmol DECIMAL(4,1) NOT NULL,
  max_mmol DECIMAL(4,1) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- User-owned data synced from the app. Sensitive numbers are encrypted (Hip\Crypto\Cipher), hence TEXT.
-- Sync never hard-deletes: deleted_at is a tombstone. client_updated_at decides conflicts (newest wins);
-- server_updated_at is the pull cursor. All datetimes are UTC.
CREATE TABLE IF NOT EXISTS profiles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL UNIQUE,
  height_cm TEXT NULL,
  pre_pregnancy_weight_kg TEXT NULL,
  client_updated_at DATETIME(3) NOT NULL,
  server_updated_at DATETIME(6) NOT NULL,
  INDEX (server_updated_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Extra self-reported profile details (date of birth, gestational week, HIP management methods) as one encrypted
-- JSON document. A separate table so an existing database only needs `php bin/migrate.php` (no ALTER TABLE).
-- It follows the profile's conflict rule: it is only written when the profile push wins.
CREATE TABLE IF NOT EXISTS profile_details (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  data TEXT NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS weight_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NOT NULL,
  weight_kg TEXT NOT NULL,
  recorded_at DATETIME NOT NULL,
  utc_offset_minutes SMALLINT NULL,
  client_updated_at DATETIME(3) NOT NULL,
  server_updated_at DATETIME(6) NOT NULL,
  deleted_at DATETIME NULL,
  INDEX (user_id, server_updated_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_days (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  data TEXT NOT NULL,
  client_updated_at DATETIME(3) NOT NULL,
  server_updated_at DATETIME(6) NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY (user_id, day),
  INDEX (user_id, server_updated_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sugar_readings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NOT NULL,
  slot VARCHAR(32) NOT NULL,
  value TEXT NOT NULL,                 -- as entered, in `unit`
  unit VARCHAR(8) NOT NULL,            -- mg/dL or mmol/L
  recorded_at DATETIME NOT NULL,
  utc_offset_minutes SMALLINT NULL,
  client_updated_at DATETIME(3) NOT NULL,
  server_updated_at DATETIME(6) NOT NULL,
  deleted_at DATETIME NULL,
  INDEX (user_id, server_updated_at),
  INDEX (user_id, recorded_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Admin-panel sessions. Only the SHA-256 of the cookie value is stored.
CREATE TABLE IF NOT EXISTS sessions (
  id CHAR(64) PRIMARY KEY,
  data MEDIUMTEXT NOT NULL,
  created_at DATETIME NOT NULL,
  last_active DATETIME NOT NULL,
  INDEX (last_active)
) ENGINE=InnoDB;

-- Admin-panel activity: exports, views of participant data, content and user changes. No health values or names.
CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  INDEX (created_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;
