-- Lunvex Mail initial schema (MariaDB 10.11+ / 11.x)
-- All timestamps are stored strictly in UTC.
-- expires_at IS NULL represents a permanent ('never') address.

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(64) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS owners (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    password_changed_at DATETIME NOT NULL,
    UNIQUE KEY uq_owners_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    scope_key VARCHAR(128) NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    first_attempt_at DATETIME NOT NULL,
    locked_until DATETIME NULL,
    KEY idx_auth_rate_limits_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mail_domains (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    domain VARCHAR(253) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_mail_domains_domain (domain),
    KEY idx_mail_domains_active (is_active, is_primary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mail_addresses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    domain_id BIGINT UNSIGNED NOT NULL,
    local_part VARCHAR(64) NOT NULL,
    full_address VARCHAR(320) NOT NULL,
    site_domain VARCHAR(253) NULL,
    ttl_preset VARCHAR(16) NOT NULL DEFAULT '24h',
    status ENUM('active', 'paused', 'deleted') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    expires_at DATETIME NULL,
    paused_at DATETIME NULL,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_mail_addresses_full (full_address),
    KEY idx_mail_addresses_owner_status (owner_id, status, expires_at),
    KEY idx_mail_addresses_cleanup (status, expires_at),
    KEY idx_mail_addresses_domain (domain_id),
    CONSTRAINT fk_mail_addresses_owner
        FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE CASCADE,
    CONSTRAINT fk_mail_addresses_domain
        FOREIGN KEY (domain_id) REFERENCES mail_domains (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS address_tombstones (
    full_address VARCHAR(320) NOT NULL PRIMARY KEY,
    domain_id BIGINT UNSIGNED NOT NULL,
    original_address_id BIGINT UNSIGNED NULL,
    reason ENUM('issued', 'expired', 'deleted', 'reserved') NOT NULL DEFAULT 'issued',
    recorded_at DATETIME NOT NULL,
    KEY idx_tombstones_domain (domain_id, recorded_at),
    CONSTRAINT fk_tombstones_domain
        FOREIGN KEY (domain_id) REFERENCES mail_domains (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    address_id BIGINT UNSIGNED NOT NULL,
    delivery_fingerprint CHAR(64) NOT NULL,
    message_id_header VARCHAR(512) NULL,
    envelope_sender VARCHAR(320) NOT NULL DEFAULT '',
    envelope_recipient VARCHAR(320) NOT NULL,
    sender_address VARCHAR(320) NOT NULL DEFAULT '',
    sender_name VARCHAR(255) NOT NULL DEFAULT '',
    header_to TEXT NULL,
    header_cc TEXT NULL,
    subject VARCHAR(998) NOT NULL DEFAULT '',
    snippet VARCHAR(500) NOT NULL DEFAULT '',
    text_body MEDIUMTEXT NULL,
    html_sanitized MEDIUMTEXT NULL,
    has_remote_resources_blocked TINYINT(1) NOT NULL DEFAULT 0,
    raw_headers MEDIUMTEXT NULL,
    raw_eml_key VARCHAR(255) NULL,
    raw_eml_size INT UNSIGNED NOT NULL DEFAULT 0,
    raw_eml_sha256 CHAR(64) NULL,
    otp_code VARCHAR(32) NULL,
    otp_context VARCHAR(120) NULL,
    category ENUM('otp', 'account', 'orders', 'notifications', 'other') NOT NULL DEFAULT 'other',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    is_pinned TINYINT(1) NOT NULL DEFAULT 0,
    has_attachments TINYINT(1) NOT NULL DEFAULT 0,
    attachment_warnings TEXT NULL,
    sent_at DATETIME NULL,
    received_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_messages_dedup (address_id, delivery_fingerprint),
    KEY idx_messages_owner_received (owner_id, received_at DESC, id DESC),
    KEY idx_messages_address_received (address_id, received_at DESC, id DESC),
    KEY idx_messages_owner_unread (owner_id, is_read, received_at DESC),
    KEY idx_messages_owner_pinned (owner_id, is_pinned, received_at DESC),
    KEY idx_messages_owner_category (owner_id, category, received_at DESC),
    KEY idx_messages_cleanup (address_id, is_pinned, received_at),
    CONSTRAINT fk_messages_owner
        FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_address
        FOREIGN KEY (address_id) REFERENCES mail_addresses (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(127) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    content_id VARCHAR(255) NULL,
    is_inline TINYINT(1) NOT NULL DEFAULT 0,
    is_safe_inline_image TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_message_attachments_storage_key (storage_key),
    KEY idx_message_attachments_message_cid (message_id, is_inline, content_id),
    CONSTRAINT fk_message_attachments_message
        FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
    owner_id BIGINT UNSIGNED NOT NULL,
    setting_key VARCHAR(64) NOT NULL,
    setting_value TEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (owner_id, setting_key),
    CONSTRAINT fk_app_settings_owner
        FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE OR REPLACE VIEW v_active_postfix_recipients AS
SELECT a.full_address
FROM mail_addresses a
INNER JOIN mail_domains d ON d.id = a.domain_id
WHERE d.is_active = 1
  AND a.status = 'active'
  AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP());
