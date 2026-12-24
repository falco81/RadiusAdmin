-- RadiusAdmin 1.0.0: own tables (prefix rd_) next to the FreeRADIUS schema.
-- Everything is additive; no existing column or row is removed.
CREATE TABLE IF NOT EXISTS rd_settings (
  name VARCHAR(64) NOT NULL PRIMARY KEY,
  value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rd_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at DATETIME NOT NULL,
  actor VARCHAR(64) NOT NULL,
  action VARCHAR(64) NOT NULL,
  target VARCHAR(190) NOT NULL DEFAULT '',
  detail VARCHAR(500) NOT NULL DEFAULT '',
  KEY at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rd_operators (
  operator_id INT NOT NULL PRIMARY KEY,
  role VARCHAR(16) NOT NULL DEFAULT 'viewer',
  lang VARCHAR(5) DEFAULT NULL,
  theme VARCHAR(8) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rd_login_failures (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at DATETIME NOT NULL,
  ip VARCHAR(45) NOT NULL,
  username VARCHAR(64) NOT NULL,
  KEY at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rd_signins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at DATETIME NOT NULL,
  username VARCHAR(128) NOT NULL DEFAULT '',
  mac VARCHAR(64) NOT NULL DEFAULT '',
  nas_ip VARCHAR(45) NOT NULL DEFAULT '',
  called VARCHAR(128) NOT NULL DEFAULT '',
  reply VARCHAR(32) NOT NULL DEFAULT '',
  eap_type VARCHAR(32) NOT NULL DEFAULT '',
  auth_type VARCHAR(32) NOT NULL DEFAULT '',
  reason VARCHAR(255) NOT NULL DEFAULT '',
  cert_cn VARCHAR(128) NOT NULL DEFAULT '',
  cert_expires VARCHAR(20) NOT NULL DEFAULT '',
  connect_info VARCHAR(128) NOT NULL DEFAULT '',
  KEY at (at),
  KEY user_at (username, at),
  KEY mac_at (mac, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS rd_mac_start ON radacct (callingstationid, acctstarttime);

-- Columns that older schemas (daloRADIUS 1.x and before) do not have.
ALTER TABLE nas ADD COLUMN IF NOT EXISTS require_ma VARCHAR(4) DEFAULT 'auto';
ALTER TABLE operators MODIFY COLUMN password VARCHAR(255) NULL;
ALTER TABLE operators ADD COLUMN IF NOT EXISTS auth_source VARCHAR(16) NOT NULL DEFAULT 'local';
ALTER TABLE operators ADD COLUMN IF NOT EXISTS totp_enabled TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE operators ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(64) DEFAULT NULL;
ALTER TABLE operators ADD COLUMN IF NOT EXISTS totp_last_counter BIGINT DEFAULT NULL;

-- Keep the sign-in history that already exists.
INSERT INTO rd_signins (at, username, reply)
  SELECT authdate, username, reply FROM radpostauth
  WHERE NOT EXISTS (SELECT 1 FROM rd_signins LIMIT 1) ORDER BY id;

-- The built-in administrator keeps full access; everybody else starts read-only.
INSERT IGNORE INTO rd_operators (operator_id, role)
  SELECT id, IF(username = 'administrator' OR (SELECT COUNT(*) FROM operators WHERE username = 'administrator') = 0, 'admin', 'viewer') FROM operators;
