<?php
declare(strict_types=1);

function landing_icon(string $name): string
{
    $paths = [
        'weather' => '<path d="M7 18a4 4 0 0 1-.6-7.96A5.5 5.5 0 0 1 17 8.5a4.5 4.5 0 0 1 .5 9H7Z"/><path d="M9 21l1-2M13 21l1-2"/>',
        'tornado' => '<path d="M3 5h18M5 9h14M8 13h9M10 17h5M12 21h1"/>',
        'river' => '<path d="M2 8c2.5-2 4.5-2 7 0s4.5 2 7 0 4.5-2 6 0M2 13c2.5-2 4.5-2 7 0s4.5 2 7 0 4.5-2 6 0M2 18c2.5-2 4.5-2 7 0s4.5 2 7 0 4.5-2 6 0"/>',
        'tide' => '<path d="M2 16c2.5-2 4.5-2 7 0s4.5 2 7 0 4.5-2 6 0"/><path d="M12 3v9M8.5 8.5 12 12l3.5-3.5"/>',
        'map' => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Z"/><path d="M9 4v14M15 6v14"/>',
        'shield' => '<path d="M12 3 4 6v6c0 4.5 3.4 8.2 8 9 4.6-.8 8-4.5 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
        'bell' => '<path d="M6 16V11a6 6 0 1 1 12 0v5l2 2H4l2-2Z"/><path d="M10 21h4"/>',
        'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
        'pulse' => '<path d="M3 12h4l2-6 4 12 2-6h6"/>',
        'file' => '<path d="M6 3h8l4 4v14H6V3Z"/><path d="M14 3v4h4M9 13h6M9 17h6"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
        'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'inbox' => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5 5h14l2 8v6H3v-6l2-8Z"/>',
        'cpu' => '<rect x="6" y="6" width="12" height="12" rx="2"/><path d="M10 10h4v4h-4zM9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4"/>',
        'siren' => '<path d="M6 18v-6a6 6 0 0 1 12 0v6"/><path d="M4 18h16v3H4zM12 2v2M4.2 5.2l1.4 1.4M19.8 5.2l-1.4 1.4"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'play' => '<path d="M7 4.5v15l12-7.5-12-7.5Z"/>',
        'pause' => '<path d="M8 5v14M16 5v14"/>',
        'replay' => '<path d="M4 12a8 8 0 1 0 2.4-5.7"/><path d="M4 4v4h4"/>',
        'download' => '<path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 19h14"/>',
        'phone' => '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
        'close' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'download' => '<path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 19h14"/>',
        'phone' => '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
    ];
    $path = $paths[$name] ?? '';
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $path . '</svg>';
}

function render_landing_page(?array $user): void
{
    $signedIn = $user !== null && ($user['status'] ?? '') === 'active';
    $primaryHref = $signedIn ? ews_landing_url($user) : '/?page=login';
    $primaryLabel = $signedIn ? 'Buka dashboard' : 'Masuk ke portal';

    $stats = [
        ['4', 'Jenis bahaya', 'dipantau dalam satu sistem'],
        ['4', 'Tingkat peringatan', 'Normal hingga Awas'],
        ['15 dtk', 'Pembaruan data', 'pada halaman monitoring'],
        ['24/7', 'Pemantauan', 'dengan evaluasi otomatis'],
    ];
    $hazards = [
        ['weather', 'Cuaca ekstrem', 'Curah hujan, angin, suhu, kelembapan, dan tekanan udara dari stasiun cuaca.', ['Curah hujan', 'Angin', 'Tekanan']],
        ['tornado', 'Angin puting beliung', 'Kecepatan angin, hembusan maksimum, dan penurunan tekanan di titik rawan.', ['Kecepatan angin', 'Hembusan', 'Tekanan']],
        ['river', 'Banjir sungai', 'Tinggi muka air, laju kenaikan, debit, dan hujan di hulu pada pos pantau sungai.', ['Muka air', 'Debit', 'Hujan hulu']],
        ['tide', 'Pasang surut & rob', 'Tinggi pasang, gelombang, dan angin di pos pantai dan muara.', ['Tinggi pasang', 'Gelombang', 'Angin']],
    ];
    $steps = [
        ['sliders', 'Konfigurasi', 'Lokasi pantau, sensor, parameter, ambang, aturan, dan penerima ditetapkan oleh pengelola.'],
        ['inbox', 'Data masuk', 'Pembacaan diterima lewat API, CSV, atau input manual. Data terlambat, duplikat, dan di luar rentang ditandai.'],
        ['cpu', 'Evaluasi', 'Mesin aturan membandingkan data dengan ambang yang disetujui, termasuk persistensi dan histeresis.'],
        ['siren', 'Tindak lanjut', 'Notifikasi terkirim. Operator mengakui, menugaskan, mengeskalasi, lalu menutup kejadian.'],
    ];
    $levels = [
        ['normal', 'Normal', 'Kondisi dalam batas aman. Pemantauan rutin berjalan.'],
        ['waspada', 'Waspada', 'Indikator mendekati ambang. Tingkatkan pemantauan.'],
        ['siaga', 'Siaga', 'Ambang terlampaui. Siapkan respons dan koordinasi.'],
        ['awas', 'Awas', 'Kondisi kritis. Penanganan segera dilakukan.'],
    ];
    $features = [
        ['pulse', 'Monitoring realtime', 'Grafik dan nilai terbaru tiap pos, diperbarui otomatis.'],
        ['layers', 'Ambang berversi', 'Wajib disetujui akun lain sebelum berlaku. Perubahan menjadi versi baru.'],
        ['bell', 'Notifikasi & eskalasi', 'Email ke kelompok penerima, eskalasi bertahap bila belum diakui.'],
        ['clock', 'Kesehatan sumber data', 'Sensor yang terlambat atau berhenti mengirim langsung terlihat.'],
        ['file', 'Laporan & ekspor', 'Rekap kejadian, waktu respons, dan kualitas data dalam CSV.'],
        ['shield', 'Jejak audit', 'Setiap perubahan konfigurasi dan tindakan tercatat beserta alasannya.'],
        ['inbox', 'Integrasi data', 'Terima data sensor lewat API bertoken, impor CSV, atau input manual.'],
        ['users', 'Akses per wilayah', 'Peran dan cakupan wilayah membatasi data setiap pengguna.'],
    ];
    $roles = [
        ['AS', 'Administrator sistem', 'Pengguna, peran, wilayah, integrasi, dan audit.'],
        ['MD', 'Pengelola master data', 'Lokasi, sensor, parameter, ambang, dan aturan.'],
        ['OP', 'Operator / analis', 'Memantau data dan menangani kejadian.'],
        ['PP', 'Pimpinan / pengamat', 'Ringkasan, tren, dan laporan penanganan.'],
        ['PL', 'Petugas lapangan', 'Menerima penugasan dan memperbarui tindakan.'],
    ];
    $radarPoints = [
        ['p1', 'normal', 'Cuaca'],
        ['p2', 'waspada', 'Puting beliung'],
        ['p3', 'siaga', 'Sungai'],
        ['p4', 'normal', 'Pantai'],
        ['p5', 'normal', 'Muara'],
        ['p6', 'waspada', 'Hulu'],
    ];
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#07131f">
        <meta name="description" content="Early Warning System: platform pemantauan dan peringatan dini terpadu untuk cuaca, angin puting beliung, banjir sungai, dan pasang surut.">
        <title>Early Warning System · Peringatan dini terpadu</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
        <script src="<?= e(asset_url('qrcode.js')) ?>" defer></script>
        <script src="<?= e(asset_url('landing.js')) ?>" defer></script>
    </head>
    <body class="lp-body">
    <a class="lp-skip" href="#lp-main">Lewati ke konten</a>

    <header class="lp-header" data-lp-header>
        <div class="lp-container lp-nav">
            <a class="brand" href="/?page=home" aria-label="EWS beranda">
                <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
                <span>EARLY WARNING <strong>SYSTEM</strong></span>
            </a>
            <nav class="lp-links" id="lp-menu" aria-label="Navigasi halaman">
                <a href="#bahaya">Jenis bahaya</a>
                <a href="#cara-kerja">Cara kerja</a>
                <a href="#tingkat">Tingkat peringatan</a>
                <a href="#fitur">Fitur</a>
                <a href="#peran">Peran</a>
                <a href="#unduh">Aplikasi</a>
                <a href="/?page=status">Status EWS</a>
            </nav>
            <div class="lp-nav-actions">
                <a class="lp-btn lp-btn-small" href="<?= e($primaryHref) ?>"><?= e($signedIn ? 'Dashboard' : 'Masuk') ?></a>
                <button class="lp-menu-toggle" type="button" aria-controls="lp-menu" aria-expanded="false" aria-label="Buka menu" data-lp-menu><?= landing_icon('menu') ?></button>
            </div>
        </div>
    </header>

    <main id="lp-main">
        <section class="lp-hero">
            <div class="lp-hero-bg" aria-hidden="true">
                <span class="lp-glow lp-glow-a"></span>
                <span class="lp-glow lp-glow-b"></span>
            </div>
            <div class="lp-container lp-hero-grid">
                <div class="lp-hero-copy">
                    <p class="lp-pill"><span class="live-dot"></span> Sistem peringatan dini terpadu</p>
                    <h1>Waspada lebih awal.<br><em>Bertindak lebih cepat.</em></h1>
                    <p class="lp-lead">Data sensor cuaca, angin, sungai, dan pasang surut dalam satu tampilan. Lihat lokasi yang berisiko, penyebabnya, dan siapa yang sedang menanganinya, sebelum terlambat.</p>
                    <div class="lp-actions">
                        <a class="lp-btn lp-btn-glow" href="<?= e($primaryHref) ?>"><?= e($primaryLabel) ?> <?= landing_icon('arrow') ?></a>
                        <a class="lp-btn lp-btn-ghost" href="#cara-kerja">Pelajari cara kerja</a>
                    </div>
                    <ul class="lp-hero-tags" aria-label="Jenis bahaya">
                        <?php foreach ($hazards as [$icon, $title]): ?>
                            <li><span class="lp-icon lp-icon-sm lp-icon-<?= e($icon) ?>"><?= landing_icon($icon) ?></span><?= e($title) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <div class="lp-visual" aria-label="Ilustrasi radar pemantauan">
                    <div class="lp-radar">
                        <span class="lp-ring lp-ring-1"></span>
                        <span class="lp-ring lp-ring-2"></span>
                        <span class="lp-ring lp-ring-3"></span>
                        <span class="lp-axis lp-axis-x"></span>
                        <span class="lp-axis lp-axis-y"></span>
                        <span class="lp-sweep"></span>
                        <?php foreach ($radarPoints as [$pos, $level, $label]): ?>
                            <span class="lp-dot lp-dot-<?= e($pos) ?> lp-dot-<?= e($level) ?>" title="<?= e($label) ?>"></span>
                        <?php endforeach; ?>
                    </div>

                    <div class="lp-float lp-float-alert">
                        <span class="lp-icon lp-icon-sm lp-icon-river"><?= landing_icon('river') ?></span>
                        <div>
                            <small>Pos sungai</small>
                            <strong>Tinggi muka air naik</strong>
                        </div>
                        <span class="lp-level lp-level-siaga">Siaga</span>
                    </div>

                    <div class="lp-float lp-float-chart">
                        <div class="lp-float-head"><small>Kecepatan angin</small><span class="lp-level lp-level-waspada">Waspada</span></div>
                        <svg class="lp-spark" viewBox="0 0 200 60" preserveAspectRatio="none" aria-hidden="true">
                            <defs>
                                <linearGradient id="lp-spark-fill" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#e2b322" stop-opacity=".45"/>
                                    <stop offset="1" stop-color="#e2b322" stop-opacity="0"/>
                                </linearGradient>
                            </defs>
                            <path class="lp-spark-area" d="M0 48 L20 44 L40 46 L60 38 L80 40 L100 30 L120 33 L140 22 L160 26 L180 14 L200 18 L200 60 L0 60 Z"/>
                            <path class="lp-spark-line" d="M0 48 L20 44 L40 46 L60 38 L80 40 L100 30 L120 33 L140 22 L160 26 L180 14 L200 18"/>
                            <path class="lp-spark-threshold" d="M0 24 H200"/>
                        </svg>
                    </div>

                    <div class="lp-float lp-float-ok">
                        <span class="lp-check"><?= landing_icon('shield') ?></span>
                        <div>
                            <small>Kejadian ditutup</small>
                            <strong>Diakui & ditangani</strong>
                        </div>
                    </div>
                    <span class="lp-visual-tag">Ilustrasi</span>
                </div>
            </div>
        </section>

        <section class="lp-stats-wrap" aria-label="Ringkasan sistem">
            <div class="lp-container">
                <dl class="lp-stats">
                    <?php foreach ($stats as [$value, $label, $hint]): ?>
                        <div class="lp-stat lp-reveal">
                            <dt><?= e($label) ?></dt>
                            <dd><strong><?= e($value) ?></strong><span><?= e($hint) ?></span></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </div>
        </section>

        <section class="lp-section" id="bahaya">
            <div class="lp-container">
                <div class="lp-heading lp-heading-center lp-reveal">
                    <p class="lp-kicker">Empat jenis bahaya</p>
                    <h2>Satu sistem untuk empat jenis peringatan dini</h2>
                    <p>Setiap bahaya punya parameter, ambang, dan aturannya sendiri, ditetapkan dan disahkan oleh otoritas teknis setempat. Klik salah satu kartu untuk melihat simulasi cara sistem bereaksi.</p>
                </div>
                <div class="lp-hazards">
                    <?php foreach ($hazards as [$icon, $title, $text, $params]): ?>
                        <article class="lp-hazard lp-hazard-<?= e($icon) ?> lp-reveal" data-sim-card="<?= e($icon) ?>">
                            <span class="lp-hazard-art" aria-hidden="true"><?= landing_icon($icon) ?></span>
                            <span class="lp-icon lp-icon-lg lp-icon-<?= e($icon) ?>"><?= landing_icon($icon) ?></span>
                            <h3><?= e($title) ?></h3>
                            <p><?= e($text) ?></p>
                            <ul class="lp-chips">
                                <?php foreach ($params as $param): ?><li><?= e($param) ?></li><?php endforeach; ?>
                            </ul>
                            <button class="lp-sim-open" type="button" data-sim-open="<?= e($icon) ?>" aria-haspopup="dialog">
                                <span class="lp-sim-open-icon"><?= landing_icon('play') ?></span> Lihat simulasi
                            </button>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="lp-section lp-section-dark" id="cara-kerja">
            <div class="lp-container">
                <div class="lp-heading lp-heading-center lp-reveal">
                    <p class="lp-kicker">Cara kerja</p>
                    <h2>Dari pembacaan sensor sampai penanganan kejadian</h2>
                    <p>Alur yang sama untuk keempat jenis bahaya, dengan setiap langkah tercatat dan dapat ditelusuri.</p>
                </div>
                <ol class="lp-timeline">
                    <?php foreach ($steps as $index => [$icon, $title, $text]): ?>
                        <li class="lp-reveal">
                            <span class="lp-timeline-node"><?= landing_icon($icon) ?></span>
                            <span class="lp-timeline-num">Langkah <?= $index + 1 ?></span>
                            <h3><?= e($title) ?></h3>
                            <p><?= e($text) ?></p>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </section>

        <section class="lp-section" id="tingkat">
            <div class="lp-container">
                <div class="lp-levels-wrap">
                    <div class="lp-heading lp-reveal">
                        <p class="lp-kicker">Tingkat peringatan</p>
                        <h2>Status yang sama dipahami semua pihak</h2>
                        <p>Kejadian dieskalasi bertahap dari Waspada ke Siaga hingga Awas. Setiap perubahan tercatat dalam kronologi kejadian.</p>
                    </div>
                    <div class="lp-meter lp-reveal">
                        <div class="lp-meter-bar" aria-hidden="true"><span class="lp-meter-thumb"></span></div>
                        <div class="lp-meter-levels">
                            <?php foreach ($levels as [$key, $label, $text]): ?>
                                <div class="lp-meter-item lp-meter-<?= e($key) ?>">
                                    <span class="lp-level lp-level-<?= e($key) ?>"><?= e($label) ?></span>
                                    <p><?= e($text) ?></p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="lp-section lp-section-alt" id="fitur">
            <div class="lp-container">
                <div class="lp-heading lp-heading-center lp-reveal">
                    <p class="lp-kicker">Fitur utama</p>
                    <h2>Dibangun untuk operasi yang dapat ditelusuri</h2>
                </div>
                <div class="lp-bento">
                    <article class="lp-bento-hero lp-reveal">
                        <div>
                            <span class="lp-icon lp-icon-dark"><?= landing_icon('map') ?></span>
                            <h3>Peta pemantauan terpadu</h3>
                            <p>Semua lokasi pantau, status sensor, dan kejadian aktif dalam satu peta interaktif, dengan warna sesuai tingkat peringatan.</p>
                        </div>
                        <div class="lp-minimap" aria-hidden="true">
                            <span class="lp-minimap-land"></span>
                            <span class="lp-pin lp-pin-1 lp-dot-normal"></span>
                            <span class="lp-pin lp-pin-2 lp-dot-siaga"></span>
                            <span class="lp-pin lp-pin-3 lp-dot-normal"></span>
                            <span class="lp-pin lp-pin-4 lp-dot-waspada"></span>
                            <span class="lp-pin lp-pin-5 lp-dot-normal"></span>
                            <span class="lp-pin lp-pin-6 lp-dot-awas"></span>
                        </div>
                    </article>
                    <?php foreach ($features as [$icon, $title, $text]): ?>
                        <article class="lp-feature lp-reveal">
                            <span class="lp-icon"><?= landing_icon($icon) ?></span>
                            <h3><?= e($title) ?></h3>
                            <p><?= e($text) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="lp-section" id="peran">
            <div class="lp-container">
                <div class="lp-heading lp-heading-center lp-reveal">
                    <p class="lp-kicker">Peran pengguna</p>
                    <h2>Akses sesuai tugas dan wilayah</h2>
                    <p>Akun baru harus disetujui administrator. Hak akses ditegakkan di server berdasarkan peran dan cakupan wilayah.</p>
                </div>
                <ul class="lp-roles">
                    <?php foreach ($roles as [$initials, $title, $text]): ?>
                        <li class="lp-reveal">
                            <span class="lp-avatar"><?= e($initials) ?></span>
                            <strong><?= e($title) ?></strong>
                            <span><?= e($text) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>

        <?php $apk = app_download_info(); ?>
        <section class="lp-section lp-section-dark lp-app" id="unduh">
            <div class="lp-container lp-app-grid">
                <div class="lp-app-copy lp-reveal">
                    <p class="lp-kicker">Aplikasi Android</p>
                    <h2>EWS Monitor di genggaman Anda</h2>
                    <p>Pantau status stasiun, grafik hari ini, peta, dan peringatan langsung dari HP. Scan QR label alat di lapangan untuk membuka data alat, lalu buka petunjuk arah ke stasiun lewat Google Maps.</p>
                    <ul class="lp-app-points">
                        <li><?= landing_icon('bell') ?> Pemberitahuan saat level naik</li>
                        <li><?= landing_icon('map') ?> Peta stasiun &amp; petunjuk arah</li>
                        <li><?= landing_icon('shield') ?> Login aman dengan akun EWS yang sama</li>
                    </ul>
                    <div class="lp-actions">
                        <?php if ($apk !== null): ?>
                            <a class="lp-btn lp-btn-glow" href="<?= e($apk['url']) ?>" download><?= landing_icon('download') ?> Unduh APK Android</a>
                        <?php endif; ?>
                        <a class="lp-btn lp-btn-ghost" href="/?page=mobile"><?= landing_icon('phone') ?> Buka versi web</a>
                    </div>
                    <?php if ($apk !== null): ?>
                        <p class="lp-app-meta">Versi <?= e((string) $apk['version_name']) ?> · <?= e($apk['size_label']) ?> · <?= e($apk['android_label']) ?><?= $apk['released_label'] !== '' ? ' · Rilis ' . e($apk['released_label']) : '' ?></p>
                    <?php else: ?>
                        <p class="lp-app-meta">APK Android segera tersedia. Sementara itu, gunakan versi web di HP.</p>
                    <?php endif; ?>
                </div>
                <div class="lp-app-card lp-reveal">
                    <?php if ($apk !== null): ?>
                        <div class="lp-app-qr-wrap">
                            <div class="lp-app-qr" data-qr-path="/?page=download-apk" role="img" aria-label="QR code unduh APK EWS Monitor"></div>
                            <p>Pindai dengan kamera HP Android untuk mengunduh</p>
                        </div>
                    <?php endif; ?>
                    <h3>Cara memasang</h3>
                    <ol class="lp-app-steps">
                        <li><strong>Unduh APK</strong> lewat tombol atau QR code di atas.</li>
                        <li>Buka file <em>ews-monitor-<?= e((string) ($apk['version_name'] ?? '')) ?>.apk</em>. Jika diminta, izinkan <strong>Instal aplikasi tidak dikenal</strong> untuk browser/File Manager.</li>
                        <li>Buka <strong>EWS Monitor</strong> lalu masuk dengan akun EWS Anda.</li>
                    </ol>
                    <p class="lp-app-note"><strong>iPhone/iPad:</strong> buka <a href="/?page=mobile">versi web</a> di Safari → Bagikan → <em>Tambahkan ke Layar Utama</em>.</p>
                    <?php if ($apk !== null): ?>
                        <details class="lp-app-verify">
                            <summary>Verifikasi keaslian file</summary>
                            <p>SHA-256 file APK:<br><code><?= e((string) $apk['sha256']) ?></code></p>
                            <?php if (($apk['cert_sha256'] ?? '') !== ''): ?>
                                <p>Sidik jari sertifikat penandatangan:<br><code><?= e((string) $apk['cert_sha256']) ?></code></p>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="lp-cta-section">
            <div class="lp-container">
                <div class="lp-cta lp-reveal">
                    <div class="lp-cta-glow" aria-hidden="true"></div>
                    <div class="lp-cta-copy">
                        <h2>Siap memantau wilayah Anda?</h2>
                        <p><?= e($signedIn ? 'Lanjutkan ke dashboard pemantauan Anda.' : 'Masuk dengan akun yang sudah disetujui administrator, atau ajukan pendaftaran akun baru.') ?></p>
                    </div>
                    <div class="lp-actions">
                        <a class="lp-btn lp-btn-glow" href="<?= e($primaryHref) ?>"><?= e($primaryLabel) ?> <?= landing_icon('arrow') ?></a>
                        <?php if (!$signedIn): ?>
                            <a class="lp-btn lp-btn-ghost" href="/?page=signup">Daftar akun</a>
                        <?php endif; ?>
                        <?php if (products_enabled()): ?>
                            <a class="lp-btn lp-btn-ghost" href="/?page=products" target="_blank" rel="noopener"><?= landing_icon('layers') ?> Produk EWS</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <dialog class="lp-sim" data-sim-dialog aria-labelledby="lp-sim-title">
        <div class="lp-sim-inner">
            <header class="lp-sim-head">
                <span class="lp-icon lp-icon-lg" data-sim-icon></span>
                <div class="lp-sim-titles">
                    <p class="lp-sim-kicker"><span class="lp-sim-tag">Simulasi</span> <span data-sim-station></span></p>
                    <h2 id="lp-sim-title" data-sim-title>Simulasi</h2>
                </div>
                <button class="lp-sim-close" type="button" data-sim-close aria-label="Tutup simulasi"><?= landing_icon('close') ?></button>
            </header>

            <ol class="lp-sim-pipeline" aria-label="Alur sistem">
                <li data-sim-stage="ingest"><?= landing_icon('inbox') ?> Data masuk</li>
                <li data-sim-stage="evaluate"><?= landing_icon('cpu') ?> Evaluasi aturan</li>
                <li data-sim-stage="alert"><?= landing_icon('siren') ?> Peringatan</li>
                <li data-sim-stage="notify"><?= landing_icon('bell') ?> Notifikasi</li>
            </ol>

            <div class="lp-sim-body">
                <section class="lp-sim-main" aria-label="Pembacaan sensor">
                    <div class="lp-sim-readout">
                        <div>
                            <small data-sim-param></small>
                            <p class="lp-sim-value"><strong data-sim-value>0</strong> <span data-sim-unit></span></p>
                            <p class="lp-sim-delta" data-sim-delta></p>
                        </div>
                        <div class="lp-sim-status">
                            <span class="lp-level lp-level-normal" data-sim-level>Normal</span>
                            <small>Waktu simulasi <strong data-sim-clock>06:00</strong></small>
                        </div>
                    </div>
                    <div class="lp-sim-chart" data-sim-chart></div>
                    <div class="lp-sim-progress" aria-hidden="true"><span data-sim-progress></span></div>
                    <div class="lp-sim-controls">
                        <button class="lp-sim-btn lp-sim-btn-primary" type="button" data-sim-toggle>
                            <span data-sim-toggle-icon><?= landing_icon('pause') ?></span><span data-sim-toggle-label>Jeda</span>
                        </button>
                        <button class="lp-sim-btn" type="button" data-sim-restart><?= landing_icon('replay') ?> Ulangi</button>
                        <div class="lp-sim-speed" role="group" aria-label="Kecepatan simulasi">
                            <button type="button" data-sim-speed="1" aria-pressed="true">1×</button>
                            <button type="button" data-sim-speed="2" aria-pressed="false">2×</button>
                            <button type="button" data-sim-speed="4" aria-pressed="false">4×</button>
                        </div>
                    </div>
                    <p class="lp-sim-note">Data dan ambang pada simulasi ini adalah contoh, bukan pembacaan sensor asli. Ambang operasional ditetapkan dan disahkan oleh otoritas teknis.</p>
                </section>
                <aside class="lp-sim-log-wrap" aria-label="Log sistem">
                    <div class="lp-sim-log-head">
                        <strong>Log sistem</strong>
                        <span class="lp-sim-live"><span class="live-dot"></span> Berjalan</span>
                    </div>
                    <ol class="lp-sim-log" data-sim-log aria-live="polite"></ol>
                </aside>
            </div>
        </div>
    </dialog>

    <template data-sim-icons>
        <?php foreach (['weather', 'tornado', 'river', 'tide', 'play', 'pause'] as $iconName): ?>
            <span data-icon="<?= e($iconName) ?>"><?= landing_icon($iconName) ?></span>
        <?php endforeach; ?>
    </template>

    <footer class="lp-footer">
        <div class="lp-container lp-footer-inner">
            <div class="lp-footer-brand">
                <a class="brand" href="/?page=home" aria-label="EWS beranda">
                    <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
                    <span>EARLY WARNING <strong>SYSTEM</strong></span>
                </a>
                <p>Platform pemantauan dan peringatan dini untuk cuaca, angin puting beliung, banjir sungai, dan pasang surut.</p>
            </div>
            <nav class="lp-footer-links" aria-label="Tautan footer">
                <a href="#bahaya">Jenis bahaya</a>
                <a href="#cara-kerja">Cara kerja</a>
                <a href="#fitur">Fitur</a>
                <a href="#unduh">Unduh aplikasi</a>
                <a href="/?page=status">Status EWS publik</a>
                <a href="<?= e($primaryHref) ?>"><?= e($signedIn ? 'Dashboard' : 'Masuk') ?></a>
            </nav>
        </div>
        <div class="lp-container lp-footer-bottom">
            <span>© <?= date('Y') ?> Early Warning System</span>
            <span>Untuk penggunaan internal · Akses khusus personel berwenang · <a href="/?page=privacy">Kebijakan Privasi</a> · <a href="/?page=delete-account">Hapus Akun</a></span>
        </div>
    </footer>
    </body>
    </html>
    <?php
}
