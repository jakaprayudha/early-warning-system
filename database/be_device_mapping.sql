-- Pemetaan sensor aplikasi ke perangkat backend EWS (t_ews.ews_id).
-- Dicocokkan dari koordinat dan jenis bahaya lokasi. Aman dijalankan ulang.
-- Jalankan: sqlite3 storage/db_ews.sqlite < database/be_device_mapping.sql
-- Setelah itu: monitoring memakai ID perangkat ini, dan php bin/sync-ews.php menyimpan datanya.
BEGIN;
UPDATE sensors SET protocol = 'http_api', endpoint = CASE code
    WHEN 'SN-CUA-KANTOR-BPBD'             THEN '26WDS01C'
    WHEN 'SN-SUN-NAGA-TIMBUL'             THEN '26WDS02S'
    WHEN 'SN-PAN-PALUH-KURAU'             THEN '26WDS03P'
    WHEN 'SN-CUA-KARANG-GADING'           THEN '26WDS04C'
    WHEN 'SN-TOR-PATUMBAK-1'              THEN '26WDS05T'
    WHEN 'SN-SUN-DURIN-SERUGUN'           THEN '26WDS06S'
    WHEN 'SN-CUA-KANTOR-CAMAT-SIBOLANGIT' THEN '26WDS07C'
    WHEN 'SN-PAN-PALUH-SIBAJI'            THEN '26WDS08P'
    WHEN 'SN-SUN-RUMAH-GERAT'             THEN '26WDS09S'
    WHEN 'SN-SUN-SELAMAT'                 THEN '26WDS10S'
    WHEN 'SN-TOR-PAYA-BAKUNG'             THEN '26WDS11T'
    WHEN 'SN-TOR-SEI-MENCIRIM'            THEN '26WDS12T'
    WHEN 'SN-TOR-DURIN-TONGGAL'           THEN '26WDS13T'
    WHEN 'SN-TOR-JATI-KESUMA'             THEN '26WDS14T'
END,
    expected_interval_minutes = 5,
    updated_at = strftime('%s', 'now')
WHERE code IN ('SN-CUA-KANTOR-BPBD', 'SN-SUN-NAGA-TIMBUL', 'SN-PAN-PALUH-KURAU', 'SN-CUA-KARANG-GADING',
    'SN-TOR-PATUMBAK-1', 'SN-SUN-DURIN-SERUGUN', 'SN-CUA-KANTOR-CAMAT-SIBOLANGIT', 'SN-PAN-PALUH-SIBAJI',
    'SN-SUN-RUMAH-GERAT', 'SN-SUN-SELAMAT', 'SN-TOR-PAYA-BAKUNG', 'SN-TOR-SEI-MENCIRIM',
    'SN-TOR-DURIN-TONGGAL', 'SN-TOR-JATI-KESUMA');
COMMIT;
