-- Lunvex Mail v1.1.0 Stage B migration:
-- Native backup history/checksums/retention ledger and background worker job queue.

CREATE TABLE IF NOT EXISTS backup_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    backup_uid VARCHAR(80) NOT NULL UNIQUE,
    trigger_type ENUM('manual', 'scheduled') NOT NULL DEFAULT 'manual',
    mode ENUM('essential', 'full') NOT NULL DEFAULT 'essential',
    schedule_tier ENUM('daily', 'weekly', 'manual') NOT NULL DEFAULT 'manual',
    local_status ENUM('pending', 'running', 'verified', 'failed', 'pruned', 'none') NOT NULL DEFAULT 'pending',
    remote_status ENUM('none', 'pending', 'uploading', 'uploaded', 'verified', 'failed', 'pruned') NOT NULL DEFAULT 'none',
    verify_status ENUM('pending', 'passed', 'failed') NOT NULL DEFAULT 'pending',
    local_rel_path VARCHAR(255) NULL,
    remote_destination_id VARCHAR(64) NULL,
    remote_object_name VARCHAR(255) NULL,
    archive_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    archive_sha256 CHAR(64) NULL,
    counts_json LONGTEXT NULL,
    last_error VARCHAR(512) NULL,
    is_protected_last_good TINYINT(1) NOT NULL DEFAULT 0,
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    KEY idx_backup_runs_created (created_at),
    KEY idx_backup_runs_status (local_status, remote_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_type VARCHAR(48) NOT NULL,
    status ENUM('queued', 'running', 'succeeded', 'failed') NOT NULL DEFAULT 'queued',
    payload_json LONGTEXT NULL,
    result_json LONGTEXT NULL,
    error_message VARCHAR(512) NULL,
    requested_by_owner_id BIGINT UNSIGNED NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
    next_attempt_at DATETIME NOT NULL,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    KEY idx_admin_jobs_poll (status, next_attempt_at),
    CONSTRAINT fk_admin_jobs_owner
        FOREIGN KEY (requested_by_owner_id) REFERENCES owners(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
