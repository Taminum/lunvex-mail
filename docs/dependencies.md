# Dependencies and Licenses

All runtime and development dependencies were selected to avoid copyleft requirements, maintain compatibility with PHP 8.3 through PHP 8.5, and provide mature RFC-compliant parsing and sanitization.

## PHP Runtime Dependencies (`composer.lock`)

| Package | Locked Version | License | Purpose |
| --- | --- | --- | --- |
| `zbateson/mail-mime-parser` | `4.0.9` | BSD-2-Clause | RFC-compliant MIME parsing, charsets, multipart/CID/attachments |
| `zbateson/mb-wrapper` | `3.0.1` | BSD-2-Clause | Encoding conversion wrapper (transitive) |
| `zbateson/stream-decorators` | `3.0.2` | BSD-2-Clause | Streaming MIME body decoders (transitive) |
| `guzzlehttp/psr7` | `3.6.0` | MIT | PSR-7 streams for MIME parser (transitive) |
| `psr/http-factory` | `1.1.0` | MIT | PSR-17 factories (transitive) |
| `psr/http-message` | `2.0` | MIT | PSR-7 interfaces (transitive) |
| `php-di/php-di` | `7.1.1` | MIT | Internal container for `mail-mime-parser` (transitive) |
| `php-di/invoker` | `2.3.7` | MIT | DI helper (transitive) |
| `psr/container` | `2.0.2` | MIT | PSR-11 interface (transitive) |
| `psr/log` | `3.0.2` | MIT | PSR-3 logging interfaces (transitive) |
| `laravel/serializable-closure` | `v2.2.0` | MIT | `php-di` transitive dependency |
| `symfony/html-sanitizer` | `v7.4.25` | MIT | Allowlist-based server HTML sanitization |
| `league/uri` | `7.10.1` | MIT | URI parsing/validation for HTML sanitizer |
| `league/uri-interfaces` | `7.10.1` | MIT | URI interfaces (transitive) |
| `masterminds/html5` | `2.12.0` | MIT | HTML5 parser for HTML sanitizer |
| `symfony/deprecation-contracts` | `v3.8.1` | MIT | Symfony contracts (transitive) |
| `symfony/polyfill-iconv` | `v1.43.0` | MIT | iconv fallback polyfill |
| `symfony/polyfill-mbstring` | `v1.43.3` | MIT | mbstring fallback polyfill |
| `symfony/polyfill-php80` | `v1.43.0` | MIT | polyfill (transitive) |
| `symfony/polyfill-php82` | `v1.43.0` | MIT | polyfill (transitive) |

## Development Dependencies (`require-dev`)

| Package | Locked Version | License | Purpose |
| --- | --- | --- | --- |
| `phpunit/phpunit` | `12.5.45` | BSD-3-Clause | Automated unit and integration test suite |
| Supporting `phpunit/*`, `sebastian/*`, `nikic/php-parser`, `myclabs/deep-copy`, `phar-io/*`, `theseer/tokenizer`, `staabm/side-effects-detector` | Locked in `composer.lock` | BSD-3-Clause / MIT | PHPUnit runtime dependencies |

## Frontend Assets

| Asset | Version / Origin | License | Purpose |
| --- | --- | --- | --- |
| `public/assets/icons/lunvex-mark.svg` | Original project asset | Project license | Lunvex Mail geometric brand mark |
| `public/assets/icons/icons-sprite.svg` | `lucide-static` v1.85.0 (selected subset) | ISC (Lucide) / MIT (Feather-derived subset) | Action and navigation UI icons |

See [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) for full third-party license texts.
