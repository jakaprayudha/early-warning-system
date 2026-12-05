-- Pengaturan aplikasi yang dikelola dari menu (mis. Integrasi email), menggantikan nilai di .env.
-- Nilai rahasia (mis. password SMTP) disimpan terenkripsi; lihat app/settings.php.
-- Aman dijalankan ulang (IF NOT EXISTS).
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL,
    is_secret TINYINT(1) NOT NULL DEFAULT 0,
    updated_by BIGINT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
