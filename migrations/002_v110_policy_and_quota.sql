-- Lunvex Mail v1.1.0 Stage A migration:
-- Unified runtime policy, atomic storage quota accounting/reservations,
-- administrative audit log, structured redacted system events, and collector snapshots.

CREATE TABLE IF NOT EXISTS system_policies (
    policy_key VARCHAR(64) NOT NULL PRIMARY KEY,
    policy_json LONGTEXT NOT NULL,
    updated_by_owner_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_system_policies_owner
        FOREIGN KEY (updated_by_owner_id) REFERENCES owners(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS storage_usage_counters (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    committed_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reconciled_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO storage_usage_counters (id, committed_bytes, reconciled_at)
VALUES (1, 0, UTC_TIMESTAMP());

UPDATE storage_usage_counters c
SET c.committed_bytes = (
    COALESCE((SELECT SUM(CASE WHEN m.raw_eml_key IS NOT NULL THEN m.raw_eml_size ELSE 0 END) FROM messages m), 0)
    + COALESCE((SELECT SUM(ma.size_bytes) FROM message_attachments ma), 0)
),
c.reconciled_at = UTC_TIMESTAMP()
WHERE c.id = 1;

CREATE TABLE IF NOT EXISTS storage_reservations (
    reservation_token CHAR(32) NOT NULL PRIMARY KEY,
    reserved_bytes BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_storage_reservations_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    target_type VARCHAR(64) NOT NULL,
    target_id VARCHAR(128) NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    client_ip VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    KEY idx_admin_audit_created (created_at),
    KEY idx_admin_audit_action (action),
    CONSTRAINT fk_admin_audit_owner
        FOREIGN KEY (owner_id) REFERENCES owners(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    channel VARCHAR(32) NOT NULL,
    severity VARCHAR(16) NOT NULL,
    event_code VARCHAR(64) NOT NULL,
    message VARCHAR(512) NOT NULL,
    context_json LONGTEXT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_system_events_created (created_at),
    KEY idx_system_events_filter (channel, severity, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collector_snapshots (
    snapshot_key VARCHAR(64) NOT NULL PRIMARY KEY,
    payload_json LONGTEXT NOT NULL,
    collected_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
