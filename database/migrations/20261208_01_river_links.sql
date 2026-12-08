-- Hubungan hulu → hilir antar stasiun sungai (app/river_links.php): jeda waktu rambat kenaikan air.

CREATE TABLE IF NOT EXISTS river_links (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    upstream_code VARCHAR(100) NOT NULL,
    downstream_code VARCHAR(100) NULL,
    downstream_name VARCHAR(255) NOT NULL DEFAULT '',
    manual_lag_hours DECIMAL(5,1) NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    INDEX river_links_up (upstream_code),
    INDEX river_links_down (downstream_code),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
