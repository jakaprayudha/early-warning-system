-- Web Push aplikasi mobile (app/push.php) dan peringatan dini dari prediksi (app/forecast_alerts.php).

-- Langganan push per perangkat/browser. Endpoint disimpan utuh; endpoint_hash untuk kunci unik.
CREATE TABLE IF NOT EXISTS push_subscriptions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    endpoint TEXT NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    p256dh VARCHAR(255) NOT NULL,
    auth_secret VARCHAR(64) NOT NULL,
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    last_sent_at BIGINT NULL,
    failures INT NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE KEY push_subscriptions_endpoint (endpoint_hash),
    INDEX push_subscriptions_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Level prediksi terakhir yang sudah diberitahukan per stasiun, agar satu kenaikan prediksi hanya dikirim sekali.
CREATE TABLE IF NOT EXISTS forecast_alert_state (
    ews_type VARCHAR(20) NOT NULL,
    station_code VARCHAR(100) NOT NULL,
    notified_level VARCHAR(10) NOT NULL DEFAULT 'normal',
    notified_at BIGINT NOT NULL DEFAULT 0,
    target_at BIGINT NULL,
    predicted_level VARCHAR(10) NOT NULL DEFAULT 'normal',
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (ews_type, station_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
