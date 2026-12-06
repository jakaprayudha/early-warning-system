(() => {
    const body = document.body;
    if (!body || !body.classList.contains('lp-body')) return;

    const header = document.querySelector('[data-lp-header]');
    if (header) {
        const update = () => header.classList.toggle('is-scrolled', window.scrollY > 12);
        update();
        window.addEventListener('scroll', update, { passive: true });
    }

    const toggle = document.querySelector('[data-lp-menu]');
    if (toggle) {
        const setOpen = (open) => {
            body.classList.toggle('lp-menu-open', open);
            toggle.setAttribute('aria-expanded', String(open));
            toggle.setAttribute('aria-label', open ? 'Tutup menu' : 'Buka menu');
        };
        toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
        document.querySelectorAll('#lp-menu a').forEach((link) => link.addEventListener('click', () => setOpen(false)));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') setOpen(false);
        });
    }

    const items = document.querySelectorAll('.lp-reveal');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!('IntersectionObserver' in window) || reduced) return;

    body.classList.add('lp-animate');
    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            entry.target.classList.add('is-visible');
            observer.unobserve(entry.target);
        });
    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

    items.forEach((item) => {
        const siblings = Array.from(item.parentElement ? item.parentElement.children : []);
        const index = siblings.filter((el) => el.classList.contains('lp-reveal')).indexOf(item);
        item.classList.add('lp-delay-' + Math.min(Math.max(index, 0), 6));
        observer.observe(item);
    });
})();

/* ===== Simulasi EWS per jenis bahaya (hanya di browser, data buatan) ===== */
(() => {
    const dialog = document.querySelector('[data-sim-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const SVG_NS = 'http://www.w3.org/2000/svg';
    const LEVELS = [
        { key: 'normal', label: 'Normal', color: '#3bb07a' },
        { key: 'waspada', label: 'Waspada', color: '#e2b322' },
        { key: 'siaga', label: 'Siaga', color: '#e57f2a' },
        { key: 'awas', label: 'Awas', color: '#d14a43' },
    ];
    const SCENARIOS = {
        weather: {
            title: 'Cuaca ekstrem',
            station: 'Stasiun cuaca contoh',
            sensor: 'SIM-RAIN-01',
            param: 'Curah hujan 1 jam',
            unit: 'mm/jam',
            decimals: 1,
            base: 2, peak: 92,
            thresholds: [20, 50, 80],
            reset: 5,
            group: 'Kelompok Siaga Cuaca Kecamatan',
            causes: ['Awan konvektif terdeteksi di sekitar stasiun.', 'Hujan mulai mereda.'],
        },
        tornado: {
            title: 'Angin puting beliung',
            station: 'Titik rawan angin contoh',
            sensor: 'SIM-WIND-01',
            param: 'Kecepatan angin',
            unit: 'km/jam',
            decimals: 1,
            base: 14, peak: 98,
            thresholds: [40, 60, 90],
            reset: 5,
            group: 'Kelompok Tanggap Angin Kencang',
            causes: ['Tekanan udara turun cepat dalam 1 jam terakhir.', 'Kecepatan angin melemah.'],
        },
        river: {
            title: 'Banjir sungai',
            station: 'Pos pantau sungai contoh',
            sensor: 'SIM-WL-01',
            param: 'Tinggi muka air',
            unit: 'cm',
            decimals: 0,
            base: 92, peak: 268,
            thresholds: [150, 200, 250],
            reset: 10,
            group: 'Kelompok Siaga Banjir DAS',
            causes: ['Hujan lebat di hulu, debit sungai meningkat.', 'Debit di hulu mulai berkurang.'],
        },
        tide: {
            title: 'Pasang surut & rob',
            station: 'Pos pantai/muara contoh',
            sensor: 'SIM-TIDE-01',
            param: 'Tinggi pasang',
            unit: 'cm',
            decimals: 0,
            base: 70, peak: 192,
            thresholds: [120, 150, 180],
            reset: 10,
            group: 'Kelompok Siaga Pesisir',
            causes: ['Pasang purnama bersamaan dengan angin dari laut.', 'Air laut mulai surut.'],
        },
    };
    const TOTAL = 54;
    const STEP_MINUTES = 10;
    const PERSISTENCE = 2;
    const BASE_INTERVAL = 650;

    const $ = (sel) => dialog.querySelector(sel);
    const els = {
        icon: $('[data-sim-icon]'),
        title: $('[data-sim-title]'),
        station: $('[data-sim-station]'),
        param: $('[data-sim-param]'),
        value: $('[data-sim-value]'),
        unit: $('[data-sim-unit]'),
        delta: $('[data-sim-delta]'),
        level: $('[data-sim-level]'),
        clock: $('[data-sim-clock]'),
        chart: $('[data-sim-chart]'),
        progress: $('[data-sim-progress]'),
        log: $('[data-sim-log]'),
        toggle: $('[data-sim-toggle]'),
        toggleIcon: $('[data-sim-toggle-icon]'),
        toggleLabel: $('[data-sim-toggle-label]'),
        restart: $('[data-sim-restart]'),
        live: $('.lp-sim-live'),
    };
    const iconTemplate = document.querySelector('[data-sim-icons]');
    const icon = (name) => {
        const node = iconTemplate && iconTemplate.content.querySelector('[data-icon="' + name + '"] svg');
        return node ? node.cloneNode(true) : document.createTextNode('');
    };

    let scenario = null;
    let series = [];
    let state = null;
    let timer = null;
    let speed = 1;
    let running = false;
    let chart = null;

    const fmt = (value) => value.toLocaleString('id-ID', {
        minimumFractionDigits: scenario.decimals,
        maximumFractionDigits: scenario.decimals,
    });
    const clockAt = (index) => {
        const minutes = 6 * 60 + index * STEP_MINUTES;
        const h = Math.floor(minutes / 60) % 24;
        const m = minutes % 60;
        return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
    };

    const buildSeries = (cfg) => {
        const out = [];
        let seed = 7;
        const rand = () => {
            seed = (seed * 16807) % 2147483647;
            return seed / 2147483647 - 0.5;
        };
        for (let i = 0; i < TOTAL; i++) {
            const x = i / (TOTAL - 1);
            const rise = Math.exp(-Math.pow((x - 0.47) / 0.19, 2));
            const noise = rand() * (cfg.peak - cfg.base) * 0.05;
            out.push(Math.max(0, cfg.base + (cfg.peak - cfg.base) * rise + noise));
        }
        return out;
    };

    const levelFor = (value) => {
        let level = 0;
        scenario.thresholds.forEach((threshold, idx) => {
            if (value >= threshold) level = idx + 1;
        });
        return level;
    };

    const flashStage = (name) => {
        const stage = dialog.querySelector('[data-sim-stage="' + name + '"]');
        if (!stage) return;
        stage.classList.remove('is-active');
        void stage.offsetWidth;
        stage.classList.add('is-active');
    };

    const addLog = (time, text, tone = 'info') => {
        const item = document.createElement('li');
        item.className = 'lp-sim-log-item lp-sim-log-' + tone;
        const stamp = document.createElement('time');
        stamp.textContent = time;
        const body = document.createElement('span');
        body.textContent = text;
        item.append(stamp, body);
        els.log.prepend(item);
    };

    const setLevelBadge = (level) => {
        const info = LEVELS[level];
        els.level.className = 'lp-level lp-level-' + info.key;
        els.level.textContent = info.label;
        dialog.dataset.level = info.key;
    };

    /* ---------- Chart ---------- */
    const W = 640;
    const H = 260;
    const PAD = { top: 14, right: 64, bottom: 26, left: 44 };
    const svgEl = (name, attrs = {}) => {
        const node = document.createElementNS(SVG_NS, name);
        Object.entries(attrs).forEach(([key, val]) => node.setAttribute(key, String(val)));
        return node;
    };

    const buildChart = () => {
        els.chart.replaceChildren();
        const target = scenario.peak * 1.1;
        const step = [5, 10, 20, 25, 50, 100, 200].find((candidate) => target / candidate <= 6) || 200;
        const maxY = Math.ceil(target / step) * step;
        const x = (i) => PAD.left + (i / (TOTAL - 1)) * (W - PAD.left - PAD.right);
        const y = (v) => PAD.top + (1 - v / maxY) * (H - PAD.top - PAD.bottom);
        const svg = svgEl('svg', { viewBox: `0 0 ${W} ${H}`, class: 'lp-sim-svg', role: 'img', 'aria-label': 'Grafik ' + scenario.param });

        const defs = svgEl('defs');
        const grad = svgEl('linearGradient', { id: 'lp-sim-area', x1: 0, y1: 0, x2: 0, y2: 1 });
        grad.append(svgEl('stop', { offset: 0, 'stop-color': 'currentColor', 'stop-opacity': 0.32 }));
        grad.append(svgEl('stop', { offset: 1, 'stop-color': 'currentColor', 'stop-opacity': 0 }));
        defs.append(grad);
        svg.append(defs);

        // Pita warna di antara ambang
        const bands = [0, ...scenario.thresholds, maxY];
        for (let i = 0; i < bands.length - 1; i++) {
            svg.append(svgEl('rect', {
                x: PAD.left, width: W - PAD.left - PAD.right,
                y: y(bands[i + 1]), height: Math.max(0, y(bands[i]) - y(bands[i + 1])),
                class: 'lp-sim-band lp-sim-band-' + LEVELS[i].key,
            }));
        }
        // Grid dan label sumbu Y
        for (let v = 0; v <= maxY; v += step) {
            svg.append(svgEl('line', { x1: PAD.left, x2: W - PAD.right, y1: y(v), y2: y(v), class: 'lp-sim-grid' }));
            const label = svgEl('text', { x: PAD.left - 8, y: y(v) + 4, class: 'lp-sim-axis', 'text-anchor': 'end' });
            label.textContent = Math.round(v);
            svg.append(label);
        }
        // Label waktu
        [0, 18, 36, TOTAL - 1].forEach((i) => {
            const label = svgEl('text', { x: x(i), y: H - 6, class: 'lp-sim-axis', 'text-anchor': 'middle' });
            label.textContent = clockAt(i);
            svg.append(label);
        });
        // Garis ambang
        scenario.thresholds.forEach((t, idx) => {
            const level = LEVELS[idx + 1];
            svg.append(svgEl('line', { x1: PAD.left, x2: W - PAD.right, y1: y(t), y2: y(t), class: 'lp-sim-threshold lp-sim-threshold-' + level.key }));
            const label = svgEl('text', { x: W - PAD.right + 6, y: y(t) + 4, class: 'lp-sim-threshold-label lp-sim-threshold-label-' + level.key });
            label.textContent = level.label + ' ' + t;
            svg.append(label);
        });

        const area = svgEl('path', { class: 'lp-sim-area' });
        const line = svgEl('path', { class: 'lp-sim-line' });
        const cursor = svgEl('line', { class: 'lp-sim-cursor', y1: PAD.top, y2: H - PAD.bottom });
        const dot = svgEl('circle', { r: 6, class: 'lp-sim-dot' });
        const halo = svgEl('circle', { r: 12, class: 'lp-sim-halo' });
        svg.append(area, line, cursor, halo, dot);
        els.chart.append(svg);
        chart = { svg, area, line, dot, halo, cursor, x, y };
    };

    const drawChart = (upto) => {
        const points = series.slice(0, upto + 1).map((v, i) => [chart.x(i), chart.y(v)]);
        const d = points.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
        chart.line.setAttribute('d', d);
        const last = points[points.length - 1];
        const baseY = chart.y(0);
        chart.area.setAttribute('d', d + ` L${last[0].toFixed(1)} ${baseY} L${points[0][0].toFixed(1)} ${baseY} Z`);
        [chart.dot, chart.halo].forEach((c) => { c.setAttribute('cx', last[0]); c.setAttribute('cy', last[1]); });
        chart.cursor.setAttribute('x1', last[0]);
        chart.cursor.setAttribute('x2', last[0]);
    };

    /* ---------- Mesin aturan sederhana ---------- */
    const evaluate = (index) => {
        const value = series[index];
        const time = clockAt(index);
        const candidate = levelFor(value);
        flashStage('ingest');
        window.setTimeout(() => flashStage('evaluate'), 120);

        if (index === 0) {
            addLog(time, `Sensor ${scenario.sensor} mengirim data tiap ${STEP_MINUTES} menit. Aturan aktif: ambang ${scenario.thresholds.join(' / ')} ${scenario.unit}, persistensi ${PERSISTENCE} pembacaan.`);
        }
        if (index > 0 && index % 6 === 0 && state.level === 0 && candidate === 0) {
            addLog(time, `Data diterima: ${fmt(value)} ${scenario.unit}. Kondisi normal.`, 'muted');
        }

        if (candidate > state.level) {
            state.pending = state.pendingLevel === candidate || state.pendingLevel > state.level ? state.pending + 1 : 1;
            state.pendingLevel = Math.max(candidate, state.pendingLevel);
            if (state.pending === 1) {
                if (state.level === 0 && !state.causeLogged) {
                    addLog(time, scenario.causes[0], 'muted');
                    state.causeLogged = true;
                }
                addLog(time, `${fmt(value)} ${scenario.unit} melewati ambang ${LEVELS[candidate].label} (≥ ${scenario.thresholds[candidate - 1]}). Menunggu konfirmasi pembacaan berikutnya.`, 'pending');
            }
            if (state.pending >= PERSISTENCE) {
                const from = state.level;
                state.level = candidate;
                state.pending = 0;
                state.pendingLevel = 0;
                setLevelBadge(state.level);
                flashStage('alert');
                if (from === 0) {
                    state.eventNo = 'SIM-' + String(100 + Math.floor(Math.random() * 800));
                    state.alertAt = index;
                    addLog(time, `Peringatan ${LEVELS[candidate].label.toUpperCase()} dibuat · kejadian ${state.eventNo}.`, LEVELS[candidate].key);
                } else {
                    addLog(time, `Eskalasi ${LEVELS[from].label} → ${LEVELS[candidate].label.toUpperCase()} pada kejadian ${state.eventNo}.`, LEVELS[candidate].key);
                }
                window.setTimeout(() => {
                    flashStage('notify');
                    addLog(time, `Notifikasi email & dashboard dikirim ke ${scenario.group}.`, 'notify');
                }, 260 / speed);
            }
        } else if (candidate <= state.level) {
            state.pending = 0;
            state.pendingLevel = 0;
            if (state.level > 0) {
                const resetValue = scenario.thresholds[state.level - 1] - scenario.reset;
                if (value < resetValue) {
                    const from = state.level;
                    state.level = candidate;
                    setLevelBadge(state.level);
                    if (state.level === 0) {
                        addLog(time, `${fmt(value)} ${scenario.unit} di bawah nilai reset (${resetValue}). Kejadian ${state.eventNo} ditutup otomatis: kondisi kembali normal.`, 'normal');
                    } else {
                        if (!state.recedeLogged) {
                            addLog(time, scenario.causes[1], 'muted');
                            state.recedeLogged = true;
                        }
                        addLog(time, `Turun di bawah nilai reset ${LEVELS[from].label} (${resetValue}). Status menjadi ${LEVELS[state.level].label}.`, LEVELS[state.level].key);
                    }
                }
            }
        }

        if (state.alertAt !== null && state.level > 0) {
            if (index === state.alertAt + 2) addLog(time, `Operator mengakui peringatan ${state.eventNo}.`, 'action');
            if (index === state.alertAt + 4) addLog(time, 'Petugas lapangan ditugaskan memeriksa lokasi.', 'action');
            if (index === state.alertAt + 7) addLog(time, 'Petugas lapangan: warga di titik rawan sudah diberi imbauan.', 'action');
        }

        if (value > state.peak) state.peak = value;
    };

    const render = (index) => {
        const value = series[index];
        const prev = index > 0 ? series[index - 1] : value;
        const diff = value - prev;
        els.value.textContent = fmt(value);
        els.delta.textContent = index === 0 ? 'Pembacaan pertama' : (diff >= 0 ? '▲ ' : '▼ ') + fmt(Math.abs(diff)) + ' ' + scenario.unit + ' dari pembacaan sebelumnya';
        els.delta.className = 'lp-sim-delta ' + (diff > 0 ? 'is-up' : diff < 0 ? 'is-down' : '');
        els.clock.textContent = clockAt(index);
        els.progress.style.width = ((index + 1) / TOTAL) * 100 + '%';
        drawChart(index);
    };

    const stop = () => {
        window.clearTimeout(timer);
        timer = null;
    };

    const setRunning = (value) => {
        running = value;
        els.toggleIcon.replaceChildren(icon(value ? 'pause' : 'play'));
        els.toggleLabel.textContent = value ? 'Jeda' : (state && state.index >= TOTAL - 1 ? 'Selesai' : 'Lanjutkan');
        els.toggle.disabled = !value && state && state.index >= TOTAL - 1;
        els.live.classList.toggle('is-paused', !value);
        els.live.lastChild.textContent = value ? ' Berjalan' : (state && state.index >= TOTAL - 1 ? ' Selesai' : ' Dijeda');
    };

    const tick = () => {
        if (!running) return;
        state.index += 1;
        if (state.index >= TOTAL) {
            state.index = TOTAL - 1;
            addLog(clockAt(state.index), `Simulasi selesai. Nilai tertinggi ${fmt(state.peak)} ${scenario.unit}.`, 'muted');
            setRunning(false);
            return;
        }
        render(state.index);
        evaluate(state.index);
        timer = window.setTimeout(tick, BASE_INTERVAL / speed);
    };

    const start = () => {
        stop();
        series = buildSeries(scenario);
        state = { index: 0, level: 0, pending: 0, pendingLevel: 0, eventNo: '', alertAt: null, peak: 0, causeLogged: false, recedeLogged: false };
        els.log.replaceChildren();
        setLevelBadge(0);
        buildChart();
        render(0);
        evaluate(0);
        setRunning(true);
        timer = window.setTimeout(tick, BASE_INTERVAL / speed);
    };

    const open = (key, trigger) => {
        scenario = SCENARIOS[key];
        if (!scenario) return;
        dialog.dataset.hazard = key;
        els.icon.className = 'lp-icon lp-icon-lg lp-icon-' + key;
        els.icon.replaceChildren(icon(key));
        els.title.textContent = 'Simulasi ' + scenario.title.toLowerCase();
        els.station.textContent = scenario.station + ' · ' + scenario.sensor;
        els.param.textContent = scenario.param;
        els.unit.textContent = scenario.unit;
        dialog.returnFocusTo = trigger || null;
        document.body.classList.add('lp-sim-open');
        dialog.showModal();
        start();
    };

    dialog.addEventListener('close', () => {
        stop();
        running = false;
        document.body.classList.remove('lp-sim-open');
        if (dialog.returnFocusTo) dialog.returnFocusTo.focus();
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    $('[data-sim-close]').addEventListener('click', () => dialog.close());
    els.toggle.addEventListener('click', () => {
        if (running) {
            stop();
            setRunning(false);
        } else if (state && state.index < TOTAL - 1) {
            setRunning(true);
            tick();
        }
    });
    els.restart.addEventListener('click', start);
    dialog.querySelectorAll('[data-sim-speed]').forEach((button) => {
        button.addEventListener('click', () => {
            speed = Number(button.dataset.simSpeed) || 1;
            dialog.querySelectorAll('[data-sim-speed]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
            if (running) {
                stop();
                timer = window.setTimeout(tick, BASE_INTERVAL / speed);
            }
        });
    });

    document.querySelectorAll('[data-sim-open]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.stopPropagation();
            open(button.dataset.simOpen, button);
        });
    });
    document.querySelectorAll('[data-sim-card]').forEach((card) => {
        card.addEventListener('click', (event) => {
            if (event.target.closest('a, button')) return;
            const button = card.querySelector('[data-sim-open]');
            open(card.dataset.simCard, button);
        });
    });
})();

// QR code unduh APK di bagian #unduh (qrcode.js, MIT).
(() => {
    const box = document.querySelector('.lp-app-qr[data-qr-path]');
    if (!box || typeof qrcode !== 'function') return;
    const qr = qrcode(0, 'M');
    qr.addData(window.location.origin + box.getAttribute('data-qr-path'));
    qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 6, margin: 0, scalable: true });
})();
