<?php
declare(strict_types=1);

function render_email_alerts_page(array $user, ?string $message, ?string $error): void
{
    try {
        db()->query('SELECT 1 FROM email_alert_state LIMIT 1');
        db()->query('SELECT 1 FROM email_outbox LIMIT 1');
        db()->query('SELECT 1 FROM app_settings LIMIT 1');
    } catch (PDOException $missing) {
        if ((int) ($missing->errorInfo[1] ?? 0) !== 1146) {
            throw $missing;
        }
        echo '<div class="hazard-admin"><div class="admin-error" role="alert">Tabel notifikasi belum ada di database ini. Jalankan migrasi di server: <code>php bin/migrate.php</code>, lalu muat ulang halaman.</div></div>';

        return;
    }
    $config = email_alert_config();
    $hazards = email_alert_hazards();
    $levels = email_alert_levels();
    $groups = email_alert_recipient_groups();
    $smtp = mail_settings();
    $wa = wa_settings();
    $waReady = $wa['token'] !== '';
    $waStats = wa_stats(time() - 86400);
    $states = email_alert_current_states();
    $stats = email_alert_stats(time() - 86400);
    $history = email_alert_history(25);
    $lastRun = json_decode((string) settings_value('notify.last_run'), true);
    $action = '/?page=dashboard&amp;section=notifications';
    $csrf = e(csrf_token());

    $sensorsByHazard = [];
    foreach (email_alert_sensors() as $sensor) {
        $hazard = email_alert_hazard_of((string) $sensor['param_code']);
        if ($hazard !== null) {
            $sensorsByHazard[$hazard][] = $sensor;
        }
    }
    $kinds = [
        'up' => 'Naik tingkat', 'down' => 'Turun tingkat', 'normal' => 'Kembali normal',
        'offline' => 'Sensor tidak mengirim', 'online' => 'Sensor kembali', 'digest' => 'Ringkasan harian',
        'forecast' => 'Peringatan dini (prediksi)',
    ];
    $pushDevices = push_subscription_count();
    $forecastRun = json_decode((string) settings_value('notify.forecast_last_run'), true);
    $statusLabels = ['sent' => ['Terkirim', 'approval-approved'], 'pending' => ['Antre', 'approval-pending'], 'failed' => ['Gagal', 'approval-rejected'], 'skipped' => ['Tanpa penerima', 'approval-draft']];
    ?>
    <div class="hazard-admin notify-settings">
        <p class="dashboard-message">Email, WhatsApp, dan/atau push aplikasi mobile otomatis ketika nilai sensor EWS melewati ambang (Waspada, Siaga, Awas), turun kembali, atau sensor berhenti mengirim data. Tingkat dihitung dari ambang yang disetujui di menu Ambang &amp; persetujuan — sama dengan warna di halaman monitoring — dan diperiksa setiap kali data tersinkron (tiap menit).</p>
        <?php render_notices($message, $error); ?>

        <section class="panel notify-status">
            <div class="notify-status-main">
                <span class="mail-status-label">Status notifikasi</span>
                <span class="status-pill <?= $config['enabled'] ? 'approval-approved' : 'approval-draft' ?>"><?= $config['enabled'] ? 'Aktif' : 'Nonaktif' ?></span>
            </div>
            <dl>
                <div><dt>Kanal</dt><dd><?= e(implode(' + ', array_filter([$config['email_enabled'] ? 'Email' : null, $config['wa_enabled'] ? 'WhatsApp' : null, $config['push_enabled'] ? 'Push' : null])) ?: 'Tidak ada') ?></dd></div>
                <div><dt>Perangkat push</dt><dd><?= $pushDevices ?> perangkat</dd></div>
                <div><dt>Terkirim 24 jam</dt><dd><?= (int) $stats['sent'] ?> email · <?= (int) $waStats['sent'] ?> WA</dd></div>
                <div><dt>Antre / gagal</dt><dd><?= (int) $stats['pending'] ?> / <?= (int) $stats['failed'] ?></dd></div>
                <div><dt>Pemeriksaan terakhir</dt><dd><?= is_array($lastRun) && isset($lastRun['at']) ? e(email_alert_time((int) $lastRun['at'])) : 'Belum pernah' ?></dd></div>
            </dl>
        </section>
        <?php if ($config['email_enabled'] && $smtp['source'] === 'none'): ?>
            <div class="admin-error" role="alert">Server email belum diatur, sehingga email tidak dapat dikirim. Atur di menu <a href="/?page=dashboard&amp;section=email">Integrasi email</a>.</div>
        <?php endif; ?>
        <?php if ($config['wa_enabled'] && !$waReady): ?>
            <div class="admin-error" role="alert">Kanal WhatsApp aktif tetapi token Fonnte belum diatur. Atur di menu <a href="/?page=dashboard&amp;section=whatsapp">Integrasi WhatsApp</a>.</div>
        <?php endif; ?>

        <form class="notify-form" method="post" action="<?= $action ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="save">

            <section class="panel hazard-create-panel">
                <label class="notify-master"><input type="checkbox" name="enabled" value="1" <?= $config['enabled'] ? 'checked' : '' ?>>
                    <span><strong>Aktifkan notifikasi peringatan EWS</strong><small>Saat pertama diaktifkan, tingkat setiap sensor dicatat dulu tanpa mengirim pesan; pesan dikirim mulai perubahan berikutnya.</small></span></label>
                <div class="notify-channels">
                    <label><input type="checkbox" name="email_enabled" value="1" <?= $config['email_enabled'] ? 'checked' : '' ?>>
                        <span><strong>✉ Email</strong><small><?= $smtp['source'] === 'none' ? 'Server email belum diatur' : e($smtp['host']) ?></small></span></label>
                    <label><input type="checkbox" name="wa_enabled" value="1" <?= $config['wa_enabled'] ? 'checked' : '' ?>>
                        <span><strong>💬 WhatsApp</strong><small><?= $waReady ? 'Fonnte terhubung · nomor dari anggota kelompok + nomor tambahan' : 'Token Fonnte belum diatur' ?></small></span></label>
                    <label><input type="checkbox" name="push_enabled" value="1" <?= $config['push_enabled'] ? 'checked' : '' ?>>
                        <span><strong>📱 Push aplikasi mobile</strong><small><?= $pushDevices ?> perangkat berlangganan · ke pengguna yang mengaktifkan pemberitahuan di aplikasi dan boleh melihat stasiunnya. Tetap berjalan walau email/WA nonaktif.</small></span></label>
                </div>
            </section>

            <section class="hazard-types-section">
                <div class="section-heading"><div><p class="eyebrow">PER JENIS EWS</p><h2>Penerima &amp; batas tingkat</h2></div></div>
                <div class="notify-hazards">
                    <?php foreach ($hazards as $code => $hazard):
                        $h = $config['hazards'][$code];
                        $sensors = $sensorsByHazard[$code] ?? [];
                        $recipientCount = count(email_alert_recipients($h));
                        $waCount = count(wa_alert_recipients($h));
                        $first = $sensors[0] ?? null;
                        $thresholds = $first === null ? [] : email_alert_sensor_thresholds($first, $code);
                        $usesDefault = $code === 'weather' && $first !== null
                            && email_alert_thresholds('rain_1h', (int) $first['location_id'], (int) $first['region_id']) === [];
                        ?>
                        <article class="panel notify-hazard">
                            <header>
                                <label class="notify-toggle"><input type="checkbox" name="hazards[<?= e($code) ?>][enabled]" value="1" <?= $h['enabled'] ? 'checked' : '' ?>>
                                    <strong><?= e($hazard['label']) ?></strong></label>
                                <span class="notify-count"><?= count($sensors) ?> sensor · <?= $recipientCount ?> email · <?= $waCount ?> WA</span>
                            </header>
                            <p class="notify-thresholds"><?= e($hazard['what']) ?>: <?= e(email_alert_threshold_text($thresholds, $hazard['unit'])) ?>
                                <?php if ($usesDefault): ?><br><small>Ambang bawaan kategori hujan per jam BMKG (belum ada ambang curah hujan yang disetujui). Ubah lewat menu Ambang &amp; persetujuan.</small><?php endif; ?>
                                <?php if ($thresholds === [] && $code !== 'weather'): ?><br><small class="notify-warn">Belum ada ambang yang disetujui — sensor ini hanya dapat memberi tahu saat tidak mengirim data.</small><?php endif; ?>
                            </p>
                            <?php if ($sensors !== []): ?>
                                <ul class="notify-sensors">
                                    <?php foreach ($sensors as $sensor):
                                        $st = $states[$sensor['id']] ?? null;
                                        $lv = $st === null ? null : $levels[$st['level']] ?? null; ?>
                                        <li><span><?= e((string) $sensor['location_name']) ?></span>
                                            <?php if ($sensor['status'] !== 'active'): ?><em class="notify-chip muted"><?= $sensor['status'] === 'maintenance' ? 'Pemeliharaan' : 'Nonaktif' ?></em>
                                            <?php elseif ($st !== null && (int) $st['is_offline'] === 1): ?><em class="notify-chip offline">Tidak mengirim</em>
                                            <?php elseif ($lv !== null): ?><em class="notify-chip level-<?= e((string) $st['level']) ?>"><?= e($lv['label']) ?> · <?= e(email_alert_number($st['latest_value'] === null ? null : (float) $st['latest_value'])) ?> <?= e($hazard['unit']) ?></em>
                                            <?php else: ?><em class="notify-chip muted">Belum diperiksa</em><?php endif; ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <div class="hazard-form notify-hazard-form">
                                <label>Kirim mulai tingkat<select name="hazards[<?= e($code) ?>][min_level]">
                                    <?php foreach (['watch', 'alert', 'warning'] as $lv): ?>
                                        <option value="<?= $lv ?>" <?= $h['min_level'] === $lv ? 'selected' : '' ?>><?= e($levels[$lv]['label']) ?><?= $lv === 'warning' ? '' : ' ke atas' ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                                <fieldset class="notify-groups"><legend>Kelompok penerima</legend>
                                    <?php if ($groups === []): ?><small>Belum ada kelompok. Buat di menu Penerima notifikasi.</small><?php endif; ?>
                                    <?php foreach ($groups as $g): ?>
                                        <label><input type="checkbox" name="hazards[<?= e($code) ?>][groups][]" value="<?= (int) $g['id'] ?>" <?= in_array((int) $g['id'], $h['groups'], true) ? 'checked' : '' ?> <?= (int) $g['is_active'] === 1 ? '' : 'disabled' ?>>
                                            <?= e((string) $g['name']) ?> <small>(<?= (int) $g['emails'] ?> email · <?= (int) $g['phones'] ?> WA<?= (int) $g['is_active'] === 1 ? '' : ', nonaktif' ?>)</small></label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <label class="hazard-description">Email tambahan<textarea name="hazards[<?= e($code) ?>][emails]" rows="2" maxlength="3000" placeholder="nama@instansi.go.id, petugas@gmail.com"><?= e(implode(', ', $h['emails'])) ?></textarea></label>
                                <label class="hazard-description">Nomor / grup WA tambahan<textarea name="hazards[<?= e($code) ?>][phones]" rows="2" maxlength="3000" placeholder="0812xxxxxxx, 120363xxxxxxxx@g.us"><?= e(implode(', ', $h['phones'])) ?></textarea></label>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="panel hazard-create-panel">
                <div class="panel-heading"><h2>Kapan pesan dikirim</h2><p>Kenaikan tingkat (mis. Waspada → Siaga) selalu dikirim segera.</p></div>
                <div class="notify-checks">
                    <label><input type="checkbox" name="notify_down" value="1" <?= $config['notify_down'] ? 'checked' : '' ?>> Tingkat turun tetapi masih di atas batas (mis. Siaga → Waspada)</label>
                    <label><input type="checkbox" name="notify_normal" value="1" <?= $config['notify_normal'] ? 'checked' : '' ?>> Kembali normal / di bawah batas notifikasi</label>
                    <label><input type="checkbox" name="notify_offline" value="1" <?= $config['notify_offline'] ? 'checked' : '' ?>> Sensor tidak mengirim data</label>
                    <label><input type="checkbox" name="notify_online" value="1" <?= $config['notify_online'] ? 'checked' : '' ?>> Sensor kembali mengirim data</label>
                </div>
                <div class="hazard-form notify-numbers">
                    <label>Dianggap tidak mengirim setelah (menit)<input type="number" name="offline_minutes" min="10" max="1440" value="<?= (int) $config['offline_minutes'] ?>" required></label>
                    <label>Konfirmasi perubahan tingkat (pembacaan berturut-turut)<input type="number" name="confirm_readings" min="1" max="6" value="<?= (int) $config['confirm_readings'] ?>" required></label>
                    <label>Tunda kabar turun/normal (menit setelah peringatan)<input type="number" name="clear_delay_minutes" min="0" max="1440" value="<?= (int) $config['clear_delay_minutes'] ?>" required></label>
                </div>
                <p class="scope-hint">Konfirmasi 2 pembacaan (±10 menit) mencegah pesan karena lonjakan sesaat. Penundaan kabar turun mencegah email bolak-balik saat nilai naik-turun di sekitar ambang; penurunan juga memakai batas reset ambang (histeresis) bila diatur.</p>
            </section>

            <section class="panel hazard-create-panel">
                <div class="panel-heading"><h2>🔮 Peringatan dini dari prediksi</h2><p>Pesan dikirim <strong>sebelum</strong> kejadian, berdasarkan prediksi 24 jam.</p></div>
                <div class="hazard-form notify-numbers">
                    <label class="notify-inline"><input type="checkbox" name="forecast_enabled" value="1" <?= $config['forecast_enabled'] ? 'checked' : '' ?>> Aktifkan peringatan dini dari prediksi</label>
                    <label>Kirim bila diprediksi mencapai<select name="forecast_min_level">
                        <?php foreach (['watch', 'alert', 'warning'] as $lv): ?>
                            <option value="<?= $lv ?>" <?= $config['forecast_min_level'] === $lv ? 'selected' : '' ?>><?= e($levels[$lv]['label']) ?><?= $lv === 'warning' ? '' : ' ke atas' ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Dalam berapa jam ke depan<input type="number" name="forecast_lead_hours" min="1" max="24" value="<?= (int) $config['forecast_lead_hours'] ?>" required></label>
                </div>
                <p class="scope-hint">Dikirim bila prediksi menunjukkan sebuah stasiun akan mencapai tingkat terpilih dalam jangka waktu itu, sementara kondisi terukur saat ini masih di bawahnya. Diperiksa tiap jam oleh cron <code>bin/forecast-ews.php</code>. Penerima dan jenis EWS yang aktif sama dengan di atas; email/WA mengikuti status notifikasi, push mengikuti kanal push.
                    Satu kenaikan level prediksi hanya diberitahukan sekali per stasiun (mis. prediksi Waspada, lalu bila naik menjadi prediksi Siaga). Level yang sama baru dikirim lagi setelah prediksinya mereda minimal <?= FORECAST_ALERT_RESET_HOURS ?> jam. Pemeriksaan terakhir: <?= is_array($forecastRun) && isset($forecastRun['at']) ? e(email_alert_time((int) $forecastRun['at'])) . ' · ' . (int) ($forecastRun['events'] ?? 0) . ' peringatan' : 'belum pernah' ?>.</p>
            </section>

            <section class="panel hazard-create-panel">
                <div class="panel-heading"><h2>Ringkasan harian</h2><p>Satu email/WA berisi tingkat saat ini dan nilai tertinggi 24 jam setiap lokasi, ke semua penerima jenis EWS yang aktif.</p></div>
                <div class="hazard-form notify-numbers">
                    <label class="notify-inline"><input type="checkbox" name="digest_enabled" value="1" <?= $config['digest_enabled'] ? 'checked' : '' ?>> Kirim ringkasan harian</label>
                    <label>Jam kirim (WIB)<input type="time" name="digest_time" value="<?= e($config['digest_time']) ?>" required></label>
                </div>
            </section>

            <div class="notify-save"><button class="save-button" type="submit">Simpan pengaturan notifikasi</button></div>
        </form>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Pratinjau &amp; kirim contoh</h2><p>Lihat tampilan email memakai data sensor sebenarnya, atau kirim contohnya lewat email / WhatsApp (ditandai [CONTOH]).</p></div>
            <form class="hazard-form notify-test" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="test">
                <label>Jenis pesan<select name="kind">
                    <?php foreach ($kinds as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                </select></label>
                <label>Jenis EWS<select name="hazard">
                    <?php foreach ($hazards as $code => $hazard): ?><option value="<?= e($code) ?>"><?= e($hazard['label']) ?></option><?php endforeach; ?>
                </select></label>
                <label>Email tujuan<input type="email" name="to" value="<?= e((string) $user['email']) ?>"></label>
                <label>Nomor WA tujuan<input name="wa_to" maxlength="64" placeholder="0812xxxxxxx" autocomplete="off"></label>
                <div class="notify-test-actions">
                    <button class="mail-secondary" type="submit" formaction="/?page=dashboard&amp;section=notifications&amp;preview=1" formtarget="_blank" formnovalidate>Pratinjau email</button>
                    <button class="save-button" type="submit" <?= $smtp['source'] === 'none' ? 'disabled' : '' ?>>Kirim contoh email</button>
                    <button class="save-button" type="submit" name="action" value="test_wa" <?= $waReady ? '' : 'disabled' ?>>Kirim contoh WA</button>
                </div>
            </form>
        </section>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">RIWAYAT</p><h2>Email terakhir <span><?= count($history) ?></span></h2></div></div>
            <?php if ($history === []): ?><p class="scope-hint">Belum ada email notifikasi. Riwayat WhatsApp ada di menu <a href="/?page=dashboard&amp;section=whatsapp">Integrasi WhatsApp</a>.</p><?php else: ?>
                <div class="table-scroll"><table class="notify-history">
                    <thead><tr><th>Waktu</th><th>Jenis</th><th>Subjek</th><th>Penerima</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $row): [$label, $class] = $statusLabels[$row['status']] ?? [$row['status'], 'approval-draft']; ?>
                        <tr>
                            <td><?= e(email_alert_time((int) $row['created_at'])) ?></td>
                            <td><?= e($kinds[$row['kind']] ?? $row['kind']) ?></td>
                            <td><?= e((string) $row['subject']) ?></td>
                            <td><?= e((string) $row['address']) ?></td>
                            <td><span class="status-pill <?= e($class) ?>"><?= e($label) ?></span><?php if ($row['error'] !== ''): ?><small class="notify-error"><?= e((string) $row['error']) ?></small><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>
    </div>
    <?php
}
