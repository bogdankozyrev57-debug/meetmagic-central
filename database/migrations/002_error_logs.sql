-- Журнал ошибок клиента для PHP API. Не удаляет существующие данные.
SET NAMES utf8mb4;
USE sbor;

CREATE TABLE IF NOT EXISTS error_logs (
  id CHAR(36) PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id CHAR(36) NULL,
  source VARCHAR(64) NOT NULL DEFAULT 'client',
  message TEXT NOT NULL,
  stack TEXT NULL,
  url TEXT NULL,
  user_agent VARCHAR(500) NULL,
  KEY idx_error_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Журнал ошибок клиента';
