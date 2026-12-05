-- Notifikasi email per sensor EWS (menu Administrasi → Notifikasi email); lihat app/email_alerts.php.
-- Aman dijalankan ulang (IF NOT EXISTS).

-- Tingkat terakhir tiap sensor dan apa yang sudah diberitahukan ke penerima.
CREATE TABLE IF NOT EXISTS email_alert_state (
    sensor_id BIGINT NOT NULL PRIMARY KEY,
    level VARCHAR(20) NOT NULL DEFAULT 'normal',
    level_since BIGINT NOT NULL,
    notified_level VARCHAR(20) NOT NULL DEFAULT 'normal',
    last_alert_level VARCHAR(20) NOT NULL DEFAULT 'normal',
    last_alert_at BIGINT NULL,
    is_offline TINYINT(1) NOT NULL DEFAULT 0,
    latest_value DOUBLE NULL,
    last_reading_at BIGINT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Antrean dan riwayat email (satu baris per penerima), dikirim ulang hingga 3 kali bila gagal.
CREATE TABLE IF NOT EXISTS email_outbox (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    batch_key VARCHAR(120) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    hazard_code VARCHAR(40) NULL,
    sensor_id BIGINT NULL,
    level VARCHAR(20) NULL,
    address VARCHAR(255) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body_text MEDIUMTEXT NOT NULL,
    body_html MEDIUMTEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    error VARCHAR(255) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    sent_at BIGINT NULL,
    UNIQUE KEY email_outbox_batch (batch_key, address),
    INDEX email_outbox_status (status, id),
    INDEX email_outbox_created (created_at),
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
