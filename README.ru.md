# Lunvex Mail

[English](README.md) | **Русский**

Самодостаточный, управляемый владельцем (**self-hosted, receive-only**) многодоменный и многопользовательский менеджер постоянных и одноразовых почтовых адресов на собственных доменах. Написан на **PHP 8.3/8.5**, **MariaDB 10.11+/11.x**, **Nginx**, **Postfix**, чистых ES-модулях без сборочного конвейера на сервере и опционального браузерного расширения **Lunvex Mail Companion**.

> **Статус проекта:** **Maintenance & Real-world Usage** (`v1.4.1`). Основные этапы развития (`v1.0.0`–`v1.4.1`) завершены; дальнейшие изменения ограничиваются поддержкой, исправлением ошибок и безопасностью.

---

## Ключевые преимущества

- **Приватные алиасы без риска исходящего спама:** Создавайте временные адреса (`10m`, `1h`, `24h`, `7d`) и постоянные адреса (`never`, `expires_at IS NULL`) на одном или нескольких собственных доменах. Исходящая отправка и SMTP relay намеренно заблокированы на уровнях UI, API, PHP-FPM и Postfix.
- **Прямой конвейер Postfix -> PHP -> MariaDB:** Входящая почта проходит напрямую через `Postfix :25 -> pipe -> bin/ingest.php -> MariaDB + приватное хранилище` через SQL-представления с минимальными привилегиями (`v_active_postfix_domains`, `v_active_postfix_recipients`, `v_ingest_account_state`).
- **Надёжная изоляция HTML и трекеров:** Серверный разбор MIME (`zbateson/mail-mime-parser`) и санитизация по белому списку (`symfony/html-sanitizer`) отображают письма внутри изолированного `<iframe sandbox="" referrerpolicy="no-referrer">` со строгой CSP, подавлением трекинг-пикселей `1×1`, проверкой ссылок, режимом чтения и отдельным пунктом `Original HTML` в меню `View`.
- **Мгновенные OTP-коды и коллекции адресов:** Извлечение кодов подтверждения на русском и английском языках без преждевременной пометки письма прочитанным, коллекции адресов с Drag & Drop + Undo и опциональная интеграция с Rspamd / карантин (`Spam`).
- **Изоляция пользователей и доменов:** Владелец (`owner`) создаёт изолированных пользователей (`role = 'user'`) с явными ACL по доменам, личными и глобальными квотами хранилища, диагностикой DNS (`MX` / `A` / `AAAA` / SPF / DMARC) и полноразмерной консолью **Administration** (`#admin/*`).
- **Проверенные шифрованные бэкапы:** Локальные архивы `.tar.gz` (формат `v5`) с контролем SHA-256, 4-категорийной политикой хранения (GFS + ручные бэкапы + dry-run ротации) и изолированной отправкой в облако через `rclone crypt` (например, зашифрованный Google Drive).
- **REST API v1 и расширение для браузера:** Поддержка PKCE-сопряжения для **Lunvex Mail Companion** (`Firefox 140+` и `Chromium 116+`) и Personal API Tokens (`lvx_pat_*`). Расширение собирается строго под **ваш** домен (`LUNVEX_ORIGIN`, `LUNVEX_EXTENSION_ID`).
- **Интерфейс Carbon Industrial и безопасный PWA:** Тёмная тема по умолчанию (`#0C0D0E` / `#17191B` / `#C4E86B` Acid Lime), светлая и системная темы, независимый масштаб интерфейса (`90%–150%`), полный перевод **English / Русский** и статический Service Worker (`sw.js`) без кэширования API и писем.

---

## Скриншоты (тёмная тема, синтетические данные)

| Десктопный ящик и ридер (EN) | Десктопный ящик (RU) | Мобильный просмотр письма |
| --- | --- | --- |
| ![Desktop Dark EN](docs/screenshots/desktop-dark-en.png) | ![Desktop Dark RU](docs/screenshots/desktop-dark-ru.png) | ![Mobile Dark Reader](docs/screenshots/mobile-dark-reader.png) |

| Панель Administration | Настройки -> Browser Integration | Popup браузерного расширения |
| --- | --- | --- |
| ![Admin Overview Dark](docs/screenshots/admin-overview-dark.png) | ![Settings Browser Integration Dark](docs/screenshots/settings-integration-dark.png) | ![Companion Popup Dark](docs/screenshots/companion-popup-dark.png) |

---

## Системные требования

- **Linux-сервер** (протестировано на Ubuntu 24.04 LTS)
- **PHP 8.3+** (проверено на **PHP 8.3** и **PHP 8.5**) с расширениями `pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`
- **MariaDB 10.11+** или **11.x** (проверено на **10.11.20** и **11.8.10**)
- **Nginx + PHP-FPM** и **Postfix** (`postfix-mysql`)
- **Composer 2** (только на этапе установки и обновления; на сервере Node.js и сборщики не требуются)
- *Опционально:* **Node.js 20+** (только для самостоятельной сборки расширения из `extension/`), **rclone** (шифрованные облачные бэкапы), **Rspamd** (локальный антиспам)

---

## Быстрый старт

### 1. Локальное тестирование (Docker Compose)

Развернуть полный стенд (`Nginx + PHP-FPM + Postfix :12525 + MariaDB`) на синтетических доменах `.example.test`:

```bash
composer install
docker compose -f docker/compose.test.yml up -d --build
```

После запуска откройте `http://127.0.0.1:18080` в браузере (учётные данные тестового владельца заданы в [docker/compose.test.yml](docker/compose.test.yml)).

### 2. Установка на свой VPS

Подробное руководство по настройке MariaDB-пользователей с минимальными правами, шаблонов Nginx / PHP-FPM / Postfix, systemd-таймеров, TLS (Certbot), `bin/migrate.php`, `bin/owner.php` и `bin/preflight.php` приведено в **[docs/deployment.md](docs/deployment.md)** и **[DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md)**.

---

## Браузерное расширение (`extension/`)

Публичный релиз содержит исходный код [extension/](extension/) **без** заранее собранных `.xpi`/`.zip` пакетов и без зашитых сторонних доменов. Пока пакеты не собраны под ваш сервер, раздел **Settings -> Browser integration** показывает нейтральный статус `Не собрано на этом сервере` (`Not built on this server`) без неработающих ссылок.

Чтобы собрать **Lunvex Mail Companion** для **вашего** HTTPS-экземпляра:

```bash
cd extension
npm ci
npm test

# Сборка дистрибутивных пакетов под ваш домен и ID расширения Firefox
LUNVEX_ORIGIN=https://mail.yourdomain.example \
LUNVEX_EXTENSION_ID=companion@mail.yourdomain.example \
node scripts/build.mjs
```

- Команда `node scripts/build.mjs --dev-only` собирает только локальные dev-пакеты и не затрагивает каталог `public/downloads/extensions/`.
- Подробности о подписи в Mozilla AMO Unlisted (`sign-firefox.ps1`), самообновляющемся `updates.json`, сборке под Chrome Web Store Unlisted и политике приватности описаны в [extension/README.md](extension/README.md), [docs/extension-signing.md](docs/extension-signing.md), [extension/CHROMEWEBSTORE.md](extension/CHROMEWEBSTORE.md) и [extension/PRIVACY.md](extension/PRIVACY.md).

---

## Ограничения и границы безопасности

- **Только приём почты:** Исходящая отправка, пересылка, ответы и публичная регистрация отсутствуют принципиально.
- **Уведомления:** Обновления в реальном времени, звуковые сигналы и Desktop Notifications работают при открытой вкладке веб-приложения или через фоновый опрос Companion; фоновый Web Push при закрытом браузере отложен в [ROADMAP.md](ROADMAP.md).
- **Изоляция офлайн-кэша:** Service Worker (`public/sw.js`) кэширует исключительно статические файлы оболочки интерфейса (`/assets/*`, иконки, манифест); запросы `/api/*`, тексты писем, OTP-коды, `.eml` и вложения никогда не попадают в Cache Storage, `localStorage` или `IndexedDB`.

---

## Документация

| Раздел | Документы |
| --- | --- |
| Архитектура и дизайн | [Architecture](docs/architecture.md) · [Design System](docs/design-system.md) · [Database Schema & Roles](docs/database.md) |
| API и расширение | [Web HTTP API](docs/api.md) · [OpenAPI v1](docs/openapi-v1.yaml) · [Browser Integration Spec](docs/v140-browser-integration-architecture.md) · [Extension Guide](extension/README.md) · [Extension Signing](docs/extension-signing.md) · [Extension Privacy](extension/PRIVACY.md) |
| Развёртывание и эксплуатация | [Deployment Guide](docs/deployment.md) · [Operations](docs/operations.md) · [Deploy Handoff](DEPLOY_HANDOFF.md) · [Upgrade Guide](UPDATE_HANDOFF.md) |
| Резервные копии и миграция | [Encrypted rclone Backups](docs/backups-rclone.md) · [Migration Format](docs/migration-format.md) · [Cutover & Rollback](docs/migration-cutover.md) |
| Приёмка и правила проекта | [Acceptance Report](docs/acceptance.md) · [Release Checklist](docs/release-checklist.md) · [Changelog](CHANGELOG.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md) · [Security Policy](SECURITY.md) · [Dependencies](docs/dependencies.md) · [Third-Party Notices](THIRD_PARTY_NOTICES.md) |

---

## Лицензия

Оригинальный исходный код распространяется по **[лицензии MIT](LICENSE)** (`Copyright (c) 2026 Taminum`). Сторонние зависимости и атрибуция статических иконок перечислены в [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) и [docs/dependencies.md](docs/dependencies.md).
