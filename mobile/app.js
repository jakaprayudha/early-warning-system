/* EWS Monitor — aplikasi mobile (PWA) untuk pemantauan EWS.
 * Hanya pemantauan: tidak ada pengelolaan master data. Data diambil dari:
 *   /?page=mobile-api&action=catalog  → pengguna, jenis EWS, stasiun, ambang
 *   /?page=api-{jenis}-feed            → pembacaan terbaru tiap stasiun (dan riwayat hari ini per stasiun)
 * Semua elemen dibuat lewat DOM (tanpa innerHTML berisi data) dan tanpa gaya inline (CSP self). */
(() => {
    'use strict';

    const CACHE_KEY = 'ews.mobile.cache.v1';
    const PREF_KEY = 'ews.mobile.prefs.v1';
    const LEVELS = ['normal', 'watch', 'alert', 'warning'];
    const RANK = { offline: 0, stale: 0, normal: 1, watch: 2, alert: 3, warning: 4 };
    const LEVEL_LABEL = { normal: 'Normal', watch: 'Waspada', alert: 'Siaga', warning: 'Awas', stale: 'Data terlambat', offline: 'Tidak ada data' };
    const TREND = {
        NAIK: 'Naik', TURUN: 'Turun', STABIL: 'Stabil', rising: 'Naik', falling: 'Turun', steady: 'Stabil', TIDAK_ADA_DATA: '—',
    };
    const DECIMALS = { 'mm/jam': 1, cm: 1, m: 2, 'km/jam': 1 };
    const TYPE_ICON = {
        weather: 'M7 16a4 4 0 1 1 .9-7.9A5.5 5.5 0 0 1 18.5 10 3.5 3.5 0 0 1 18 17H7M8 19l-1 2m5-2-1 2m5-2-1 2',
        river: 'M3 8c2 0 2-2 4.5-2S10 8 12 8s2.5-2 4.5-2S19 8 21 8M3 13c2 0 2-2 4.5-2s2.5 2 4.5 2 2.5-2 4.5-2 2.5 2 4.5 2M3 18c2 0 2-2 4.5-2s2.5 2 4.5 2 2.5-2 4.5-2 2.5 2 4.5 2',
        tide: 'M8 3v8m-3-3 3 3 3-3m5 3V3m-3 3 3-3 3 3M3 17c2 0 2-2 4.5-2s2.5 2 4.5 2 2.5-2 4.5-2 2.5 2 4.5 2',
        tornado: 'M3 5h18M5 9h14M7 13h10M9 17h6m-4 4h2',
    };
    // Parameter tambahan yang ditampilkan di halaman detail tiap jenis EWS.
    const EXTRA = {
        weather: [
            ['rain_total_mm', 'Hujan hari ini', 'mm', 1],
            ['temperature_c', 'Suhu', '°C', 1],
            ['humidity_pct', 'Kelembapan', '%', 0],
            ['wind_kmh', 'Angin', 'km/jam', 1, 'wind_direction'],
            ['pressure_hpa', 'Tekanan', 'hPa', 1],
        ],
        river: [
            ['change_1h_cm', 'Perubahan 1 jam', 'cm', 1, null, true],
            ['trend', 'Tren', '', null],
            ['sensor_distance_cm', 'Jarak sensor', 'cm', 1],
        ],
        tide: [
            ['change_1h_m', 'Perubahan 1 jam', 'm', 3, null, true],
            ['trend', 'Tren', '', null],
            ['sensor_distance_m', 'Jarak sensor', 'm', 3],
        ],
        tornado: [
            ['change_1h_kmh', 'Perubahan 1 jam', 'km/jam', 1, null, true],
            ['wind_direction', 'Arah angin', '', null],
            ['temperature_c', 'Suhu', '°C', 1],
            ['humidity_pct', 'Kelembapan', '%', 0],
            ['pressure_hpa', 'Tekanan', 'hPa', 1],
            ['rain_mm', 'Curah hujan', 'mm', 1],
            ['lightning_count', 'Jumlah petir', '', 0],
            ['lightning_distance', 'Jarak petir', 'km', 1],
        ],
    };

    const state = {
        catalog: null,      // respons mobile-api
        feeds: {},          // jenis → { rows: {kode: baris}, at: ISO, error: bool }
        lastOk: null,       // waktu pemuatan berhasil terakhir (ms)
        loading: false,
        auth: 'unknown',    // unknown | ok | login | forbidden
        known: {},          // jenis:kode → level terakhir (untuk deteksi kenaikan level)
        detail: null,       // { key, rows, at } riwayat stasiun yang sedang dibuka
        forecast: null,     // { key, data, at, error } prediksi 24 jam stasiun yang sedang dibuka
        forecastSummary: null, // { items, at } ringkasan prediksi semua stasiun (Beranda)
        updateReady: false, // versi kerangka aplikasi di server berbeda dari yang terpasang
        push: { checked: false, enabled: false, subscribed: false, busy: false }, // Web Push (app/push.php)
        reports: {},        // kunci ('all' | jenis:kode | status:…) → { items, counts, canHandle, at, error }
        report: null,       // { id, item, error } laporan yang sedang dibuka
        incidents: null,    // { items, canManage, at, error, loading } kejadian aktif
        incident: null,     // { id, item, assignees, canManage, error } kejadian yang sedang dibuka
        draft: null,        // isian formulir laporan (bertahan saat layar dirender ulang)
        sop: null,          // { key, data, error, busy } checklist SOP stasiun yang sedang dibuka
        sopLevel: {},       // jenis:kode → level checklist yang dipilih pengguna
        installPrompt: null,
        timer: null,
        animateNext: false, // paksa animasi masuk pada render berikutnya
        screen: null,       // layar terakhir yang dirender
    };
    const REDUCED = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const prefs = Object.assign({ refresh: 120, notify: false, mapType: 'all' }, readJSON(PREF_KEY) || {});

    // ------------------------------------------------------------ utilitas

    function readJSON(key) {
        try {
            return JSON.parse(localStorage.getItem(key) || 'null');
        } catch (error) {
            return null;
        }
    }
    function writeJSON(key, value) {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch (error) {
            // penyimpanan penuh / mode privat: abaikan
        }
    }

    // Pembuat elemen: h('div', {class: 'x', onclick: fn}, 'teks', anak, ...)
    function h(tag, attrs, ...children) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs || {})) {
            if (value === null || value === undefined || value === false) continue;
            if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else if (key === 'class') node.className = value;
            else node.setAttribute(key, value === true ? '' : value);
        }
        append(node, children);
        return node;
    }
    function append(node, children) {
        for (const child of children.flat(Infinity)) {
            if (child === null || child === undefined || child === false) continue;
            node.appendChild(typeof child === 'object' ? child : document.createTextNode(String(child)));
        }
        return node;
    }
    function svg(tag, attrs, ...children) {
        const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
        for (const [key, value] of Object.entries(attrs || {})) {
            if (value !== null && value !== undefined) node.setAttribute(key, value);
        }
        children.flat().forEach((child) => child && node.appendChild(typeof child === 'object' ? child : document.createTextNode(String(child))));
        return node;
    }
    function icon(path) {
        return svg('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' }, svg('path', { d: path }));
    }

    function fmt(value, decimals) {
        if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) return '—';
        return Number(value).toLocaleString('id-ID', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    }
    function fmtSigned(value, decimals) {
        if (value === null || value === undefined || Number.isNaN(Number(value))) return '—';
        return (Number(value) > 0 ? '+' : '') + fmt(value, decimals);
    }
    function clock(iso) {
        if (!iso) return '—';
        const date = new Date(iso);
        return Number.isNaN(date.getTime()) ? '—' : date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    }
    function ago(iso) {
        if (!iso) return 'belum ada data';
        const minutes = Math.round((Date.now() - Date.parse(iso)) / 60000);
        if (Number.isNaN(minutes)) return '—';
        if (minutes < 1) return 'baru saja';
        if (minutes < 60) return minutes + ' mnt lalu';
        if (minutes < 1440) return Math.floor(minutes / 60) + ' jam lalu';
        return Math.floor(minutes / 1440) + ' hari lalu';
    }
    function initials(name) {
        return String(name || '?').trim().split(/\s+/).slice(0, 2).map((part) => part[0] || '').join('').toUpperCase() || '?';
    }

    // ------------------------------------------------------------ status level

    function compare(value, threshold) {
        switch (threshold.op) {
            case '>': return value > threshold.value;
            case '<': return value < threshold.value;
            case '<=': return value <= threshold.value;
            default: return value >= threshold.value;
        }
    }
    function levelOf(value, thresholds) {
        let level = 'normal';
        for (const severity of ['watch', 'alert', 'warning']) {
            if (thresholds && thresholds[severity] && compare(value, thresholds[severity])) level = severity;
        }
        return level;
    }

    // Status satu stasiun dari baris feed terbaru (offline / terlambat / normal…awas).
    function statusOf(type, station) {
        const row = (state.feeds[type.code] && state.feeds[type.code].rows[station.code]) || null;
        const observedAt = row && row.observed_at ? row.observed_at : null;
        const raw = row ? row[type.metric] : null;
        const value = raw === null || raw === undefined || raw === '' ? null : Number(raw);
        if (!observedAt) return { level: 'offline', value: null, observedAt: null, row };
        const ageMinutes = (Date.now() - Date.parse(observedAt)) / 60000;
        const measured = value === null ? null : levelOf(value, station.thresholds);
        if (ageMinutes > (state.catalog.stale_minutes || 15)) {
            return { level: 'stale', measured, value, observedAt, row };
        }
        if (value === null) {
            // Cuaca: intensitas hujan kosong berarti belum ada kenaikan akumulasi → tidak hujan.
            return type.code === 'weather' ? { level: 'normal', value: 0, observedAt, row } : { level: 'offline', value: null, observedAt, row };
        }
        return { level: measured, value, observedAt, row };
    }

    function allStations() {
        const list = [];
        for (const type of (state.catalog ? state.catalog.types : [])) {
            for (const station of type.stations) {
                list.push({ type, station, status: statusOf(type, station) });
            }
        }
        return list;
    }
    function worst(items) {
        return items.reduce((best, item) => (RANK[item.status.level] > RANK[best] ? item.status.level : best), 'normal');
    }
    function findStation(typeCode, code) {
        const type = state.catalog && state.catalog.types.find((item) => item.code === typeCode);
        const station = type && type.stations.find((item) => item.code === code);
        return type && station ? { type, station } : null;
    }
    function valueText(type, status) {
        return fmt(status.value, DECIMALS[type.unit] ?? 1);
    }
    function chip(level, text) {
        return h('span', { class: 'chip lv lv-' + level }, text || LEVEL_LABEL[level]);
    }

    // Petunjuk arah ke stasiun lewat Google Maps (membuka aplikasi Maps di HP bila terpasang).
    function directionsUrl(station) {
        return 'https://www.google.com/maps/dir/?api=1&destination=' + station.lat + ',' + station.lng + '&travelmode=driving';
    }
    function placeUrl(station) {
        return 'https://www.google.com/maps/search/?api=1&query=' + station.lat + ',' + station.lng;
    }
    const ICON_ROUTE = 'M9 18 3 21V6l6-3 6 3 6-3v15l-6 3-6-3zm0 0V3m6 18V6';
    const ICON_PIN = 'M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21zm0-9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z';
    function directionsButton(station, extraClass) {
        return h('a', { class: 'btn' + (extraClass ? ' ' + extraClass : ''), href: directionsUrl(station), target: '_blank', rel: 'noopener' }, icon(ICON_ROUTE), 'Petunjuk arah');
    }

    // Radar mini (gaya landing page): sapuan berputar dan titik stasiun sesuai posisi & level.
    function radar(items, size) {
        const box = h('div', { class: 'radar' + (size ? ' radar-' + size : ''), 'aria-hidden': 'true' },
            h('span', { class: 'radar-ring radar-ring-1' }),
            h('span', { class: 'radar-ring radar-ring-2' }),
            h('span', { class: 'radar-ring radar-ring-3' }),
            h('span', { class: 'radar-axis radar-axis-x' }),
            h('span', { class: 'radar-axis radar-axis-y' }),
            h('span', { class: 'radar-sweep' }));
        const located = items.filter((item) => item.station && item.station.lat !== null && item.station.lng !== null);
        if (!located.length) return box;
        const lats = located.map((item) => item.station.lat);
        const lngs = located.map((item) => item.station.lng);
        const midLat = (Math.max(...lats) + Math.min(...lats)) / 2;
        const midLng = (Math.max(...lngs) + Math.min(...lngs)) / 2;
        const span = Math.max(Math.max(...lats) - Math.min(...lats), Math.max(...lngs) - Math.min(...lngs), 0.01);
        located.slice(0, 40).forEach((item, index) => {
            let dx = (item.station.lng - midLng) / span;
            let dy = (midLat - item.station.lat) / span;
            const dist = Math.hypot(dx, dy);
            if (dist > 0.5) {
                dx = (dx / dist) * 0.5;
                dy = (dy / dist) * 0.5;
            }
            const level = item.status.level;
            const dot = h('span', { class: 'radar-dot lv lv-' + level + (RANK[level] >= RANK.watch ? ' is-hot' : '') });
            dot.style.left = (50 + dx * 76) + '%';
            dot.style.top = (50 + dy * 76) + '%';
            dot.style.setProperty('--d', ((index * 0.37) % 2.4).toFixed(2) + 's');
            box.appendChild(dot);
        });
        return box;
    }
    // Contoh titik untuk layar login (tanpa data pengguna).
    function demoRadar() {
        const demo = [[0.3, -0.25, 'normal'], [0.62, 0.2, 'watch'], [0.42, 0.62, 'normal'], [-0.4, 0.3, 'alert'], [-0.2, -0.5, 'normal'], [0.1, 0.05, 'warning']];
        return radar(demo.map(([x, y, level]) => ({ station: { lat: -y, lng: x }, status: { level } })), 'lg');
    }

    // Angka bergulir naik (count-up) saat tampilan dibuka.
    function countUp(node, target, decimals, suffixNode) {
        if (REDUCED || !Number.isFinite(target)) return;
        const start = performance.now();
        const duration = 900;
        const frame = (now) => {
            const t = Math.min(1, (now - start) / duration);
            const eased = 1 - Math.pow(1 - t, 3);
            node.firstChild.nodeValue = fmt(target * eased, decimals);
            if (t < 1) requestAnimationFrame(frame);
        };
        node.firstChild.nodeValue = fmt(0, decimals);
        requestAnimationFrame(frame);
    }

    // ------------------------------------------------------------ data

    async function getJSON(url) {
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        if (response.status === 401) {
            const error = new Error('unauthorized');
            error.auth = 'login';
            throw error;
        }
        if (response.status === 403 && url.includes('mobile-api')) {
            const error = new Error('forbidden');
            error.auth = 'forbidden';
            throw error;
        }
        if (!response.ok) throw new Error('HTTP ' + response.status);
        return response.json();
    }

    function restoreCache() {
        const cache = readJSON(CACHE_KEY);
        if (!cache || !cache.catalog) return false;
        state.catalog = cache.catalog;
        state.feeds = cache.feeds || {};
        state.lastOk = cache.lastOk || null;
        state.known = cache.known || {};
        state.auth = 'ok';
        return true;
    }
    function saveCache() {
        writeJSON(CACHE_KEY, { catalog: state.catalog, feeds: state.feeds, lastOk: state.lastOk, known: state.known });
    }
    function clearCache() {
        localStorage.removeItem(CACHE_KEY);
        state.catalog = null;
        state.feeds = {};
        state.known = {};
        state.lastOk = null;
        state.detail = null;
    }

    async function load(manual) {
        if (state.loading) return;
        state.loading = true;
        refreshBtn.classList.add('spinning');
        app.classList.add('is-loading');
        try {
            const catalog = await getJSON('/?page=mobile-api&action=catalog');
            const firstLoad = state.catalog === null || state.catalog.user.email !== catalog.user.email;
            if (firstLoad && state.catalog !== null) clearCache();
            state.catalog = catalog;
            state.auth = 'ok';
            checkBuild(catalog.build, manual);
            syncPush();
            const results = await Promise.allSettled(catalog.types.map((type) => getJSON(type.feed)));
            let failed = 0;
            catalog.types.forEach((type, index) => {
                const result = results[index];
                if (result.status === 'fulfilled' && Array.isArray(result.value.stations)) {
                    const rows = {};
                    result.value.stations.forEach((row) => { rows[row.code] = row; });
                    state.feeds[type.code] = { rows, at: result.value.generated_at || new Date().toISOString(), error: false };
                } else {
                    failed += 1;
                    state.feeds[type.code] = Object.assign({ rows: {}, at: null }, state.feeds[type.code] || {}, { error: true });
                }
            });
            state.lastOk = Date.now();
            detectChanges(firstLoad);
            saveCache();
            setNet(failed ? 'Sebagian data sensor gagal dimuat (' + failed + ' jenis EWS). Menampilkan data terakhir.' : null, failed > 0);
            if (manual && manual !== 'check') toast('Data diperbarui ' + clock(new Date().toISOString()));
        } catch (error) {
            if (error.auth) {
                state.auth = error.auth;
                if (error.auth === 'login') clearCache();
            } else {
                setNet(navigator.onLine
                    ? 'Server tidak dapat dihubungi. Menampilkan data terakhir' + (state.lastOk ? ' (' + clock(new Date(state.lastOk).toISOString()) + ')' : '') + '.'
                    : 'Anda sedang luring. Menampilkan data terakhir' + (state.lastOk ? ' (' + clock(new Date(state.lastOk).toISOString()) + ')' : '') + '.', true);
            }
        } finally {
            state.loading = false;
            refreshBtn.classList.remove('spinning');
            app.classList.remove('is-loading');
            render();
            if (state.detail && state.auth === 'ok') {
                loadDetail(false);
                loadForecast(manual === true);
            }
            if (state.auth === 'ok') loadForecastSummary(manual);
        }
    }

    // ------------------------------------------------------------ prediksi & pembaruan aplikasi

    const BUILD = (document.querySelector('meta[name="app-build"]') || {}).content || '';
    function checkBuild(serverBuild, manual) {
        const ready = Boolean(serverBuild && BUILD && serverBuild !== BUILD);
        if (ready && !state.updateReady) toast('Versi baru EWS Monitor tersedia. Ketuk "Perbarui".');
        state.updateReady = ready;
        updateBar.hidden = !ready;
        if (manual === 'check' && !ready) toast('Aplikasi sudah versi terbaru (build ' + BUILD + ').');
    }
    // Muat ulang ke versi terbaru: service worker baru diaktifkan dulu bila ada, lalu halaman dimuat ulang.
    async function applyUpdate() {
        updateBtn.disabled = true;
        updateBtn.textContent = 'Memperbarui…';
        try {
            if ('serviceWorker' in navigator) {
                const registration = await navigator.serviceWorker.getRegistration('/?page=mobile');
                if (registration) await registration.update();
            }
        } catch (error) { /* tetap muat ulang */ }
        window.location.reload();
    }

    // ------------------------------------------------------------ push (pemberitahuan walau aplikasi tertutup)

    const PUSH_SUPPORTED = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    const PUSH_API = '/?page=mobile-api&action=';

    function b64uBytes(text) {
        const raw = atob(text.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((text.length + 3) % 4));
        return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    }
    function sameKey(subscription, key) {
        const current = subscription.options && subscription.options.applicationServerKey;
        if (!current) return true;
        const a = new Uint8Array(current);
        const b = b64uBytes(key);
        return a.length === b.length && a.every((value, index) => value === b[index]);
    }
    async function postJSON(action, data) {
        const response = await fetch(PUSH_API + action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-EWS-App': '1' },
            body: JSON.stringify(data || {}),
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw Object.assign(new Error(body.error || 'HTTP ' + response.status), { status: response.status, body });
        return body;
    }
    // Pastikan langganan perangkat ini terdaftar untuk akun yang sedang masuk (sekali per sesi aplikasi).
    async function syncPush(force) {
        if (!PUSH_SUPPORTED || (state.push.checked && !force)) return;
        state.push.checked = true;
        try {
            const registration = await navigator.serviceWorker.ready;
            let subscription = await registration.pushManager.getSubscription();
            const info = await getJSON(PUSH_API + 'push-key' + (subscription ? '&endpoint=' + encodeURIComponent(subscription.endpoint) : ''));
            state.push.enabled = Boolean(info.enabled);
            if (prefs.notify && Notification.permission === 'granted' && info.enabled) {
                if (subscription && !sameKey(subscription, info.public_key)) {
                    await subscription.unsubscribe();
                    subscription = null;
                }
                const fresh = !subscription;
                if (fresh) subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64uBytes(info.public_key) });
                if (fresh || !info.subscribed) await postJSON('push-subscribe', subscription.toJSON());
                state.push.subscribed = true;
            } else {
                state.push.subscribed = Boolean(subscription && info.subscribed);
            }
        } catch (error) {
            state.push.subscribed = false;
        }
        if (route().name === 'account') render();
    }
    async function disablePush() {
        if (!PUSH_SUPPORTED) return;
        try {
            const registration = await navigator.serviceWorker.ready;
            const subscription = await registration.pushManager.getSubscription();
            if (subscription) {
                await postJSON('push-unsubscribe', { endpoint: subscription.endpoint }).catch(() => {});
                await subscription.unsubscribe();
            }
        } catch (error) { /* abaikan */ }
        state.push.subscribed = false;
    }
    async function testPush() {
        state.push.busy = true;
        render();
        try {
            await postJSON('push-test');
            toast('Pemberitahuan uji dikirim. Periksa panel notifikasi perangkat.');
        } catch (error) {
            toast('Pemberitahuan uji gagal dikirim. Coba nonaktifkan lalu aktifkan lagi.', 'warning');
        }
        state.push.busy = false;
        render();
    }

    async function loadForecastSummary(force) {
        const fresh = state.forecastSummary && Date.now() - state.forecastSummary.at < 10 * 60000;
        if (fresh && !force) return;
        try {
            const data = await getJSON('/?page=mobile-api&action=forecast-summary');
            state.forecastSummary = { items: Array.isArray(data.items) ? data.items : [], at: Date.now() };
            if (route().name === 'home') render();
        } catch (error) { /* ringkasan prediksi opsional */ }
    }

    async function loadForecast(force) {
        const target = state.detail;
        if (!target) return;
        const key = target.key;
        if (!force && state.forecast && state.forecast.key === key && state.forecast.data && Date.now() - state.forecast.at < 10 * 60000) return;
        if (!state.forecast || state.forecast.key !== key) state.forecast = { key, data: null, at: 0, error: false };
        try {
            const data = await getJSON('/?page=mobile-api&action=forecast&type=' + encodeURIComponent(target.type) + '&code=' + encodeURIComponent(target.code));
            if (!state.forecast || state.forecast.key !== key) return;
            state.forecast = { key, data, at: Date.now(), error: false };
        } catch (error) {
            if (state.forecast && state.forecast.key === key) state.forecast.error = true;
        } finally {
            if (state.detail && state.detail.key === key) render();
        }
    }

    // Beri tahu bila level stasiun naik ke Waspada/Siaga/Awas sejak pemuatan sebelumnya.
    function detectChanges(firstLoad) {
        const raised = [];
        for (const item of allStations()) {
            const key = item.type.code + ':' + item.station.code;
            const level = item.status.level;
            if (!(level in RANK) || level === 'stale' || level === 'offline') continue;
            const before = state.known[key];
            if (!firstLoad && before && RANK[level] > RANK[before] && RANK[level] >= RANK.watch) raised.push(item);
            state.known[key] = level;
        }
        updateBadge();
        if (!raised.length) return;
        raised.sort((a, b) => RANK[b.status.level] - RANK[a.status.level]);
        const top = raised[0];
        const text = LEVEL_LABEL[top.status.level].toUpperCase() + ' · ' + top.station.name + ' (' + valueText(top.type, top.status) + ' ' + top.type.unit + ')'
            + (raised.length > 1 ? ' dan ' + (raised.length - 1) + ' stasiun lain' : '');
        toast(text, top.status.level);
        if (navigator.vibrate) navigator.vibrate(top.status.level === 'warning' ? [300, 120, 300, 120, 300] : [200]);
        // Bila push server aktif, pemberitahuan sistem datang dari server (juga saat aplikasi tertutup).
        if (prefs.notify && !state.push.subscribed && 'Notification' in window && Notification.permission === 'granted' && navigator.serviceWorker) {
            navigator.serviceWorker.ready.then((registration) => {
                raised.slice(0, 3).forEach((item) => registration.showNotification(
                    LEVEL_LABEL[item.status.level] + ' — ' + item.type.label,
                    {
                        body: item.station.name + ': ' + item.type.metric_label + ' ' + valueText(item.type, item.status) + ' ' + item.type.unit + ' (' + clock(item.status.observedAt) + ')',
                        tag: 'ews-' + item.type.code + '-' + item.station.code,
                        renotify: true,
                        icon: '/?page=mobile-asset&f=icons/icon-192.png',
                        badge: '/?page=mobile-asset&f=icons/icon-192.png',
                        data: { url: '/?page=mobile#/s/' + item.type.code + '/' + encodeURIComponent(item.station.code) },
                    }
                ));
            }).catch(() => {});
        }
    }

    function updateBadge() {
        const count = state.catalog ? allStations().filter((item) => RANK[item.status.level] >= RANK.watch).length : 0;
        alertBadge.hidden = count === 0;
        alertBadge.textContent = count > 99 ? '99+' : String(count);
    }

    async function loadDetail(showSpinner) {
        const target = state.detail;
        if (!target) return;
        const found = findStation(target.type, target.code);
        if (!found) return;
        if (showSpinner) refreshBtn.classList.add('spinning');
        try {
            const feed = await getJSON(found.type.feed + '&code=' + encodeURIComponent(target.code) + '&history=1');
            if (state.detail !== target) return;
            target.rows = Array.isArray(feed.history) ? feed.history : (Array.isArray(feed.data) ? feed.data : []);
            target.at = Date.now();
            target.error = false;
            if (feed.latest && state.feeds[found.type.code]) {
                state.feeds[found.type.code].rows[target.code] = Object.assign({ code: target.code }, feed.latest);
            }
        } catch (error) {
            if (state.detail === target) target.error = true;
            if (error.auth) {
                state.auth = error.auth;
                clearCache();
            }
        } finally {
            if (showSpinner) refreshBtn.classList.remove('spinning');
            if (state.detail === target || state.auth !== 'ok') render();
        }
    }

    function schedule() {
        clearInterval(state.timer);
        state.timer = setInterval(() => {
            if (!document.hidden && state.auth === 'ok') load(false);
        }, Math.max(30, prefs.refresh) * 1000);
    }

    // ------------------------------------------------------------ kerangka

    const app = document.getElementById('app');
    const view = document.getElementById('view');
    const topTitle = document.getElementById('topTitle');
    const topKicker = document.getElementById('topKicker');
    const backBtn = document.getElementById('backBtn');
    const refreshBtn = document.getElementById('refreshBtn');
    const scanBtn = document.getElementById('scanBtn');
    const netbar = document.getElementById('netbar');
    const updateBar = document.getElementById('updateBar');
    const updateBtn = document.getElementById('updateBtn');
    updateBtn.addEventListener('click', applyUpdate);
    const toastBox = document.getElementById('toast');
    const alertBadge = document.getElementById('alertBadge');
    const tabbar = document.getElementById('tabbar');
    let toastTimer = null;
    let cleanup = null;

    function toast(text, level) {
        toastBox.textContent = text;
        toastBox.className = 'toast' + (level ? ' lv lv-' + level : '');
        toastBox.hidden = true;
        void toastBox.offsetWidth;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toastBox.hidden = true; }, level && RANK[level] >= RANK.alert ? 8000 : 3500);
    }
    function setNet(text, isError) {
        netbar.hidden = !text;
        netbar.textContent = text || '';
        netbar.classList.toggle('error', Boolean(isError) && navigator.onLine);
    }
    function setTop(title, kicker, back) {
        topTitle.textContent = title;
        topKicker.textContent = kicker || 'Early Warning System';
        backBtn.hidden = !back;
        backBtn.dataset.target = back || '';
        document.title = title + ' · EWS Monitor';
    }
    function setTab(tab) {
        tabbar.querySelectorAll('a').forEach((link) => link.classList.toggle('is-active', link.dataset.tab === tab));
    }

    function route() {
        const parts = (location.hash.replace(/^#\/?/, '') || '').split('/').map((part) => decodeURIComponent(part));
        return { name: parts[0] || 'home', args: parts.slice(1) };
    }

    function render() {
        // Animasi masuk hanya saat layar berganti (rute/login/memuat), bukan saat data diperbarui.
        const screen = state.auth === 'login' || state.auth === 'forbidden' ? 'login' : (!state.catalog ? 'loading' : 'ready' + location.hash);
        const animate = !REDUCED && (state.animateNext || screen !== state.screen);
        state.screen = screen;
        state.animateNext = false;
        renderView();
        view.classList.toggle('is-entering', animate);
        if (!animate) return;
        // Muncul bertahap (fade-up) seperti bagian landing page.
        const blocks = view.querySelectorAll(':scope > *, :scope > .login > *, .type-grid > *, .list > *, .metrics > *, .hero-counts > *, .settings > *');
        let index = 0;
        blocks.forEach((node) => {
            if (node.classList.contains('list') || node.classList.contains('type-grid') || node.classList.contains('metrics') || node.classList.contains('login')) return;
            node.classList.add('rv');
            node.style.setProperty('--i', String(Math.min(index, 14)));
            index += 1;
        });
        view.querySelectorAll('[data-count]').forEach((node) => countUp(node, Number(node.dataset.count), Number(node.dataset.decimals || 0)));
        clearTimeout(render.timer);
        render.timer = setTimeout(() => view.classList.remove('is-entering'), 1800);
    }

    function renderView() {
        if (cleanup) {
            cleanup();
            cleanup = null;
        }
        view.classList.remove('no-pad');
        view.replaceChildren();
        if (state.auth === 'login' || state.auth === 'forbidden') {
            app.dataset.state = 'login';
            scanBtn.hidden = true;
            setTop('EWS Monitor', null, null);
            setNet(null);
            return renderLogin(state.auth === 'forbidden');
        }
        if (!state.catalog) {
            app.dataset.state = 'loading';
            return append(view, [h('div', { class: 'splash' }, demoRadar(), h('p', null, 'Memuat data pemantauan…'))]);
        }
        app.dataset.state = 'ready';
        scanBtn.hidden = false;
        updateBadge();
        const { name, args } = route();
        if (name !== 's') state.detail = null;
        switch (name) {
            case 'incident': return renderIncidentDetail(args[0]);
            case 'report': return args[0] === 'new' ? renderReportForm(args[1], args[2]) : (args[0] ? renderReportDetail(args[0]) : renderReports());
            case 'ews': return renderEws(args[0]);
            case 's': return renderDetail(args[0], args[1]);
            case 'alerts': return renderAlerts();
            case 'map': return renderMap();
            case 'account': return renderAccount();
            default: return renderHome();
        }
    }

    // ------------------------------------------------------------ login

    function renderLogin(forbidden) {
        append(view, [h('div', { class: 'login' },
            h('div', { class: 'login-visual' }, demoRadar(), h('img', { class: 'login-logo', src: '/?page=mobile-asset&f=icons/icon-192.png', alt: '' })),
            h('p', { class: 'live-pill' }, h('span', { class: 'live-dot' }), 'Sistem peringatan dini terpadu'),
            h('div', null,
                h('h2', null, forbidden ? 'Akses monitoring belum tersedia' : h('span', null, 'Pantau EWS ', h('em', null, 'dari genggaman'))),
                h('p', null, forbidden
                    ? 'Akun Anda belum memiliki izin melihat data pemantauan. Hubungi administrator sistem.'
                    : 'Masuk dengan akun EWS Anda untuk melihat kondisi stasiun cuaca, sungai, pasang surut, dan tornado secara realtime.')),
            forbidden ? null : h('ul', null,
                h('li', null, 'Status Normal, Waspada, Siaga, Awas tiap stasiun'),
                h('li', null, 'Grafik pembacaan hari ini & peta lokasi'),
                h('li', null, 'Pemberitahuan saat level naik')),
            h('div', null,
                forbidden
                    ? h('button', { class: 'btn btn-danger', type: 'button', onclick: logout }, 'Keluar')
                    : h('a', { class: 'btn', href: '/?page=mobile-login' }, 'Masuk'),
                forbidden ? null : h('a', { class: 'btn btn-ghost', href: '/?page=signup' }, 'Daftar akun petugas / desa'),
                h('p', { class: 'legal-links' },
                    h('a', { href: '/?page=privacy&from=app' }, 'Kebijakan Privasi'), ' · ',
                    h('a', { href: '/?page=delete-account&from=app' }, 'Hapus akun')))
        )]);
    }

    // ------------------------------------------------------------ beranda

    function renderHome() {
        setTab('home');
        const user = state.catalog.user;
        setTop('Ringkasan', 'Halo, ' + user.name.split(' ')[0], null);
        const items = allStations();
        const top = worst(items);
        const counts = { warning: 0, alert: 0, watch: 0, normal: 0, late: 0 };
        items.forEach((item) => {
            if (item.status.level in counts) counts[item.status.level] += 1;
            else counts.late += 1;
        });
        const headline = !items.length ? 'Belum ada stasiun' : (top === 'normal' ? 'Semua aman' : LEVEL_LABEL[top]);
        append(view, [
            h('section', { class: 'hero lv lv-' + top },
                h('span', { class: 'hero-grid', 'aria-hidden': 'true' }),
                h('span', { class: 'hero-glow hero-glow-a', 'aria-hidden': 'true' }),
                h('span', { class: 'hero-glow hero-glow-b', 'aria-hidden': 'true' }),
                h('div', { class: 'hero-main' },
                    h('div', { class: 'hero-copy' },
                        h('p', { class: 'live-pill' }, h('span', { class: 'live-dot' }), 'Live · ' + items.length + ' stasiun'),
                        h('p', { class: 'hero-status' }, h('em', null, headline)),
                        h('p', { class: 'hero-sub' }, (counts.late ? counts.late + ' tanpa data terbaru · ' : '') + 'Diperbarui ' + (state.lastOk ? ago(new Date(state.lastOk).toISOString()) : '—'))),
                    radar(items)),
                h('div', { class: 'hero-counts' },
                    ['warning', 'alert', 'watch', 'normal'].map((level) => h('div', { class: 'hero-count lv lv-' + level + (counts[level] && level !== 'normal' ? ' is-hot' : '') },
                        h('b', { 'data-count': counts[level] }, String(counts[level])), h('span', null, LEVEL_LABEL[level]))))),
            h('h2', { class: 'section-title' }, 'Jenis EWS'),
            h('div', { class: 'type-grid' }, state.catalog.types.map(typeCard)),
        ]);
        if (!state.catalog.types.length) {
            append(view, [h('div', { class: 'card empty' }, 'Belum ada EWS yang ditetapkan untuk akun Anda.')]);
        }
        const attention = items.filter((item) => RANK[item.status.level] >= RANK.watch)
            .sort((a, b) => RANK[b.status.level] - RANK[a.status.level]);
        append(view, [
            h('h2', { class: 'section-title' }, 'Perlu perhatian', h('small', null, attention.length ? attention.length + ' stasiun' : '')),
            attention.length
                ? h('div', { class: 'list' }, attention.slice(0, 8).map(stationRow))
                : h('div', { class: 'card empty' }, 'Tidak ada stasiun berstatus Waspada, Siaga, atau Awas.'),
            forecastHome(),
        ]);
    }

    // Beranda: stasiun yang diprediksi mencapai Waspada atau lebih dalam 24 jam.
    function forecastHome() {
        const summary = state.forecastSummary;
        const title = h('h2', { class: 'section-title' }, 'Prediksi 24 jam');
        if (!summary) return h('div', { class: 'fc-home' }, title, h('div', { class: 'card empty' }, 'Memuat prediksi…'));
        const known = new Set(allStations().map((item) => item.type.code + ':' + item.station.code));
        const items = summary.items.filter((item) => known.has(item.type + ':' + item.code));
        const risky = items.filter((item) => RANK[item.level] >= RANK.watch)
            .sort((a, b) => RANK[b.level] - RANK[a.level] || String(firstTime(a)).localeCompare(String(firstTime(b))));
        title.appendChild(h('small', null, items.length + ' stasiun dianalisis'));
        if (!risky.length) {
            return h('div', { class: 'fc-home' }, title, h('div', { class: 'card empty fc-calm' }, items.length
                ? 'Tidak ada stasiun yang diprediksi naik ke Waspada atau lebih dalam 24 jam ke depan.'
                : 'Belum ada prediksi untuk stasiun Anda.'));
        }
        return h('div', { class: 'fc-home' }, title, h('div', { class: 'list' }, risky.slice(0, 8).map((item) => {
            const found = findStation(item.type, item.code);
            const type = found ? found.type : { short: item.type, unit: item.unit };
            const when = firstTime(item);
            return h('a', { class: 'card station fc-row lv lv-' + item.level, href: '#/s/' + item.type + '/' + encodeURIComponent(item.code) },
                h('span', { class: 'station-name' }, item.name),
                h('span', { class: 'station-value' },
                    h('b', null, item.peak ? fmt(item.peak.v, item.decimals) : '—', h('small', null, item.unit)),
                    chip(item.level, 'Prediksi ' + LEVEL_LABEL[item.level])),
                h('span', { class: 'station-meta' }, type.short + ' · ' + (when ? 'mulai ± ' + clock(when) + ' (' + inHours(when) + ')' : '') + (item.peak ? ' · puncak ' + clock(item.peak.t) : '')));
        })));
    }
    function firstTime(item) {
        const first = item.first || {};
        return first.watch || first.alert || first.warning || null;
    }
    function inHours(iso) {
        const hours = Math.round((Date.parse(iso) - Date.now()) / 3600000);
        return hours <= 0 ? 'segera' : hours + ' jam lagi';
    }

    function typeCard(type) {
        const items = type.stations.map((station) => ({ type, station, status: statusOf(type, station) }));
        const top = worst(items);
        const late = items.filter((item) => item.status.level === 'stale' || item.status.level === 'offline').length;
        return h('a', { class: 'card type-card lv lv-' + top, href: '#/ews/' + type.code },
            h('div', { class: 'type-row' },
                h('span', { class: 'type-icon' }, icon(TYPE_ICON[type.code])),
                chip(top, items.length ? LEVEL_LABEL[top] : '—')),
            h('div', null,
                h('h3', null, type.short),
                h('p', null, items.length + ' stasiun' + (late ? ' · ' + late + ' tanpa data' : ''))));
    }

    function stationRow(item) {
        const { type, station, status } = item;
        const levelClass = status.level === 'stale' && status.measured ? status.measured : status.level;
        return h('a', { class: 'card station lv lv-' + levelClass, href: '#/s/' + type.code + '/' + encodeURIComponent(station.code) },
            h('span', { class: 'station-name' }, station.name),
            h('span', { class: 'station-value' },
                h('b', { 'data-count': status.level === 'offline' || status.value === null ? null : status.value, 'data-decimals': DECIMALS[type.unit] ?? 1 }, status.level === 'offline' ? '—' : valueText(type, status), status.level === 'offline' ? null : h('small', null, type.unit)),
                chip(status.level)),
            h('span', { class: 'station-meta' }, type.short + ' · ' + shortRegion(station) + ' · ' + ago(status.observedAt)));
    }
    // Wilayah ringkas: bagian terakhir jalur wilayah (mis. kecamatan).
    function shortRegion(station) {
        const parts = String(station.region || '').split('›').map((part) => part.trim()).filter(Boolean);
        return parts.length ? parts[parts.length - 1] : station.code;
    }

    // ------------------------------------------------------------ daftar EWS

    function renderEws(typeCode) {
        setTab('ews');
        const types = state.catalog.types;
        const type = types.find((item) => item.code === typeCode) || types[0];
        if (!type) {
            setTop('EWS', null, null);
            return append(view, [h('div', { class: 'card empty' }, 'Belum ada EWS yang ditetapkan untuk akun Anda.')]);
        }
        setTop(type.label, type.stations.length + ' stasiun · ' + type.metric_label, null);
        const list = h('div', { class: 'list' });
        const fill = (query) => {
            const q = query.trim().toLowerCase();
            const items = type.stations
                .filter((station) => !q || (station.name + ' ' + station.code + ' ' + station.region).toLowerCase().includes(q))
                .map((station) => ({ type, station, status: statusOf(type, station) }))
                .sort((a, b) => RANK[b.status.level] - RANK[a.status.level] || a.station.name.localeCompare(b.station.name, 'id'));
            list.replaceChildren(...(items.length ? items.map(stationRow) : [h('div', { class: 'card empty' }, q ? 'Tidak ada stasiun yang cocok.' : 'Belum ada stasiun aktif.')]));
        };
        const input = h('input', { type: 'search', placeholder: 'Cari stasiun atau wilayah…', 'aria-label': 'Cari stasiun', oninput: (event) => fill(event.target.value) });
        append(view, [
            types.length > 1 ? h('div', { class: 'segmented' }, types.map((item) => h('a', { href: '#/ews/' + item.code, class: item === type ? 'is-active' : null }, item.short))) : null,
            type.stations.length > 5 ? h('div', { class: 'search' }, input) : null,
            state.feeds[type.code] && state.feeds[type.code].error ? h('p', { class: 'muted' }, 'Data sensor ' + type.short + ' gagal dimuat; menampilkan data terakhir.') : null,
            list,
        ]);
        fill('');
    }

    // ------------------------------------------------------------ detail stasiun

    function renderDetail(typeCode, code) {
        setTab('ews');
        const found = findStation(typeCode, code);
        if (!found) {
            setTop('Stasiun', null, '#/ews');
            return append(view, [h('div', { class: 'card empty' }, 'Stasiun tidak ditemukan atau bukan bagian dari akses Anda.')]);
        }
        const { type, station } = found;
        const key = type.code + ':' + station.code;
        if (!state.detail || state.detail.key !== key) {
            state.detail = { key, type: type.code, code: station.code, rows: null, at: null, error: false };
            loadDetail(false);
            loadForecast(false);
        }
        const status = statusOf(type, station);
        const row = status.row || {};
        const decimals = DECIMALS[type.unit] ?? 1;
        setTop(station.name, type.label + ' · ' + station.code, '#/ews/' + type.code);

        const reading = h('section', { class: 'reading lv lv-' + (status.level === 'stale' && status.measured ? status.measured : status.level) },
            h('div', { class: 'reading-top' },
                h('span', { class: 'reading-label' }, type.metric_label),
                chip(status.level)),
            h('p', { class: 'reading-value', 'data-count': status.level === 'offline' || status.value === null ? null : status.value, 'data-decimals': decimals }, status.level === 'offline' ? '—' : valueText(type, status), h('small', null, type.unit)),
            h('div', { class: 'reading-sub' },
                h('span', null, 'Pembacaan ', h('b', null, clock(status.observedAt)), ' (' + ago(status.observedAt) + ')'),
                row.trend && TREND[row.trend] && row.trend !== 'TIDAK_ADA_DATA' ? h('span', null, 'Tren ', h('b', null, TREND[row.trend])) : null),
            thresholdScale(type, station, status));

        const extras = (EXTRA[type.code] || []).map(([field, label, unit, dec, suffixField, signed]) => {
            let text = row[field];
            if (field === 'trend') text = TREND[text] || '—';
            else if (dec !== null) text = signed ? fmtSigned(text, dec) : fmt(text, dec);
            else text = text || '—';
            return h('div', { class: 'card metric' },
                h('span', null, label),
                h('b', null, text),
                unit && text !== '—' ? h('small', null, unit) : null,
                suffixField && row[suffixField] ? h('small', null, ' ' + row[suffixField]) : null);
        });

        const detail = state.detail;
        const rows = (detail.rows || []).filter((item) => item[type.metric] !== null && item[type.metric] !== undefined);
        const chartCard = h('section', { class: 'card chart-card' },
            h('div', { class: 'chart-head' }, h('b', null, type.metric_label + ' hari ini'), h('span', null, type.unit)));
        if (detail.rows === null) chartCard.appendChild(h('p', { class: 'empty' }, detail.error ? 'Riwayat gagal dimuat.' : 'Memuat riwayat…'));
        else if (rows.length < 2) chartCard.appendChild(h('p', { class: 'empty' }, 'Belum cukup data hari ini untuk grafik.'));
        else chartCard.appendChild(lineChart(rows, type, station, decimals));

        const recent = rows.slice(-12).reverse();
        append(view, [
            reading,
            extras.length ? h('h2', { class: 'section-title' }, 'Parameter lain') : null,
            extras.length ? h('div', { class: 'metrics' }, extras) : null,
            h('h2', { class: 'section-title' }, 'Grafik', h('small', null, rows.length ? rows.length + ' pembacaan' : '')),
            chartCard,
            h('h2', { class: 'section-title' }, 'Prediksi 24 jam', h('small', null, state.forecast && state.forecast.data ? 'dibuat ' + clock(state.forecast.data.generated_at) : '')),
            forecastSection(type, station),
            h('h2', { class: 'section-title' }, 'Checklist SOP', h('small', null, sopProgressText())),
            sopSection(type, station, status),
            h('h2', { class: 'section-title' }, 'Laporan lapangan', h('small', null, h('a', { href: '#/report' }, 'Semua laporan'))),
            stationReports(type, station),
            recent.length ? h('h2', { class: 'section-title' }, 'Pembacaan terakhir') : null,
            recent.length ? h('div', { class: 'card' }, h('table', { class: 'table' },
                h('thead', null, h('tr', null, h('th', null, 'Waktu'), h('th', { class: 'num' }, type.unit), h('th', { class: 'num' }, 'Status'))),
                h('tbody', null, recent.map((item) => {
                    const value = Number(item[type.metric]);
                    const level = levelOf(value, station.thresholds);
                    return h('tr', null,
                        h('td', null, clock(item.observed_at)),
                        h('td', { class: 'num' }, fmt(value, decimals)),
                        h('td', { class: 'num' }, chip(level)));
                })))) : null,
            h('h2', { class: 'section-title' }, 'Lokasi'),
            h('div', { class: 'card metric metric-wide' },
                h('span', null, 'Wilayah'), h('b', null, station.region || '—'),
                station.lat !== null ? h('p', { class: 'muted' }, fmt(station.lat, 5) + ', ' + fmt(station.lng, 5)) : null),
            station.sensors && station.sensors.length ? h('p', { class: 'muted sensor-codes' }, 'Kode alat: ' + station.sensors.join(', ')) : null,
            h('div', { class: 'section-title' }),
            station.lat !== null ? directionsButton(station) : h('p', { class: 'muted' }, 'Koordinat stasiun belum diisi, petunjuk arah tidak tersedia.'),
            station.lat !== null ? h('div', { class: 'btn-row' },
                h('a', { class: 'btn btn-ghost', href: '#/map/' + type.code + '/' + encodeURIComponent(station.code) }, icon(ICON_PIN), 'Peta EWS'),
                h('a', { class: 'btn btn-ghost', href: placeUrl(station), target: '_blank', rel: 'noopener' }, 'Google Maps')) : null,
            h('a', { class: 'btn btn-ghost', href: station.web_url }, 'Buka monitor lengkap (web)'),
        ]);
    }

    // Skala ambang: Normal | Waspada | Siaga | Awas dengan penanda nilai saat ini.
    function thresholdScale(type, station, status) {
        const th = station.thresholds || {};
        const marks = ['watch', 'alert', 'warning'].filter((severity) => th[severity]);
        if (!marks.length) {
            return h('p', { class: 'muted scale' }, 'Ambang peringatan belum diatur untuk stasiun ini.');
        }
        const decimals = DECIMALS[type.unit] ?? 1;
        const values = marks.map((severity) => th[severity].value);
        const low = Math.min(0, ...values);
        const high = values[values.length - 1] + (values[values.length - 1] - (values.length > 1 ? values[0] : low)) / Math.max(1, values.length - 1);
        // Posisi penanda: tiap segmen selebar 1/4 skala, interpolasi linier di dalam segmen.
        const bounds = [low, ...values, Math.max(high, values[values.length - 1] + 1)];
        let position = null;
        if (status.value !== null && status.level !== 'offline') {
            const v = status.value;
            const segments = bounds.length - 1;
            let index = segments - 1;
            for (let i = 0; i < segments; i += 1) {
                if (v < bounds[i + 1]) {
                    index = i;
                    break;
                }
            }
            const span = bounds[index + 1] - bounds[index] || 1;
            const within = Math.max(0, Math.min(1, (v - bounds[index]) / span));
            position = ((index + within) / segments) * 100;
        }
        const segClasses = ['normal', ...marks];
        const marker = h('span');
        const wrap = h('div', { class: 'scale' },
            h('div', { class: 'scale-bar' }, segClasses.map((level) => h('i', { class: 'seg-' + level }))),
            h('div', { class: 'scale-marker' }, position === null ? null : marker),
            h('div', { class: 'scale-legend' },
                segClasses.map((level, index) => h('span', null,
                    h('b', null, LEVEL_LABEL[level]),
                    index === 0 ? '< ' + fmt(values[0], decimals) : (th[level].op === '>' ? '> ' : '≥ ') + fmt(th[level].value, decimals)))));
        if (position !== null) marker.style.left = Math.max(2, Math.min(98, position)) + '%';
        wrap.querySelector('.scale-legend').style.gridTemplateColumns = 'repeat(' + segClasses.length + ', 1fr)';
        return wrap;
    }

    // Grafik garis riwayat hari ini dengan garis ambang dan kursor sentuh.
    function lineChart(rows, type, station, decimals) {
        const W = 340;
        const H = 190;
        const pad = { l: 38, r: 10, t: 10, b: 24 };
        const points = rows.map((row) => ({ t: Date.parse(row.observed_at), v: Number(row[type.metric]), row }))
            .filter((point) => !Number.isNaN(point.t) && !Number.isNaN(point.v));
        const t0 = points[0].t;
        const t1 = Math.max(points[points.length - 1].t, t0 + 60000);
        let min = Math.min(...points.map((point) => point.v));
        let max = Math.max(...points.map((point) => point.v));
        const span0 = Math.max(max - min, Math.abs(max) * 0.05, 0.1);
        const ths = ['watch', 'alert', 'warning'].filter((severity) => station.thresholds && station.thresholds[severity])
            .map((severity) => ({ severity, value: station.thresholds[severity].value }))
            .filter((item) => item.value >= min - span0 * 1.5 && item.value <= max + span0 * 1.5);
        ths.forEach((item) => {
            min = Math.min(min, item.value);
            max = Math.max(max, item.value);
        });
        const margin = Math.max((max - min) * 0.08, 0.05);
        min -= margin;
        max += margin;
        if (type.code !== 'tide' && min < 0 && Math.min(...points.map((point) => point.v)) >= 0) min = 0;
        const x = (t) => pad.l + ((t - t0) / (t1 - t0)) * (W - pad.l - pad.r);
        const y = (v) => pad.t + (1 - (v - min) / (max - min)) * (H - pad.t - pad.b);

        const axisDecimals = Math.max(0, Math.min(3, Math.ceil(-Math.log10((max - min) / 3))));
        const chart = svg('svg', { class: 'chart', viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': 'Grafik ' + type.metric_label });
        for (let i = 0; i <= 3; i += 1) {
            const value = min + ((max - min) * i) / 3;
            chart.appendChild(svg('line', { class: 'grid', x1: pad.l, x2: W - pad.r, y1: y(value), y2: y(value) }));
            chart.appendChild(svg('text', { class: 'axis', x: pad.l - 6, y: y(value) + 3, 'text-anchor': 'end' }, fmt(value, axisDecimals)));
        }
        const hours = (t1 - t0) / 3600000;
        const step = (hours > 12 ? 4 : hours > 6 ? 2 : 1) * 3600000;
        for (let t = Math.ceil(t0 / step) * step; t <= t1; t += step) {
            chart.appendChild(svg('text', { class: 'axis', x: x(t), y: H - 6, 'text-anchor': 'middle' }, new Date(t).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })));
        }
        ths.forEach((item) => chart.appendChild(svg('line', { class: 'th th-' + item.severity, x1: pad.l, x2: W - pad.r, y1: y(item.value), y2: y(item.value) })));
        const path = points.map((point, index) => (index ? 'L' : 'M') + x(point.t).toFixed(1) + ' ' + y(point.v).toFixed(1)).join(' ');
        // Garis tergambar perlahan saat grafik stasiun pertama kali tampil.
        const firstDraw = !REDUCED && state.detail && !state.detail.drawn;
        if (state.detail) state.detail.drawn = true;
        chart.appendChild(svg('path', { class: 'area' + (firstDraw ? ' draw' : ''), d: path + ' L' + x(points[points.length - 1].t).toFixed(1) + ' ' + (H - pad.b) + ' L' + x(points[0].t).toFixed(1) + ' ' + (H - pad.b) + ' Z' }));
        chart.appendChild(svg('path', { class: 'line' + (firstDraw ? ' draw' : ''), d: path, pathLength: firstDraw ? 1 : null }));
        const cursor = svg('line', { class: 'cursor', y1: pad.t, y2: H - pad.b, visibility: 'hidden' });
        const dot = svg('circle', { class: 'dot', r: 4.5, visibility: 'hidden' });
        chart.appendChild(cursor);
        chart.appendChild(dot);

        const last = points[points.length - 1];
        const tip = h('div', { class: 'chart-tip' });
        const showTip = (point) => {
            cursor.setAttribute('x1', x(point.t));
            cursor.setAttribute('x2', x(point.t));
            dot.setAttribute('cx', x(point.t));
            dot.setAttribute('cy', y(point.v));
            cursor.setAttribute('visibility', 'visible');
            dot.setAttribute('visibility', 'visible');
            tip.replaceChildren(clock(new Date(point.t).toISOString()) + ' · ', h('b', null, fmt(point.v, decimals) + ' ' + type.unit), ' · ' + LEVEL_LABEL[levelOf(point.v, station.thresholds)]);
        };
        const onMove = (event) => {
            const box = chart.getBoundingClientRect();
            const t = t0 + ((((event.clientX - box.left) / box.width) * W - pad.l) / (W - pad.l - pad.r)) * (t1 - t0);
            let best = points[0];
            for (const point of points) if (Math.abs(point.t - t) < Math.abs(best.t - t)) best = point;
            showTip(best);
        };
        chart.addEventListener('pointerdown', onMove);
        chart.addEventListener('pointermove', onMove);
        const wrap = h('div', null, chart, tip);
        showTip(last);
        return wrap;
    }

    // ------------------------------------------------------------ prediksi stasiun

    function forecastSection(type, station) {
        const fc = state.forecast && state.forecast.key === type.code + ':' + station.code ? state.forecast : null;
        if (!fc || (!fc.data && !fc.error)) return h('section', { class: 'card fc-card' }, h('p', { class: 'empty' }, 'Menghitung prediksi…'));
        if (!fc.data) return h('section', { class: 'card fc-card' }, h('p', { class: 'empty' }, 'Prediksi belum dapat dimuat. Coba perbarui beberapa saat lagi.'));
        const data = fc.data;
        if (!data.points || !data.points.length) {
            return h('section', { class: 'card fc-card' }, h('p', { class: 'empty' }, 'Belum ada data stasiun yang cukup untuk membuat prediksi.'));
        }
        const decimals = data.decimals ?? (DECIMALS[type.unit] ?? 1);
        const level = data.summary.level || 'normal';
        const first = data.summary.first || {};
        const reach = ['warning', 'alert', 'watch'].filter((lv) => first[lv]).map((lv) =>
            h('li', { class: 'lv lv-' + lv }, h('b', null, LEVEL_LABEL[lv]), ' mulai ± ' + clock(first[lv]) + ' (' + inHours(first[lv]) + ')'));
        const peak = data.summary.peak;
        const skill = data.skill;
        const skillText = skill && (skill.mae_short !== null || skill.mae_long !== null)
            ? 'Akurasi 7 hari: selisih rata-rata ' + [skill.mae_short !== null ? '±' + fmt(skill.mae_short, decimals) + ' ' + data.unit + ' (1–6 jam)' : null,
                skill.mae_long !== null ? '±' + fmt(skill.mae_long, decimals) + ' ' + data.unit + ' (7–24 jam)' : null].filter(Boolean).join(', ')
            : 'Akurasi dihitung otomatis setelah prediksi dibandingkan dengan data aktual.';
        return h('section', { class: 'card fc-card lv lv-' + level },
            h('div', { class: 'fc-head' },
                h('div', null,
                    h('span', { class: 'reading-label' }, 'Level tertinggi diprediksi'),
                    h('p', { class: 'fc-peak' }, peak ? fmt(peak.v, decimals) : '—', h('small', null, data.unit + (peak ? ' · ' + clock(peak.t) : '')))),
                chip(level)),
            reach.length
                ? h('ul', { class: 'fc-reach' }, reach)
                : h('p', { class: 'fc-calm-text' }, 'Diprediksi tetap ' + LEVEL_LABEL[level] + ' selama 24 jam ke depan.'),
            forecastChart(data, type, station, decimals),
            h('div', { class: 'fc-legend' },
                h('span', { class: 'fc-key fc-key-obs' }, 'Terukur'),
                h('span', { class: 'fc-key fc-key-fc' }, 'Prediksi'),
                h('span', { class: 'fc-key fc-key-band' }, 'Rentang 90%')),
            h('ul', { class: 'fc-meta' },
                h('li', null, h('b', null, 'Model: '), data.model.name),
                h('li', null, h('b', null, 'Basis: '), data.model.basis + (data.model.history_days ? ' (' + fmt(data.model.history_days, 1) + ' hari riwayat)' : '')),
                h('li', null, skillText),
                (data.notes || []).map((note) => h('li', null, note))),
            h('p', { class: 'fc-disclaimer' }, 'Prediksi adalah perkiraan, bukan peringatan resmi. Ikuti status terukur dan arahan petugas.'));
    }

    // Grafik: terukur 24 jam terakhir (garis penuh) + prediksi 24 jam (garis putus-putus dan rentang).
    function forecastChart(data, type, station, decimals) {
        const W = 340;
        const H = 200;
        const pad = { l: 38, r: 10, t: 12, b: 24 };
        const obs = (data.observed || []).map((p) => ({ t: Date.parse(p.t), v: Number(p.v) })).filter((p) => !Number.isNaN(p.t));
        const fc = data.points.map((p) => ({ t: Date.parse(p.t), v: Number(p.v), lo: Number(p.lo), hi: Number(p.hi), level: p.level, prob: p.prob }));
        const all = obs.concat(fc);
        const t0 = all[0].t;
        const t1 = fc[fc.length - 1].t;
        let min = Math.min(...obs.map((p) => p.v), ...fc.map((p) => p.lo));
        let max = Math.max(...obs.map((p) => p.v), ...fc.map((p) => p.hi));
        const span0 = Math.max(max - min, Math.abs(max) * 0.05, 0.1);
        const th = station.thresholds || {};
        const ths = ['watch', 'alert', 'warning'].filter((s) => th[s]).map((s) => ({ severity: s, value: th[s].value }))
            .filter((item) => item.value <= max + span0 * 1.5);
        ths.forEach((item) => { max = Math.max(max, item.value); min = Math.min(min, item.value); });
        const margin = Math.max((max - min) * 0.08, 0.05);
        min -= margin;
        max += margin;
        if (type.code !== 'tide' && min < 0) min = 0;
        const x = (t) => pad.l + ((t - t0) / Math.max(1, t1 - t0)) * (W - pad.l - pad.r);
        const y = (v) => pad.t + (1 - (v - min) / (max - min)) * (H - pad.t - pad.b);
        const chart = svg('svg', { class: 'chart fc-chart', viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': 'Grafik prediksi ' + type.metric_label });
        const axisDecimals = Math.max(0, Math.min(3, Math.ceil(-Math.log10((max - min) / 3))));
        for (let i = 0; i <= 3; i += 1) {
            const value = min + ((max - min) * i) / 3;
            chart.appendChild(svg('line', { class: 'grid', x1: pad.l, x2: W - pad.r, y1: y(value), y2: y(value) }));
            chart.appendChild(svg('text', { class: 'axis', x: pad.l - 6, y: y(value) + 3, 'text-anchor': 'end' }, fmt(value, axisDecimals)));
        }
        const step = 6 * 3600000;
        for (let t = Math.ceil(t0 / step) * step; t <= t1; t += step) {
            chart.appendChild(svg('text', { class: 'axis', x: x(t), y: H - 6, 'text-anchor': 'middle' }, new Date(t).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })));
        }
        ths.forEach((item) => chart.appendChild(svg('line', { class: 'th th-' + item.severity, x1: pad.l, x2: W - pad.r, y1: y(item.value), y2: y(item.value) })));
        const band = fc.map((p, i) => (i ? 'L' : 'M') + x(p.t).toFixed(1) + ' ' + y(p.hi).toFixed(1)).join(' ')
            + ' ' + fc.slice().reverse().map((p) => 'L' + x(p.t).toFixed(1) + ' ' + y(p.lo).toFixed(1)).join(' ') + ' Z';
        chart.appendChild(svg('path', { class: 'fc-band', d: band }));
        const now = Date.now();
        if (now > t0 && now < t1) {
            chart.appendChild(svg('line', { class: 'fc-now', x1: x(now), x2: x(now), y1: pad.t, y2: H - pad.b }));
            chart.appendChild(svg('text', { class: 'axis fc-now-label', x: x(now) + 3, y: pad.t + 8 }, 'Sekarang'));
        }
        if (obs.length > 1) {
            chart.appendChild(svg('path', { class: 'line', d: obs.map((p, i) => (i ? 'L' : 'M') + x(p.t).toFixed(1) + ' ' + y(p.v).toFixed(1)).join(' ') }));
        }
        const join = obs.length ? [obs[obs.length - 1]].concat(fc) : fc;
        chart.appendChild(svg('path', { class: 'fc-line', d: join.map((p, i) => (i ? 'L' : 'M') + x(p.t).toFixed(1) + ' ' + y(p.v).toFixed(1)).join(' ') }));
        const cursor = svg('line', { class: 'cursor', y1: pad.t, y2: H - pad.b, visibility: 'hidden' });
        const dot = svg('circle', { class: 'dot', r: 4.5, visibility: 'hidden' });
        chart.appendChild(cursor);
        chart.appendChild(dot);
        const tip = h('div', { class: 'chart-tip' });
        const show = (p) => {
            cursor.setAttribute('x1', x(p.t));
            cursor.setAttribute('x2', x(p.t));
            dot.setAttribute('cx', x(p.t));
            dot.setAttribute('cy', y(p.v));
            cursor.setAttribute('visibility', 'visible');
            dot.setAttribute('visibility', 'visible');
            const isFc = p.lo !== undefined;
            tip.replaceChildren((isFc ? 'Prediksi ' : 'Terukur ') + clock(new Date(p.t).toISOString()) + ' · ',
                h('b', null, fmt(p.v, decimals) + ' ' + data.unit),
                isFc ? ' (' + fmt(p.lo, decimals) + '–' + fmt(p.hi, decimals) + ')' : '',
                ' · ' + LEVEL_LABEL[levelOf(p.v, station.thresholds)],
                isFc && p.prob !== undefined && p.prob !== null ? ' · peluang hujan ' + p.prob + '%' : '');
        };
        const onMove = (event) => {
            const box = chart.getBoundingClientRect();
            const t = t0 + ((((event.clientX - box.left) / box.width) * W - pad.l) / (W - pad.l - pad.r)) * (t1 - t0);
            let best = all[0];
            for (const p of all) if (Math.abs(p.t - t) < Math.abs(best.t - t)) best = p;
            show(best);
        };
        chart.addEventListener('pointerdown', onMove);
        chart.addEventListener('pointermove', onMove);
        const peakIndex = fc.reduce((best, p, i) => (p.v > fc[best].v ? i : best), 0);
        show(fc[peakIndex]);
        return h('div', null, chart, tip);
    }

    // ------------------------------------------------------------ peringatan

    function renderAlerts() {
        setTab('alerts');
        setTop('Peringatan', 'Status level saat ini', null);
        const items = allStations();
        const active = items.filter((item) => RANK[item.status.level] >= RANK.watch)
            .sort((a, b) => RANK[b.status.level] - RANK[a.status.level] || a.station.name.localeCompare(b.station.name, 'id'));
        const late = items.filter((item) => item.status.level === 'stale' || item.status.level === 'offline');
        const alertItem = (item) => h('a', { class: 'card alert-item lv lv-' + (item.status.level === 'stale' ? 'stale' : item.status.level), href: '#/s/' + item.type.code + '/' + encodeURIComponent(item.station.code) },
            h('span', { class: 'alert-dot' }),
            h('span', { class: 'alert-body' },
                h('b', null, item.station.name),
                h('span', null, item.type.label + ' · ' + LEVEL_LABEL[item.status.level] + ' · ' + ago(item.status.observedAt))),
            h('span', { class: 'alert-value' }, item.status.level === 'offline' ? '—' : valueText(item.type, item.status) + ' ' + item.type.unit));
        const reportsAll = state.reports.all;
        if (!reportsAll || Date.now() - reportsAll.at > 120000) loadReports('all', {});
        const newReports = reportsAll && reportsAll.counts ? reportsAll.counts.new : 0;
        const incidents = state.incidents;
        if (!incidents || (!incidents.loading && Date.now() - incidents.at > 60000)) loadIncidents();
        append(view, [
            incidentSection(),
            h('a', { class: 'card report-link', href: '#/report' },
                h('span', { class: 'report-link-icon', 'aria-hidden': 'true' }, '📝'),
                h('span', { class: 'alert-body' }, h('b', null, 'Laporan lapangan'), h('span', null, newReports ? newReports + ' laporan baru belum ditindaklanjuti' : 'Kondisi dari petugas & perangkat desa')),
                newReports ? h('span', { class: 'chip lv lv-watch' }, newReports + ' baru') : h('span', { class: 'chev', 'aria-hidden': 'true' }, '›')),
            h('h2', { class: 'section-title' }, 'Level peringatan aktif', h('small', null, String(active.length))),
            active.length ? h('div', { class: 'list' }, active.map(alertItem)) : h('div', { class: 'card empty' }, 'Semua stasiun dalam kondisi Normal.'),
            h('h2', { class: 'section-title' }, 'Gangguan data', h('small', null, String(late.length))),
            late.length ? h('div', { class: 'list' }, late.map(alertItem)) : h('div', { class: 'card empty' }, 'Semua stasiun mengirim data terbaru.'),
            h('p', { class: 'muted install-hint' }, 'Data dianggap terlambat bila pembacaan terakhir lebih dari ' + (state.catalog.stale_minutes || 15) + ' menit lalu.'),
        ]);
    }

    // ------------------------------------------------------------ kejadian aktif

    async function loadIncidents() {
        state.incidents = Object.assign({ items: null }, state.incidents, { loading: true, at: Date.now() });
        try {
            const data = await getJSON(API + 'incidents');
            state.incidents = { items: data.items, canManage: data.can_manage, at: Date.now(), error: false };
        } catch (error) {
            state.incidents = Object.assign({}, state.incidents, { loading: false, error: true, at: Date.now() });
        }
        if (route().name === 'alerts') render();
    }

    function incidentCard(item) {
        const handling = [item.acknowledged_at ? 'Diakui' : 'Belum diakui', item.assignee ? 'PJ: ' + item.assignee : null].filter(Boolean).join(' · ');
        return h('a', { class: 'card alert-item incident-item lv lv-' + item.severity, href: '#/incident/' + item.id },
            h('span', { class: 'alert-dot' }),
            h('span', { class: 'alert-body' },
                h('b', null, item.location),
                h('span', null, item.hazard_label + ' · ' + ago(item.started_at)),
                h('span', { class: 'incident-handling' + (item.acknowledged_at ? '' : ' is-pending') }, handling)),
            chip(item.severity));
    }

    function incidentSection() {
        const entry = state.incidents;
        const items = entry && entry.items;
        const title = entry && entry.canManage === false ? 'Kejadian yang ditugaskan ke Anda' : 'Kejadian aktif';
        return h('div', { class: 'incident-section' },
            h('h2', { class: 'section-title' }, title, h('small', null, items ? String(items.length) : '…')),
            items === null || items === undefined
                ? h('div', { class: 'card empty' }, entry && entry.error ? 'Kejadian gagal dimuat.' : 'Memuat kejadian…')
                : items.length ? h('div', { class: 'list' }, items.map(incidentCard))
                    : h('div', { class: 'card empty' }, 'Tidak ada kejadian yang sedang ditangani.'));
    }

    async function loadIncident(id) {
        state.incident = { id, item: null, error: false };
        try {
            const data = await getJSON(API + 'incident&id=' + encodeURIComponent(id));
            state.incident = { id, item: data.item, assignees: data.assignees || [], canManage: data.can_manage, error: false };
        } catch (error) {
            state.incident = { id, item: null, error: true };
        }
        render();
    }

    function renderIncidentDetail(id) {
        setTab('alerts');
        setTop('Kejadian #' + id, 'Kejadian aktif', '#/alerts');
        if (!state.incident || state.incident.id !== id) {
            loadIncident(id);
            return append(view, [h('div', { class: 'card empty' }, 'Memuat kejadian…')]);
        }
        const entry = state.incident;
        if (!entry.item) return append(view, [h('div', { class: 'card empty' }, 'Kejadian tidak ditemukan atau bukan bagian dari akses Anda.')]);
        const item = entry.item;
        const when = (iso) => new Date(iso).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
        const rows = [
            ['Jenis bahaya', item.hazard_label],
            ['Wilayah', item.region],
            item.trigger ? ['Pemicu', item.trigger + (item.value ? ': ' + item.value : '')] : null,
            item.threshold ? ['Ambang', item.threshold] : null,
            item.source ? ['Sumber', item.source] : null,
            ['Mulai', when(item.started_at)],
            ['Diakui', item.acknowledged_at ? (item.acknowledged_by || '—') + ' · ' + when(item.acknowledged_at) : 'Belum diakui'],
            ['Penanggung jawab', item.assignee || 'Belum ditetapkan'],
        ].filter(Boolean);
        append(view, [
            h('section', { class: 'card report-detail lv lv-' + item.severity },
                h('div', { class: 'report-detail-head' }, h('b', null, item.location), chip(item.severity)),
                h('dl', { class: 'report-facts' }, rows.map(([label, value]) => [h('dt', null, label), h('dd', null, value)]))),
            item.status === 'open' ? incidentActions(item, entry) : h('div', { class: 'card empty' }, 'Kejadian sudah ditutup' + (item.close_reason ? ': ' + item.close_reason : '.')),
            h('h2', { class: 'section-title' }, 'Riwayat tindakan', h('small', null, String((item.timeline || []).length))),
            h('div', { class: 'card incident-timeline' }, (item.timeline || []).map((log) => h('div', { class: 'incident-log' },
                h('b', null, log.label),
                log.details ? h('p', null, log.details) : null,
                h('span', { class: 'muted' }, log.actor + ' · ' + when(log.at))))),
        ]);
    }

    function incidentActions(item, entry) {
        const run = async (button, action, extra, done) => {
            button.disabled = true;
            try {
                const data = await postJSON('incident-action', Object.assign({ id: item.id, action }, extra));
                state.incident.item = data.item;
                state.incidents = null;
                toast(done);
            } catch (error) {
                toast(error.body && error.body.error ? error.body.error : 'Gagal menyimpan. Periksa koneksi.', 'warning');
            }
            render();
        };
        const note = h('textarea', { rows: 3, maxlength: 1000, placeholder: 'Tulis catatan tindakan di lapangan' });
        const noteBtn = h('button', { class: 'btn', type: 'button' }, 'Simpan catatan');
        noteBtn.addEventListener('click', () => {
            if (!note.value.trim()) return toast('Catatan tidak boleh kosong.', 'watch');
            run(noteBtn, 'note', { note: note.value }, 'Catatan tersimpan.');
        });
        const parts = [h('b', null, 'Tindak lanjuti kejadian')];
        if (entry.canManage) {
            const row = h('div', { class: 'incident-buttons' });
            if (!item.acknowledged_at) {
                const ack = h('button', { class: 'btn', type: 'button' }, 'Akui kejadian');
                ack.addEventListener('click', () => run(ack, 'acknowledge', {}, 'Kejadian diakui.'));
                row.appendChild(ack);
            }
            if (item.severity !== 'warning') {
                const next = item.severity === 'watch' ? 'alert' : 'warning';
                const esc = h('button', { class: 'btn btn-ghost', type: 'button' }, 'Eskalasi ke ' + LEVEL_LABEL[next]);
                esc.addEventListener('click', () => {
                    if (confirm('Naikkan tingkat kejadian ini menjadi ' + LEVEL_LABEL[next] + '?')) run(esc, 'escalate', {}, 'Tingkat dinaikkan menjadi ' + LEVEL_LABEL[next] + '.');
                });
                row.appendChild(esc);
            }
            parts.push(row);
            if (entry.assignees && entry.assignees.length) {
                const select = h('select', { 'aria-label': 'Penanggung jawab' },
                    h('option', { value: '' }, 'Pilih penanggung jawab…'),
                    entry.assignees.map((u) => h('option', { value: String(u.id) }, u.name + ' · ' + u.role)));
                if (item.assignee_id) select.value = String(item.assignee_id);
                const assign = h('button', { class: 'btn btn-ghost', type: 'button' }, 'Tetapkan');
                assign.addEventListener('click', () => {
                    if (!select.value) return toast('Pilih petugas penanggung jawab.', 'watch');
                    run(assign, 'assign', { assignee_id: Number(select.value) }, 'Penanggung jawab ditetapkan.');
                });
                parts.push(h('div', { class: 'incident-assign' }, select, assign));
            }
        }
        parts.push(note, noteBtn);
        if (entry.canManage) {
            const reason = h('input', { type: 'text', maxlength: 1000, placeholder: 'Alasan penutupan' });
            const close = h('button', { class: 'btn btn-danger', type: 'button' }, 'Tutup kejadian');
            close.addEventListener('click', () => {
                if (!reason.value.trim()) return toast('Alasan penutupan wajib diisi.', 'watch');
                if (confirm('Tutup kejadian ini? Kejadian yang ditutup tidak dapat diubah lagi.')) run(close, 'close', { reason: reason.value }, 'Kejadian ditutup.');
            });
            parts.push(h('div', { class: 'incident-close' }, reason, close));
        }
        return h('section', { class: 'card report-form incident-form' }, parts);
    }

    // ------------------------------------------------------------ laporan lapangan

    const API = '/?page=mobile-api&action=';
    const REPORT_STATUS_LEVEL = { new: 'watch', in_progress: 'alert', resolved: 'normal' };

    async function loadReports(key, params) {
        const previous = state.reports[key];
        state.reports[key] = Object.assign({ items: null, counts: null, at: 0 }, previous, { loading: true, at: Date.now() });
        try {
            const query = Object.entries(params).filter(([, v]) => v).map(([k, v]) => '&' + k + '=' + encodeURIComponent(v)).join('');
            const data = await getJSON(API + 'reports' + query);
            state.reports[key] = { items: data.items, counts: data.counts, canHandle: data.can_handle, at: Date.now(), error: false };
        } catch (error) {
            state.reports[key] = Object.assign({}, previous || { items: null }, { error: true, at: Date.now() });
        }
        render();
    }

    function reportCard(item, compact) {
        return h('a', { class: 'card report-card', href: '#/report/' + item.id },
            item.photo ? h('img', { class: 'report-thumb', src: item.photo, alt: '', loading: 'lazy' }) : h('span', { class: 'report-thumb report-thumb-empty', 'aria-hidden': 'true' }, '📝'),
            h('span', { class: 'report-body' },
                h('b', null, item.category_label, item.level ? ' · ' + LEVEL_LABEL[item.level] : ''),
                compact ? null : h('span', { class: 'report-station' }, item.station),
                item.note ? h('span', { class: 'report-note' }, item.note) : null,
                h('span', { class: 'report-meta' }, item.reporter + ' · ' + ago(item.created_at))),
            h('span', { class: 'chip lv lv-' + REPORT_STATUS_LEVEL[item.status] }, item.status_label));
    }

    // Bagian laporan pada detail stasiun: 3 laporan terbaru + tombol kirim.
    function stationReports(type, station) {
        const key = type.code + ':' + station.code;
        const entry = state.reports[key];
        if (!entry || (!entry.loading && Date.now() - entry.at > 120000)) loadReports(key, { type: type.code, code: station.code, limit: 3 });
        const items = entry && entry.items ? entry.items.slice(0, 3) : null;
        return h('div', { class: 'report-section' },
            items === null
                ? h('div', { class: 'card empty' }, entry && entry.error ? 'Laporan gagal dimuat.' : 'Memuat laporan…')
                : items.length ? h('div', { class: 'list' }, items.map((item) => reportCard(item, true)))
                    : h('div', { class: 'card empty' }, 'Belum ada laporan lapangan untuk stasiun ini.'),
            h('a', { class: 'btn', href: '#/report/new/' + type.code + '/' + encodeURIComponent(station.code) }, 'Kirim laporan lapangan'));
    }

    function renderReports() {
        setTab('alerts');
        setTop('Laporan lapangan', 'Dari petugas & perangkat desa', '#/alerts');
        const filter = prefs.reportFilter || '';
        const key = 'status:' + filter;
        const entry = state.reports[key];
        if (!entry || (!entry.loading && Date.now() - entry.at > 60000)) loadReports(key, { status: filter, limit: 50 });
        const counts = (entry && entry.counts) || (state.reports.all && state.reports.all.counts) || {};
        const statuses = state.catalog.report_statuses || {};
        const filters = [['', 'Semua']].concat(Object.entries(statuses));
        append(view, [
            h('div', { class: 'chips-row' }, filters.map(([value, label]) => h('button', {
                type: 'button',
                class: 'filter-chip' + (filter === value ? ' is-active' : ''),
                onclick: () => {
                    prefs.reportFilter = value;
                    writeJSON(PREF_KEY, prefs);
                    render();
                },
            }, label, value && counts[value] ? ' (' + counts[value] + ')' : ''))),
            !entry || entry.items === null
                ? h('div', { class: 'card empty' }, entry && entry.error ? 'Laporan gagal dimuat. Periksa koneksi.' : 'Memuat laporan…')
                : entry.items.length ? h('div', { class: 'list' }, entry.items.map((item) => reportCard(item, false)))
                    : h('div', { class: 'card empty' }, filter ? 'Tidak ada laporan dengan status ini.' : 'Belum ada laporan lapangan.'),
            h('p', { class: 'muted install-hint' }, 'Kirim laporan dari halaman detail stasiun (tab EWS → pilih stasiun → Kirim laporan lapangan) atau setelah scan QR alat.'),
        ]);
    }

    async function loadReport(id) {
        state.report = { id, item: null, error: false };
        try {
            const data = await getJSON(API + 'report&id=' + encodeURIComponent(id));
            state.report = { id, item: data.item, canHandle: data.can_handle, error: false };
        } catch (error) {
            state.report = { id, item: null, error: true };
        }
        render();
    }

    function renderReportDetail(id) {
        setTab('alerts');
        setTop('Laporan #' + id, 'Laporan lapangan', '#/report');
        if (!state.report || state.report.id !== id) {
            loadReport(id);
            return append(view, [h('div', { class: 'card empty' }, 'Memuat laporan…')]);
        }
        if (!state.report.item) return append(view, [h('div', { class: 'card empty' }, 'Laporan tidak ditemukan atau bukan bagian dari akses Anda.')]);
        const item = state.report.item;
        const found = findStation(item.type, item.code);
        const decimals = found ? DECIMALS[found.type.unit] ?? 1 : 1;
        const rows = [
            ['Stasiun', found ? h('a', { href: '#/s/' + item.type + '/' + encodeURIComponent(item.code) }, item.station) : item.station],
            ['Jenis laporan', item.category_label],
            item.level ? ['Tingkat terlihat', chip(item.level)] : null,
            item.value !== null ? ['Nilai terlihat', fmt(item.value, decimals) + (found ? ' ' + found.type.unit : '')] : null,
            ['Pelapor', item.reporter],
            ['Waktu', new Date(item.created_at).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' })],
            item.lat !== null ? ['Lokasi pelapor', h('a', { href: 'https://www.google.com/maps/search/?api=1&query=' + item.lat + ',' + item.lng, target: '_blank', rel: 'noopener' }, fmt(item.lat, 5) + ', ' + fmt(item.lng, 5) + (item.accuracy ? ' (±' + item.accuracy + ' m)' : ''))] : null,
        ].filter(Boolean);
        const handle = state.report.canHandle ? reportHandleForm(item) : null;
        append(view, [
            item.photo ? h('a', { class: 'report-photo', href: item.photo, target: '_blank', rel: 'noopener' }, h('img', { src: item.photo, alt: 'Foto laporan' })) : null,
            h('section', { class: 'card report-detail' },
                h('div', { class: 'report-detail-head' }, h('b', null, item.category_label), h('span', { class: 'chip lv lv-' + REPORT_STATUS_LEVEL[item.status] }, item.status_label)),
                item.note ? h('p', { class: 'report-detail-note' }, item.note) : null,
                h('dl', { class: 'report-facts' }, rows.map(([label, value]) => [h('dt', null, label), h('dd', null, value)]))),
            item.handler || item.response_note ? h('section', { class: 'card report-detail' },
                h('div', { class: 'report-detail-head' }, h('b', null, 'Tindak lanjut')),
                item.response_note ? h('p', { class: 'report-detail-note' }, item.response_note) : null,
                item.handler ? h('p', { class: 'muted' }, item.handler + ' · ' + new Date(item.handled_at).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' })) : null) : null,
            handle,
        ]);
    }

    function reportHandleForm(item) {
        const note = h('textarea', { rows: 3, maxlength: 2000, placeholder: 'Catatan tindak lanjut (opsional)' });
        const statuses = state.catalog.report_statuses || {};
        let chosen = item.status;
        const buttons = Object.entries(statuses).map(([value, label]) => h('button', {
            type: 'button',
            class: 'filter-chip' + (value === chosen ? ' is-active' : ''),
            onclick: (event) => {
                chosen = value;
                event.currentTarget.parentNode.querySelectorAll('button').forEach((b) => b.classList.toggle('is-active', b === event.currentTarget));
            },
        }, label));
        const save = h('button', { class: 'btn', type: 'button' }, 'Simpan tindak lanjut');
        save.addEventListener('click', async () => {
            save.disabled = true;
            try {
                const data = await postJSON('report-status', { id: item.id, status: chosen, note: note.value });
                state.report.item = data.item;
                state.reports = {};
                toast('Status laporan diperbarui.');
            } catch (error) {
                toast(error.body && error.body.error ? error.body.error : 'Gagal menyimpan. Periksa koneksi.', 'warning');
            }
            render();
        });
        return h('section', { class: 'card report-form' },
            h('b', null, 'Tindak lanjuti laporan'),
            h('div', { class: 'chips-row' }, buttons),
            note, save);
    }

    // Perkecil foto di perangkat (maks. 1600 px, JPEG) sebelum diunggah.
    async function shrinkPhoto(file) {
        try {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale);
            canvas.height = Math.round(bitmap.height * scale);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));
            return blob || file;
        } catch (error) {
            return file;
        }
    }
    function dataUrl(blob) {
        return new Promise((resolve) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = () => resolve(null);
            reader.readAsDataURL(blob);
        });
    }

    function renderReportForm(typeCode, code) {
        setTab('ews');
        const found = findStation(typeCode, code);
        if (!found) {
            setTop('Kirim laporan', null, '#/report');
            return append(view, [h('div', { class: 'card empty' }, 'Stasiun tidak ditemukan atau bukan bagian dari akses Anda.')]);
        }
        const { type, station } = found;
        const back = '#/s/' + type.code + '/' + encodeURIComponent(station.code);
        setTop('Kirim laporan', station.name, back);
        const key = type.code + ':' + station.code;
        if (!state.draft || state.draft.key !== key) {
            state.draft = { key, category: '', level: '', value: '', note: '', photo: null, preview: null, gps: true, sending: false };
        }
        const draft = state.draft;
        const categories = state.catalog.report_categories || {};
        const chipGroup = (options, field) => h('div', { class: 'chips-row' }, options.map(([value, label]) => h('button', {
            type: 'button',
            class: 'filter-chip' + (draft[field] === value ? ' is-active' : ''),
            onclick: () => {
                draft[field] = draft[field] === value && field === 'level' ? '' : value;
                render();
            },
        }, label)));
        const value = h('input', { type: 'number', inputmode: 'decimal', step: 'any', value: draft.value, placeholder: 'Mis. ' + fmt(station.thresholds && station.thresholds.watch ? station.thresholds.watch.value : 0, DECIMALS[type.unit] ?? 1) });
        value.addEventListener('input', () => { draft.value = value.value; });
        const note = h('textarea', { rows: 4, maxlength: 2000, placeholder: 'Ceritakan kondisi di lapangan: ketinggian air, sumbatan, kerusakan alat, warga terdampak…' });
        note.value = draft.note;
        note.addEventListener('input', () => { draft.note = note.value; });
        const photoInput = h('input', { type: 'file', accept: 'image/*', capture: 'environment', class: 'visually-hidden', id: 'reportPhoto' });
        photoInput.addEventListener('change', async () => {
            const file = photoInput.files && photoInput.files[0];
            if (!file) return;
            draft.photo = await shrinkPhoto(file);
            draft.preview = await dataUrl(draft.photo);
            render();
        });
        const gps = h('input', { type: 'checkbox', checked: draft.gps });
        gps.addEventListener('change', () => { draft.gps = gps.checked; });
        const send = h('button', { class: 'btn', type: 'button', disabled: draft.sending }, draft.sending ? 'Mengirim…' : 'Kirim laporan');
        send.addEventListener('click', () => submitReport(type, station));
        append(view, [
            h('section', { class: 'card report-form' },
                h('label', { class: 'form-label' }, 'Jenis laporan'),
                chipGroup(Object.entries(categories), 'category'),
                h('label', { class: 'form-label' }, 'Tingkat yang terlihat ', h('small', null, '(opsional)')),
                chipGroup([['normal', 'Normal'], ['watch', 'Waspada'], ['alert', 'Siaga'], ['warning', 'Awas']], 'level'),
                h('label', { class: 'form-label' }, type.metric_label + ' yang terlihat ', h('small', null, '(opsional, ' + type.unit + ')')),
                value,
                h('label', { class: 'form-label' }, 'Catatan'),
                note,
                h('label', { class: 'form-label' }, 'Foto ', h('small', null, '(opsional)')),
                draft.preview
                    ? h('div', { class: 'photo-preview' }, h('img', { src: draft.preview, alt: 'Pratinjau foto' }),
                        h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => { draft.photo = null; draft.preview = null; render(); } }, 'Hapus foto'))
                    : h('label', { class: 'btn btn-ghost photo-pick', for: 'reportPhoto' }, '📷 Ambil / pilih foto'),
                photoInput,
                h('label', { class: 'check-row' }, gps, h('span', null, 'Sertakan lokasi saya (GPS)', h('small', null, 'Membantu petugas menemukan titik yang Anda laporkan')))),
            send,
            h('p', { class: 'muted install-hint' }, 'Laporan dikirim ke petugas penanganan dan tampil di dashboard web. Foto diperkecil dan metadata lokasinya dihapus sebelum dikirim.'),
        ]);
    }

    function currentPosition() {
        return new Promise((resolve) => {
            if (!navigator.geolocation) return resolve(null);
            navigator.geolocation.getCurrentPosition((pos) => resolve(pos.coords), () => resolve(null), { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
        });
    }

    async function submitReport(type, station) {
        const draft = state.draft;
        if (!draft.category) return toast('Pilih jenis laporan dulu.', 'watch');
        if (draft.note.trim().length < 3 && !draft.photo) return toast('Tulis catatan singkat atau lampirkan foto.', 'watch');
        draft.sending = true;
        render();
        const form = new FormData();
        form.append('type', type.code);
        form.append('code', station.code);
        form.append('category', draft.category);
        form.append('level', draft.level);
        form.append('value', draft.value);
        form.append('note', draft.note);
        if (draft.gps) {
            const coords = await currentPosition();
            if (coords) {
                form.append('lat', coords.latitude);
                form.append('lng', coords.longitude);
                form.append('accuracy', coords.accuracy);
            }
        }
        if (draft.photo) form.append('photo', draft.photo, 'laporan.jpg');
        try {
            const response = await fetch(API + 'report-create', { method: 'POST', credentials: 'same-origin', headers: { 'X-EWS-App': '1', Accept: 'application/json' }, body: form });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.error || 'HTTP ' + response.status);
            state.draft = null;
            state.reports = {};
            state.report = { id: String(data.item.id), item: data.item, canHandle: state.catalog.user.can_handle };
            toast('Laporan terkirim. Terima kasih!');
            location.hash = '#/report/' + data.item.id;
        } catch (error) {
            draft.sending = false;
            toast(navigator.onLine ? (error.message || 'Laporan gagal dikirim.') : 'Tidak ada koneksi. Laporan belum terkirim, coba lagi.', 'warning');
            render();
        }
    }

    // ------------------------------------------------------------ SOP & checklist

    function sopProgressText() {
        const data = state.sop && state.sop.data;
        if (!data || !data.steps.length) return '';
        return data.steps.filter((step) => step.done).length + '/' + data.steps.length + ' langkah';
    }

    function sopSection(type, station, status) {
        const stationKey = type.code + ':' + station.code;
        const measured = ['watch', 'alert', 'warning'].includes(status.level) ? status.level
            : (status.level === 'stale' && ['watch', 'alert', 'warning'].includes(status.measured) ? status.measured : null);
        const forecast = state.forecast && state.forecast.key === stationKey && state.forecast.data ? state.forecast.data : null;
        const predicted = forecast && forecast.summary && RANK[forecast.summary.level] >= RANK.watch ? forecast.summary.level : null;
        const level = state.sopLevel[stationKey] || measured || predicted || 'watch';
        const mode = measured === level ? 'measured' : (predicted === level ? 'forecast' : 'measured');
        const key = stationKey + ':' + level;
        if (!state.sop || state.sop.key !== key) {
            state.sop = { key, data: null, error: false, busy: false };
            getJSON(API + 'sop&type=' + type.code + '&code=' + encodeURIComponent(station.code) + '&level=' + level)
                .then((data) => { if (state.sop.key === key) state.sop.data = data; })
                .catch(() => { if (state.sop.key === key) state.sop.error = true; })
                .finally(() => render());
        }
        const lead = measured
            ? 'Status terukur ' + LEVEL_LABEL[measured] + '. Kerjakan dan centang langkah SOP berikut.'
            : predicted
                ? 'Persiapan: stasiun diprediksi ' + LEVEL_LABEL[predicted] + (forecast.summary.first && forecast.summary.first[predicted] ? ' ± ' + clock(forecast.summary.first[predicted]) : '') + '.'
                : 'Tidak ada status bahaya saat ini. Lihat langkah SOP per level.';
        const tabs = h('div', { class: 'chips-row' }, ['watch', 'alert', 'warning'].map((lv) => h('button', {
            type: 'button',
            class: 'filter-chip lv-tab lv-' + lv + (lv === level ? ' is-active' : ''),
            onclick: () => { state.sopLevel[stationKey] = lv; render(); },
        }, LEVEL_LABEL[lv], lv === measured ? ' •' : '')));
        const sop = state.sop;
        let body;
        if (!sop.data) body = h('p', { class: 'empty' }, sop.error ? 'Checklist gagal dimuat.' : 'Memuat checklist…');
        else if (!sop.data.steps.length) body = h('p', { class: 'empty' }, 'Belum ada langkah SOP untuk level ini. Atur di web: Master data → SOP & checklist.');
        else {
            body = h('div', { class: 'sop-steps' }, sop.data.steps.map((step) => h('button', {
                type: 'button',
                class: 'sop-step' + (step.done ? ' is-done' : ''),
                disabled: sop.busy,
                'aria-pressed': step.done ? 'true' : 'false',
                onclick: () => toggleSop(type, station, level, mode, step),
            },
            h('span', { class: 'sop-box', 'aria-hidden': 'true' }, step.done ? '✓' : ''),
            h('span', null, step.title, step.done ? h('small', null, step.by + ' · ' + clock(step.at)) : null))));
        }
        const run = sop.data && sop.data.run;
        return h('section', { class: 'card sop-card lv lv-' + (measured || predicted || 'normal') },
            h('p', { class: 'sop-lead' }, lead),
            tabs,
            body,
            run ? h('p', { class: 'muted sop-run' }, 'Dimulai ' + run.started_by + ' · ' + clock(run.started_at) + (run.mode === 'forecast' ? ' (persiapan dari prediksi)' : '')) : null,
            run ? h('button', { type: 'button', class: 'btn btn-ghost', disabled: sop.busy, onclick: () => closeSop(type, station, level) }, 'Tutup checklist (situasi tertangani)') : null);
    }

    async function toggleSop(type, station, level, mode, step) {
        state.sop.busy = true;
        render();
        try {
            state.sop.data = await postJSON('sop-check', { type: type.code, code: station.code, level, mode, step_id: step.id, done: !step.done });
        } catch (error) {
            toast('Checklist gagal disimpan. Periksa koneksi.', 'warning');
        }
        state.sop.busy = false;
        render();
    }

    async function closeSop(type, station, level) {
        if (!window.confirm('Tutup checklist ' + LEVEL_LABEL[level] + ' untuk ' + station.name + '? Checklist berikutnya dimulai dari awal.')) return;
        state.sop.busy = true;
        render();
        try {
            state.sop.data = await postJSON('sop-close', { type: type.code, code: station.code, level });
            toast('Checklist ditutup.');
        } catch (error) {
            toast('Gagal menutup checklist.', 'warning');
        }
        state.sop.busy = false;
        render();
    }

    // ------------------------------------------------------------ peta

    function renderMap() {
        setTab('map');
        setTop('Peta EWS', 'Lokasi & status stasiun', null);
        view.classList.add('no-pad');
        const { args } = route();
        const focus = args.length >= 2 ? args[0] + ':' + args[1] : null;
        if (focus) prefs.mapType = 'all';
        const TILE = 256;
        const wrap = h('div', { class: 'map-wrap' });
        const tileLayer = h('div', { class: 'map-tiles' });
        const markerLayer = h('div', { class: 'map-markers' });
        const sheet = h('div', { class: 'map-sheet', hidden: true });
        const tiles = new Map();
        const markers = new Map();
        const map = { lat: -2.5, lng: 118, zoom: 5 };
        let selected = null;

        const types = state.catalog.types;
        const filter = h('div', { class: 'segmented map-filter' },
            [{ code: 'all', short: 'Semua' }, ...types].map((type) => h('button', {
                type: 'button',
                class: prefs.mapType === type.code ? 'is-active' : null,
                onclick: () => {
                    prefs.mapType = type.code;
                    writeJSON(PREF_KEY, prefs);
                    render();
                },
            }, type.short)));
        const points = allStations().filter((item) => item.station.lat !== null && item.station.lng !== null
            && (prefs.mapType === 'all' || item.type.code === prefs.mapType));

        const lngToX = (lng) => (lng + 180) / 360;
        const latToY = (lat) => {
            const s = Math.sin((Math.max(-85, Math.min(85, lat)) * Math.PI) / 180);
            return 0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI);
        };
        const xToLng = (x) => x * 360 - 180;
        const yToLat = (y) => (Math.atan(Math.sinh(Math.PI * (1 - 2 * y))) * 180) / Math.PI;
        const world = () => TILE * 2 ** map.zoom;
        const size = () => ({ w: wrap.clientWidth, h: wrap.clientHeight });
        const project = (lat, lng) => {
            const { w, h: hh } = size();
            return { x: (lngToX(lng) - lngToX(map.lng)) * world() + w / 2, y: (latToY(lat) - latToY(map.lat)) * world() + hh / 2 };
        };

        const draw = () => {
            const { w, h: hh } = size();
            if (!w || !hh) return;
            const z = Math.round(map.zoom);
            const count = 2 ** z;
            const scale = TILE * count;
            const originX = lngToX(map.lng) * scale - w / 2;
            const originY = latToY(map.lat) * scale - hh / 2;
            const needed = new Set();
            for (let tx = Math.floor(originX / TILE); tx <= Math.floor((originX + w) / TILE); tx += 1) {
                for (let ty = Math.max(0, Math.floor(originY / TILE)); ty <= Math.min(count - 1, Math.floor((originY + hh) / TILE)); ty += 1) {
                    const key = z + '/' + tx + '/' + ty;
                    needed.add(key);
                    let tile = tiles.get(key);
                    if (!tile) {
                        tile = document.createElement('img');
                        tile.alt = '';
                        tile.draggable = false;
                        tile.decoding = 'async';
                        tile.referrerPolicy = 'origin-when-cross-origin';
                        tile.className = 'map-tile';
                        tile.addEventListener('error', () => tile.classList.add('failed'));
                        tile.src = 'https://tile.openstreetmap.org/' + z + '/' + (((tx % count) + count) % count) + '/' + ty + '.png';
                        tileLayer.appendChild(tile);
                        tiles.set(key, tile);
                    }
                    tile.style.transform = 'translate(' + (tx * TILE - originX) + 'px,' + (ty * TILE - originY) + 'px)';
                }
            }
            tiles.forEach((tile, key) => {
                if (!needed.has(key)) {
                    tile.remove();
                    tiles.delete(key);
                }
            });
            points.forEach((item) => {
                const position = project(item.station.lat, item.station.lng);
                markers.get(item).style.transform = 'translate(' + position.x.toFixed(1) + 'px,' + position.y.toFixed(1) + 'px)';
            });
        };

        const setZoom = (zoom, ax, ay) => {
            const next = Math.max(3, Math.min(18, Math.round(zoom)));
            if (next === map.zoom) return;
            const { w, h: hh } = size();
            const px = ax ?? w / 2;
            const py = ay ?? hh / 2;
            const anchorX = lngToX(map.lng) + (px - w / 2) / world();
            const anchorY = latToY(map.lat) + (py - hh / 2) / world();
            map.zoom = next;
            map.lng = xToLng(anchorX - (px - w / 2) / world());
            map.lat = yToLat(anchorY - (py - hh / 2) / world());
            draw();
        };

        const fit = () => {
            const { w, h: hh } = size();
            if (!points.length) return draw();
            const xs = points.map((item) => lngToX(item.station.lng));
            const ys = points.map((item) => latToY(item.station.lat));
            const spanX = Math.max(...xs) - Math.min(...xs);
            const spanY = Math.max(...ys) - Math.min(...ys);
            let zoom = 15;
            while (zoom > 3 && (spanX * TILE * 2 ** zoom > w - 80 || spanY * TILE * 2 ** zoom > hh - 200)) zoom -= 1;
            map.zoom = zoom;
            map.lng = xToLng((Math.max(...xs) + Math.min(...xs)) / 2);
            map.lat = yToLat((Math.max(...ys) + Math.min(...ys)) / 2);
            draw();
        };

        const select = (item) => {
            selected = item;
            markers.forEach((marker, key) => marker.classList.toggle('is-selected', key === item));
            if (!item) {
                sheet.hidden = true;
                return;
            }
            const { type, station, status } = item;
            sheet.replaceChildren(
                h('div', { class: 'type-row' }, h('span', { class: 'muted' }, type.label), chip(status.level)),
                h('h3', null, station.name),
                h('p', null, (station.region || station.code) + ' · ' + type.metric_label + ' ' + (status.level === 'offline' ? '—' : valueText(type, status) + ' ' + type.unit) + ' · ' + ago(status.observedAt)),
                h('div', { class: 'btn-row' },
                    h('a', { class: 'btn', href: '#/s/' + type.code + '/' + encodeURIComponent(station.code) }, 'Lihat detail'),
                    directionsButton(station, 'btn-ghost')));
            sheet.hidden = false;
        };

        points.forEach((item) => {
            const level = item.status.level === 'stale' && item.status.measured ? 'stale' : item.status.level;
            const marker = h('button', {
                type: 'button',
                class: 'map-marker lv lv-' + level,
                'aria-label': item.station.name + ' — ' + LEVEL_LABEL[item.status.level],
                onclick: (event) => {
                    event.stopPropagation();
                    select(item);
                },
            });
            marker.style.setProperty('--i', String(Math.min(markers.size, 30)));
            markers.set(item, marker);
            markerLayer.appendChild(marker);
        });

        // Geser & cubit (pinch) dengan Pointer Events.
        const pointers = new Map();
        let pinch = null;
        let moved = false;
        wrap.addEventListener('pointerdown', (event) => {
            if (event.target.closest('.map-controls, .map-sheet, .map-filter, .map-marker')) return;
            wrap.setPointerCapture(event.pointerId);
            pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
            moved = false;
            if (pointers.size === 2) {
                const [a, b] = [...pointers.values()];
                pinch = { dist: Math.hypot(a.x - b.x, a.y - b.y), zoom: map.zoom };
            }
        });
        wrap.addEventListener('pointermove', (event) => {
            const last = pointers.get(event.pointerId);
            if (!last) return;
            const current = { x: event.clientX, y: event.clientY };
            pointers.set(event.pointerId, current);
            if (pointers.size === 2 && pinch) {
                const [a, b] = [...pointers.values()];
                const ratio = Math.hypot(a.x - b.x, a.y - b.y) / pinch.dist;
                const box = wrap.getBoundingClientRect();
                const target = pinch.zoom + Math.log2(ratio);
                if (Math.abs(target - map.zoom) >= 0.75) setZoom(target, (a.x + b.x) / 2 - box.left, (a.y + b.y) / 2 - box.top);
                moved = true;
                return;
            }
            const dx = current.x - last.x;
            const dy = current.y - last.y;
            if (Math.abs(dx) + Math.abs(dy) > 1) moved = true;
            map.lng = xToLng(lngToX(map.lng) - dx / world());
            map.lat = yToLat(latToY(map.lat) - dy / world());
            draw();
        });
        const release = (event) => {
            pointers.delete(event.pointerId);
            if (pointers.size < 2) pinch = null;
        };
        wrap.addEventListener('pointerup', (event) => {
            release(event);
            if (!moved && !event.target.closest('.map-controls, .map-sheet, .map-filter, .map-marker')) select(null);
        });
        wrap.addEventListener('pointercancel', release);
        wrap.addEventListener('wheel', (event) => {
            event.preventDefault();
            const box = wrap.getBoundingClientRect();
            setZoom(map.zoom + (event.deltaY < 0 ? 1 : -1), event.clientX - box.left, event.clientY - box.top);
        }, { passive: false });
        let lastTap = 0;
        wrap.addEventListener('pointerup', (event) => {
            if (event.target.closest('.map-controls, .map-sheet, .map-filter, .map-marker') || moved) return;
            const now = Date.now();
            if (now - lastTap < 300) {
                const box = wrap.getBoundingClientRect();
                setZoom(map.zoom + 1, event.clientX - box.left, event.clientY - box.top);
            }
            lastTap = now;
        });

        append(wrap, [
            tileLayer,
            markerLayer,
            types.length > 1 ? filter : null,
            h('div', { class: 'map-controls' },
                h('button', { type: 'button', 'aria-label': 'Perbesar', onclick: () => setZoom(map.zoom + 1) }, '+'),
                h('button', { type: 'button', 'aria-label': 'Perkecil', onclick: () => setZoom(map.zoom - 1) }, '−'),
                h('button', { type: 'button', 'aria-label': 'Tampilkan semua stasiun', onclick: fit }, '⤢')),
            h('div', { class: 'map-attrib' }, '© OpenStreetMap'),
            sheet,
        ]);
        view.appendChild(wrap);
        if (!points.length) {
            sheet.replaceChildren(h('p', null, 'Belum ada stasiun dengan koordinat untuk ditampilkan.'));
            sheet.hidden = false;
        }
        fit();
        const target = focus && points.find((item) => item.type.code + ':' + item.station.code === focus);
        if (target) {
            map.zoom = Math.max(map.zoom, 13);
            map.lat = target.station.lat;
            map.lng = target.station.lng;
            draw();
            select(target);
        }
        const onResize = () => draw();
        window.addEventListener('resize', onResize);
        cleanup = () => window.removeEventListener('resize', onResize);
    }

    // ------------------------------------------------------------ akun

    // Halaman status publik (tanpa login) untuk dibagikan ke warga, mis. lewat WhatsApp.
    async function sharePublicStatus() {
        const url = new URL(state.catalog.links.public_status, location.origin).href;
        const text = 'Status Early Warning System (cuaca, sungai, pasang surut) terkini:';
        try {
            if (navigator.share) return await navigator.share({ title: 'Status EWS', text, url });
        } catch (error) {
            if (error && error.name === 'AbortError') return;
        }
        try {
            await navigator.clipboard.writeText(url);
            toast('Tautan status publik disalin.');
        } catch (error) {
            window.open(url, '_blank', 'noopener');
        }
    }

    function renderAccount() {
        setTab('account');
        setTop('Akun', 'Pengaturan aplikasi', null);
        const user = state.catalog.user;
        const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
        const notifySupported = 'Notification' in window && 'serviceWorker' in navigator;
        const notifyOn = prefs.notify && notifySupported && Notification.permission === 'granted';

        const refreshSelect = h('select', {
            'aria-label': 'Interval pembaruan',
            onchange: (event) => {
                prefs.refresh = Number(event.target.value);
                writeJSON(PREF_KEY, prefs);
                schedule();
                toast('Data diperbarui tiap ' + event.target.selectedOptions[0].textContent);
            },
        }, [[60, '1 menit'], [120, '2 menit'], [300, '5 menit'], [600, '10 menit']].map(([value, label]) => h('option', { value, selected: prefs.refresh === value }, label)));

        append(view, [
            h('section', { class: 'card profile' },
                h('span', { class: 'avatar' }, initials(user.name)),
                h('div', null, h('b', null, user.name), h('span', null, user.email), h('span', null, user.role + (user.point_restricted ? ' · akses titik EWS' : '')))),
            h('h2', { class: 'section-title' }, 'Aplikasi'),
            h('div', { class: 'card settings' },
                h('label', { class: 'setting' }, h('span', null, 'Perbarui data otomatis', h('small', null, 'Saat aplikasi terbuka')), refreshSelect),
                h('button', {
                    type: 'button',
                    class: 'setting',
                    disabled: !notifySupported,
                    onclick: toggleNotify,
                }, h('span', null, 'Pemberitahuan peringatan', h('small', null, !notifySupported
                    ? 'Tidak didukung perangkat ini'
                    : Notification.permission === 'denied' ? 'Diblokir di pengaturan browser'
                        : notifyOn && state.push.subscribed ? 'Aktif · kenaikan level & prediksi masuk walau aplikasi tertutup'
                            : PUSH_SUPPORTED ? 'Kenaikan level & prediksi bahaya, walau aplikasi tertutup'
                                : 'Muncul saat aplikasi aktif / di latar belakang')), h('span', { class: 'switch' + (notifyOn ? ' on' : '') })),
                notifyOn && state.push.subscribed ? h('button', {
                    type: 'button',
                    class: 'setting',
                    disabled: state.push.busy,
                    onclick: testPush,
                }, h('span', null, 'Kirim pemberitahuan uji', h('small', null, state.push.busy ? 'Mengirim…' : 'Pastikan notifikasi muncul di perangkat ini')), h('span', { class: 'chev', 'aria-hidden': 'true' }, '›')) : null,
                standalone ? h('div', { class: 'setting' }, h('span', null, 'Aplikasi terpasang', h('small', null, 'Berjalan sebagai aplikasi di perangkat ini'))) : null),
            !standalone && state.installPrompt ? h('button', { class: 'btn', type: 'button', onclick: install, 'data-gap': '' }, 'Pasang aplikasi di layar utama') : null,
            !standalone && !state.installPrompt ? h('p', { class: 'install-hint' }, isIos
                ? 'Pasang di iPhone/iPad: buka di Safari, ketuk tombol Bagikan, lalu pilih "Tambahkan ke Layar Utama".'
                : 'Pasang aplikasi: buka menu browser (⋮) lalu pilih "Instal aplikasi" atau "Tambahkan ke layar utama".') : null,
            h('h2', { class: 'section-title' }, 'Akun'),
            h('a', { class: 'btn btn-ghost', href: state.catalog.links.security }, 'Keamanan akun & sesi perangkat'),
            h('a', { class: 'btn btn-ghost', href: state.catalog.links.web }, 'Buka versi web lengkap'),
            state.catalog.links.public_status ? h('button', { class: 'btn btn-ghost', type: 'button', onclick: sharePublicStatus }, 'Bagikan status EWS publik') : null,
            state.updateReady
                ? h('button', { class: 'btn', type: 'button', onclick: applyUpdate }, 'Perbarui ke versi terbaru')
                : h('button', { class: 'btn btn-ghost', type: 'button', onclick: () => load('check') }, 'Periksa pembaruan aplikasi'),
            h('button', { class: 'btn btn-danger', type: 'button', onclick: logout }, 'Keluar'),
            h('p', { class: 'legal-links' },
                h('a', { href: state.catalog.links.privacy || '/?page=privacy&from=app' }, 'Kebijakan Privasi'), ' · ',
                h('a', { href: state.catalog.links.delete_account || '/?page=delete-account&from=app' }, 'Hapus akun')),
            h('p', { class: 'version' }, 'EWS Monitor · build ' + (document.querySelector('meta[name="app-build"]') || {}).content),
        ]);
    }

    async function toggleNotify() {
        if (!('Notification' in window)) return;
        if (prefs.notify && Notification.permission === 'granted') {
            prefs.notify = false;
            writeJSON(PREF_KEY, prefs);
            await disablePush();
            toast('Pemberitahuan dimatikan.');
        } else {
            const permission = Notification.permission === 'default' ? await Notification.requestPermission() : Notification.permission;
            prefs.notify = permission === 'granted';
            writeJSON(PREF_KEY, prefs);
            if (!prefs.notify) {
                toast('Izin pemberitahuan ditolak. Aktifkan di pengaturan browser.');
            } else {
                await syncPush(true);
                toast(state.push.subscribed
                    ? 'Pemberitahuan aktif, juga saat aplikasi tertutup.'
                    : 'Pemberitahuan aktif saat aplikasi terbuka.');
            }
        }
        render();
    }

    async function install() {
        if (!state.installPrompt) return;
        state.installPrompt.prompt();
        await state.installPrompt.userChoice.catch(() => null);
        state.installPrompt = null;
        render();
    }

    async function logout() {
        // Perangkat ini berhenti menerima push untuk akun yang keluar.
        await disablePush();
        state.push.checked = false;
        try {
            await fetch('/?page=logout', { method: 'POST', credentials: 'same-origin', redirect: 'manual' });
        } catch (error) {
            // tetap hapus data lokal
        }
        clearCache();
        state.auth = 'login';
        location.hash = '#/';
        render();
    }

    // ------------------------------------------------------------ scan QR alat

    // Cocokkan isi QR label sensor (URL /?page=sensor-detail&code=…) atau kode teks dengan stasiun pengguna.
    function resolveScan(text) {
        let code = String(text || '').trim();
        try {
            const url = new URL(code, location.origin);
            if (url.searchParams.get('code')) code = url.searchParams.get('code');
        } catch (error) {
            // bukan URL: anggap kode langsung
        }
        code = code.trim();
        const needle = code.toLowerCase();
        for (const type of (state.catalog ? state.catalog.types : [])) {
            for (const station of type.stations) {
                const sensor = (station.sensors || []).find((item) => item.toLowerCase() === needle);
                if (sensor || station.code.toLowerCase() === needle) return { code, type, station, sensor: sensor || null };
            }
        }
        return { code, type: null, station: null, sensor: null };
    }

    const scanner = { overlay: null, stream: null, timer: null, detector: null, busy: false, canvas: null };

    function loadJsQR() {
        if (window.jsQR) return Promise.resolve(window.jsQR);
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            const build = (document.querySelector('meta[name="app-build"]') || {}).content || '0';
            script.src = '/?page=mobile-asset&f=vendor%2FjsQR.js&v=' + encodeURIComponent(build);
            script.onload = () => (window.jsQR ? resolve(window.jsQR) : reject(new Error('jsQR')));
            script.onerror = () => reject(new Error('jsQR'));
            document.head.appendChild(script);
        });
    }

    async function openScanner() {
        if (scanner.overlay) return;
        const video = h('video', { class: 'scan-video', playsinline: true, muted: true, autoplay: true });
        video.muted = true;
        const status = h('p', { class: 'scan-status' }, 'Arahkan kamera ke QR code pada label alat');
        const result = h('div', { class: 'scan-result', hidden: true });
        const torchBtn = h('button', { class: 'scan-chip', type: 'button', hidden: true }, 'Senter');
        const manual = h('input', { type: 'text', placeholder: 'Atau ketik kode alat / stasiun', 'aria-label': 'Kode alat', autocapitalize: 'characters', autocomplete: 'off', enterkeyhint: 'go' });
        const form = h('form', {
            class: 'scan-manual',
            onsubmit: (event) => {
                event.preventDefault();
                if (manual.value.trim()) handleScan(manual.value, true);
            },
        }, manual, h('button', { class: 'scan-chip', type: 'submit' }, 'Buka'));
        scanner.overlay = h('div', { class: 'scanner', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Scan QR code alat' },
            video,
            h('div', { class: 'scan-top' },
                h('button', { class: 'icon-btn', type: 'button', 'aria-label': 'Tutup pemindai', onclick: closeScanner },
                    icon('M6 6l12 12M18 6 6 18')),
                h('b', null, 'Scan QR alat'),
                torchBtn),
            h('div', { class: 'scan-frame' }, h('i'), h('i'), h('i'), h('i'), h('span', { class: 'scan-line' })),
            h('div', { class: 'scan-bottom' }, status, result, form));
        scanner.status = status;
        scanner.result = result;
        scanner.video = video;
        document.body.appendChild(scanner.overlay);
        document.body.classList.add('is-scanning');
        history.pushState({ scanner: true }, '');

        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            status.textContent = 'Kamera hanya bisa dipakai lewat HTTPS. Ketik kode alat di bawah.';
            return;
        }
        try {
            scanner.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
        } catch (error) {
            status.textContent = error && error.name === 'NotAllowedError'
                ? 'Izin kamera ditolak. Aktifkan izin kamera untuk situs ini, atau ketik kode alat di bawah.'
                : 'Kamera tidak tersedia. Ketik kode alat di bawah.';
            return;
        }
        if (!scanner.overlay) {
            scanner.stream.getTracks().forEach((track) => track.stop());
            return;
        }
        video.srcObject = scanner.stream;
        await video.play().catch(() => {});
        const track = scanner.stream.getVideoTracks()[0];
        const caps = track && track.getCapabilities ? track.getCapabilities() : {};
        if (caps.torch) {
            torchBtn.hidden = false;
            let on = false;
            torchBtn.addEventListener('click', () => {
                on = !on;
                track.applyConstraints({ advanced: [{ torch: on }] }).catch(() => {});
                torchBtn.classList.toggle('is-on', on);
            });
        }
        if ('BarcodeDetector' in window) {
            try {
                const formats = await window.BarcodeDetector.getSupportedFormats();
                if (formats.includes('qr_code')) scanner.detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            } catch (error) {
                scanner.detector = null;
            }
        }
        if (!scanner.detector) {
            try {
                await loadJsQR();
            } catch (error) {
                status.textContent = 'Pemindai gagal dimuat. Ketik kode alat di bawah.';
                return;
            }
        }
        scanner.canvas = document.createElement('canvas');
        scanLoop();
    }

    async function scanLoop() {
        if (!scanner.overlay || !scanner.video) return;
        const video = scanner.video;
        if (!scanner.busy && video.readyState >= 2 && video.videoWidth) {
            scanner.busy = true;
            try {
                let text = null;
                if (scanner.detector) {
                    const codes = await scanner.detector.detect(video);
                    text = codes.length ? codes[0].rawValue : null;
                } else if (window.jsQR) {
                    const scale = Math.min(1, 720 / Math.max(video.videoWidth, video.videoHeight));
                    const w = Math.round(video.videoWidth * scale);
                    const hh = Math.round(video.videoHeight * scale);
                    scanner.canvas.width = w;
                    scanner.canvas.height = hh;
                    const ctx = scanner.canvas.getContext('2d', { willReadFrequently: true });
                    ctx.drawImage(video, 0, 0, w, hh);
                    const found = window.jsQR(ctx.getImageData(0, 0, w, hh).data, w, hh, { inversionAttempts: 'attemptBoth' });
                    text = found ? found.data : null;
                }
                if (text) handleScan(text, false);
            } catch (error) {
                // bingkai gagal dibaca; coba lagi
            }
            scanner.busy = false;
        }
        scanner.timer = setTimeout(scanLoop, scanner.detector ? 120 : 180);
    }

    function handleScan(text, manual) {
        if (!scanner.overlay || scanner.paused) return;
        const found = resolveScan(text);
        if (found.station) {
            if (navigator.vibrate) navigator.vibrate(80);
            closeScanner(true);
            // Ganti entri riwayat pemindai dengan halaman stasiun (tombol kembali tidak membuka pemindai lagi).
            history.replaceState(null, '', '#/s/' + found.type.code + '/' + encodeURIComponent(found.station.code));
            render();
            window.scrollTo(0, 0);
            toast((found.sensor ? 'Alat ' + found.sensor + ' · ' : '') + found.station.name);
            return;
        }
        // Tidak dikenal: tampilkan sebentar lalu lanjut memindai.
        scanner.paused = true;
        if (navigator.vibrate) navigator.vibrate([40, 60, 40]);
        scanner.result.hidden = false;
        scanner.result.replaceChildren(
            h('b', null, 'Kode "' + found.code.slice(0, 60) + '" tidak dikenali'),
            h('span', null, 'Alat ini bukan bagian dari EWS yang dapat Anda pantau, atau QR bukan label alat EWS.'));
        setTimeout(() => {
            scanner.paused = false;
            if (scanner.result) scanner.result.hidden = true;
        }, manual ? 3500 : 2500);
    }

    function closeScanner(fromPop) {
        clearTimeout(scanner.timer);
        if (scanner.stream) scanner.stream.getTracks().forEach((track) => track.stop());
        if (scanner.overlay) scanner.overlay.remove();
        scanner.overlay = null;
        scanner.stream = null;
        scanner.video = null;
        scanner.paused = false;
        document.body.classList.remove('is-scanning');
        if (fromPop !== true && history.state && history.state.scanner) history.back();
    }

    // ------------------------------------------------------------ mulai

    scanBtn.addEventListener('click', openScanner);
    window.addEventListener('popstate', () => {
        if (scanner.overlay) closeScanner(true);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && scanner.overlay) closeScanner();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden && scanner.overlay) closeScanner();
    });

    backBtn.addEventListener('click', () => {
        location.hash = backBtn.dataset.target || '#/';
    });
    refreshBtn.addEventListener('click', () => {
        load(true);
    });
    window.addEventListener('hashchange', () => {
        render();
        view.focus({ preventScroll: true });
        window.scrollTo(0, 0);
    });
    window.addEventListener('online', () => load(false));
    window.addEventListener('offline', () => setNet('Anda sedang luring. Menampilkan data terakhir.', false));
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && state.auth === 'ok' && (!state.lastOk || Date.now() - state.lastOk > prefs.refresh * 1000)) load(false);
    });
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        state.installPrompt = event;
        if (route().name === 'account') render();
    });
    window.addEventListener('appinstalled', () => {
        state.installPrompt = null;
        toast('EWS Monitor terpasang di layar utama.');
    });
    // Perbarui label "x mnt lalu" tanpa memuat ulang data.
    setInterval(() => {
        if (!document.hidden && state.auth === 'ok' && ['home', 'alerts'].includes(route().name)) render();
    }, 60000);

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/?page=mobile-sw', { scope: '/?page=mobile' }).catch(() => {});
    }

    if (restoreCache()) render();
    load(false);
    schedule();
})();
