# Early Warning System

Portal autentikasi awal EWS menggunakan PHP native, MySQL/MariaDB, HTML, CSS, dan JavaScript tanpa framework.

## Kebutuhan

- PHP 8.1 atau lebih baru dengan ekstensi `pdo_mysql` dan `sodium`, serta MySQL 8.0.16+ atau MariaDB 10.4+
- Konfigurasi pengiriman email PHP (`mail()`) untuk reset password

## Menjalankan secara lokal

Dari direktori proyek:

```sh
APP_BASE_URL=http://localhost:8000 APP_MAIL_FROM=no-reply@example.test php -S localhost:8000 -t public
```

`APP_MAIL_FROM` harus diganti dengan alamat pengirim yang diizinkan oleh konfigurasi mail server. Jika aplikasi dijalankan di jaringan publik, gunakan HTTPS dan `APP_BASE_URL` dengan URL HTTPS.

Database memakai MySQL/MariaDB. Atur koneksi di `.env`: `DB_HOST`, `DB_PORT`, `DB_DATABASE` (default `db_ews`), `DB_USERNAME`, `DB_PASSWORD` (atau `DB_SOCKET`). Buat database kosongnya (`CREATE DATABASE db_ews CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`); skema `database/mysql_schema.sql` dipasang otomatis saat aplikasi pertama kali dibuka. Database bisa dikelola dengan klien MySQL biasa (TablePlus, DBeaver, phpMyAdmin, dll.). Waktu disimpan sebagai Unix timestamp (detik, UTC).

**Migrasi database:** perubahan skema untuk database yang sudah berjalan ada di `database/migrations/*.sql`. Setelah memperbarui kode (lokal maupun live), jalankan `php bin/migrate.php` — hanya migrasi yang belum pernah diterapkan yang dijalankan (dicatat di tabel `schema_migrations`). `php bin/migrate.php status` menampilkan daftar, `--dry-run` hanya menampilkan yang akan diterapkan. Database baru yang dipasang otomatis dari `mysql_schema.sql` sudah berisi tabel yang sama; menjalankan migrasi di atasnya aman (idempoten).

**Pindah dari SQLite lama:** `php bin/migrate-sqlite-to-mysql.php [storage/db_ews.sqlite]` menyalin seluruh data ke database MySQL di `.env` (tambahkan `--force` untuk menimpa isi MySQL). File SQLite tidak diubah. Berkas seed di `database/*.sql` di bawah ini masih berformat SQLite; untuk data baru, gunakan migrasi ini atau isi lewat aplikasi.

## Membuat administrator pertama

Pendaftaran publik selalu membuat akun berstatus menunggu persetujuan dan tidak dapat masuk sampai administrator mengaktifkannya. Buat akun administrator pertama lewat terminal:

```sh
php bin/create-admin.php
```

Perintah ini meminta nama, email, dan password (minimal 12 karakter; input password disembunyikan pada terminal). Akun disimpan melalui pernyataan parameter pada [`database/create_admin.sql`](./database/create_admin.sql); password di-hash oleh PHP dan tidak pernah ditulis sebagai teks biasa ke database. Perintah hanya berjalan jika belum ada administrator aktif. Setelah itu, masuk ke aplikasi dan buka **Kelola akun dan wilayah**.

Untuk mengisi akun dummy lokal sesuai contoh, jalankan `database/seed_admin.sql` sekali pada database SQLite. Akun uji adalah `admin@example.test` dengan password `Admin123!`. SQL menggunakan format hash PHP yang dapat diverifikasi aplikasi; contoh `SHA2(..., 256)` dari MySQL tidak kompatibel dengan `password_verify()` PHP maupun SQL SQLite. Login masih dapat menerima hash SHA-256 lama dan langsung memperbaruinya ke format hash PHP yang lebih kuat setelah autentikasi berhasil. Akun demo hanya untuk pengujian lokal; hapus atau ganti password sebelum deployment.

## Fitur

- Landing page publik di `/` (`?page=home`) berisi penjelasan EWS: jenis bahaya, cara kerja, tingkat peringatan, fitur, dan peran. Tombol **Masuk** menuju `?page=login`; pengguna yang sudah login diarahkan ke dashboard. Konten statis, tanpa data dari database. Tampilan ada di `app/landing_views.php` dan `public/assets/landing.js` (menu mobile, animasi scroll), style berprefix `.lp-`. Kartu jenis bahaya membuka **simulasi** di browser: data buatan naik melewati ambang contoh (sungai 150/200/250 cm, pasang 120/150/180 cm, angin 40/60/90 km/jam, hujan 20/50/80 mm/jam) lengkap dengan persistensi, eskalasi, notifikasi, histeresis, dan penutupan kejadian. Simulasi tidak memanggil server dan tidak menulis ke database.
- Daftar akun dan login menggunakan password hash PHP.
- Reset password melalui token acak sekali pakai dengan masa berlaku 60 menit. Token disimpan dalam bentuk hash.
- Token CSRF pada seluruh formulir yang mengubah data.
- Session cookie `HttpOnly`, `SameSite=Lax`, dan `Secure` saat koneksi HTTPS.
- Pesan reset password tidak membocorkan apakah sebuah email terdaftar. Kegagalan konfigurasi/pengiriman email dicatat di log PHP.
- Administrator sistem dapat menyetujui/menangguhkan akun, menetapkan peran, mengelola hierarki wilayah, serta memberikan satu atau beberapa wilayah kepada pengguna.
- Peran yang tersedia: administrator sistem, pengelola master data, operator/analis, pimpinan/pengamat, dan petugas lapangan. Hak akses peran ditegakkan di server, bukan hanya disembunyikan di antarmuka.
- Cakupan wilayah mencakup wilayah yang ditetapkan beserta seluruh turunannya. Gunakan `user_has_region_access($user, $regionId)` untuk membatasi setiap pembacaan/operasi data wilayah pada modul berikutnya. Administrator sistem memiliki cakupan seluruh wilayah.
- Perubahan peran, status akun, cakupan, pembuatan wilayah, dan pembuatan administrator pertama dicatat pada tabel `access_audit_log`. Alasan wajib diisi untuk perubahan melalui antarmuka admin.
- Sistem mencegah administrator menonaktifkan administrator aktif terakhir.
- Dashboard pasca-login menyediakan sidebar sesuai peran untuk pemantauan, kejadian, riwayat, master data bahaya/lokasi/sensor/parameter/ambang/aturan/penerima, integrasi, laporan, kesehatan sistem, pengguna, dan audit.
- Ringkasan dashboard, kejadian aktif, riwayat peringatan, pengelolaan jenis bahaya, serta administrasi pengguna/wilayah sudah tersedia. Peta dan metrik sensor belum terhubung ke data operasional; master lokasi, sensor, parameter, dan aturan masih menunggu implementasi.
- Kejadian aktif mendukung laporan manual terkontrol, pengakuan, penetapan petugas, eskalasi Waspada → Siaga → Awas, catatan tindakan, penutupan beralasan, filter, dan riwayat tindakan. Riwayat peringatan mendukung filter dan ekspor CSV yang dibatasi cakupan wilayah.
- Peringatan otomatis belum dihasilkan karena ingest sensor dan mesin evaluasi aturan belum dibuat. Laporan manual ditandai sebagai laporan awal, bukan hasil evaluasi sensor.

## Data demo pemantauan dan riwayat

Setelah aplikasi dijalankan setidaknya sekali (agar tabel akun dan wilayah dibuat), isi contoh kejadian aktif, kejadian selesai, kronologi tindakan, dan wilayah demo dengan:

```sh
sqlite3 storage/db_ews.sqlite < database/monitoring_demo.sql
```

Skrip membuat tabel kejadian/kronologi bila belum tersedia dan aman dijalankan ulang tanpa menggandakan contoh. Semua catatan demo memakai sumber `DEMO-SEED:` agar mudah dikenali. Administrator sistem dapat melihat seluruh wilayah; pengguna lain hanya melihat data yang berada dalam cakupan wilayah akunnya.

## Jenis bahaya

Katalog jenis bahaya disimpan di tabel `hazard_types` dan otomatis disiapkan aplikasi saat startup. Untuk menyiapkan katalog empat jenis EWS secara manual di SQLite:

```sh
sqlite3 storage/db_ews.sqlite < database/hazard_types.sql
```

Menu **Master data → Jenis bahaya** menyediakan tambah, lihat, ubah, nonaktifkan, dan hapus jenis bahaya. Kode tidak dapat diubah setelah dibuat. Alasan dan nilai sebelum/sesudah setiap perubahan dicatat di `hazard_type_audit_log`. Jenis yang telah dipakai kejadian tidak dapat dihapus agar referensi riwayat tetap utuh; nonaktifkan jenis tersebut untuk mencegah kejadian baru menggunakannya.

Dashboard pasca-login dan navigasi peran sudah tersedia. Peringatan otomatis, peta monitoring, dan halaman master operasional masih menunggu implementasi modul berikutnya. Setiap modul/data baru tetap harus menerapkan pemeriksaan izin dan cakupan wilayah di sisi server.

## Wilayah & lokasi

Menu **Master data → Wilayah & lokasi** (FR-03) memiliki dua tab:

- **Lokasi pantau**: tambah, filter, ubah, nonaktifkan, dan hapus lokasi dengan koordinat, elevasi/datum opsional, geometri GeoJSON opsional, pengelola, dan jenis bahaya yang dipantau.
- **Hierarki wilayah**: tambah, ubah (nama, induk, tingkat administrasi, zona waktu), dan hapus wilayah. Wilayah yang masih punya turunan, lokasi, kejadian, atau akses pengguna tidak dapat dihapus; induk tidak boleh berupa turunannya sendiri.

Akses dibatasi oleh cakupan wilayah pengguna, dan setiap perubahan beserta alasannya dicatat di `access_audit_log`. Data contoh (7 lokasi, idempoten; jalankan setelah aplikasi dibuka sekali dan `monitoring_demo.sql` dimuat):

```bash
sqlite3 storage/db_ews.sqlite < database/locations_demo.sql
```

Tab **Peta** menampilkan lokasi pada peta interaktif (seret, scroll/tombol untuk zoom, tombol ⤢ untuk menampilkan semua lokasi) dengan ikon dan warna berbeda per tipe alat/lokasi, popup detail, dan daftar lokasi di samping. Ubin peta dimuat dari `tile.openstreetmap.org` (diizinkan pada CSP `img-src`); tanpa internet, peta tetap menampilkan penanda pada latar polos.

## Parameter dan Ambang (FR-05)

- `?page=dashboard&section=parameters`: CRUD parameter terukur (kode tetap, bahaya, satuan, agregasi). Parameter yang sudah punya ambang tidak dapat dihapus, nonaktifkan saja.
- `?page=dashboard&section=thresholds`: ambang per parameter/wilayah/lokasi dengan operator, histeresis (nilai reset), persistensi, prioritas, masa berlaku, dan versi.
- Alur: draf → diajukan → disetujui/ditolak. **Pembuat tidak dapat menyetujui ambangnya sendiri** (butuh dua akun `manage_master_data`; seed memuat `admin@ews.local` dan `admin@example.test`). Ambang yang disetujui tidak diubah langsung: buat versi baru, dan saat versi baru disetujui versi lama menjadi "Digantikan".
- Seed demo: `sqlite3 storage/db_ews.sqlite < database/thresholds_demo.sql` (muat satu halaman aplikasi dulu agar tabel terbentuk).

## Status sensor di peta

Tab Peta menampilkan titik status sensor pada penanda (hijau sehat, merah terlambat, kuning pemeliharaan, biru belum ada data, abu tanpa sensor/nonaktif), daftar sensor di popup, dan filter "Status sensor".

## Aturan & eskalasi (FR-06)

- `?page=dashboard&section=rules`: aturan menggabungkan indikator (hanya ambang berstatus **disetujui** dengan bahaya yang sama) memakai mode DAN/ATAU, menghasilkan tingkat peringatan, kelompok penerima, kanal (dashboard/email/SMS/WhatsApp/push), jeda pengulangan, batas pengakuan, dan jam aktif.
- Eskalasi bila belum diakui: langkah berurutan (menit sejak peringatan, penerima, kanal). Langkah harus lebih lama dari langkah sebelumnya dan tidak lebih cepat dari batas pengakuan.
- Semua perubahan wajib beralasan, dibatasi cakupan wilayah, dan dicatat di audit. Pengiriman notifikasi nyata dan evaluasi otomatis menyusul (FR-07/08, modul Penerima notifikasi).
- Seed demo: `sqlite3 storage/db_ews.sqlite < database/rules_demo.sql` (setelah `thresholds_demo.sql`).

## Penerima notifikasi (FR-06)

Menu `?page=dashboard&section=recipients`: kelompok penerima per wilayah/bahaya (kanal, jam aktif) beserta anggota. Kontak disamarkan di daftar dan tidak masuk audit; kelompok yang dipakai aturan tidak bisa dihapus (nonaktifkan). Nama kelompok disarankan di form aturan lewat datalist. Seed: `sqlite3 storage/db_ews.sqlite < database/recipients_demo.sql`.

## Integrasi data (FR-07)

Menu `?page=dashboard&section=integrations`: token API per wilayah (hanya hash disimpan, token tampil sekali), input manual, impor CSV (`sensor_code,value,timestamp`), rentang valid dan batas keterlambatan per sensor, serta riwayat pembacaan. Pembacaan ditandai `accepted`, `late`, `duplicate`, `out_of_range`, atau `invalid`.

Endpoint: `POST /?page=api-ingest` dengan `Authorization: Bearer <token>` dan JSON `{"readings":[{"sensor_code":"...","value":1.2,"timestamp":"2026-10-06T08:00:00+07:00"}]}` (maks. 100 per permintaan). Waktu tanpa zona dibaca UTC. Gunakan HTTPS di produksi.

## Laporan & ekspor (FR-12)

Menu `?page=dashboard&section=reports` (izin `view_reports`): filter periode/wilayah/bahaya, ringkasan kejadian (per tingkat, bahaya, wilayah, hari; rata-rata waktu pengakuan dan penyelesaian), kualitas data per sensor, serta ekspor CSV (kejadian, kualitas data, pembacaan; maks. 10.000 baris, UTC, aman dari formula injection). Setiap ekspor dicatat di audit.

## Kesehatan sistem (FR-14)

Menu `?page=dashboard&section=health`: banner status keseluruhan, ringkasan kesehatan sumber (sehat, terlambat, belum ada data, pemeliharaan, nonaktif), pemeriksaan layanan (database, integritas, relasi, penyimpanan, disk, HTTPS, PHP), aktivitas ingest 1 jam/24 jam, dan tabel status sumber yang diurutkan dari yang paling terlambat. Sumber dianggap terlambat bila tidak terlihat lebih dari 2× interval yang diharapkan.

## Pengguna & akses

Menu `?page=admin`: ringkasan akun, pencarian/filter (nama, email, peran, status), tambah pengguna (tautan atur password dikirim lewat email, admin tidak pernah melihat password), ubah peran/status/wilayah, dan kirim tautan reset password. Admin tidak bisa mengubah peran atau menangguhkan akunnya sendiri. Pengiriman email membutuhkan `APP_BASE_URL` dan `APP_MAIL_FROM`; bila belum diatur, akun tetap dibuat dan tautan bisa dikirim ulang. Semua perubahan masuk audit akses.

## Perangkat desa & petugas lapangan (akses per titik EWS)
- Di halaman **Daftar** (`?page=signup`) pendaftar memilih jenis akun: **Pengguna umum**, **Perangkat desa**, atau **Petugas lapangan**. Dua jenis terakhir wajib mengisi No. HP/WhatsApp dan desa/instansi (jabatan opsional) serta memilih **satu atau lebih titik EWS** dari semua jenis EWS (cuaca, sungai, pasang surut, tornado). Akun dibuat dengan peran Petugas lapangan dan status menunggu persetujuan (migrasi `20261205_05_user_locations.sql`: tabel `user_locations`, `user_profiles`).
- Admin menyetujui di **Pengguna & akses**: kartu akun menampilkan jenis akun, desa, jabatan, nomor HP, dan titik EWS yang diminta; di **Ubah akses** titik bisa ditambah/dikurangi dan profil diubah. Admin juga bisa membuat akun titik EWS langsung dari **+ Tambah pengguna** (wilayah tidak wajib bila titik dipilih).
- Akun yang memiliki titik EWS **hanya** dapat membuka titik tersebut: `list_monitoring_locations()` dan `list_sensors()` menyaring ke titik itu sehingga halaman monitoring, feed data, peta, dan detail sensor ikut terbatas; titik lain menghasilkan 404. Setelah login langsung masuk ke halaman EWS titik pertama; tab EWS dan daftar stasiun hanya berisi titik miliknya; bilah atas berisi **Peta** dan **Akun saya**. Dashboard (kecuali Keamanan akun), kejadian, riwayat, laporan, dan administrasi dialihkan ke halaman EWS-nya. Cakupan wilayah dan pilihan "EWS yang dikelola" diabaikan untuk akun ini; kosongkan semua titik untuk kembali ke akses berbasis wilayah.
- **Pemberitahuan pendaftar baru:** setiap pendaftaran mengirim email ke semua administrator sistem aktif (bila SMTP diatur) dan WhatsApp ke admin yang nomor HP-nya diisi di profil (bila Integrasi WhatsApp aktif), berisi nama, email, jenis akun, desa, jabatan, HP, titik EWS yang diminta, dan tautan `?page=admin&status=pending`. Dikirim setelah respons halaman Daftar; maksimal 10 pendaftaran per jam yang dikirimi pemberitahuan (selebihnya tetap terlihat di angka "Menunggu persetujuan").
- Perubahan titik dan profil tercatat di Audit aktivitas (`user.access_updated` / `user.created`, berisi `location_ids` sebelum/sesudah). Saat `bin/db-sync.php push`, `user_locations` dan `user_profiles` ikut disalin (data aplikasi).

## Sesi login, perangkat & lokasi
- Setiap login dicatat di `login_sessions` (migrasi `20261205_04_login_sessions.sql`): perangkat (jenis & model, mis. SM-A525F / iPhone / PC Windows), browser dan sistem operasi (dari user agent + Client Hints `Accept-CH` di HTTPS, sehingga model HP Android dan Windows 11 terbaca di Chrome/Edge), alamat IP, dan perkiraan lokasi (kota, provinsi, negara, ISP).
- Lokasi IP dari layanan publik **ipwho.is** (cadangan **ip-api.com**), di-cache 30 hari di `ip_geo_cache`; IP lokal/privat tidak dicari. Matikan dengan `IP_GEO_LOOKUP=off`. Bila aplikasi di belakang proxy/Cloudflare, set `TRUST_PROXY_HEADERS=1` agar IP asli dibaca dari `CF-Connecting-IP` / `X-Forwarded-For`.
- **Lokasi GPS (opsional):** di halaman login (khusus HTTPS) ada pilihan "Sertakan lokasi GPS perangkat"; bila dicentang dan diizinkan browser, koordinat & akurasinya ikut tersimpan (tautan ke peta OpenStreetMap). Pilihan diingat di perangkat itu.
- **Keamanan akun** (`?page=dashboard&section=security`, semua pengguna; tautan dari nama di sidebar): sesi aktif per perangkat, tombol **Keluarkan** / **Keluar dari semua perangkat lain**, dan riwayat login (berhasil/gagal) dengan perangkat & lokasi.
- **Sesi & perangkat** (`?page=dashboard&section=sessions`, administrator sistem): semua sesi aktif dan percobaan login seluruh akun, filter akun/status/kata kunci, peringatan IP dengan ≥5 login gagal dalam 24 jam, dan keluarkan sesi satu akun sekaligus.
- Sesi yang dikeluarkan langsung berakhir pada permintaan berikutnya perangkat itu. Login dari perangkat yang belum pernah dipakai akun memicu **email "Login dari perangkat baru"** ke pemilik akun (bila SMTP diatur; dikirim setelah respons, login tidak melambat). Detail perangkat/lokasi juga masuk ke Audit aktivitas.
- Saat `bin/db-sync.php push`, tabel per server juga dilewati: `--skip=app_settings,email_alert_state,email_outbox,wa_outbox,login_sessions,ip_geo_cache,push_subscriptions,forecast_alert_state`.

## Audit aktivitas

Menu `?page=dashboard&section=audit` (izin `manage_access`): tampilan baca-saja yang menggabungkan aktivitas login & sesi (login, gagal login, logout, pendaftaran, reset password — dengan IP dan browser), audit konfigurasi/akses (termasuk pengaturan email), jenis bahaya, dan penanganan kejadian. Filter: kata kunci, sumber, pelaku, aksi, dan periode; paginasi 25 catatan; detail JSON bisa dibuka; ekspor CSV (maks. 10.000 baris, UTC) yang juga dicatat di audit. Tidak ada fitur ubah/hapus.

## Data demo utama: Deli Serdang

`database/deli_serdang_demo.sql` (SQLite) menggantikan data demo Jawa Barat/DKI: Sumatera Utara → Kabupaten Deli Serdang → 11 kecamatan, 14 titik rawan (tornado, sungai, cuaca, pantai) dengan koordinat, 1 sensor per lokasi, serta kejadian, ambang, dan aturan yang diselaraskan. Jalankan: `sqlite3 storage/db_ews.sqlite < database/deli_serdang_demo.sql`.

## Monitoring cuaca

Menu `?page=dashboard&section=weather` (grup Pemantauan): menampilkan lokasi berbahaya **Cuaca** beserta pembacaan sensor terbaru (curah hujan mm/jam dan klasifikasinya, suhu, kelembapan, angin, tekanan). Browser memuat ulang data tiap 15 detik dari `GET /?page=api-weather-feed` (wajib login, dibatasi cakupan wilayah).

- Saat ini data berasal dari **simulasi** (`weather_dummy_feed()` di `app/weather.php`), tidak disimpan ke database.
- Untuk memakai API sensor asli, atur env `APP_WEATHER_FEED_URL` ke endpoint JSON dengan skema: `{"generated_at": "...", "stations": [{"code": "<kode lokasi>", "observed_at": "ISO8601", "rain_mm_h": 0, "temperature_c": 0, "humidity_pct": 0, "wind_kmh": 0, "wind_deg": 0, "pressure_hpa": 0}]}`. Bila gagal dibaca, tampilan kembali ke simulasi.

## Monitoring sungai

Menu `?page=dashboard&section=river` (grup Pemantauan): menampilkan lokasi berbahaya **Banjir sungai** dengan tinggi muka air (cm), tren 1 jam, hujan hulu, debit, serta status Normal/Waspada/Siaga/Awas yang dihitung dari ambang `water_level` berstatus *approved* (lokasi atau wilayah induk). Data dimuat ulang tiap 15 detik dari `GET /?page=api-river-feed` (wajib login, sesuai cakupan wilayah).

- Saat ini data berasal dari **simulasi** (`river_dummy_feed()` di `app/river.php`), tidak disimpan.
- API asli: atur env `APP_RIVER_FEED_URL` ke JSON `{"generated_at": "...", "stations": [{"code": "<kode lokasi>", "observed_at": "ISO8601", "water_level_cm": 0, "change_1h_cm": 0, "rain_upstream_mm_h": 0, "flow_m3s": 0}]}`. Bila gagal dibaca, kembali ke simulasi.

## Monitoring pasang surut

Menu **Pemantauan → Monitoring pasang surut** menampilkan pos pantai/muara (bahaya `coastal_tide`) beserta tinggi pasang terbaru. Status Normal/Waspada/Siaga/Awas dihitung dari ambang `tide_height` yang berstatus approved (cm di Parameter dikonversi ke meter).

- Endpoint JSON: `GET /?page=` (wajib login, dibatasi cakupan wilayah). Halaman memperbarui diri tiap 15 detik.
- Tanpa konfigurasi, data berasal dari simulasi (tidak disimpan). Isi `APP_TIDE_FEED_URL` dengan URL http(s) API sensor asli; bila gagal, kembali ke simulasi.
- Skema JSON: `{"generated_at": "...", "stations": [{"code": "DS-PAN-PALUH-KURAU", "observed_at": "...", "tide_level_m": 1.5, "change_1h_m": 0.2, "wave_height_m": 0.4, "wind_kmh": 18}]}`

## Monitoring tornado

Menu **Pemantauan → Monitoring tornado** menampilkan titik rawan tornado (bahaya `tornado`) beserta kecepatan angin terbaru. Status dihitung dari ambang `wind_speed` (km/jam) yang berstatus approved (seed: Waspada ≥40, Siaga ≥60, Awas ≥90).

- Endpoint JSON: `GET /?page=api-tornado-feed` (wajib login, dibatasi cakupan wilayah); halaman memperbarui diri tiap 15 detik.
- Tanpa konfigurasi, data berasal dari simulasi. Isi `APP_TORNADO_FEED_URL` dengan URL http(s) API sensor asli; bila gagal, kembali ke simulasi.
- Skema JSON: `{"generated_at": "...", "stations": [{"code": "DS-TOR-PAYA-BAKUNG", "observed_at": "...", "wind_kmh": 52.5, "change_1h_kmh": -11.3, "gust_kmh": 62.9, "pressure_hpa": 1003.6}]}`

### Halaman monitoring penuh (cuaca)

Setiap kartu stasiun di Monitoring cuaca punya tautan **Buka monitoring penuh** ke `/?page=weather-monitor&code=<kode>`: halaman layar penuh tanpa sidebar/header dengan nilai realtime, grafik (hujan, suhu, kelembapan, angin, tekanan) dan tabel data terbaru, diperbarui tiap 5 detik. Riwayat awal 3 jam berasal dari simulasi; bila `APP_WEATHER_FEED_URL` aktif, grafik terisi dari polling. Endpoint: `/?page=api-weather-feed&code=<kode>&history=1`.

### Halaman monitoring penuh (sungai)

Kartu pos di Monitoring sungai punya tautan **Buka monitoring penuh** ke `/?page=river-monitor&code=<kode>`: layar penuh tanpa sidebar/header dengan nilai realtime, grafik tinggi muka air (dengan garis ambang Waspada/Siaga/Awas), perubahan 1 jam, hujan hulu, debit, dan tabel data terbaru (polling 5 detik). Endpoint: `/?page=api-river-feed&code=<kode>&history=1`.

### Halaman monitoring penuh (pasang surut)

Kartu pos di Monitoring pasang surut punya tautan **Buka monitoring penuh** ke `/?page=tide-monitor&code=<kode>`: layar penuh tanpa sidebar/header dengan nilai realtime, grafik tinggi pasang (dengan garis ambang), perubahan 1 jam, gelombang, angin, dan tabel data terbaru (polling 5 detik). Endpoint: `/?page=api-tide-feed&code=<kode>&history=1`.

### Halaman monitoring penuh (tornado)

Kartu titik di Monitoring tornado punya tautan **Buka monitoring penuh** ke `/?page=tornado-monitor&code=<kode>`: layar penuh tanpa sidebar/header dengan nilai realtime, grafik kecepatan angin (dengan garis ambang), hembusan maksimum, tekanan udara, perubahan 1 jam, dan tabel data terbaru (polling 5 detik). Endpoint: `/?page=api-tornado-feed&code=<kode>&history=1`.

## Spesifikasi sensor, QR, dan akun
- Menu Sensor: tombol "Spesifikasi" per sensor; QR di kartu mengarah ke halaman detail sensor (`?page=sensor-detail&code=`), label cetak di `?page=sensor-label`. Cetak QR dari domain produksi.
- Pengguna: admin dapat mengatur password langsung dan menghapus akun (kecuali diri sendiri dan super admin).

## Evaluasi aturan otomatis (FR-08)
- Sensor dihubungkan ke parameter lewat "Parameter operasional". Aturan aktif dievaluasi terhadap ambang berstatus disetujui, dengan agregasi, persistensi, histeresis (reset), jam aktif, dan konversi satuan.
- Berjalan otomatis setiap data masuk (API/CSV/manual), lewat tombol "Evaluasi aturan sekarang" di menu Aturan, atau cron: `* * * * * php bin/evaluate-alerts.php`.
- Kejadian dibuat/ditutup otomatis dan eskalasi dicatat di log. Pengiriman notifikasi nyata (email/WA/SMS) belum aktif. Feed simulasi monitoring tidak menulis ke `sensor_readings`.

## Data historis sensor
Halaman detail sensor (`?page=sensor-detail&code=`) menampilkan filter tanggal (maks. 1 tahun), ringkasan min/maks/rata-rata, grafik, dan tabel 200 data terbaru. "Ekspor CSV" (`?page=sensor-export`) mengunduh data lengkap rentang tersebut. Data berasal dari `sensor_readings` (API/CSV/manual).

## Notifikasi email (SMTP)
- Atur lewat menu **Administrasi → Integrasi email** (`?page=dashboard&section=email`, khusus administrator sistem): host, port, enkripsi (`starttls`/`ssl`/`none`), username, password, email dan nama pengirim, serta tombol **Kirim email uji**. Pengaturan disimpan di tabel `app_settings` (butuh migrasi `20261205_01_app_settings.sql`); password dienkripsi (sodium) dan tidak pernah ditampilkan lagi — kosongkan kolom password untuk mempertahankan yang tersimpan. Setiap perubahan dan uji kirim tercatat di Audit aktivitas.
- Kunci enkripsi: `APP_KEY` di `.env` bila diisi (teks acak panjang; samakan di semua server yang berbagi/menyinkronkan database), selain itu `storage/app.key` yang dibuat otomatis. Bila kunci berbeda (mis. data disalin dengan `bin/db-sync.php` ke server lain), halaman menandai password "tidak dapat dibuka" dan password cukup diisi ulang.
- Selama menu belum diisi, aplikasi tetap memakai `.env` (cara lama): `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_PASS`, `APP_MAIL_FROM`, `APP_MAIL_FROM_NAME`. Tombol **Salin dari .env ke database** memindahkannya; setelah itu baris-baris tersebut boleh dihapus dari `.env`. Untuk Gmail gunakan App Password.
- **Pindah di server live:** perbarui kode → `php bin/migrate.php` → buka menu Integrasi email → **Salin dari .env ke database** (atau isi manual) → **Kirim email uji** → hapus baris SMTP dari `.env`.
- **Notifikasi peringatan per sensor EWS** (email + WhatsApp) — menu **Administrasi → Notifikasi peringatan** (`?page=dashboard&section=notifications`, butuh migrasi `20261205_02_email_alerts.sql`). Setiap sinkronisasi (`bin/sync-ews.php`, tiap menit) menghitung tingkat tiap sensor aktif (Normal/Waspada/Siaga/Awas) dari ambang yang disetujui — sama dengan halaman monitoring; EWS cuaca memakai curah hujan 1 jam dengan ambang bawaan kategori BMKG (≥10/20/50 mm) bila belum ada ambang `rain_1h` yang disetujui. Email dikirim saat tingkat naik (segera), turun, kembali normal, sensor tidak mengirim data/kembali, dan ringkasan harian. Per jenis EWS: aktif/nonaktif, tingkat minimal, kelompok penerima, email tambahan. Anti-spam: konfirmasi N pembacaan, histeresis batas reset, dan penundaan kabar turun/normal. Saat pertama aktif tingkat dicatat tanpa email. Email HTML + teks; antrean/riwayat di `email_outbox` (dicoba ulang 3 kali); state di `email_alert_state`. Ada pratinjau dan kirim contoh.
- Saat evaluator membuat kejadian atau mengeskalasi, email diantre ke anggota aktif grup penerima (kanal `email`) lalu dikirim setelah transaksi selesai; gagal dicoba ulang hingga 3 kali. Riwayat ada di tabel `notification_log`, tanpa duplikat per kejadian/tahap/alamat.
- Email reset password dan undangan juga memakai SMTP bila dikonfigurasi.
- SMS dan kanal WhatsApp pada **Aturan & eskalasi** belum didukung (tercatat `skipped`); WhatsApp untuk notifikasi per sensor ada di bagian berikut.

## Integrasi WhatsApp (Fonnte)
- Menu **Administrasi → Integrasi WhatsApp** (`?page=dashboard&section=whatsapp`, khusus administrator sistem; butuh migrasi `20261205_03_whatsapp.sql`). Isi **token perangkat Fonnte** (fonnte.com → Device → Connect/scan QR → Token); token disimpan terenkripsi di `app_settings` (`wa.token`), seperti password SMTP. Kartu status menampilkan nomor, status terhubung, paket, kuota, dan masa aktif dari API Fonnte.
- **Notifikasi EWS via WA:** di menu Notifikasi peringatan centang kanal **WhatsApp**. Penerima = nomor telepon anggota aktif kelompok penerima yang dipilih + **Nomor / grup WA tambahan** per jenis EWS (format `0812…`, `62812…`, `+62…`, atau ID grup `…@g.us`). Keputusan kirim (naik/turun/normal/offline/online/ringkasan harian) sama dengan email; isi WA berupa teks ringkas dengan penanda warna tingkat.
- **Blast:** kirim pesan manual ke kelompok penerima dan/atau daftar nomor (maks. 1000), dengan template dan variabel `{name}`. Fonnte mengirim bertahap dengan jeda acak (pengaturan *Jeda antarpesan*, bawaan `2-5` detik) untuk mengurangi risiko nomor diblokir.
- **Bot:** aktifkan di menu, lalu tempel **URL webhook** (`/?page=wa-webhook&key=…`, rahasia acak, bisa dibuat ulang) di Fonnte → Device → Webhook. Perintah: `status`, `siaga`, `cuaca`, `sungai`, `pasut`, `tornado`, `menu` (di grup WA diawali `!`). Bawaan hanya melayani nomor anggota kelompok penerima; balasan dibatasi 6/menit per percakapan. Webhook harus dapat diakses dari internet (domain prod).
- Semua pesan WA (notifikasi, blast, uji, balasan bot) tercatat di `wa_outbox`; yang gagal dicoba ulang oleh `bin/sync-ews.php` hingga 3 kali. Saat `bin/db-sync.php push`, lewati tabel per server: `--skip=app_settings,email_alert_state,email_outbox,wa_outbox`.

## Aplikasi mobile monitoring (PWA)
- Buka **`/?page=mobile`** di HP lalu **Instal aplikasi** / **Tambahkan ke Layar Utama** (Chrome Android: menu ⋮ atau tombol di tab Akun; iPhone: Safari → Bagikan → Tambahkan ke Layar Utama). Butuh HTTPS di prod. Tanpa migrasi database.
- Khusus pemantauan, tanpa pengelolaan master data: **Beranda** (status keseluruhan & per jenis EWS), **EWS** (daftar stasiun per jenis, pencarian), **detail stasiun** (nilai terkini, skala ambang Normal/Waspada/Siaga/Awas, parameter lain, grafik hari ini, pembacaan terakhir), **Peringatan** (stasiun berlevel ≥ Waspada & gangguan data > 15 menit), **Peta** (OpenStreetMap, warna penanda = level), dan **Akun** (interval pembaruan, pemberitahuan kenaikan level, keamanan akun, keluar).
- Sumber berada di folder **`mobile/`** (di luar `public/`): `index.html` (kerangka), `app.js`, `app.css`, `sw.js` (service worker), `manifest.webmanifest`, `icons/`. Semuanya disajikan oleh router lewat `app/mobile.php`: `?page=mobile` (kerangka), `?page=mobile-asset&f=…` (aset berversi, hanya berkas dalam daftar putih), `?page=mobile-sw` (service worker, cakupan `/?page=mobile`), `?page=mobile-api&action=catalog` (pengguna, jenis EWS, stasiun, koordinat, ambang).
- Data terbaru diambil dari feed yang sudah ada (`?page=api-weather-feed`, `api-river-feed`, `api-tide-feed`, `api-tornado-feed`; riwayat stasiun dengan `&code=…&history=1`), jadi hak akses sama dengan web: penugasan EWS dan **akses per titik EWS** (perangkat desa/petugas lapangan hanya melihat titiknya).
- Login memakai halaman login web (`?page=mobile-login` → `?page=login` → kembali ke aplikasi), termasuk pencatatan sesi & perangkat. Data terakhir disimpan di perangkat sehingga aplikasi tetap terbuka saat luring; data lokal dihapus saat keluar.
- Pemberitahuan kenaikan level berjalan selama aplikasi terbuka/di latar belakang (bukan push server); peringatan resmi tetap lewat email/WhatsApp.
- **Petunjuk arah**: detail stasiun dan kartu di Peta punya tombol yang membuka navigasi Google Maps ke koordinat stasiun (plus tautan "Google Maps" untuk lokasinya). Tombol tidak muncul bila koordinat belum diisi.
- **Scan QR alat** (ikon di kanan atas): memindai QR label sensor yang dicetak dari web (`/?page=sensor-detail&code=…`) lalu langsung membuka detail stasiunnya. Kode dicocokkan dengan kode sensor atau kode stasiun yang boleh dilihat pengguna; kode lain ditolak dengan pesan merah. Tersedia juga input kode manual dan senter (jika didukung). Kamera butuh HTTPS (atau localhost). Pemindai memakai `BarcodeDetector` bawaan browser, atau jsQR 1.4.0 (`mobile/vendor/`, lisensi Apache-2.0) yang dimuat hanya saat diperlukan.

### APK Android (Trusted Web Activity)
- Folder **`android/`** berisi proyek APK **EWS Monitor** (paket `com.ewsconnect.deliserdang`). APK ini membuka `https://deliserdang.ewsconnect.com/?page=mobile` di Chrome tanpa bilah alamat, jadi tampilan dan data selalu mengikuti versi di server tanpa perlu update APK. Kalau Chrome tidak ada, aplikasi dibuka di WebView.
- Build: `cd android && JAVA_HOME="/Applications/Android Studio.app/Contents/jbr/Contents/Home" ./gradlew assembleRelease`. Hasilnya ada di `android/app/build/outputs/apk/release/app-release.apk`. Domain diatur di `android/app/build.gradle` (`twaHost`). Setiap rilis baru, naikkan `versionCode`.
- Tanda tangan APK memakai `android/keystore/ews-monitor-release.jks` dan `android/keystore.properties`. Keduanya tidak masuk git. **Simpan cadangannya**, karena tanpa kunci yang sama APK tidak bisa diperbarui di HP yang sudah terpasang.
- Halaman publik **Kebijakan Privasi** (`?page=privacy`) dan **Hapus Akun** (`?page=delete-account`) ada di `app/legal.php`. Keduanya ditautkan dari halaman login, landing, dan aplikasi mobile. Pengguna menghapus akunnya sendiri dengan password dan mengetik HAPUS. Profil, akses, sesi perangkat, dan catatan login ikut terhapus. Super admin dan administrator aktif terakhir tidak bisa menghapus akunnya sendiri. Nama & kontak pengelola diatur di `.env` lewat `APP_OPERATOR_NAME` dan `APP_CONTACT_EMAIL` (bawaan: `APP_MAIL_FROM`).
- **Unduh APK dari situs sendiri**: bagian **Aplikasi** di landing page (`/?page=home#unduh`, tautan pendek `?page=download-app`) berisi tombol unduh, QR code, langkah pemasangan, dan sidik jari file. File disajikan dari `downloads/ews-monitor.apk` lewat `?page=download-apk`. Untuk rilis baru: naikkan `versionCode`/`versionName`, jalankan `bin/release-apk.sh` (build + salin ke `downloads/` + tulis `downloads/ews-monitor.json`), lalu commit `downloads/` dan deploy.
- Upload ke Google Play Store: lihat **[android/PLAY_STORE.md](android/PLAY_STORE.md)**. File yang di-upload adalah AAB dari `./gradlew bundleRelease`.
- Verifikasi domain memakai **`public/.well-known/assetlinks.json`** yang berisi sidik jari SHA-256 kunci tersebut. Pastikan `https://deliserdang.ewsconnect.com/.well-known/assetlinks.json` bisa diakses (HTTP 200, JSON). Kalau belum bisa, aplikasi tetap jalan tapi muncul bilah alamat Chrome di atas.

## Prediksi 24 jam (forecasting)
- Modul **`app/forecast.php`** membuat prediksi per jam untuk 24 jam ke depan bagi setiap stasiun EWS. Basis pengetahuannya: riwayat `sensor_readings` hingga 60 hari (dirata-rata per jam, angin pakai maksimum), pembacaan realtime terakhir alat, dan prakiraan eksternal: **Google Weather API** bila `GOOGLE_WEATHER_API_KEY` diisi, atau **Open-Meteo** (gratis, tanpa key) untuk hujan/angin dan Open-Meteo Marine untuk tinggi muka laut.
- Model per jenis EWS:
  - **Pasang surut**: harmonik pasang surut (M2, K1, M4, lalu O1/S2/N2 bila riwayat cukup), atau model laut eksternal yang dikalibrasi ke stasiun. Model dipilih dari uji 12 jam terakhir. Selisih aktual (surge) saat ini diteruskan dan meluruh dalam 12 jam.
  - **Sungai**: regresi respons hujan → tinggi muka air dari riwayat stasiun, dijalankan maju memakai prakiraan hujan.
  - **Cuaca**: prakiraan hujan eksternal yang dikoreksi faktor bias dari perbandingan dengan data stasiun.
  - **Tornado**: kalibrasi linear hembusan angin prakiraan terhadap angin terukur.
  - Bila data kurang: persistensi (nilai terakhir).
- Setiap titik punya rentang 90% (±1,64 × RMSE), level menurut ambang yang sama dengan monitoring, dan perkiraan waktu mulai Waspada/Siaga/Awas. Hasil di-cache 30 menit di `storage/cache/forecast/`.
- Setiap prediksi disimpan ke tabel **`ews_forecasts`** (migrasi `database/migrations/20261206_01_ews_forecasts.sql`, jalankan `php bin/migrate.php`). Setelah waktunya lewat, prediksi dibandingkan dengan data aktual untuk menampilkan akurasi (MAE 1–6 jam dan 7–24 jam). Data lebih dari 45 hari dibersihkan otomatis.
- Cron tiap jam untuk memperbarui semua stasiun: `5 * * * * php /path/bin/forecast-ews.php` (opsi `--type=weather|river|tide|tornado`). Agar model langsung akurat di server baru, isi riwayat dulu dengan `php bin/sync-ews.php --days=31`.
- API mobile: `?page=mobile-api&action=forecast&type=…&code=…` (detail satu stasiun) dan `action=forecast-summary` (ringkasan semua stasiun yang boleh dilihat pengguna). Hak akses sama dengan monitoring.
- Di web: menu **Pemantauan → Prediksi 24 jam** (`?page=dashboard&section=forecast`) berisi ringkasan semua stasiun (jumlah diprediksi Waspada/Siaga/Awas, puncak, jam mulai, model, akurasi) dengan filter per jenis EWS, dan detail per stasiun (`&type=…&code=…`) berisi grafik terukur + prediksi + rentang 90% + garis ambang, tabel per jam, serta model dan akurasinya. Akun titik EWS hanya melihat titiknya sendiri.
- **Akurasi prediksi** (`?page=dashboard&section=forecast&view=accuracy`, tombol *Akurasi prediksi →* di halaman Prediksi, `app/forecast_accuracy.php`): prediksi di `ews_forecasts` dibandingkan dengan data terukur per jam selama 14 hari terakhir. Per stasiun ditampilkan selisih rata-rata (MAE) untuk jarak waktu 1–3, 4–6, 7–12, dan 13–24 jam, bias (cenderung tinggi atau rendah), perbandingan dengan persistensi (nilai saat prediksi dibuat dianggap tetap; positif berarti model lebih baik), ketepatan level, dan tren selisih harian. Tombol **Grafik** menampilkan data terukur vs prediksi 1–6 jam sebelumnya untuk 72 jam terakhir. Akun titik EWS hanya melihat titiknya sendiri.
- Di aplikasi mobile: bagian **Prediksi 24 jam** di detail stasiun (grafik terukur + prediksi + rentang, puncak, waktu mencapai level, model, dan akurasi) dan daftar stasiun yang diprediksi mencapai Waspada atau lebih di **Beranda**.

### Peringatan dini dari prediksi
- Menu **Administrasi → Notifikasi peringatan**, bagian **Peringatan dini dari prediksi**: aktifkan, pilih tingkat minimal (Waspada/Siaga/Awas) dan jangkauan jam (1–24, bawaan 12).
- Setiap putaran cron `bin/forecast-ews.php` (tiap jam) memeriksa prediksi tiap stasiun (`app/forecast_alerts.php`). Pesan dikirim bila stasiun diprediksi mencapai tingkat itu dalam jangkauan jam, sementara nilai terukur saat ini masih di bawahnya. Isinya: perkiraan jam mulai, puncak dan rentang prediksi, nilai terkini, ambang, model, dan tautan ke halaman Prediksi.
- Kanal dan penerima sama dengan notifikasi sensor: email/WA (kelompok penerima dan alamat tambahan per jenis EWS, mengikuti status notifikasi) dan push aplikasi.
- Anti-spam: tiap kenaikan level prediksi per stasiun hanya dikirim sekali (tabel `forecast_alert_state`, misalnya Waspada lalu Siaga). Level yang sama baru dikirim lagi setelah prediksinya mereda minimal 6 jam.
- Contoh pesan bisa dipratinjau atau dikirim dari bagian **Pratinjau & kirim contoh**, dengan jenis pesan "Peringatan dini (prediksi)".
- **Ringkasan harian** (email/WA) kini memuat bagian **Prediksi 24 jam ke depan**: stasiun yang diprediksi mencapai Waspada atau lebih, beserta level, nilai dan jam puncak, serta jam mulai Waspada. Datanya dibaca dari cache prediksi (maks. 3 jam, diperbarui cron `bin/forecast-ews.php`), jadi pengiriman ringkasan tidak menunggu perhitungan model. Hanya jenis EWS yang termasuk ringkasan yang ditampilkan.

### Pemberitahuan push (walau aplikasi tertutup)
- Di aplikasi: **Akun → Pemberitahuan peringatan** (aktifkan, izinkan notifikasi). Perangkat didaftarkan ke server (`push_subscriptions`). Ada tombol **Kirim pemberitahuan uji**. Saat keluar (logout), langganan perangkat itu dihapus.
- Server mengirim push untuk **kenaikan tingkat terukur** (dari `bin/sync-ews.php`, mengikuti tingkat minimal per jenis EWS) dan **peringatan dini prediksi** ke setiap pengguna berlangganan yang boleh melihat stasiun itu (penugasan EWS/titik EWS). Klik notifikasi membuka detail stasiun di aplikasi.
- Kanal **Push aplikasi mobile** di menu Notifikasi peringatan menyalakan atau mematikannya. Push tetap berjalan walau email/WA nonaktif, karena tiap pengguna mengaktifkannya sendiri di perangkatnya.
- Implementasi `app/push.php` tanpa pustaka luar: VAPID (RFC 8292) dan enkripsi aes128gcm (RFC 8291, cocok dengan vektor uji RFC) memakai ekstensi openssl dan curl. Kunci VAPID dibuat otomatis sekali dan disimpan di `app_settings` (`push.vapid`). **Jangan disalin antar server**, karena langganan terikat ke kunci itu. Langganan kedaluwarsa (HTTP 404/410) atau yang gagal 5 kali berturut-turut dihapus otomatis.
- Butuh HTTPS di prod dan migrasi `20261206_02_push_forecast_alerts.sql` (`php bin/migrate.php`). APK tidak perlu di-build ulang: di APK (TWA) notifikasi tampil lewat Chrome.

### Pembaruan aplikasi tanpa unduh ulang
- Aplikasi mobile (PWA maupun APK) selalu memuat tampilan dari server. Katalog API mengirim `build` (`mobile_build_version()`, sidik berkas `mobile/`). Bila berbeda dengan build yang sedang terbuka, muncul bilah **"Versi baru tersedia → Perbarui"**. Tombolnya memperbarui service worker lalu memuat ulang aplikasi. Pengguna juga bisa mengetuk **Akun → Periksa pembaruan aplikasi**. Cukup deploy server; APK tidak perlu di-build ulang.

## Laporan lapangan
- Di aplikasi mobile: detail stasiun → **Kirim laporan lapangan**, atau lewat Scan QR alat. Isi kategori (normal, air naik, hujan lebat, angin kencang, gangguan alat, lainnya), level dan tinggi air yang terlihat, catatan, foto (opsional), dan lokasi GPS (opsional). Foto diperkecil di perangkat. Server lalu menyimpannya ulang sebagai JPEG maks. 1600 px tanpa EXIF di `storage/uploads/field-reports/` (folder harus bisa ditulis web server). Foto hanya disajikan lewat `?page=mobile-api&action=report-photo&id=` ke pengguna yang berhak.
- Daftar laporan ada di aplikasi (**Peringatan → Laporan lapangan**, atau `#/report`) dan di web (**Pemantauan → Laporan lapangan**). Status: Baru → Ditindaklanjuti → Selesai, dengan catatan tindak lanjut. Status bisa diubah oleh peran dengan izin menangani peringatan (operator, petugas lapangan, admin sistem).
- Dari web: tombol **+ Kirim laporan lapangan** di menu Laporan lapangan (pilih stasiun) dan di halaman monitoring setiap stasiun. Isiannya sama dengan aplikasi (foto opsional; lokasi GPS hanya dari aplikasi).
- Laporan baru mengirim push ke pengguna lain yang berlangganan dan berhak menangani stasiun itu. Pembuatan laporan dan perubahan status tercatat di audit.
- API mobile (POST wajib header `X-EWS-App: 1`): `reports`, `report`, `report-photo`, `report-create` (multipart), `report-status`.

## SOP & checklist respons
- Menu web **Master data → SOP & checklist**: daftar langkah per jenis EWS dan level (Waspada/Siaga/Awas). Langkah bisa ditambah, diubah, diurutkan, dinonaktifkan, atau dihapus. Contoh langkah bawaan diisi otomatis saat tabel masih kosong.
- Di aplikasi: detail stasiun → **Checklist SOP**. Level mengikuti status terukur. Bila stasiun normal tetapi diprediksi naik, checklist dibuka sebagai *persiapan (prediksi)*. Setiap centang membuat atau melanjutkan satu pelaksanaan (`sop_runs`, dipakai ulang hingga 48 jam) dan tercatat di `sop_checks` serta di audit (`sop.checked`/`sop.unchecked`/`sop.closed`). Riwayat pelaksanaan beserta progresnya tampil di halaman SOP web.
- Dari web: bagian **Checklist SOP** di halaman monitoring stasiun. Level otomatis mengikuti kondisi terukur, atau prediksi bila stasiun normal tetapi diprediksi naik. Level juga bisa dipilih manual (Waspada/Siaga/Awas). Setiap centang tercatat dengan nama dan waktu, sama seperti dari aplikasi.
- Migrasi: `20261207_01_field_reports_sop.sql` (`php bin/migrate.php`).

## Halaman monitoring stasiun: prediksi, laporan & SOP
- Di bawah grafik setiap halaman monitoring (cuaca, sungai, pasang surut, tornado) ada panel lapangan berisi ringkasan **Prediksi 24 jam** (level, puncak, jam mulai Waspada, tautan detail), **3 laporan lapangan terbaru** stasiun itu, formulir **Kirim laporan lapangan**, dan **Checklist SOP**. Prediksi dibaca dari cache (maks. 3 jam), jadi halaman tidak menunggu perhitungan model.
- **Ringkasan** dashboard menampilkan kartu **Diprediksi naik (24 jam)** dan **Laporan lapangan baru**. Menu samping menampilkan angka penanda untuk kejadian yang belum diakui (atau yang ditugaskan kepada petugas) dan laporan baru.
- Akun titik EWS (petugas lapangan/perangkat desa) kini bisa **ditugaskan menangani kejadian** di wilayah titik-titiknya. Kejadian yang ditugaskan tampil di menu **Kejadian aktif** (web) dan di aplikasi. Akun itu hanya bisa menambah catatan.

## Laporan situasi (sitrep) per kejadian
- Tautan **Laporan situasi ↗** di setiap kartu kejadian (Kejadian aktif & Riwayat), atau `?page=sitrep&id=ID` (`app/ops_center.php`). Isinya: ringkasan (mulai, durasi, waktu diakui, penanggung jawab, pemicu, puncak terukur, penutupan), grafik sensor stasiun kejadian (12 jam sebelum hingga 3 jam setelah ditutup, maks. 7 hari) dengan penanda mulai/ditutup, prediksi dan kondisi hulu (bila masih berlangsung), **kronologi gabungan** (tindakan kejadian, laporan lapangan & tindak lanjutnya, centang SOP), foto laporan lapangan, pelaksanaan SOP, dan kolom tanda tangan.
- Tombol **Cetak / simpan PDF** memakai cetak browser (tata letak A4). Hak akses sama dengan kejadiannya. Akun titik EWS hanya bisa membuka kejadian yang ditugaskan kepadanya.

## Halaman produk EWS
- `?page=products` menampilkan empat produk EWS; `&item=cuaca|tornado|pasang-surut|sungai` menampilkan detail komponennya. Tombol **Produk EWS** muncul di banner "Siap memantau wilayah Anda?".
- Mati secara bawaan. Nyalakan dengan `PRODUCTS_PAGE=on` di `.env`. `PRODUCTS_PRICE_LABEL` (mis. `Rp40 juta – Rp200 juta`) dan `PRODUCTS_CONTACT_URL` opsional.
- Isi katalog ada di `app/products_data.php`.

## Layar posko (command center)
- Menu **Pemantauan → Layar posko** (`?page=posko`): tampilan gelap untuk TV atau monitor posko. Isinya jam besar, jumlah stasiun per level, diprediksi naik, kejadian aktif, laporan baru, peta semua stasiun, kartu setiap stasiun (nilai, level, prediksi naik, grafik kecil), daftar kejadian (klik untuk membuka sitrep), kenaikan hulu → hilir, stasiun yang diprediksi naik, dan laporan lapangan terbaru.
- Data diperbarui otomatis tiap 60 detik tanpa memuat ulang halaman (`public/assets/ops.js`), jadi mode **Layar penuh** tetap aktif. Cakupannya mengikuti akses akun yang login. Untuk TV posko, sebaiknya pakai akun khusus.

## Peringatan hulu → hilir (sungai)
- Menu **Prediksi 24 jam → Hulu → hilir** (`&view=upstream`, `app/river_links.php`). Admin atau pengelola master data mencatat pasangan **stasiun hulu → stasiun hilir**, atau hilir berupa **tempat tanpa alat** dengan jeda manual (jam). Migrasi: `20261208_01_river_links.sql` (`php bin/migrate.php`).
- Jeda rambat dipelajari dari korelasi silang perubahan tinggi muka air per jam (lag 0–12 jam, riwayat 30 hari, cache 6 jam). Kemiringan regresinya memperkirakan besarnya kenaikan di hilir. Jeda dari data hanya dipakai bila keterkaitannya minimal sedang (r ≥ 0,3). Jika lebih lemah, isi jeda manual.
- Bila hulu **naik cepat** (kenaikan 3 jam > 2× variasi normalnya, minimal 2 cm) atau sudah Waspada, sistem menampilkan perkiraan jam tiba dan kenaikan di hilir. Perkiraan ini tampil di halaman Hulu → hilir, di layar posko, di sitrep, dan sebagai peringatan "Kenaikan dari hulu" di halaman monitoring stasiun hilir.

## Kejadian aktif di aplikasi mobile
- Menu **Peringatan** di aplikasi menampilkan **Kejadian aktif** (tabel `alert_events`) di atas daftar level stasiun. Ketuk sebuah kejadian untuk melihat detail dan riwayat tindakannya (`#/incident/ID`).
- Admin sistem dan operator dapat **mengakui**, **menetapkan penanggung jawab**, **mengeskalasi tingkat**, **menambah catatan**, dan **menutup kejadian** (dengan alasan). Aturannya sama dengan halaman Kejadian aktif di web (`handle_alert_event`), dan semua tindakan tercatat di riwayat kejadian serta di Audit aktivitas.
- Petugas lapangan dan akun titik EWS hanya melihat kejadian yang ditugaskan kepadanya, dan hanya dapat menambah catatan.
- API mobile (POST wajib header `X-EWS-App: 1`): `incidents`, `incident&id=`, `incident-action` (`{id, action: acknowledge|assign|escalate|note|close, assignee_id, note, reason}`).

## Halaman status publik
- `?page=status` (tanpa login; tautan **Status EWS** di landing page) menampilkan level terkini semua stasiun, peta, grafik kecil 24 jam terakhir, dan prediksi dari cache. Tidak memuat data pribadi atau kode alat. Hasilnya di-cache 60 detik. `&embed=1` dapat disematkan sebagai iframe di situs lain, dan `&type=weather|river|tide|tornado` menyaring per jenis EWS. Nonaktifkan dengan `PUBLIC_STATUS_PAGE=0` di `.env`.
- Di aplikasi: **Akun → Bagikan status EWS publik** membagikan tautannya (menu bagikan ponsel, atau menyalin tautan).

## Data live dari backend EWS & penyimpanan ke database
- Isi `EWS_API_TOKEN` di `.env` (lihat `.env.example`). Alamat API bisa diganti lewat `EWS_SENSOR_API_URL`; respons di-cache `EWS_API_CACHE_SECONDS` detik (default 60) di `storage/cache/` agar backend tidak dipanggil berulang.
- Lokasi dicocokkan ke perangkat backend (`26WDS..`, katalog `EWS_DEVICES` di `app/ews_api.php`) **tanpa bergantung kode lokasi**, sehingga database tiap server boleh berbeda. Urutan: (1) sensor lokasi dengan protokol **HTTP API** dan **Endpoint** = ID perangkat, (2) kode lokasi = ID perangkat, (3) koordinat terdekat dengan jenis bahaya sama dalam radius `EWS_MATCH_RADIUS_M` (default 2000 m).
- Cek hasilnya di server: `php bin/ews-devices.php` (lokasi yang tidak cocok, perangkat tanpa lokasi, lokasi tanpa sensor). `php bin/ews-devices.php --apply` menyimpan hasil pencocokan ke Endpoint sensor agar permanen.
- Halaman monitoring (cuaca, sungai, pasang surut, tornado) membaca data hari ini langsung dari backend. Bila token/API bermasalah, halaman menampilkan "Sensor tidak tersedia" (tidak ada data simulasi).
- Simpan ke database: `php bin/sync-ews.php` (cron tiap menit: `* * * * * php /path/bin/sync-ews.php`). Pembacaan baru disimpan ke `sensor_readings` lewat validasi ingest yang sama (duplikat, rentang valid, terlambat), lalu aturan peringatan dievaluasi sehingga kejadian dan notifikasi dibuat otomatis. Opsi `--days=N` mengambil N hari terakhir (maks. 31).
- Konversi: tinggi air/pasang dari `tinggi_air`/`water_height_mm` (mm) ke satuan sensor; curah hujan backend berupa akumulasi harian sehingga disimpan sebagai intensitas (mm/jam) dari selisih antar-pembacaan; kecepatan angin disimpan apa adanya.

