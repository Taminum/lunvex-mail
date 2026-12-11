-- Lunvex Mail v1.4.0 additive schema migration: Browser Integration API, Device Pairing, PATs, Idempotency & Rate Limits

CREATE TABLE IF NOT EXISTS api_pairing_flows (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    flow_token_hash CHAR(64) NOT NULL,
    user_code_hash CHAR(64) NOT NULL,
    code_challenge CHAR(64) NOT NULL,
    client_name VARCHAR(80) NOT NULL,
    browser_family VARCHAR(32) NOT NULL,
    client_version VARCHAR(32) NOT NULL,
    requested_scopes_json TEXT NOT NULL,
    status ENUM('pending', 'approved', 'denied', 'consumed', 'expired') NOT NULL DEFAULT 'pending',
    owner_id BIGINT UNSIGNED NULL DEFAULT NULL,
    approved_scopes_json TEXT NULL DEFAULT NULL,
    device_id BIGINT UNSIGNED NULL DEFAULT NULL,
    poll_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_polled_at DATETIME NULL DEFAULT NULL,
    created_ip VARCHAR(64) NULL DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    approved_at DATETIME NULL DEFAULT NULL,
    consumed_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_apf_flow_token (flow_token_hash),
    UNIQUE KEY uq_apf_user_code (user_code_hash),
    KEY idx_apf_status_expires (status, expires_at),
    KEY idx_apf_owner (owner_id),
    CONSTRAINT fk_apf_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    device_name VARCHAR(80) NOT NULL,
    browser_family VARCHAR(32) NOT NULL,
    client_version VARCHAR(32) NOT NULL,
    scopes_json TEXT NOT NULL,
    auth_epoch INT UNSIGNED NOT NULL DEFAULT 1,
    access_token_hash CHAR(64) NOT NULL,
    access_expires_at DATETIME NOT NULL,
    refresh_token_hash CHAR(64) NOT NULL,
    refresh_prev_hash CHAR(64) NULL DEFAULT NULL,
    refresh_generation INT UNSIGNED NOT NULL DEFAULT 1,
    refresh_expires_at DATETIME NOT NULL,
    absolute_expires_at DATETIME NOT NULL,
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    revoked_at DATETIME NULL DEFAULT NULL,
    revoked_reason VARCHAR(64) NULL DEFAULT NULL,
    last_seen_at DATETIME NULL DEFAULT NULL,
    last_ip VARCHAR(64) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_ad_access (access_token_hash),
    UNIQUE KEY uq_ad_refresh (refresh_token_hash),
    KEY idx_ad_refresh_prev (refresh_prev_hash),
    KEY idx_ad_owner_status (owner_id, status),
    CONSTRAINT fk_ad_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(80) NOT NULL,
    token_prefix VARCHAR(24) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    scopes_json TEXT NOT NULL,
    auth_epoch INT UNSIGNED NOT NULL DEFAULT 1,
    expires_at DATETIME NOT NULL,
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    revoked_at DATETIME NULL DEFAULT NULL,
    last_used_at DATETIME NULL DEFAULT NULL,
    last_ip VARCHAR(64) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_at_token (token_hash),
    KEY idx_at_owner_status (owner_id, status),
    CONSTRAINT fk_at_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_idempotency_keys (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    operation VARCHAR(64) NOT NULL,
    idempotency_key_hash CHAR(64) NOT NULL,
    request_body_hash CHAR(64) NOT NULL,
    response_status SMALLINT UNSIGNED NOT NULL,
    response_json LONGTEXT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_aik_lookup (owner_id, operation, idempotency_key_hash),
    KEY idx_aik_expires (expires_at),
    CONSTRAINT fk_aik_owner FOREIGN KEY (owner_id) REFERENCES owners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_rate_limits (
    bucket_key VARCHAR(160) NOT NULL PRIMARY KEY,
    hit_count INT UNSIGNED NOT NULL DEFAULT 0,
    window_reset_at DATETIME NOT NULL,
    KEY idx_arl_reset (window_reset_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
