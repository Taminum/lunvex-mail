# Database Schema & Roles

Lunvex Mail uses **MariaDB 10.11+ / 11.x** (`utf8mb4` / `utf8mb4_unicode_ci`) with all timestamps stored strictly in **UTC**.

Migrations live in `migrations/` and are tracked idempotently in `schema_migrations`.

## Core Tables (`migrations/001_initial_schema.sql`)

| Table / View | Purpose |
| --- | --- |
| `schema_migrations` | Applied migration versions and UTC timestamps |
| `owners` | Accounts (`username`, `role` `'owner'`\|`'user'`, `status` `'active'`\|`'paused'`, optional `quota_bytes`, optional `max_active_addresses`, `password_hash`, `last_login_at`, `paused_at`, `archived_at`) |
| `auth_rate_limits` | Login brute-force tracking (`attempts`, `locked_until`) |
| `mail_domains` | Receiving domains (`domain`, `status` `'pending_dns'`\|`'active'`\|`'paused'`\|`'archived'`, `is_active`, `is_primary`, `is_default`, `display_name`, DNS diagnostic snapshot fields, `deactivated_at`, `archived_at`, `updated_at`) |
| `owner_domain_permissions` | Domain ACL binding user accounts to allowed domains (`owner_id`, `domain_id`, `granted_by_owner_id`) |
| `owner_storage_usage_counters` | Per-account committed storage bytes (`owner_id`, `committed_bytes`, `reconciled_at`) enforced alongside global `storage_usage_counters` |
| `mail_addresses` | Owned addresses (`local_part`, `full_address` unique, `site_domain`, nullable `collection_id` FK `ON DELETE SET NULL`, `ttl_preset`, `status`, `expires_at NULL`) |
| `address_collections` | Account-scoped address folders (`slug_key`, `name`, `normalized_name`, `is_system_default`; one collection max per address; `Uncategorized` represented as `collection_id IS NULL`) |
| `address_tombstones` | Permanent record of issued/expired/deleted/reserved addresses to prevent random re-issuance |
| `messages` | Delivered mail bound to `address_id` and `owner_id`, deduplicated per `(address_id, delivery_fingerprint)` |
| `message_attachments` | Attachment metadata, SHA-256, `storage_key`, `content_id`, and `is_safe_inline_image` flag |
| `app_settings` | Account UI/retention preferences (`default_ttl_preset`, `default_domain`, `ui_scale`, `density`, `reader_width`, `sidebar_open`, `sidebar_width`, `reader_share`, `collections_seeded`, sound/desktop notification flags) |
| `v_active_postfix_domains` | Read-only SQL view exposing `status = 'active'` and `is_active = 1` domains for Postfix `virtual_mailbox_domains` |
| `v_active_postfix_recipients` | Read-only SQL view joining `mail_addresses`, `mail_domains`, `owners`, and `owner_domain_permissions` for Postfix `RCPT TO` verification |
| `v_ingest_account_state` | Least-privilege SQL view exposing `(id, role, status, quota_bytes)` to `lunvex_ingest` without `password_hash` |

## Administration, Policy, Collections & Operational Tables (`migrations/002..006`)

- **Included in manifest v5 backups:** `owners`, `mail_domains`, `owner_domain_permissions`, `address_collections`, `mail_addresses`, `address_tombstones`, `app_settings`, `system_policies`, `spam_rules`, `spam_list_entries`, `messages`, `message_attachments` (with `owner_storage_usage_counters` and `storage_usage_counters` recalculated cleanly on restore). Legacy `v2`–`v4` bundles lacking v1.3.0 multi-user/domain tables/columns are flagged incomplete, blocked from default `--wipe` restores without `--allow-incomplete`, and restore legacy entities safely without overwriting existing target policies/collections.
- **Additive `006_v130_domains_and_users.sql`:** Extends `owners` and `mail_domains`, creates `owner_domain_permissions` and `owner_storage_usage_counters` (backfilled from existing mail), adds `owner_id` to `storage_reservations`, and creates `v_active_postfix_domains` + `v_ingest_account_state` + multi-domain `v_active_postfix_recipients`. See [UPDATE_HANDOFF.md](../UPDATE_HANDOFF.md) for pre-expansion rollback and point-of-no-return rules.
- **Transient / worker-only:** `storage_reservations` (atomic ingest locks), `admin_jobs`, `backup_runs`, `collector_snapshots`.
- **Excluded from application backups by policy:** `system_events` and `admin_audit_logs` (high-volume diagnostic and audit trails rotate independently from application recovery snapshots; preserve separately at OS/DB layer if required).

## Least-Privilege Database Users

In production, never grant `root` or schema-admin privileges to runtime processes:

- **`lunvex_app`** (PHP-FPM web/API & `lunvex-backup` CLI worker): `SELECT, INSERT, UPDATE, DELETE` on application tables; temporary `CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW` is granted only during initial setup or maintenance migrations (`bin/migrate.php`) and revoked immediately afterward.
- **`lunvex_ingest`** (Postfix pipe CLI `bin/ingest.php`): `SELECT` on `mail_domains`, `mail_addresses`, `owner_domain_permissions`, `v_ingest_account_state`, `system_policies`, `spam_list_entries`; `SELECT, UPDATE` on `spam_rules`; `SELECT, INSERT` on `messages`; `INSERT` on `message_attachments`, `system_events`; `SELECT, INSERT, UPDATE, DELETE` on `storage_usage_counters`, `owner_storage_usage_counters`, `storage_reservations`. Zero access to `owners.password_hash` or `auth_rate_limits`.
- **`lunvex_postfix`** (Postfix `virtual_mailbox_domains` & `virtual_mailbox_maps`): `SELECT` **only** on `v_active_postfix_domains` and `v_active_postfix_recipients`.

## TTL & Tombstone Rules

1. **`never` Preset (`expires_at IS NULL`)**: Permanent addresses must always store `NULL` in `expires_at` and never fall back to a default finite TTL.
2. **Immediate Delivery Cutoff**: Both `v_active_postfix_recipients` and `bin/ingest.php` check `status = 'active'` and `(expires_at IS NULL OR expires_at > UTC_TIMESTAMP())`, so expired or paused addresses stop receiving mail immediately before cleanup runs.
3. **Tombstone Protection**: Every created address inserts into `address_tombstones`. Random generation always excludes both `mail_addresses` and `address_tombstones`.
4. **Pinned Archive**: Messages with `is_pinned = 1` survive address expiration and manual address deletion until explicitly deleted by the owner.
