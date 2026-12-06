<?php
declare(strict_types=1);

// SOP & checklist respons per level. Langkah SOP diatur per jenis EWS dan level (Waspada/Siaga/Awas) di menu
// Master data → SOP & checklist (contoh bawaan bergaya BPBD diisi otomatis saat tabel kosong). Petugas
// mencentang langkah dari aplikasi mobile pada detail stasiun; setiap pelaksanaan (sop_runs) mencatat siapa
// dan kapan tiap langkah dikerjakan (sop_checks) dan masuk Audit aktivitas.
// Satu pelaksanaan dipakai ulang untuk stasiun+level yang sama selama belum ditutup dan belum lewat 48 jam.

const SOP_RUN_REUSE_SECONDS = 48 * 3600;

function sop_levels(): array
{
    return ['watch' => 'Waspada', 'alert' => 'Siaga', 'warning' => 'Awas'];
}

function sop_type_labels(): array
{
    return ['weather' => 'EWS Cuaca', 'river' => 'EWS Sungai', 'tide' => 'EWS Pasang surut', 'tornado' => 'EWS Tornado'];
}

// Contoh SOP bawaan; dapat diubah sesuai SOP daerah.
function sop_default_steps(): array
{
    return [
        'river' => [
            'watch' => [
                'Pantau tinggi muka air tiap 30 menit dan laporkan perubahannya',
                'Periksa kondisi tanggul, pintu air, dan sumbatan sampah di aliran sungai',
                'Informasikan status Waspada kepada kepala desa/lurah',
                'Siapkan perlengkapan: pelampung, senter, HT/telepon, P3K',
            ],
            'alert' => [
                'Siagakan tim reaksi cepat desa dan relawan',
                'Umumkan status Siaga kepada warga bantaran sungai (pengeras suara/masjid)',
                'Siapkan jalur dan tempat evakuasi sementara',
                'Data kelompok rentan: lansia, anak, penyandang disabilitas, ibu hamil',
                'Koordinasi dengan BPBD Kabupaten',
            ],
            'warning' => [
                'Perintahkan evakuasi warga bantaran ke tempat evakuasi',
                'Pastikan kelompok rentan dievakuasi lebih dulu',
                'Tutup akses jalan/jembatan yang berbahaya',
                'Laporkan jumlah pengungsi dan kebutuhan mendesak ke BPBD',
                'Kirim laporan kondisi lapangan tiap jam lewat aplikasi',
            ],
        ],
        'tide' => [
            'watch' => [
                'Pantau tinggi pasang dan jadwal pasang tertinggi hari ini',
                'Informasikan nelayan dan warga pesisir',
                'Periksa tanggul pantai dan pintu air',
                'Amankan perahu dan alat tangkap',
            ],
            'alert' => [
                'Imbau warga menghentikan aktivitas melaut dan di bibir pantai',
                'Siapkan evakuasi warga pesisir dataran rendah',
                'Amankan barang berharga dan ternak ke tempat lebih tinggi',
                'Koordinasi dengan BPBD Kabupaten',
            ],
            'warning' => [
                'Evakuasi warga pesisir dataran rendah',
                'Tutup akses ke pantai dan dermaga',
                'Laporkan genangan rob dan jumlah pengungsi ke BPBD',
                'Kirim laporan kondisi lapangan tiap jam lewat aplikasi',
            ],
        ],
        'weather' => [
            'watch' => [
                'Pantau intensitas hujan dan kondisi saluran drainase',
                'Bersihkan sumbatan saluran dan gorong-gorong',
                'Waspadai titik rawan genangan dan longsor',
                'Informasikan warga di daerah rawan',
            ],
            'alert' => [
                'Siagakan tim reaksi cepat desa',
                'Periksa lereng rawan longsor dan pohon rawan tumbang',
                'Siapkan pompa air dan perlengkapan darurat',
                'Koordinasi dengan BPBD Kabupaten',
            ],
            'warning' => [
                'Evakuasi warga di zona rawan banjir/longsor',
                'Tutup jalan yang berbahaya',
                'Laporkan kejadian, kerusakan, dan korban ke BPBD',
                'Kirim laporan kondisi lapangan tiap jam lewat aplikasi',
            ],
        ],
        'tornado' => [
            'watch' => [
                'Pantau kecepatan angin',
                'Amankan benda mudah terbang: atap seng, baliho, tenda',
                'Periksa pohon dan tiang yang rawan tumbang',
                'Informasikan warga',
            ],
            'alert' => [
                'Imbau warga tetap di dalam bangunan yang kokoh',
                'Hentikan kegiatan di luar ruangan',
                'Siapkan alat potong pohon dan P3K',
                'Koordinasi dengan PLN dan BPBD',
            ],
            'warning' => [
                'Arahkan warga ke bangunan aman',
                'Tutup jalan yang terancam pohon/tiang tumbang',
                'Laporkan kerusakan dan korban ke BPBD',
                'Kirim laporan kondisi lapangan tiap jam lewat aplikasi',
            ],
        ],
    ];
}

function sop_audit(?int $actorId, string $action, array $details, string $reason = ''): void
{
    db()->prepare('INSERT INTO access_audit_log (actor_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$actorId, 'sop.' . $action, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $reason, time()]);
}

function sop_seed_if_empty(): void
{
    if ((int) db()->query('SELECT COUNT(*) FROM sop_steps')->fetchColumn() > 0) {
        return;
    }
    $insert = db()->prepare('INSERT INTO sop_steps (ews_type, level, position, title, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)');
    $now = time();
    foreach (sop_default_steps() as $type => $levels) {
        foreach ($levels as $level => $titles) {
            foreach ($titles as $index => $title) {
                $insert->execute([$type, $level, ($index + 1) * 10, $title, $now, $now]);
            }
        }
    }
}

function sop_steps(?string $type = null, ?string $level = null, bool $activeOnly = true): array
{
    sop_seed_if_empty();
    $where = [];
    $params = [];
    if ($type !== null) {
        $where[] = 'ews_type = ?';
        $params[] = $type;
    }
    if ($level !== null) {
        $where[] = 'level = ?';
        $params[] = $level;
    }
    if ($activeOnly) {
        $where[] = 'is_active = 1';
    }
    $statement = db()->prepare('SELECT * FROM sop_steps' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY ews_type, FIELD(level, "watch", "alert", "warning"), position, id');
    $statement->execute($params);

    return $statement->fetchAll();
}

function sop_open_run(string $type, string $code, string $level): ?array
{
    $statement = db()->prepare(
        'SELECT r.*, u.name AS started_by_name FROM sop_runs r LEFT JOIN users u ON u.id = r.started_by
         WHERE r.ews_type = ? AND r.station_code = ? AND r.level = ? AND r.closed_at IS NULL AND r.started_at >= ?
         ORDER BY r.id DESC LIMIT 1'
    );
    $statement->execute([$type, $code, $level, time() - SOP_RUN_REUSE_SECONDS]);

    return $statement->fetch() ?: null;
}

function sop_run_checks(int $runId): array
{
    $statement = db()->prepare(
        'SELECT c.*, u.name AS checked_by_name FROM sop_checks c LEFT JOIN users u ON u.id = c.checked_by WHERE c.run_id = ? ORDER BY c.checked_at'
    );
    $statement->execute([$runId]);
    $checks = [];
    foreach ($statement->fetchAll() as $row) {
        $checks[(int) $row['step_id']] = $row;
    }

    return $checks;
}

// Status checklist satu stasiun & level untuk aplikasi mobile.
function sop_state(string $type, array $station, string $level): array
{
    $steps = sop_steps($type, $level);
    $run = sop_open_run($type, (string) $station['code'], $level);
    $checks = $run === null ? [] : sop_run_checks((int) $run['id']);
    $iso = static fn(int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format(DATE_ATOM);

    return [
        'type' => $type,
        'code' => (string) $station['code'],
        'level' => $level,
        'level_label' => sop_levels()[$level],
        'steps' => array_map(static function (array $step) use ($checks, $iso): array {
            $check = $checks[(int) $step['id']] ?? null;

            return [
                'id' => (int) $step['id'],
                'title' => (string) $step['title'],
                'done' => $check !== null,
                'by' => $check === null ? null : ($check['checked_by_name'] ?? 'Akun dihapus'),
                'at' => $check === null ? null : $iso((int) $check['checked_at']),
                'note' => $check['note'] ?? '',
            ];
        }, $steps),
        'run' => $run === null ? null : [
            'id' => (int) $run['id'],
            'mode' => (string) $run['mode'],
            'started_at' => $iso((int) $run['started_at']),
            'started_by' => $run['started_by_name'] ?? 'Akun dihapus',
        ],
    ];
}

function sop_check(array $user, string $type, array $station, string $level, string $mode, int $stepId, bool $done, string $note = ''): array
{
    if (!isset(sop_levels()[$level])) {
        throw new InvalidArgumentException('Level tidak valid.');
    }
    $step = null;
    foreach (sop_steps($type, $level) as $candidate) {
        if ((int) $candidate['id'] === $stepId) {
            $step = $candidate;
        }
    }
    if ($step === null) {
        throw new InvalidArgumentException('Langkah SOP tidak ditemukan.');
    }
    $code = (string) $station['code'];
    $run = sop_open_run($type, $code, $level);
    $now = time();
    if ($run === null) {
        if (!$done) {
            return sop_state($type, $station, $level);
        }
        db()->prepare('INSERT INTO sop_runs (ews_type, station_code, station_name, level, mode, started_by, started_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$type, $code, (string) $station['name'], $level, $mode === 'forecast' ? 'forecast' : 'measured', (int) $user['id'], $now]);
        $runId = (int) db()->lastInsertId();
    } else {
        $runId = (int) $run['id'];
    }
    if ($done) {
        db()->prepare('INSERT IGNORE INTO sop_checks (run_id, step_id, step_title, checked_by, checked_at, note) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$runId, $stepId, (string) $step['title'], (int) $user['id'], $now, mb_substr(trim($note), 0, 500)]);
    } else {
        db()->prepare('DELETE FROM sop_checks WHERE run_id = ? AND step_id = ?')->execute([$runId, $stepId]);
    }
    sop_audit((int) $user['id'], $done ? 'checked' : 'unchecked', [
        'run' => $runId, 'type' => $type, 'station' => $code, 'level' => $level, 'step' => (string) $step['title'],
    ]);

    return sop_state($type, $station, $level);
}

function sop_close(array $user, string $type, array $station, string $level): array
{
    $run = sop_open_run($type, (string) $station['code'], $level);
    if ($run !== null) {
        db()->prepare('UPDATE sop_runs SET closed_at = ?, closed_by = ? WHERE id = ?')->execute([time(), (int) $user['id'], $run['id']]);
        sop_audit((int) $user['id'], 'closed', ['run' => (int) $run['id'], 'type' => $type, 'station' => $station['code'], 'level' => $level]);
    }

    return sop_state($type, $station, $level);
}

// Riwayat pelaksanaan untuk dashboard web.
function sop_recent_runs(int $limit = 30): array
{
    $runs = db()->query(
        'SELECT r.*, su.name AS started_by_name, cu.name AS closed_by_name,
                (SELECT COUNT(*) FROM sop_checks c WHERE c.run_id = r.id) AS done_count,
                (SELECT COUNT(*) FROM sop_steps s WHERE s.ews_type = r.ews_type AND s.level = r.level AND s.is_active = 1) AS step_count,
                (SELECT MAX(c.checked_at) FROM sop_checks c WHERE c.run_id = r.id) AS last_check_at
         FROM sop_runs r LEFT JOIN users su ON su.id = r.started_by LEFT JOIN users cu ON cu.id = r.closed_by
         ORDER BY r.started_at DESC LIMIT ' . max(1, min(200, $limit))
    )->fetchAll();
    foreach ($runs as &$run) {
        $run['checks'] = array_values(sop_run_checks((int) $run['id']));
    }

    return $runs;
}

// ---------------------------------------------------------------- pengelolaan langkah (web)

function sop_add_step(int $actorId, string $type, string $level, string $title): void
{
    $title = trim($title);
    if (!isset(sop_type_labels()[$type]) || !isset(sop_levels()[$level])) {
        throw new InvalidArgumentException('Jenis EWS atau level tidak valid.');
    }
    if (mb_strlen($title) < 3 || mb_strlen($title) > 255) {
        throw new InvalidArgumentException('Isi langkah 3–255 karakter.');
    }
    $statement = db()->prepare('SELECT COALESCE(MAX(position), 0) FROM sop_steps WHERE ews_type = ? AND level = ?');
    $statement->execute([$type, $level]);
    $now = time();
    db()->prepare('INSERT INTO sop_steps (ews_type, level, position, title, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)')
        ->execute([$type, $level, (int) $statement->fetchColumn() + 10, $title, $now, $now]);
    sop_audit($actorId, 'step_created', ['type' => $type, 'level' => $level, 'title' => $title]);
}

function sop_find_step(int $id): array
{
    $statement = db()->prepare('SELECT * FROM sop_steps WHERE id = ?');
    $statement->execute([$id]);
    $step = $statement->fetch();
    if ($step === false) {
        throw new InvalidArgumentException('Langkah SOP tidak ditemukan.');
    }

    return $step;
}

function sop_update_step(int $actorId, int $id, string $title, bool $active): void
{
    $step = sop_find_step($id);
    $title = trim($title);
    if (mb_strlen($title) < 3 || mb_strlen($title) > 255) {
        throw new InvalidArgumentException('Isi langkah 3–255 karakter.');
    }
    db()->prepare('UPDATE sop_steps SET title = ?, is_active = ?, updated_at = ? WHERE id = ?')->execute([$title, $active ? 1 : 0, time(), $id]);
    sop_audit($actorId, 'step_updated', ['type' => $step['ews_type'], 'level' => $step['level'], 'before' => $step['title'], 'after' => $title, 'active' => $active]);
}

function sop_move_step(int $actorId, int $id, int $direction): void
{
    $step = sop_find_step($id);
    $siblings = sop_steps((string) $step['ews_type'], (string) $step['level'], false);
    $ids = array_map(static fn(array $s): int => (int) $s['id'], $siblings);
    $index = array_search($id, $ids, true);
    $target = $index + ($direction < 0 ? -1 : 1);
    if ($index === false || $target < 0 || $target >= count($ids)) {
        return;
    }
    [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
    $update = db()->prepare('UPDATE sop_steps SET position = ?, updated_at = ? WHERE id = ?');
    foreach ($ids as $position => $stepId) {
        $update->execute([($position + 1) * 10, time(), $stepId]);
    }
    sop_audit($actorId, 'step_moved', ['type' => $step['ews_type'], 'level' => $step['level'], 'title' => $step['title']]);
}

function sop_delete_step(int $actorId, int $id): void
{
    $step = sop_find_step($id);
    db()->prepare('DELETE FROM sop_steps WHERE id = ?')->execute([$id]);
    sop_audit($actorId, 'step_deleted', ['type' => $step['ews_type'], 'level' => $step['level'], 'title' => $step['title']]);
}
