-- Riwayat prediksi EWS per jam (app/forecast.php): dipakai untuk menghitung akurasi prediksi
-- terhadap data aktual. Satu baris = nilai prediksi satu stasiun untuk satu jam sasaran.
CREATE TABLE IF NOT EXISTS ews_forecasts (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ews_type VARCHAR(20) NOT NULL,
    station_code VARCHAR(60) NOT NULL,
    issued_at BIGINT NOT NULL,
    target_at BIGINT NOT NULL,
    value DOUBLE NOT NULL,
    lower_value DOUBLE NOT NULL,
    upper_value DOUBLE NOT NULL,
    model VARCHAR(20) NOT NULL DEFAULT '',
    UNIQUE KEY ews_forecasts_run (ews_type, station_code, issued_at, target_at),
    INDEX ews_forecasts_target (ews_type, station_code, target_at),
    INDEX ews_forecasts_issued (issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
