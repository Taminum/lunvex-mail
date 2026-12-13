# Lunvex Mail

[English](README.md) | **Русский**

> **Self-hosted менеджер почтовых адресов на собственных доменах.** Временные и постоянные ящики, мгновенные OTP-коды и интеграция с браузером.

Lunvex Mail — это управляемый владельцем почтовый портал (**только приём почты**) для создания одноразовых и постоянных алиасов на ваших доменах. Входящие письма принимаются через Postfix, открываются изолированно без внешних трекеров и работают с раздельными учётными записями, шифрованными бэкапами и опциональным расширением **Lunvex Mail Companion**.

> **Статус:** **Maintenance & Real-world Usage** (`v1.4.2`). Активная разработка функциональности завершена; в `v1.4.2` добавлены однокомандный установщик (`install.sh`), готовые GHCR-образы и локальный режим `--demo`.

![Lunvex Mail — десктопный ящик и ридер](docs/screenshots/desktop-dark-ru.png)

---

## Быстрый старт

### Вариант A — Быстрое локальное знакомство (`--demo`, Linux и Windows WSL2 `amd64`)

Запустите Lunvex Mail за минуту на `http://127.0.0.1:8080` без домена, DNS, внешнего SMTP-порта `25` и TLS (с готовыми тестовыми OTP-письмами):

```bash
curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh | bash -s -- --demo
```

После запуска установщик выведет адрес `http://127.0.0.1:8080` и сгенерированный пароль администратора. Управление и удаление:

```bash
lunvex-mail status
lunvex-mail uninstall --purge
```

### Вариант B — Развёртывание на VPS (`Ubuntu 24.04 / 26.04 LTS`, `amd64`)

Установка одной командой из готовых GHCR-образов (`Nginx + PHP-FPM + Postfix + внутренний LMTP + MariaDB + Certbot`):

```bash
curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh | sudo bash
```

Если хотите сначала проверить скрипт перед запуском с правами `root`:

```bash
curl -fsSLO https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2/install.sh
less install.sh
sudo bash install.sh
```

Установщик проверит систему и конфликты портов, при необходимости установит официальный Docker (после подтверждения), создаст изолированные секреты, выведет нужные DNS-записи (`A`, `MX`) и порты (`25`, `80`, `443`), выполнит изолированную миграцию БД, настроит fail-closed TLS и выдаст данные для первого входа. Если на сервере уже есть Nginx/Caddy/Traefik, используйте флаг `--external-proxy`.

Подробнее об управлении (`lunvex-mail doctor`, `backup`, `update`, `rollback`, `tls`), шифрованных облачных бэкапах, UFW и проверке digest-ов — в **[docs/docker-operations.md](docs/docker-operations.md)**.

### Вариант C — Ручная нативная установка (без Docker)

Для развёртывания напрямую на systemd/Ubuntu используйте **[docs/deployment.md](docs/deployment.md)** и **[DEPLOY_HANDOFF.md](DEPLOY_HANDOFF.md)**.

---

## Основные возможности

- **Временные и постоянные алиасы:** Создавайте адреса со сроком жизни (`10m`, `1h`, `24h`, `7d`) или постоянные (`never`) на одном или нескольких собственных доменах.
- **Модель безопасности receive-only:** Исходящая отправка, SMTP relay, ответы, пересылка и публичная регистрация заблокированы на уровнях интерфейса, API и Postfix.
- **Изолированный просмотр писем:** Серверная очистка HTML и изолированный рендер без скриптов и трекинг-пикселей, плюс режим чтения и отдельный пункт `Original HTML` в меню просмотра.
- **Мгновенные OTP-коды и порядок:** Автоматическое распознавание кодов подтверждения на русском и английском без пометки письма прочитанным, коллекции с Drag & Drop + Undo и опциональный карантин Rspamd / правил антиспама (`Spam`).
- **Разделение пользователей и доменов:** Учётные записи с правами по доменам, личными и общими квотами хранилища, диагностикой DNS и консолью **Administration**.
- **Проверенные шифрованные бэкапы:** Локальные архивы `.tar.gz` с контролем целостности, гибкой политикой хранения и опциональной шифрованной выгрузкой в облако (`rclone`).
- **Расширение для браузера и REST API v1:** Безопасное PKCE-сопряжение и токены для **Lunvex Mail Companion** (`Firefox 140+` и `Chromium 116+`) под **ваш** собственный домен, интерфейс EN/RU, тёмная/светлая/системная темы и статический PWA.

<details>
<summary>Дополнительные скриншоты (английский UI, мобильный вид, Administration, настройки расширения, popup)</summary>

| Десктопный ящик и ридер (EN) | Мобильный просмотр письма |
| --- | --- |
| ![Desktop Dark EN](docs/screenshots/desktop-dark-en.png) | ![Mobile Dark Reader](docs/screenshots/mobile-dark-reader.png) |

| Панель Administration | Настройки -> Browser Integration | Popup расширения |
| --- | --- | --- |
| ![Admin Overview Dark](docs/screenshots/admin-overview-dark.png) | ![Settings Browser Integration Dark](docs/screenshots/settings-integration-dark.png) | ![Companion Popup Dark](docs/screenshots/companion-popup-dark.png) |

</details>

---

## Браузерное расширение (`extension/`)

Публичные релизы содержат исходный код [extension/](extension/) **без** готовых `.xpi`/`.zip` и зашитых сторонних доменов. Пока пакеты не собраны под ваш сервер, в **Settings -> Browser integration** отображается нейтральный статус `Не собрано на этом сервере` (`Not built on this server`).

Сборка **Lunvex Mail Companion** строго под **ваш** HTTPS-экземпляр:

```bash
cd extension
npm ci
npm test

LUNVEX_ORIGIN=https://mail.yourdomain.example \
LUNVEX_EXTENSION_ID=companion@mail.yourdomain.example \
node scripts/build.mjs
```

- Для локальной отладки без изменения `public/downloads/extensions/` используйте `node scripts/build.mjs --dev-only`.
- Подробности о подписи Firefox AMO Unlisted (`sign-firefox.ps1`), самообновляющемся `updates.json`, пакетах для Chrome Web Store Unlisted и разрешениях описаны в [extension/README.md](extension/README.md), [docs/extension-signing.md](docs/extension-signing.md), [extension/CHROMEWEBSTORE.md](extension/CHROMEWEBSTORE.md) и [extension/PRIVACY.md](extension/PRIVACY.md).

---

## Системные требования

- **Рекомендуемый путь (Docker):** Docker Engine + Docker Compose v2 на `Ubuntu 24.04 / 26.04 LTS` (`linux/amd64`), или Linux / Windows WSL2 (`amd64`) для `--demo`
- **Альтернативный путь (без Docker):** Linux (`Ubuntu 24.04 / 26.04 LTS`), **PHP 8.3+** (`pdo_mysql`, `mbstring`, `fileinfo`, `xml`, `intl`, `json`; проверено на PHP 8.3 и 8.5), **MariaDB 10.11+ / 11.x**, **Nginx + PHP-FPM**, **Postfix** (`postfix-mysql`), **Composer 2**
- *Опционально:* **Node.js 20+** (только для сборки Companion), **rclone** (шифрованные облачные бэкапы), **Rspamd**

---

## Границы и ограничения

- **Только приём почты:** Исходящая отправка, relay, ответы, пересылка и публичная регистрация отсутствуют.
- **Нет фонового Web Push при закрытом браузере:** Живые уведомления работают при открытой вкладке или фоновом опросе Companion; фоновый Web Push отложен в [ROADMAP.md](ROADMAP.md).
- **Изоляция офлайн-кэша:** Service Worker (`public/sw.js`) кэширует только статическую оболочку интерфейса и никогда не сохраняет `/api/*`, письма, `.eml`, OTP-коды или вложения.

---

## Документация

| Раздел | Документы |
| --- | --- |
| Архитектура и дизайн | [Architecture](docs/architecture.md) · [Design System](docs/design-system.md) · [Database Schema & Roles](docs/database.md) |
| API и расширение | [Web HTTP API](docs/api.md) · [OpenAPI v1](docs/openapi-v1.yaml) · [Browser Integration Spec](docs/v140-browser-integration-architecture.md) · [Extension Guide](extension/README.md) · [Signing](docs/extension-signing.md) · [Privacy](extension/PRIVACY.md) |
| Развёртывание и эксплуатация | [Docker Operations](docs/docker-operations.md) · [Deployment Guide](docs/deployment.md) · [Operations](docs/operations.md) · [Deploy Handoff](DEPLOY_HANDOFF.md) · [Upgrade Guide](UPDATE_HANDOFF.md) |
| Бэкапы и миграция | [Encrypted Backups](docs/backups-rclone.md) · [Migration Format](docs/migration-format.md) · [Cutover & Rollback](docs/migration-cutover.md) |
| Приёмка и правила проекта | [Acceptance Report](docs/acceptance.md) · [Release Checklist](docs/release-checklist.md) · [Changelog](CHANGELOG.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md) · [Security Policy](SECURITY.md) · [Dependencies](docs/dependencies.md) · [Third-Party Notices](THIRD_PARTY_NOTICES.md) |

---

## Лицензия

Код распространяется по **[лицензии MIT](LICENSE)** (`Copyright (c) 2026 Taminum`). Сторонние пакеты и атрибуция иконок указаны в [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) и [docs/dependencies.md](docs/dependencies.md).
