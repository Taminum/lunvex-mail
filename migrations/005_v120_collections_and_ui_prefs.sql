-- Lunvex Mail v1.2.0 migration:
-- Address collections table and optional collection link on mail_addresses.
-- Non-destructive and rollback-compatible: collection_id defaults to NULL.

CREATE TABLE IF NOT EXISTS address_collections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    slug_key VARCHAR(40) NULL,
    name VARCHAR(64) NOT NULL,
    normalized_name VARCHAR(64) NOT NULL,
    is_system_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_address_collections_owner_name (owner_id, normalized_name),
    KEY idx_address_collections_owner (owner_id, id),
    CONSTRAINT fk_address_collections_owner
        FOREIGN KEY (owner_id) REFERENCES owners(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE mail_addresses
    ADD COLUMN IF NOT EXISTS collection_id BIGINT UNSIGNED NULL AFTER site_domain,
    ADD KEY IF NOT EXISTS idx_mail_addresses_collection (owner_id, collection_id),
    ADD CONSTRAINT fk_mail_addresses_collection
        FOREIGN KEY IF NOT EXISTS (collection_id) REFERENCES address_collections(id)
        ON DELETE SET NULL;
