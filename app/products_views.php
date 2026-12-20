<?php
declare(strict_types=1);

// Halaman produk EWS untuk calon pembeli: ?page=products (daftar) dan &item=<kunci> (detail).
// Aktif hanya bila PRODUCTS_PAGE=on di .env, agar situs resmi pelanggan tidak menampilkan penawaran.

// Gambar di public/assets/products/ dihasilkan/diolah AI (penanda C2PA pada berkas asal); ganti catatan ini bila memakai foto asli.
const PRODUCTS_PHOTO_NOTE = 'Gambar dibuat dengan bantuan AI sebagai ilustrasi. Bentuk alat dan lokasi sebenarnya dapat berbeda.';

function products_enabled(): bool
{
    return in_array(strtolower((string) env_value('PRODUCTS_PAGE', 'off')), ['1', 'on', 'true'], true);
}

function products_price_label(): string
{
    return (string) env_value('PRODUCTS_PRICE_LABEL', '');
}

function products_rupiah(int $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}

function products_contact_url(): ?string
{
    $url = (string) env_value('PRODUCTS_CONTACT_URL', '');

    return preg_match('#^(https?://|mailto:)#i', $url) === 1 ? $url : null;
}

function render_products_page(string $itemKey): void
{
    $products = ews_products();
    $item = $products[$itemKey] ?? null;
    if ($itemKey !== '' && $item === null) {
        http_response_code(404);
    }
    $title = $item['name'] ?? 'Produk EWS';
    $summary = $item['summary'] ?? 'Empat sistem peringatan dini untuk cuaca, angin puting beliung, pasang surut, dan sungai. Lengkap dari sensor di lapangan sampai dashboard.';
    $contact = products_contact_url();
    $price = products_price_label();
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#07131f">
        <meta name="description" content="<?= e($summary) ?>">
        <title><?= e($title) ?> · Early Warning System</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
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
            <nav class="lp-links" id="lp-menu" aria-label="Navigasi produk">
                <a href="/?page=products"<?= $item === null ? ' aria-current="page"' : '' ?>>Semua produk</a>
                <?php foreach ($products as $key => $product): ?>
                    <a href="/?page=products&amp;item=<?= e($key) ?>"<?= $key === $itemKey ? ' aria-current="page"' : '' ?>><?= e(products_short_name($key)) ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="lp-nav-actions">
                <a class="lp-btn lp-btn-small" href="/?page=home">Beranda</a>
                <button class="lp-menu-toggle" type="button" aria-controls="lp-menu" aria-expanded="false" aria-label="Buka menu" data-lp-menu><?= landing_icon('menu') ?></button>
            </div>
        </div>
    </header>

    <main id="lp-main">
        <section class="pr-hero">
            <div class="lp-container<?= $item !== null ? ' pr-hero-grid' : '' ?>">
                <div>
                <?php if ($item !== null): ?>
                    <p class="pr-crumb"><a href="/?page=products">Produk EWS</a> / <?= e($item['name']) ?></p>
                    <span class="lp-icon lp-icon-lg lp-icon-<?= e($item['icon']) ?>"><?= landing_icon($item['icon']) ?></span>
                <?php endif; ?>
                <h1><?= e($title) ?></h1>
                <p class="pr-lead"><?= e($summary) ?></p>
                <?php if ($item !== null): ?>
                    <p class="pr-price"><span>Mulai dari</span> <strong><?= e(products_rupiah($item['price'])) ?></strong> <small><?= e(products_rupiah($item['price_tax'])) ?> termasuk pajak</small></p>
                <?php elseif ($price !== ''): ?>
                    <p class="pr-price"><span>Harga</span> <strong><?= e($price) ?></strong> <small>tergantung jumlah titik dan kebutuhan</small></p>
                <?php endif; ?>
                <div class="lp-actions">
                    <?php if ($contact !== null): ?>
                        <a class="lp-btn lp-btn-glow" href="<?= e($contact) ?>" target="_blank" rel="noopener">Minta penawaran <?= landing_icon('arrow') ?></a>
                    <?php endif; ?>
                    <?php if ($item !== null): ?>
                        <a class="lp-btn lp-btn-ghost" href="<?= e($item['catalog']) ?>" target="_blank" rel="noopener">Lihat di e-Katalog</a>
                    <?php else: ?>
                        <a class="lp-btn lp-btn-ghost" href="/?page=status">Lihat status langsung</a>
                    <?php endif; ?>
                </div>
                </div>
                <?php if ($item !== null): ?>
                    <img class="pr-hero-photo" src="<?= e(asset_url('products/' . $item['photos'][0][0])) ?>" width="900" height="1200" alt="<?= e('Ilustrasi ' . $item['name']) ?>">
                <?php endif; ?>
            </div>
        </section>
        <?php $item === null ? render_products_list($products) : render_product_detail($item); ?>
    </main>

    <footer class="lp-footer">
        <div class="lp-container lp-footer-bottom">
            <span>© <?= date('Y') ?> Early Warning System</span>
            <span><a href="/?page=home">Beranda</a> · <a href="/?page=privacy">Kebijakan Privasi</a></span>
        </div>
    </footer>
    </body>
    </html>
    <?php
}

function products_short_name(string $key): string
{
    return ['cuaca' => 'Cuaca', 'tornado' => 'Puting beliung', 'pasang-surut' => 'Pasang surut', 'sungai' => 'Sungai'][$key] ?? $key;
}

function render_products_list(array $products): void
{
    ?>
    <section class="lp-section pr-section">
        <div class="lp-container pr-list">
            <?php foreach ($products as $key => $product): ?>
                <article class="pr-product pr-product-<?= e($product['icon']) ?>">
                    <img class="pr-cover" src="<?= e(asset_url('products/' . $product['photos'][0][0])) ?>" width="900" height="1200" loading="lazy" alt="<?= e('Ilustrasi ' . $product['name']) ?>">
                    <h2><a href="/?page=products&amp;item=<?= e($key) ?>"><?= e($product['name']) ?></a></h2>
                    <p><?= e($product['summary']) ?></p>
                    <h3>Sensor</h3>
                    <ul class="pr-chips">
                        <?php foreach ($product['groups']['Sensor'] as [$name]): ?><li><?= e($name) ?></li><?php endforeach; ?>
                    </ul>
                    <p class="pr-from">Mulai dari <strong><?= e(products_rupiah($product['price'])) ?></strong></p>
                    <p class="pr-more"><?= array_sum(array_map('count', $product['groups'])) ?> komponen dan fitur <span>Lihat detail <?= landing_icon('arrow') ?></span></p>
                </article>
            <?php endforeach; ?>
        </div>
        <div class="lp-container"><p class="pr-note pr-note-list"><?= e(PRODUCTS_PHOTO_NOTE) ?></p></div>
    </section>
    <?php
}

function render_product_detail(array $product): void
{
    $sections = [
        'Perangkat di lapangan' => ['Sensor', 'Controller & komunikasi', 'Energi mandiri', 'Daya & proteksi', 'Proteksi & instalasi', 'Alarm & output'],
        'Sistem dan dashboard' => ['Fitur utama', 'Dashboard web', 'Notifikasi', 'Teknologi'],
    ];
    ?>
    <section class="lp-section pr-section">
        <div class="lp-container">
            <h2 class="pr-title">Tingkat peringatan</h2>
            <ol class="pr-levels">
                <?php foreach ($product['levels'] as [$level, $name, $condition, $text]): ?>
                    <li class="pr-level pr-level-<?= e($level) ?>">
                        <strong><?= e($name) ?></strong>
                        <span><?= e($condition) ?></span>
                        <p><?= e($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <h2 class="pr-title">Ilustrasi pemasangan</h2>
            <p class="pr-note"><?= e(PRODUCTS_PHOTO_NOTE) ?></p>
            <div class="pr-photos">
                <?php foreach ($product['photos'] as [$file, $place]): ?>
                    <figure>
                        <img src="<?= e(asset_url('products/' . $file)) ?>" width="900" height="1200" loading="lazy" alt="<?= e('Ilustrasi ' . $product['name'] . ' di ' . $place) ?>">
                        <figcaption><?= e($place) ?></figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>
            <?php foreach ($sections as $heading => $groups): ?>
                <h2 class="pr-title"><?= e($heading) ?></h2>
                <?php foreach ($groups as $group): ?>
                    <?php if (!isset($product['groups'][$group])) { continue; } ?>
                    <section class="pr-group">
                        <h3><?= e($group) ?></h3>
                        <dl>
                            <?php foreach ($product['groups'][$group] as [$name, $type, $text]): ?>
                                <div>
                                    <dt><?= e($name) ?><?php if ($type !== ''): ?><small><?= e($type) ?></small><?php endif; ?></dt>
                                    <dd><?= e($text) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    </section>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
}
