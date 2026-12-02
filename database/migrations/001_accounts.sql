-- Безопасное дополнение существующей базы: не удаляет профили и мероприятия.
-- phpMyAdmin -> выбрать базу sbor -> Импорт -> этот файл.
SET NAMES utf8mb4;
USE sbor;

CREATE TABLE IF NOT EXISTS accounts (
  id CHAR(36) PRIMARY KEY,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_accounts_email (email),
  CONSTRAINT fk_accounts_profile FOREIGN KEY (id) REFERENCES profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Аккаунты PHP: почта и хеш пароля';