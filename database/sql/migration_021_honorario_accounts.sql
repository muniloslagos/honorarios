CREATE TABLE IF NOT EXISTS honorario_accounts (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  recovery_email VARCHAR(180) NOT NULL,
  password_hash VARCHAR(255) NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
  expires_at DATETIME NULL,
  requested_at DATETIME NULL,
  CONSTRAINT fk_honorario_accounts_user FOREIGN KEY (user_id) REFERENCES system_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
