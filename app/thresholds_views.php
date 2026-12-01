<?php

declare(strict_types=1);

function render_notices(?string $message, ?string $error): void
{
    if ($message !== null) {
        echo '<div class="notice" role="status">' . e($message) . '</div>';
    }
    if ($error !== null) {
        echo '<div class="admin-error" role="alert">' . e($error) . '</div>';
    }
}

function render_select(string $name, array $options, string $selected, bool $required = true): void
{
    echo '<select name="' . e($name) . '"' . ($required ? ' required' : '') . '>';
    foreach ($options as $key => $label) {
        echo '<option value="' . e((string) $key) . '"' . ($selected === (string) $key ? ' selected' : '') . '>' . e((string) $label) . '</option>';
    }
    echo '</select>';
}

function render_parameter_fields(?array $parameter, array $hazards): void
{
    $value = static fn(string $key, string $default = ''): string => $parameter === null
        ? $default
        : (string) ($parameter[$key] ?? $default);
    ?>
    <label>Kode<input name="code" maxlength="40" pattern="[A-Za-z][A-Za-z0-9_\x2D]{1,39}" value="<?= e($value('code')) ?>" placeholder="contoh: rain_1h" <?= $parameter === null ? 'required' : 'disabled' ?>></label>
    <label>Nama parameter<input name="name" maxlength="100" value="<?= e($value('name')) ?>" required></label>
    <label>Jenis bahaya<?php render_select('hazard_code', $hazards, strtolower($value('hazard_code'))); ?></label>
    <label>Satuan<input name="unit" maxlength="24" value="<?= e($value('unit')) ?>" placeholder="mm"></label>
    <label>Agregasi<?php render_select('aggregation', parameter_aggregations(), $value('aggregation', 'instant')); ?></label>
    <label>Jendela agregasi (menit)<input name="aggregation_minutes" type="number" min="0" max="10080" value="<?= e($value('aggregation_minutes', '0')) ?>"></label>
    <label class="hazard-description">Deskripsi<textarea name="description" rows="2" maxlength="500"><?= e($value('description')) ?></textarea></label>
    <label class="check-row"><input type="checkbox" name="is_active" value="1" <?= $parameter === null || (int) $parameter['is_active'] === 1 ? 'checked' : '' ?>> Aktif</label>
    <?php
}

function render_parameters_page(array $user, ?string $message, ?string $error): void
{
    $hazards = array_change_key_case(alert_hazards(true), CASE_LOWER);
    $allHazards = array_change_key_case(alert_hazards(), CASE_LOWER);
    $filter = is_string($_GET['hazard'] ?? null) ? strtolower($_GET['hazard']) : '';
    $parameters = array_values(array_filter(
        list_parameters(),
        static fn(array $p): bool => $filter === '' || strtolower((string) $p['hazard_code']) === $filter
    ));
    $action = '/?page=dashboard&amp;section=parameters';
    $csrf = e(csrf_token());
    ?>
    <div class="hazard-admin">
        <p class="dashboard-message">Parameter adalah variabel terukur (curah hujan, tinggi muka air, dsb.) beserta satuan dan cara agregasinya. Ambang dan aturan merujuk ke parameter ini.</p>
        <?php render_notices($message, $error); ?>
        <?php
        $activeCount = count(array_filter($parameters, static fn(array $p): bool => (int) $p['is_active'] === 1));
        $usedCount = count(array_filter($parameters, static fn(array $p): bool => (int) $p['threshold_count'] > 0));
        ?>
        <div class="sensor-summary threshold-summary">
            <div class="sensor-summary-item approval-tile"><strong><?= count($parameters) ?></strong><span>Parameter</span></div>
            <div class="sensor-summary-item approval-tile approval-tile-approved"><strong><?= $activeCount ?></strong><span>Aktif</span></div>
            <div class="sensor-summary-item approval-tile approval-tile-pending"><strong><?= $usedCount ?></strong><span>Punya ambang</span></div>
            <div class="sensor-summary-item approval-tile approval-tile-rejected"><strong><?= count($parameters) - $activeCount ?></strong><span>Nonaktif</span></div>
        </div>
        <section class="panel hazard-create-panel">
            <details class="create-details">
            <summary><span>+ Tambah parameter</span></summary>
            <form class="hazard-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="create_parameter">
                <?php render_parameter_fields(null, $hazards); ?>
                <label class="hazard-reason">Alasan perubahan<input name="reason" maxlength="500" required placeholder="Dasar penambahan parameter"></label>
                <button class="save-button" type="submit">Tambah parameter</button>
            </form>
            </details>
        </section>
        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">KATALOG</p><h2>Parameter <span><?= count($parameters) ?></span></h2></div></div>
            <form class="location-filter" method="get" action="/">
                <input type="hidden" name="page" value="dashboard"><input type="hidden" name="section" value="parameters">
                <select name="hazard" aria-label="Jenis bahaya"><option value="">Semua bahaya</option><?php foreach ($allHazards as $code => $name): ?><option value="<?= e((string) $code) ?>" <?= $filter === $code ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select>
                <button class="save-button" type="submit">Terapkan</button>
            </form>
            <?php if ($parameters === []): ?><p class="scope-hint">Belum ada parameter.</p><?php endif; ?>
            <div class="parameter-grid">
            <?php foreach ($parameters as $parameter): $on = (int) $parameter['is_active'] === 1; ?>
                <article class="parameter-card<?= $on ? '' : ' is-off' ?>">
                    <header class="parameter-head">
                        <span class="parameter-icon"><?= e(mb_strtoupper(mb_substr((string) $parameter['name'], 0, 1))) ?></span>
                        <div>
                            <span class="threshold-hazard"><?= e($parameter['hazard_name']) ?></span>
                            <h3><?= e($parameter['name']) ?></h3>
                            <code><?= e($parameter['code']) ?></code>
                        </div>
                        <span class="status-pill <?= $on ? 'approval-approved' : 'approval-draft' ?>"><?= $on ? 'Aktif' : 'Nonaktif' ?></span>
                    </header>
                    <div class="parameter-chips">
                        <span class="chip-unit"><?= e($parameter['unit'] !== '' ? $parameter['unit'] : 'tanpa satuan') ?></span>
                        <span><?= e(parameter_aggregations()[$parameter['aggregation']]) ?><?= (int) $parameter['aggregation_minutes'] > 0 ? ' · ' . (int) $parameter['aggregation_minutes'] . ' mnt' : '' ?></span>
                        <span><?= (int) $parameter['threshold_count'] ?> ambang</span>
                    </div>
                    <?php if ($parameter['description'] !== ''): ?><p class="parameter-desc"><?= e($parameter['description']) ?></p><?php endif; ?>
                    <details class="edit-details">
                        <summary>Ubah parameter</summary>
                        <form id="parameter-<?= (int) $parameter['id'] ?>" class="hazard-form" method="post" action="<?= $action ?>">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="update_parameter">
                            <input type="hidden" name="parameter_id" value="<?= (int) $parameter['id'] ?>">
                            <?php render_parameter_fields($parameter, $allHazards); ?>
                            <label class="hazard-reason">Alasan perubahan<input name="reason" maxlength="500" required></label>
                        </form>
                        <div class="hazard-form-actions">
                            <button class="save-button" type="submit" form="parameter-<?= (int) $parameter['id'] ?>">Simpan perubahan</button>
                            <form class="hazard-delete-form" method="post" action="<?= $action ?>">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="delete_parameter">
                                <input type="hidden" name="parameter_id" value="<?= (int) $parameter['id'] ?>">
                                <input name="reason" maxlength="500" required placeholder="Alasan hapus" aria-label="Alasan hapus">
                                <button class="danger-button" type="submit">Hapus</button>
                            </form>
                        </div>
                    </details>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
    </div>
    <?php
}

function render_threshold_fields(?array $t, array $parameters, array $labels, array $locations): void
{
    $value = static fn(string $key, string $default = ''): string => $t === null ? $default : (string) ($t[$key] ?? $default);
    $paramOptions = [];
    foreach ($parameters as $p) {
        if ((int) $p['is_active'] === 1 || ($t !== null && (int) $t['parameter_id'] === (int) $p['id'])) {
            $paramOptions[$p['id']] = $p['hazard_name'] . ' — ' . $p['name'] . ($p['unit'] !== '' ? ' (' . $p['unit'] . ')' : '');
        }
    }
    $locOptions = ['' => 'Seluruh wilayah'];
    foreach ($locations as $l) {
        $locOptions[$l['id']] = $l['name'];
    }
    ?>
    <label>Parameter<?php render_select('parameter_id', $paramOptions, $value('parameter_id')); ?></label>
    <label>Wilayah<select name="region_id" required><option value="">Pilih wilayah</option><?php render_region_options($labels, $t === null ? null : (int) $t['region_id']); ?></select></label>
    <label>Lokasi (opsional)<?php render_select('location_id', $locOptions, $value('location_id'), false); ?></label>
    <label>Tingkat<?php render_select('severity', alert_severities(), $value('severity', 'watch')); ?></label>
    <label>Operator<?php render_select('operator', threshold_operators(), $value('operator', '>=')); ?></label>
    <label>Nilai ambang<input name="value" type="number" step="any" value="<?= e($value('value')) ?>" required></label>
    <label>Nilai reset (histeresis)<input name="reset_value" type="number" step="any" value="<?= e($value('reset_value')) ?>" placeholder="opsional"></label>
    <label>Persistensi (menit)<input name="persistence_minutes" type="number" min="0" max="10080" value="<?= e($value('persistence_minutes', '0')) ?>"></label>
    <label>Prioritas (1–100)<input name="priority" type="number" min="1" max="100" value="<?= e($value('priority', '50')) ?>"></label>
    <label>Berlaku mulai<input name="valid_from" type="date" value="<?= e($value('valid_from', date('Y-m-d'))) ?>" required></label>
    <label>Berlaku sampai<input name="valid_until" type="date" value="<?= e($value('valid_until')) ?>"></label>
    <label class="hazard-description">Catatan<textarea name="notes" rows="2" maxlength="500"><?= e($value('notes')) ?></textarea></label>
    <?php
}

function render_threshold_state_form(string $action, int $id, string $label, string $class, string $csrf, string $target): void
{
    ?>
    <form class="threshold-action" method="post" action="<?= $target ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="<?= e($action) ?>">
        <input type="hidden" name="threshold_id" value="<?= $id ?>">
        <input name="reason" maxlength="500" required placeholder="Alasan / catatan" aria-label="Alasan">
        <button class="<?= e($class) ?>" type="submit"><?= e($label) ?></button>
    </form>
    <?php
}

function render_river_device_configs(array $user, string $csrf, string $action): void
{
    if (!function_exists('river_stations')) {
        return;
    }
    $riverStations = river_stations($user);
    if ($riverStations === []) {
        return;
    }
    $fmtCm = static fn(mixed $mm): string => is_numeric($mm)
        ? number_format((float) $mm / 10, 1, ',', '.') . ' cm'
        : '—';
    ?>
    <section class="hazard-types-section river-config-section">
        <div class="section-heading">
            <div>
                <p class="eyebrow">KONFIGURASI PER ALAT · BE &amp; ESP32</p>
                <h2>Ambang EWS Sungai <span><?= count($riverStations) ?></span></h2>
                <p class="section-note">Setiap alat diatur terpisah (dalam mm). Saat disimpan, BE langsung memperbarui MariaDB, mengirim MQTT <code>CONFIG_UPDATE</code>, dan me-restart ESP32 otomatis.</p>
            </div>
        </div>
        <div class="river-config-grid">
        <?php foreach ($riverStations as $station):
            $code = (string) $station['code'];
            $cfg = is_array($station['be_config'] ?? null) ? $station['be_config'] : [];
            $ver = $cfg['config_version'] ?? null;
            $hasThresholds = is_numeric($cfg['threshold_waspada_mm'] ?? null)
                && is_numeric($cfg['threshold_siaga_mm'] ?? null)
                && is_numeric($cfg['threshold_awas_mm'] ?? null);
            $val = static fn(string $key, string $default = ''): string => isset($cfg[$key]) && $cfg[$key] !== null
                ? (string) $cfg[$key]
                : $default;
            ?>
            <article class="threshold-card river-config-card" id="river-device-<?= e($code) ?>">
                <header class="threshold-head">
                    <div class="threshold-rule">
                        <span class="threshold-hazard">EWS SUNGAI · <code><?= e($code) ?></code></span>
                        <h3><?= e((string) $station['name']) ?></h3>
                        <p class="section-note"><?= e((string) ($station['region_label'] ?? $station['region_name'] ?? '')) ?></p>
                    </div>
                    <div class="threshold-badges">
                        <?php if ($hasThresholds): ?>
                            <span class="status-pill approval-approved">Tersinkron BE</span>
                        <?php else: ?>
                            <span class="status-pill approval-pending">Belum diatur di BE</span>
                        <?php endif; ?>
                        <span class="version-chip"><?= $ver !== null ? 'v' . (int) $ver : 'v0' ?></span>
                    </div>
                </header>
                <?php if ($hasThresholds): ?>
                    <div class="parameter-chips">
                        <span class="chip-unit">Waspada: <?= e($fmtCm($cfg['threshold_waspada_mm'])) ?></span>
                        <span class="chip-unit">Siaga: <?= e($fmtCm($cfg['threshold_siaga_mm'])) ?></span>
                        <span class="chip-unit">Awas: <?= e($fmtCm($cfg['threshold_awas_mm'])) ?></span>
                    </div>
                <?php endif; ?>
                <form class="hazard-form" method="post" action="<?= $action ?>">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="save_river_device_config">
                    <input type="hidden" name="code" value="<?= e($code) ?>">
                    <label>Tinggi sensor ke dasar sungai (mm)<input name="radar_to_riverbed_mm" type="number" min="1" step="1" value="<?= e($val('radar_to_riverbed_mm')) ?>" placeholder="contoh: 6502" required></label>
                    <label>Ambang Waspada (mm)<input name="threshold_waspada_mm" type="number" min="1" step="1" value="<?= e($val('threshold_waspada_mm')) ?>" placeholder="contoh: 2000" required></label>
                    <label>Ambang Siaga (mm)<input name="threshold_siaga_mm" type="number" min="1" step="1" value="<?= e($val('threshold_siaga_mm')) ?>" placeholder="contoh: 2500" required></label>
                    <label>Ambang Awas (mm)<input name="threshold_awas_mm" type="number" min="1" step="1" value="<?= e($val('threshold_awas_mm')) ?>" placeholder="contoh: 3000" required></label>
                    <label>Histeresis alarm (mm)<input name="alarm_hysteresis_mm" type="number" min="1" step="1" value="<?= e($val('alarm_hysteresis_mm', '100')) ?>" placeholder="contoh: 100" required></label>
                    <label>Laju naik peringatan (mm/menit)<input name="rise_rate_alert_mm_min" type="number" min="1" step="1" value="<?= e($val('rise_rate_alert_mm_min', '50')) ?>" placeholder="contoh: 50" required></label>
                    <details class="edit-details river-advanced-details">
                        <summary>Pengaturan lanjutan sensor &amp; filter (opsional)</summary>
                        <div class="hazard-form">
                            <label>Jarak radar minimum valid (mm)<input name="radar_min_valid_mm" type="number" min="1" step="1" value="<?= e($val('radar_min_valid_mm')) ?>" placeholder="opsional"></label>
                            <label>Batas lonjakan radar (mm)<input name="radar_max_step_mm" type="number" min="1" step="1" value="<?= e($val('radar_max_step_mm')) ?>" placeholder="opsional"></label>
                            <label>Konfirmasi lonjakan (sampel)<input name="spike_confirm_count" type="number" min="1" step="1" value="<?= e($val('spike_confirm_count')) ?>" placeholder="opsional"></label>
                            <input type="hidden" name="rtc_stores_wib" value="0">
                            <label class="check-row"><input type="checkbox" name="rtc_stores_wib" value="1" <?= !isset($cfg['rtc_stores_wib']) || $cfg['rtc_stores_wib'] ? 'checked' : '' ?>> RTC menyimpan waktu WIB</label>
                        </div>
                    </details>
                    <label class="hazard-reason">Alasan perubahan<input name="reason" maxlength="500" required placeholder="Misal: Kalibrasi ambang banjir pos <?= e($code) ?>"></label>
                    <button class="save-button" type="submit">Simpan ke BE &amp; Restart ESP32</button>
                </form>
            </article>
        <?php endforeach; ?>
        </div>
    </section>
    <?php
}

function render_thresholds_page(array $user, ?string $message, ?string $error): void
{
    $action = '/?page=dashboard&amp;section=thresholds';
    $csrf = e(csrf_token());
    ?>
    <div class="hazard-admin">
        <?php render_notices($message, $error); ?>
        <?php render_river_device_configs($user, $csrf, $action); ?>
    </div>
    <?php
}
