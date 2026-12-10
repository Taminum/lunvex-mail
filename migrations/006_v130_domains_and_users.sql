-- Lunvex Mail v1.3.0 additive schema migration: Multi-Domain, Multi-User, Per-User Quotas & Domain Permissions

ALTER TABLE owners
    ADD COLUMN IF NOT EXISTS role ENUM('owner', 'user') NOT NULL DEFAULT 'owner' AFTER username,
    ADD COLUMN IF NOT EXISTS status ENUM('active', 'paused') NOT NULL DEFAULT 'active' AFTER role,
    ADD COLUMN IF NOT EXISTS quota_bytes BIGINT UNSIGNED NULL DEFAULT NULL AFTER status,
    ADD COLUMN IF NOT EXISTS max_active_addresses INT UNSIGNED NULL DEFAULT NULL AFTER quota_bytes,
    ADD COLUMN IF NOT EXISTS last_login_at DATETIME NULL DEFAULT NULL AFTER password_changed_at,
    ADD COLUMN IF NOT EXISTS paused_at DATETIME NULL DEFAULT NULL AFTER last_login_at,
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL DEFAULT NULL AFTER paused_at;

UPDATE owners
SET
    role = CASE WHEN role IS NULL OR role = '' THEN 'owner' ELSE role END,
    status = CASE WHEN status IS NULL OR status = '' THEN 'active' ELSE status END;

ALTER TABLE mail_domains
    ADD COLUMN IF NOT EXISTS status ENUM('pending_dns', 'active', 'paused', 'archived') NOT NULL DEFAULT 'active' AFTER domain,
    ADD COLUMN IF NOT EXISTS is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER is_primary,
    ADD COLUMN IF NOT EXISTS display_name VARCHAR(120) NULL DEFAULT NULL AFTER is_default,
    ADD COLUMN IF NOT EXISTS dns_last_checked_at DATETIME NULL DEFAULT NULL AFTER display_name,
    ADD COLUMN IF NOT EXISTS dns_last_status VARCHAR(32) NULL DEFAULT NULL AFTER dns_last_checked_at,
    ADD COLUMN IF NOT EXISTS dns_last_summary_json LONGTEXT NULL AFTER dns_last_status,
    ADD COLUMN IF NOT EXISTS deactivated_at DATETIME NULL DEFAULT NULL AFTER dns_last_summary_json,
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL DEFAULT NULL AFTER deactivated_at,
    ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL DEFAULT NULL AFTER archived_at;

UPDATE mail_domains
SET
    status = CASE WHEN is_active = 0 AND status = 'active' THEN 'paused' ELSE status END,
    is_default = CASE WHEN is_primary = 1 THEN 1 ELSE is_default END,
    updated_at = COALESCE(updated_at, created_at);

CREATE TABLE IF NOT EXISTS owner_domain_permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    domain_id BIGINT UNSIGNED NOT NULL,
    granted_by_owner_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_owner_domain (owner_id, domain_id),
    KEY idx_odp_domain (domain_id),
    CONSTRAINT fk_odp_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE,
    CONSTRAINT fk_odp_domain FOREIGN KEY (domain_id) REFERENCES mail_domains(id) ON DELETE CASCADE,
    CONSTRAINT fk_odp_granter FOREIGN KEY (granted_by_owner_id) REFERENCES owners(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS owner_storage_usage_counters (
    owner_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    committed_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reconciled_at DATETIME NULL,
    CONSTRAINT fk_osuc_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO owner_storage_usage_counters (owner_id, committed_bytes, reconciled_at)
SELECT
    o.id,
    COALESCE((
        SELECT SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END)
        FROM messages m
        WHERE m.owner_id = o.id
    ), 0)
    + COALESCE((
        SELECT SUM(ma.size_bytes)
        FROM message_attachments ma
        INNER JOIN messages m2 ON m2.id = ma.message_id
        WHERE m2.owner_id = o.id
    ), 0),
    UTC_TIMESTAMP()
FROM owners o;

ALTER TABLE storage_reservations
    ADD COLUMN IF NOT EXISTS owner_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER reservation_token;

CREATE INDEX IF NOT EXISTS idx_storage_reservations_owner_expires
    ON storage_reservations (owner_id, expires_at);

CREATE INDEX IF NOT EXISTS idx_mail_domains_status_default
    ON mail_domains (status, is_default, id);

CREATE OR REPLACE VIEW v_active_postfix_domains AS
SELECT domain
FROM mail_domains
WHERE status = 'active'
  AND is_active = 1;

CREATE OR REPLACE VIEW v_active_postfix_recipients AS
SELECT a.full_address
FROM mail_addresses a
INNER JOIN mail_domains d ON d.id = a.domain_id
INNER JOIN owners o ON o.id = a.owner_id
LEFT JOIN owner_domain_permissions p ON p.owner_id = o.id AND p.domain_id = d.id
WHERE d.status = 'active'
  AND d.is_active = 1
  AND o.status = 'active'
  AND (o.role = 'owner' OR p.id IS NOT NULL)
  AND a.status = 'active'
  AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP());

CREATE OR REPLACE VIEW v_ingest_account_state AS
SELECT id, role, status, quota_bytes
FROM owners;
