// Laporan situasi (cetak) dan layar posko (jam, layar penuh, pembaruan tanpa memuat ulang halaman).
(() => {
    document.querySelectorAll('[data-print]').forEach((button) => button.addEventListener('click', () => window.print()));

    const clock = document.querySelector('[data-clock]');
    if (clock) {
        const fmt = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
        const tick = () => { clock.textContent = fmt.format(new Date()).replace(/:/g, '.'); };
        tick();
        setInterval(tick, 1000);
    }

    const full = document.querySelector('[data-fullscreen]');
    if (full) {
        if (!document.documentElement.requestFullscreen) {
            full.hidden = true;
        } else {
            full.addEventListener('click', () => {
                if (document.fullscreenElement) document.exitFullscreen();
                else document.documentElement.requestFullscreen().catch(() => {});
            });
            document.addEventListener('fullscreenchange', () => {
                full.textContent = document.fullscreenElement ? 'Keluar layar penuh' : 'Layar penuh';
            });
        }
    }

    // Layar posko: ambil ulang halaman tiap 60 detik lalu ganti isi panel (peta tetap, warna penanda diperbarui).
    if (!document.querySelector('.posko')) return;
    const swap = ['.posko-kpis', '.posko-stations', '.posko-side', '.posko-brand small'];
    const refresh = async () => {
        try {
            const response = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store' });
            if (response.redirected || !response.ok) {
                location.reload();
                return;
            }
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            swap.forEach((selector) => {
                const now = document.querySelector(selector);
                const next = doc.querySelector(selector);
                if (now && next) now.replaceWith(next);
            });
            const data = doc.getElementById('ps-data');
            const markers = document.querySelector('[data-ps-markers]');
            if (data && markers) {
                JSON.parse(data.textContent || '[]').forEach((point, index) => {
                    const marker = markers.children[index];
                    if (marker) marker.className = 'ps-marker ps-lv-' + point.level;
                });
            }
        } catch (error) {
            // jaringan terputus: coba lagi pada putaran berikutnya
        }
    };
    setInterval(refresh, 60000);
})();
