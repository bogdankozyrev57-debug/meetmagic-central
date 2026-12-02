# PHP REST-сервис «Сбор» — MySQL / XAMPP

## База и запуск

1. В XAMPP включите Apache и MySQL.
2. **Новая база:** импортируйте `database/sbor_mysql.sql` через phpMyAdmin. Полный файл пересоздаёт таблицы и содержит демонстрационные мероприятия.
3. **Существующая база:** выберите `sbor` и импортируйте только `database/migrations/001_accounts.sql`. Профили, роли, события, билеты и отзывы сохранятся; повторный импорт безопасен.
4. Скопируйте `api-php/.env.example` в `api-php/.env`. Проверьте DB_DSN, DB_USER, DB_PASSWORD и точный FRONTEND_ORIGIN (схема + адрес + порт, без завершающего `/`).
5. Запустите из корня: `php -S localhost:8000 -t api-php/public api-php/public/index.php`.
6. Откройте `http://localhost:8000/api/health`. Для Apache включите mod_rewrite: маршрутизацию обеспечивает `public/.htaccess`.

Нужен PHP 8.1+ с pdo_mysql и mbstring, MySQL 5.7+ / MariaDB 10.3+.

### Аккаунты

`accounts.id` связан с `profiles.id`, email уникален без учёта регистра, пароль — только `password_hash(PASSWORD_DEFAULT)`, проверка — `password_verify`. Открытые пароли и тестовые аккаунты в SQL не включены. Старые облачные профили сами по себе не становятся PHP-аккаунтами: хеши паролей из облака не переносятся. Создайте новый локальный аккаунт через PHP API. Минимум 8 символов и максимум 72 байта (ограничение bcrypt); пробелы пароля не обрезаются.

Роль администратора при регистрации выдаётся только адресам из серверной настройки ADMIN_EMAILS; остальные получают user. Любой вошедший пользователь может создать своё событие и стать organizer. Роли на каждом защищённом запросе перечитываются из user_roles — отзыв роли действует и для ранее открытых сессий.

### Запросы с сессией

Сначала `GET /csrf` с cookies (`credentials: "include"`), затем JSON-запрос с `X-CSRF-Token`. Сессия HttpOnly + SameSite=Lax; по HTTPS также Secure. После регистрации, входа или выхода заново получите `/csrf`: идентификатор сессии и токен меняются. Для локальной разработки используйте один hostname (например, localhost для сайта и API), а не смесь localhost и 127.0.0.1.

| Метод | Путь | Доступ |
| --- | --- | --- |
| GET | `/api/health`, `/csrf` | публично |
| POST | `/api/auth/register`, `/api/auth/login` | CSRF |
| POST | `/api/auth/logout` | CSRF |
| GET | `/api/auth/me` | вход |
| GET | `/api/events?q=&category=&sort=&dir=&page=&limit=` | публично |
| GET | `/api/events/{id}`, `/api/events/{id}/reviews` | публично |
| POST | `/api/events` | вход + CSRF |
| PUT / DELETE | `/api/events/{id}` | владелец-организатор или admin + CSRF |
| POST | `/api/events/{id}/register`, `/api/events/{id}/reviews` | вход + CSRF; отзыв только участника |
| GET | `/api/events/{id}/stats` | владелец-организатор или admin |
| POST | `/api/checkin` | организатор своего события или admin + CSRF |
| GET | `/api/report/attendance.csv`, `/api/admin/users` | admin |
| PATCH | `/api/admin/users/{id}/role` | admin + CSRF |
| POST | `/api/admin/sync` | admin + CSRF; 410 (старый импорт отключён) |

## Защита

| Проверка | Реализация |
| --- | --- |
| SQLi | Только PDO prepare + bindValue + execute, эмуляция выключена. Данные — параметры; в SQL подставляются только фиксированные поля и направления из whitelist. LIMIT/OFFSET привязаны как целые числа. |
| XSS | JSON + nosniff + X-Frame-Options: DENY, no-store; CORS только при точном Origin. React не вставляет пользовательский HTML. CSV экранирует формулы, включая ведущие пробелы и управляющие символы. |
| CSRF | HttpOnly + SameSite=Lax; проверка X-CSRF-Token до чтения тела на POST/PUT/PATCH/DELETE; новый токен после смены сессии. |
| Валидация | Проверки типов, длин, UUID, почты, категории, роли, целой вместимости, координат, цены, boolean и календарной даты; 400/422. |
| Права | 401 без входа, 403 для запрещённой роли/чужой записи, 404 если сущность отсутствует; роль не берётся из данных клиента. |
| БД | Ошибки и trace только в error_log; клиенту общий ответ 500 без SQL и параметров подключения. Уникальность email и связь accounts → profiles обеспечены БД. |

**Старый импорт облачного SQL отключён**, включая sync.php и SYNC_AUTO: он исполнял полученный SQL вне PDO и пересоздавал профили, что несовместимо с локальными аккаунтами. Удалите старое задание SborSync из планировщика. Менять данные через PHP API можно как обычно: они сразу видны в phpMyAdmin.

**Граница этой доработки:** React-страницы пока подключены к Lovable Cloud, а не к PHP; создание таблицы не переключает сайт автоматически. Дизайн и маршруты не менялись.

## Проверки

`python3 api-php/tests/test_security.py` — интеграционные проверки в отдельной временной MariaDB, не в вашей базе. Нужны python3 и доступные в PATH php, mariadbd, mariadb-install-db, mariadb. Тесты самостоятельно запускают и останавливают временные серверы, импортируют SQL, проверяют регистрацию/вход, хеши, CSRF, роли, сортировку, валидацию и безопасные ошибки.
