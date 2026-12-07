// Peta ringan halaman status publik (?page=status): ubin OpenStreetMap + penanda stasiun berwarna level.
(() => {
    const map = document.querySelector('[data-ps-map]');
    const dataNode = document.getElementById('ps-data');
    if (!map || !dataNode) return;
    let points;
    try {
        points = JSON.parse(dataNode.textContent || '[]');
    } catch (error) {
        return;
    }
    if (!points.length) return;

    const TILE = 256;
    const tileLayer = map.querySelector('[data-ps-tiles]');
    const markerLayer = map.querySelector('[data-ps-markers]');
    const tiles = new Map();
    const state = { lat: 0, lng: 0, zoom: 10 };

    const mercatorY = (lat) => {
        const s = Math.sin((lat * Math.PI) / 180);
        return 0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI);
    };
    const lngToX = (lng) => (lng + 180) / 360;
    const xToLng = (x) => x * 360 - 180;
    const yToLat = (y) => (Math.atan(Math.sinh(Math.PI * (1 - 2 * y))) * 180) / Math.PI;
    const world = () => TILE * 2 ** state.zoom;
    const size = () => ({ w: map.clientWidth, h: map.clientHeight });
    const project = (lat, lng) => {
        const { w, h } = size();
        const scale = world();
        return {
            x: (lngToX(lng) - lngToX(state.lng)) * scale + w / 2,
            y: (mercatorY(lat) - mercatorY(state.lat)) * scale + h / 2,
        };
    };

    const markers = points.map((point) => {
        const marker = document.createElement('a');
        marker.className = 'ps-marker ps-lv-' + point.level;
        marker.href = '#st-' + point.i;
        marker.title = point.name + ' · ' + point.type;
        marker.setAttribute('aria-label', point.name + ' (' + point.type + ')');
        marker.addEventListener('click', () => {
            const card = document.getElementById('st-' + point.i);
            if (!card) return;
            card.classList.remove('ps-flash');
            void card.offsetWidth;
            card.classList.add('ps-flash');
        });
        markerLayer.appendChild(marker);
        return marker;
    });

    const render = () => {
        const { w, h } = size();
        if (!w || !h) return;
        const scale = world();
        const z = state.zoom;
        const count = 2 ** z;
        const originX = lngToX(state.lng) * scale - w / 2;
        const originY = mercatorY(state.lat) * scale - h / 2;
        const needed = new Set();
        const y0 = Math.max(0, Math.floor(originY / TILE));
        const y1 = Math.min(count - 1, Math.floor((originY + h) / TILE));
        for (let tx = Math.floor(originX / TILE); tx <= Math.floor((originX + w) / TILE); tx += 1) {
            for (let ty = y0; ty <= y1; ty += 1) {
                const key = z + '/' + tx + '/' + ty;
                needed.add(key);
                let tile = tiles.get(key);
                if (!tile) {
                    tile = document.createElement('img');
                    tile.alt = '';
                    tile.draggable = false;
                    tile.referrerPolicy = 'origin-when-cross-origin';
                    tile.className = 'ps-tile';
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
        points.forEach((point, index) => {
            const p = project(point.lat, point.lng);
            markers[index].style.transform = 'translate(' + p.x + 'px,' + p.y + 'px)';
        });
    };

    const clearTiles = () => {
        tiles.forEach((tile) => tile.remove());
        tiles.clear();
    };

    const fit = () => {
        const { w, h } = size();
        const xs = points.map((p) => lngToX(p.lng));
        const ys = points.map((p) => mercatorY(p.lat));
        const spanX = Math.max(...xs) - Math.min(...xs);
        const spanY = Math.max(...ys) - Math.min(...ys);
        let zoom = 13;
        while (zoom > 3 && (spanX * TILE * 2 ** zoom > w - 60 || spanY * TILE * 2 ** zoom > h - 60)) zoom -= 1;
        state.zoom = zoom;
        state.lng = xToLng((Math.max(...xs) + Math.min(...xs)) / 2);
        state.lat = yToLat((Math.max(...ys) + Math.min(...ys)) / 2);
        clearTiles();
        render();
    };

    map.querySelectorAll('[data-ps-zoom]').forEach((button) => {
        button.addEventListener('click', () => {
            const next = Math.max(3, Math.min(17, state.zoom + Number(button.dataset.psZoom)));
            if (next === state.zoom) return;
            state.zoom = next;
            clearTiles();
            render();
        });
    });

    let drag = null;
    map.addEventListener('pointerdown', (event) => {
        if (event.target.closest('button, a')) return;
        drag = { x: event.clientX, y: event.clientY };
        map.setPointerCapture(event.pointerId);
        map.classList.add('dragging');
    });
    map.addEventListener('pointermove', (event) => {
        if (!drag) return;
        const scale = world();
        state.lng = xToLng(lngToX(state.lng) - (event.clientX - drag.x) / scale);
        state.lat = yToLat(Math.max(0, Math.min(1, mercatorY(state.lat) - (event.clientY - drag.y) / scale)));
        drag = { x: event.clientX, y: event.clientY };
        render();
    });
    const endDrag = () => {
        drag = null;
        map.classList.remove('dragging');
    };
    map.addEventListener('pointerup', endDrag);
    map.addEventListener('pointercancel', endDrag);

    let width = map.clientWidth;
    window.addEventListener('resize', () => {
        if (Math.abs(map.clientWidth - width) > 40) {
            width = map.clientWidth;
            fit();
        } else {
            render();
        }
    });
    fit();
})();
