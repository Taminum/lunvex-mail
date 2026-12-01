# Migration Bundle Format (`lunvex-export-v1`)

To migrate existing data into Lunvex Mail without coupling the new codebase to legacy source code, a separate legacy exporter produces a neutral directory bundle containing `bundle.json` and a `files/` tree.

## Directory Layout

```text
export-bundle/
  bundle.json
  files/
    eml/...
    attachments/...
```

## `bundle.json` Schema

- `format` (`string`, required): must equal `"lunvex-export-v1"`.
- `exportedAtUtc` (`string`, ISO-8601 UTC): export timestamp.
- `owner` (`object`, optional): `{ "username": "owner", "passwordHash": "$argon2id$..." }` (never plaintext passwords; if omitted, provision or reset via `bin/owner.php`).
- `domains` (`array`): `{ "domain": "example.test", "isActive": true, "isPrimary": true }`.
- `addresses` (`array`):
  - `fullAddress`, `domain`, `localPart`
  - `siteDomain` (`string|null`)
  - `ttlPreset`: `"10m" | "1h" | "24h" | "7d" | "never"`
  - `status`: `"active" | "paused" | "deleted"`
  - `createdAtUtc` (`string`, UTC)
  - `expiresAtUtc` (`string|null`, strictly `null` when `ttlPreset === "never"`)
- `tombstones` (`array`): `{ "fullAddress", "domain", "reason": "issued|expired|deleted|reserved", "recordedAtUtc" }`.
- `messages` (`array`):
  - `externalKey` (`string`, unique deterministic key for idempotent re-import)
  - `recipientAddress`, `envelopeSender`, `senderAddress`, `senderName`, `headerTo`, `headerCc`, `messageIdHeader`
  - `subject`, `textBody`, `rawHtmlBody`, `rawHeaders`
  - `rawEmlRelPath` (`string|null`, safe path inside `files/`), `rawEmlSha256` (`string|null`)
  - `otpCode`, `otpContext`, `category`, `isRead`, `isPinned`, `sentAtUtc`, `receivedAtUtc`
  - `attachments`: `[{ "filename", "mimeType", "sizeBytes", "sha256", "contentId", "isInline", "relPath" }]`

## Importing

```bash
php bin/import.php /path/to/export-bundle --dry-run
php bin/import.php /path/to/export-bundle
```

The importer validates timestamps, SHA-256 file checksums, path traversal boundaries, re-sanitizes HTML via `HtmlSanitizerService`, and deduplicates using `sha256("import|" + externalKey)` so repeated runs never duplicate messages.
