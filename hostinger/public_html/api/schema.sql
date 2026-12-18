-- Mohammadia app: MySQL / MariaDB tables. setup.php creates these for you;
-- this file is here if you prefer phpMyAdmin (hPanel -> Databases -> phpMyAdmin -> SQL).

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  account VARCHAR(20) NOT NULL UNIQUE,          -- shop | employee | bank
  email VARCHAR(191) NOT NULL UNIQUE,           -- internal name the apps use for the login
  password_hash VARCHAR(255) NOT NULL DEFAULT '',
  pw_changed_ms BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_sessions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL UNIQUE,
  user_id INT UNSIGNED NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  last_seen INT UNSIGNED NOT NULL,
  expires_at INT UNSIGNED NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  agent VARCHAR(255) NOT NULL DEFAULT '',
  KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_failures (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  at INT UNSIGNED NOT NULL,
  KEY (ip, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- All app data: one row per document (stock state, each sale, each hisab day, ...)
CREATE TABLE IF NOT EXISTS docs (
  col VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,   -- e.g. mohammadia_library/main_db/sales
  id  VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,   -- e.g. the invoice number
  rev BIGINT UNSIGNED NOT NULL,                                          -- revision of the last change
  deleted TINYINT(1) NOT NULL DEFAULT 0,
  data LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,          -- the document as JSON
  updated_ms BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (col, id),
  KEY col_rev (col, rev)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS counters (
  k VARCHAR(20) NOT NULL PRIMARY KEY,
  v BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;
INSERT IGNORE INTO counters (k, v) VALUES ('rev', 0);
