# Changelog

All notable changes to **Lunvex Mail** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project aims to adhere to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Initialized clean Git repository on `main` branch with `.gitignore`, `.gitattributes`, and `.env.example`.
- Established directory layout (`public/`, `src/`, `bin/`, `migrations/`, `tests/`, `deploy/`, `docs/`, `prototype/`).
- Created project documentation: `README.md`, `CHANGELOG.md`, `ROADMAP.md`, `SECURITY.md`, and `docs/architecture.md`.
- Configured Composer project (`zbateson/mail-mime-parser`, `symfony/html-sanitizer`, `phpunit/phpunit`) and documented third-party licenses.
- Added initial MariaDB schema migration (`migrations/001_initial_schema.sql`) and core configuration/TTL/address validation modules with unit tests.
- Created interactive visual prototype (`prototype/`) with synthetic emails for desktop (`1920x1080`) and mobile (`390x844`) in light and dark themes.
