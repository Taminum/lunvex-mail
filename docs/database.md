# Database Schema & Roles

Lunvex Mail uses **MariaDB 10.11+ / 11.x** (`utf8mb4` / `utf8mb4_unicode_ci`) with all timestamps stored strictly in **UTC**.

Migrations live in `migrations/` and are tracked idempotently in `schema_migrations`.

## Core Tables (`migrations/001_initial_schema.sql`)

| Table / View | Purpose |
| --- | --- |
| `schema_migrations` | Applied migration versions and UTC timestamps |
| `owners` | Single owner account (`username`, `password_hash`, `password_changed_at`) |
| `auth_rate_limits` | Login brute-force tracking (`attempts`, `locked_until`) |
| `mail_domains` | Receiving domains (`domain`, `is_active`, `is_primary`) enabling future multi-domain expansion |
| `mail_addresses` | Owned addresses (`local_part`, `full_address` unique, `site_domain`, nullable `collection_id` FK `ON DELETE SET NULL`, `ttl_preset`, `status`, `expires_at NULL`) |
| `address_collections` | Owner-scoped address folders (`slug_key`, `name`, `normalized_name`, `is_system_default`; one collection max per address; `Uncategorized` represented as `collection_id IS NULL`) |
| `address_tombstones` | Permanent record of issued/expired/deleted/reserved addresses to prevent random re-issuance |
| `messages` | Delivered mail bound to `address_id` and `owner_id`, deduplicated per `(address_id, delivery_fingerprint)` |
| `message_attachments` | Attachment metadata, SHA-256, `storage_key`, `content_id`, and `is_safe_inline_image` flag |
| `app_settings` | Owner UI/retention preferences (`default_ttl_preset`, `ui_scale`, `density`, `reader_width`, `sidebar_open`, `sidebar_width`, `reader_share`, `collections_seeded`, sound/desktop notification flags) |
| `v_active_postfix_recipients` | Read-only SQL view exposing active, non-expired `full_address` rows for Postfix `RCPT TO` verification |

## Administration, Policy, Collections & Operational Tables (`migrations/002..005`)

- **Included in manifest v4 backups:** `address_collections`, `system_policies`, `storage_usage_counters`, `spam_list_entries`, `spam_rules`, `backup_runs` (metadata for verified snapshot tracking). Legacy `v3` and `v2` bundles lacking `address_collections` are flagged incomplete for collections, blocked from default `--wipe` restores without `--allow-incomplete`, and restore legacy addresses cleanly into `Uncategorized` (`collection_id = NULL`) while preserving existing target collections.
- **Rollback-compatible `005_v120_collections_and_ui_prefs.sql`:** Adds `address_collections` and nullable `mail_addresses.collection_id` (`ON DELETE SET NULL`); upgrades default pre-existing addresses to `Uncategorized`, and rolling back to `v1.1.0` preserves all collections and new mail without dropping columns.
- **Transient / worker-only:** `storage_reservations` (atomic ingest locks), `backup_jobs`, `collector_snapshots`.
- **Excluded from application backups by policy:** `system_events` and `admin_audit_logs` (high-volume diagnostic and audit trails rotate independently from application recovery snapshots; preserve separately at OS/DB layer if required).

## Least-Privilege Database Users

In production, never grant `root` or schema-admin privileges to runtime processes:

- **`lunvex_app`** (PHP-FPM web/API & `lunvex-backup` CLI worker): `SELECT, INSERT, UPDATE, DELETE` on application tables; temporary `CREATE, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` is granted only during maintenance migrations (`bin/migrate.php`) and revoked immediately afterward.
- **`lunvex_ingest`** (Postfix pipe CLI `bin/ingest.php`): `SELECT` on `mail_domains`, `mail_addresses`, `system_policies`, `spam_list_entries`; `SELECT, UPDATE` on `spam_rules`; `SELECT, INSERT` on `messages`; `INSERT` on `message_attachments`, `system_events`; `SELECT, INSERT, UPDATE, DELETE` on `storage_usage_counters`, `storage_reservations`. No access to `owners` password hashes or `auth_rate_limits`.
- **`lunvex_postfix`** (Postfix `virtual_mailbox_maps` / recipient lookup): `SELECT` **only** on `v_active_postfix_recipients`.

## TTL & Tombstone Rules

1. **`never` Preset (`expires_at IS NULL`)**: Permanent addresses must always store `NULL` in `expires_at` and never fall back to a default finite TTL.
2. **Immediate Delivery Cutoff**: Both `v_active_postfix_recipients` and `bin/ingest.php` check `status = 'active'` and `(expires_at IS NULL OR expires_at > UTC_TIMESTAMP())`, so expired or paused addresses stop receiving mail immediately before cleanup runs.
3. **Tombstone Protection**: Every created address inserts into `address_tombstones`. Random generation always excludes both `mail_addresses` and `address_tombstones`.
4. **Pinned Archive**: Messages with `is_pinned = 1` survive address expiration and manual address deletion until explicitly deleted by the owner.
