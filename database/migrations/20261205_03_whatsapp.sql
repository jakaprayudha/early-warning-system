-- Integrasi WhatsApp (Fonnte): antrean & riwayat pesan WA — notifikasi EWS, blast, uji kirim, balasan bot.
CREATE TABLE IF NOT EXISTS wa_outbox (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    batch_key VARCHAR(120) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    hazard_code VARCHAR(40) NULL,
    sensor_id BIGINT NULL,
    level VARCHAR(20) NULL,
    target VARCHAR(64) NOT NULL,
    recipient_name VARCHAR(255) NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    error VARCHAR(255) NOT NULL DEFAULT '',
    provider_id VARCHAR(64) NOT NULL DEFAULT '',
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    sent_at BIGINT NULL,
    UNIQUE KEY wa_outbox_batch (batch_key, target),
    INDEX wa_outbox_status (status, id),
    INDEX wa_outbox_created (created_at),
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
