-- Skema MySQL / MariaDB aplikasi Early Warning System.
-- Dipasang otomatis oleh aplikasi saat database kosong (lihat db() di app/bootstrap.php),
-- atau manual:  mysql -u USER -p NAMA_DB < database/mysql_schema.sql
-- Butuh MySQL 8.0.16+ atau MariaDB 10.4+ (CHECK constraint & default ekspresi untuk TEXT).
-- Waktu disimpan sebagai Unix timestamp (BIGINT), sama seperti versi SQLite sebelumnya.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(191) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at BIGINT NOT NULL,
    role VARCHAR(40) NOT NULL DEFAULT 'observer'
        CHECK (role IN ('system_admin', 'master_data_manager', 'operator', 'observer', 'field_officer')),
    status VARCHAR(20) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    token_hash VARCHAR(128) NOT NULL PRIMARY KEY,
    user_id BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    INDEX password_reset_tokens_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS regions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    parent_id BIGINT NULL,
    created_at BIGINT NOT NULL,
    admin_level VARCHAR(40) NOT NULL DEFAULT 'other',
    timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Jakarta',
    FOREIGN KEY (parent_id) REFERENCES regions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_regions (
    user_id BIGINT NOT NULL,
    region_id BIGINT NOT NULL,
    PRIMARY KEY (user_id, region_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_ews (
    user_id BIGINT NOT NULL,
    ews_code VARCHAR(20) NOT NULL CHECK (ews_code IN ('weather', 'river', 'tide', 'tornado')),
    PRIMARY KEY (user_id, ews_code),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hazard_types (
    code VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    icon VARCHAR(32) NOT NULL DEFAULT '',
    color VARCHAR(16) NOT NULL DEFAULT '#27856E',
    default_unit VARCHAR(32) NOT NULL DEFAULT '',
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hazard_type_audit_log (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    hazard_code VARCHAR(64) NOT NULL,
    actor_id BIGINT NULL,
    action VARCHAR(20) NOT NULL CHECK (action IN ('created', 'updated', 'deleted')),
    old_values TEXT NOT NULL DEFAULT (''),
    new_values TEXT NOT NULL DEFAULT (''),
    reason TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS access_audit_log (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT NULL,
    target_user_id BIGINT NULL,
    action VARCHAR(100) NOT NULL,
    details TEXT NOT NULL,
    reason TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    INDEX access_audit_log_time (created_at),
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS monitoring_locations (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    region_id BIGINT NOT NULL,
    location_type VARCHAR(40) NOT NULL DEFAULT 'station',
    latitude DOUBLE NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude DOUBLE NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    elevation_m DOUBLE NULL,
    vertical_datum VARCHAR(100) NOT NULL DEFAULT '',
    geometry_geojson MEDIUMTEXT NOT NULL DEFAULT (''),
    managed_by VARCHAR(255) NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT (''),
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    INDEX monitoring_locations_region (region_id),
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS location_hazards (
    location_id BIGINT NOT NULL,
    hazard_code VARCHAR(64) NOT NULL,
    PRIMARY KEY (location_id, hazard_code),
    FOREIGN KEY (location_id) REFERENCES monitoring_locations(id) ON DELETE CASCADE,
    FOREIGN KEY (hazard_code) REFERENCES hazard_types(code) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parameters (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    hazard_code VARCHAR(64) NOT NULL,
    unit VARCHAR(32) NOT NULL DEFAULT '',
    aggregation VARCHAR(20) NOT NULL DEFAULT 'instant'
        CHECK (aggregation IN ('instant', 'avg', 'sum', 'max', 'min', 'rate')),
    aggregation_minutes INT NOT NULL DEFAULT 0 CHECK (aggregation_minutes BETWEEN 0 AND 10080),
    description TEXT NOT NULL DEFAULT (''),
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (hazard_code) REFERENCES hazard_types(code) ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sensors (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    sensor_type VARCHAR(40) NOT NULL,
    location_id BIGINT NOT NULL,
    parameter VARCHAR(255) NOT NULL,
    unit VARCHAR(32) NOT NULL DEFAULT '',
    protocol VARCHAR(20) NOT NULL DEFAULT 'manual',
    endpoint VARCHAR(1000) NOT NULL DEFAULT '',
    technical_contact VARCHAR(255) NOT NULL DEFAULT '',
    expected_interval_minutes INT NOT NULL DEFAULT 15 CHECK (expected_interval_minutes BETWEEN 1 AND 10080),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'maintenance', 'inactive')),
    last_heartbeat_at BIGINT NULL,
    last_data_at BIGINT NULL,
    `last_value` VARCHAR(255) NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT (''),
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    parameter_id BIGINT NULL,
    INDEX sensors_location (location_id),
    FOREIGN KEY (location_id) REFERENCES monitoring_locations(id) ON DELETE RESTRICT,
    FOREIGN KEY (parameter_id) REFERENCES parameters(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sensor_specs (
    sensor_id BIGINT NOT NULL PRIMARY KEY,
    manufacturer VARCHAR(255) NOT NULL DEFAULT '',
    model VARCHAR(255) NOT NULL DEFAULT '',
    serial_number VARCHAR(255) NOT NULL DEFAULT '',
    range_min VARCHAR(255) NOT NULL DEFAULT '',
    range_max VARCHAR(255) NOT NULL DEFAULT '',
    accuracy VARCHAR(255) NOT NULL DEFAULT '',
    resolution VARCHAR(255) NOT NULL DEFAULT '',
    sampling_rate VARCHAR(255) NOT NULL DEFAULT '',
    power_supply VARCHAR(255) NOT NULL DEFAULT '',
    operating_temp VARCHAR(255) NOT NULL DEFAULT '',
    ip_rating VARCHAR(255) NOT NULL DEFAULT '',
    firmware VARCHAR(255) NOT NULL DEFAULT '',
    installed_on VARCHAR(32) NOT NULL DEFAULT '',
    last_calibrated_on VARCHAR(32) NOT NULL DEFAULT '',
    next_calibration_on VARCHAR(32) NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT (''),
    updated_by BIGINT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS thresholds (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    parameter_id BIGINT NOT NULL,
    region_id BIGINT NOT NULL,
    location_id BIGINT NULL,
    severity VARCHAR(20) NOT NULL CHECK (severity IN ('watch', 'alert', 'warning')),
    operator VARCHAR(4) NOT NULL CHECK (operator IN ('>', '>=', '<', '<=')),
    value DOUBLE NOT NULL,
    reset_value DOUBLE NULL,
    persistence_minutes INT NOT NULL DEFAULT 0 CHECK (persistence_minutes BETWEEN 0 AND 10080),
    priority INT NOT NULL DEFAULT 50 CHECK (priority BETWEEN 1 AND 100),
    valid_from VARCHAR(10) NOT NULL,
    valid_until VARCHAR(10) NULL,
    version INT NOT NULL DEFAULT 1,
    supersedes_id BIGINT NULL,
    approval_status VARCHAR(20) NOT NULL DEFAULT 'draft'
        CHECK (approval_status IN ('draft', 'pending', 'approved', 'rejected', 'superseded', 'retired')),
    notes TEXT NOT NULL DEFAULT (''),
    created_by BIGINT NULL,
    decided_by BIGINT NULL,
    decided_at BIGINT NULL,
    decision_reason TEXT NOT NULL DEFAULT (''),
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    INDEX thresholds_parameter (parameter_id),
    FOREIGN KEY (parameter_id) REFERENCES parameters(id) ON DELETE RESTRICT,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE RESTRICT,
    FOREIGN KEY (location_id) REFERENCES monitoring_locations(id) ON DELETE RESTRICT,
    FOREIGN KEY (supersedes_id) REFERENCES thresholds(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_rules (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    hazard_code VARCHAR(64) NOT NULL,
    region_id BIGINT NOT NULL,
    severity VARCHAR(20) NOT NULL CHECK (severity IN ('watch', 'alert', 'warning')),
    combine_mode VARCHAR(10) NOT NULL DEFAULT 'all' CHECK (combine_mode IN ('all', 'any')),
    recipient_group VARCHAR(255) NOT NULL,
    channels VARCHAR(255) NOT NULL,
    repeat_interval_minutes INT NOT NULL DEFAULT 0 CHECK (repeat_interval_minutes BETWEEN 0 AND 10080),
    ack_timeout_minutes INT NOT NULL DEFAULT 30 CHECK (ack_timeout_minutes BETWEEN 1 AND 10080),
    active_from VARCHAR(10) NULL,
    active_until VARCHAR(10) NULL,
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    notes TEXT NOT NULL DEFAULT (''),
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (hazard_code) REFERENCES hazard_types(code) ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_rule_conditions (
    rule_id BIGINT NOT NULL,
    threshold_id BIGINT NOT NULL,
    PRIMARY KEY (rule_id, threshold_id),
    FOREIGN KEY (rule_id) REFERENCES alert_rules(id) ON DELETE CASCADE,
    FOREIGN KEY (threshold_id) REFERENCES thresholds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_rule_escalations (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    rule_id BIGINT NOT NULL,
    after_minutes INT NOT NULL CHECK (after_minutes BETWEEN 1 AND 10080),
    recipient_group VARCHAR(255) NOT NULL,
    channels VARCHAR(255) NOT NULL,
    INDEX alert_rule_escalations_rule (rule_id),
    FOREIGN KEY (rule_id) REFERENCES alert_rules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recipient_groups (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(191) NOT NULL UNIQUE,
    description TEXT NOT NULL DEFAULT (''),
    region_id BIGINT NOT NULL,
    hazard_code VARCHAR(64) NULL,
    channels VARCHAR(255) NOT NULL,
    active_from VARCHAR(10) NULL,
    active_until VARCHAR(10) NULL,
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE RESTRICT,
    FOREIGN KEY (hazard_code) REFERENCES hazard_types(code) ON UPDATE CASCADE ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recipient_members (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT NOT NULL,
    name VARCHAR(255) NOT NULL,
    position VARCHAR(255) NOT NULL DEFAULT '',
    email VARCHAR(255) NOT NULL DEFAULT '',
    phone VARCHAR(64) NOT NULL DEFAULT '',
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    INDEX recipient_members_group (group_id),
    FOREIGN KEY (group_id) REFERENCES recipient_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_events (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    hazard_type VARCHAR(64) NOT NULL,
    region_id BIGINT NOT NULL,
    location_name VARCHAR(255) NOT NULL,
    severity VARCHAR(20) NOT NULL CHECK (severity IN ('watch', 'alert', 'warning')),
    trigger_indicator VARCHAR(255) NOT NULL,
    trigger_value VARCHAR(255) NOT NULL,
    threshold_value VARCHAR(255) NOT NULL DEFAULT '',
    source_label VARCHAR(255) NOT NULL DEFAULT '',
    handling_status VARCHAR(20) NOT NULL DEFAULT 'open' CHECK (handling_status IN ('open', 'closed')),
    acknowledged_by BIGINT NULL,
    acknowledged_at BIGINT NULL,
    assigned_to BIGINT NULL,
    created_by BIGINT NULL,
    started_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    close_reason TEXT NOT NULL DEFAULT (''),
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    rule_id BIGINT NULL,
    location_id BIGINT NULL,
    INDEX alert_events_status_region (handling_status, region_id, started_at),
    INDEX alert_events_hazard_severity (hazard_type, severity, started_at),
    INDEX alert_events_rule_location (rule_id, location_id, handling_status),
    FOREIGN KEY (hazard_type) REFERENCES hazard_types(code) ON UPDATE CASCADE ON DELETE RESTRICT,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE RESTRICT,
    FOREIGN KEY (acknowledged_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (rule_id) REFERENCES alert_rules(id) ON DELETE SET NULL,
    FOREIGN KEY (location_id) REFERENCES monitoring_locations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_event_log (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT NOT NULL,
    actor_id BIGINT NULL,
    action VARCHAR(100) NOT NULL,
    details TEXT NOT NULL DEFAULT (''),
    created_at BIGINT NOT NULL,
    INDEX alert_event_log_event_time (event_id, created_at),
    FOREIGN KEY (event_id) REFERENCES alert_events(id) ON DELETE CASCADE,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_log (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT NOT NULL,
    stage VARCHAR(40) NOT NULL,
    channel VARCHAR(20) NOT NULL,
    recipient_name VARCHAR(255) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL CHECK (status IN ('pending', 'sent', 'failed', 'skipped')),
    error TEXT NOT NULL DEFAULT (''),
    attempts INT NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    UNIQUE INDEX notification_log_unique (event_id, stage, channel, address),
    FOREIGN KEY (event_id) REFERENCES alert_events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS integration_tokens (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    token_hash VARCHAR(128) NOT NULL UNIQUE,
    token_prefix VARCHAR(32) NOT NULL,
    region_id BIGINT NOT NULL,
    is_active TINYINT NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    last_used_at BIGINT NULL,
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    FOREIGN KEY (region_id) REFERENCES regions(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sensor_ingest_config (
    sensor_id BIGINT NOT NULL PRIMARY KEY,
    valid_min DOUBLE NULL,
    valid_max DOUBLE NULL,
    late_after_minutes INT NOT NULL DEFAULT 60 CHECK (late_after_minutes BETWEEN 1 AND 10080),
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sensor_readings (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sensor_id BIGINT NOT NULL,
    value DOUBLE NULL,
    raw_value TEXT NOT NULL DEFAULT (''),
    source_ts BIGINT NULL,
    received_at BIGINT NOT NULL,
    status VARCHAR(20) NOT NULL CHECK (status IN ('accepted', 'late', 'duplicate', 'invalid', 'out_of_range')),
    note TEXT NOT NULL DEFAULT (''),
    channel VARCHAR(10) NOT NULL CHECK (channel IN ('api', 'manual', 'csv')),
    token_id BIGINT NULL,
    INDEX sensor_readings_sensor (sensor_id, source_ts),
    INDEX sensor_readings_received (received_at),
    FOREIGN KEY (sensor_id) REFERENCES sensors(id) ON DELETE CASCADE,
    FOREIGN KEY (token_id) REFERENCES integration_tokens(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan aplikasi dari menu (Integrasi email, dll.); sama dengan database/migrations/20261205_01_app_settings.sql.
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL,
    is_secret TINYINT(1) NOT NULL DEFAULT 0,
    updated_by BIGINT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notifikasi email per sensor EWS; sama dengan database/migrations/20261205_02_email_alerts.sql.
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

INSERT IGNORE INTO hazard_types (code, name, description, icon, color, default_unit, is_active, created_at, updated_at) VALUES
    ('weather', 'Cuaca', 'Cuaca ekstrem dan kondisi meteorologi.', '☁', '#3986C6', 'mm/jam', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
    ('tornado', 'Tornado', 'Angin puting beliung dan pusaran angin.', '↻', '#8C63B8', 'km/jam', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
    ('river_flood', 'Banjir sungai', 'Kenaikan muka air dan luapan sungai.', '≋', '#D18A32', 'cm', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
    ('coastal_tide', 'Pasang surut pantai/muara', 'Pasang tinggi dan genangan pesisir atau muara.', '≈', '#278F91', 'm', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

SET FOREIGN_KEY_CHECKS = 1;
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


-- Web Push & peringatan dini prediksi (migrasi 20261206_02)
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


-- Laporan lapangan & SOP checklist (migrasi 20261207_01).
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

-- Hulu → hilir antar stasiun sungai (migrasi 20261208_01)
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
