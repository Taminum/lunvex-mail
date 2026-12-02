-- Lunvex Mail v1.1.0 Stage C migration:
-- Orthogonal Spam quarantine flow, trusted auth telemetry, allow/block lists, and deterministic spam rules.

ALTER TABLE messages
    ADD COLUMN IF NOT EXISTS is_spam TINYINT(1) NOT NULL DEFAULT 0 AFTER is_pinned,
    ADD COLUMN IF NOT EXISTS spam_score DECIMAL(8,2) NULL AFTER is_spam,
    ADD COLUMN IF NOT EXISTS spam_source VARCHAR(32) NULL AFTER spam_score,
    ADD COLUMN IF NOT EXISTS spam_reason VARCHAR(255) NULL AFTER spam_source,
    ADD COLUMN IF NOT EXISTS spam_manual_override ENUM('spam', 'not_spam') NULL AFTER spam_reason,
    ADD COLUMN IF NOT EXISTS auth_results_json LONGTEXT NULL AFTER spam_manual_override;

CREATE INDEX IF NOT EXISTS idx_messages_owner_spam_received
    ON messages (owner_id, is_spam, received_at, id);

CREATE TABLE IF NOT EXISTS spam_list_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    list_type ENUM('allow', 'block') NOT NULL,
    entry_type ENUM('email', 'domain') NOT NULL,
    pattern VARCHAR(320) NOT NULL,
    include_subdomains TINYINT(1) NOT NULL DEFAULT 1,
    scope_field ENUM('envelope_sender', 'from_header', 'both') NOT NULL DEFAULT 'both',
    note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_spam_list (list_type, entry_type, pattern, scope_field)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS spam_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    priority INT NOT NULL DEFAULT 100,
    target_field ENUM('envelope_sender', 'from_address', 'subject', 'body_text', 'any_header_text') NOT NULL,
    match_mode ENUM('exact', 'contains', 'domain', 'ends_with') NOT NULL,
    pattern VARCHAR(320) NOT NULL,
    action ENUM('allow', 'tag', 'quarantine') NOT NULL DEFAULT 'quarantine',
    hit_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_spam_rules_order (is_enabled, priority, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
