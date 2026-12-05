-- Sesi login per perangkat (perangkat, IP, perkiraan lokasi) dan cache lokasi IP.
CREATE TABLE IF NOT EXISTS login_sessions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    session_hash CHAR(64) NOT NULL,
    device_key CHAR(64) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    user_agent VARCHAR(400) NOT NULL DEFAULT '',
    browser VARCHAR(80) NOT NULL DEFAULT '',
    os VARCHAR(80) NOT NULL DEFAULT '',
    device_type VARCHAR(20) NOT NULL DEFAULT 'desktop',
    device_name VARCHAR(120) NOT NULL DEFAULT '',
    city VARCHAR(120) NOT NULL DEFAULT '',
    region VARCHAR(120) NOT NULL DEFAULT '',
    country VARCHAR(120) NOT NULL DEFAULT '',
    country_code VARCHAR(4) NOT NULL DEFAULT '',
    isp VARCHAR(160) NOT NULL DEFAULT '',
    latitude DECIMAL(9,6) NULL,
    longitude DECIMAL(9,6) NULL,
    accuracy_m INT NULL,
    geo_source VARCHAR(10) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    ended_at BIGINT NULL,
    end_reason VARCHAR(30) NOT NULL DEFAULT '',
    UNIQUE KEY login_sessions_hash (session_hash),
    INDEX login_sessions_user (user_id, ended_at, last_seen_at),
    INDEX login_sessions_seen (last_seen_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ip_geo_cache (
    ip VARCHAR(45) NOT NULL PRIMARY KEY,
    data TEXT NOT NULL,
    fetched_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
