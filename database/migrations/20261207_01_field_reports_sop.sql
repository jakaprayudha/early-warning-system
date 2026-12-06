-- Laporan lapangan dari aplikasi mobile (app/field_reports.php) dan SOP & checklist respons per level (app/sop.php).

CREATE TABLE IF NOT EXISTS field_reports (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NULL,
    ews_type VARCHAR(20) NOT NULL,
    station_code VARCHAR(100) NOT NULL,
    station_name VARCHAR(255) NOT NULL,
    category VARCHAR(20) NOT NULL,
    observed_level VARCHAR(10) NULL,
    observed_value DECIMAL(12,3) NULL,
    note TEXT NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    accuracy_m INT NULL,
    photo_path VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    handled_by BIGINT NULL,
    handled_at BIGINT NULL,
    response_note TEXT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    INDEX field_reports_station (ews_type, station_code, created_at),
    INDEX field_reports_status (status, created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (handled_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Langkah SOP per jenis EWS & level (watch/alert/warning); contoh bawaan diisi aplikasi saat tabel kosong.
CREATE TABLE IF NOT EXISTS sop_steps (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ews_type VARCHAR(20) NOT NULL,
    level VARCHAR(10) NOT NULL,
    position INT NOT NULL DEFAULT 0,
    title VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    INDEX sop_steps_level (ews_type, level, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu pelaksanaan checklist untuk satu stasiun pada satu level (terukur atau persiapan dari prediksi).
CREATE TABLE IF NOT EXISTS sop_runs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ews_type VARCHAR(20) NOT NULL,
    station_code VARCHAR(100) NOT NULL,
    station_name VARCHAR(255) NOT NULL,
    level VARCHAR(10) NOT NULL,
    mode VARCHAR(10) NOT NULL DEFAULT 'measured',
    started_by BIGINT NULL,
    started_at BIGINT NOT NULL,
    closed_by BIGINT NULL,
    closed_at BIGINT NULL,
    INDEX sop_runs_station (ews_type, station_code, level, closed_at),
    INDEX sop_runs_time (started_at),
    FOREIGN KEY (started_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sop_checks (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    run_id BIGINT NOT NULL,
    step_id BIGINT NOT NULL,
    step_title VARCHAR(255) NOT NULL,
    checked_by BIGINT NULL,
    checked_at BIGINT NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    UNIQUE KEY sop_checks_step (run_id, step_id),
    FOREIGN KEY (run_id) REFERENCES sop_runs(id) ON DELETE CASCADE,
    FOREIGN KEY (checked_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
