-- Индексы для афиши и поиска. Не удаляет данные; повторный запуск безопасен (MariaDB 10.5+/MySQL 8).
SET NAMES utf8mb4;
USE sbor;
CREATE INDEX IF NOT EXISTS idx_events_pub_start ON events (is_published, starts_at);
CREATE INDEX IF NOT EXISTS idx_events_category ON events (category, starts_at);
CREATE INDEX IF NOT EXISTS idx_reg_user_created ON registrations (user_id, created_at);
