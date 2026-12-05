// Pertahankan posisi gulir menu sidebar antar halaman agar menu tidak "melompat" ke atas.
// Dimuat tanpa defer di akhir <aside class="app-sidebar">, sehingga posisi dipulihkan
// sebelum halaman pertama kali digambar.
(() => {
    const nav = document.querySelector('.app-nav');
    if (!nav) {
        return;
    }
    const key = 'ews-sidebar-scroll';
    const saved = Number(sessionStorage.getItem(key));
    if (Number.isFinite(saved) && saved > 0) {
        nav.scrollTop = saved;
    } else {
        nav.querySelector('.nav-link.is-active')?.scrollIntoView({ block: 'nearest' });
    }
    const save = () => sessionStorage.setItem(key, String(nav.scrollTop));
    nav.addEventListener('click', save);
    addEventListener('pagehide', save);
})();
