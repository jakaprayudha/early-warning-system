-- Akses per titik EWS (perangkat desa / petugas lapangan) dan profil pendaftar.
CREATE TABLE IF NOT EXISTS user_locations (
    user_id BIGINT NOT NULL,
    location_id BIGINT NOT NULL,
    PRIMARY KEY (user_id, location_id),
    INDEX user_locations_location (location_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (location_id) REFERENCES monitoring_locations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_profiles (
    user_id BIGINT NOT NULL PRIMARY KEY,
    account_type VARCHAR(20) NOT NULL DEFAULT 'general',
    phone VARCHAR(32) NOT NULL DEFAULT '',
    organization VARCHAR(160) NOT NULL DEFAULT '',
    position VARCHAR(120) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
