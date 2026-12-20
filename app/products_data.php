<?php
declare(strict_types=1);

// Katalog produk EWS (halaman ?page=products). Sumber: spreadsheet komponen EWS; tanpa catatan pembelian/pemasok.
// Harga: harga e-Katalog per unit dalam rupiah, sebelum dan termasuk pajak (dicek 20 Des 2026).
// Foto: [berkas di public/assets/products/, lokasi pada ilustrasi]; yang pertama dipakai sebagai sampul.
// Baris item: [nama, tipe/keterangan, deskripsi]. Level: [kunci warna, nama, kondisi, deskripsi].
function ews_products(): array
{
    return [
        'cuaca' => [
            'icon' => 'weather',
            'name' => 'EWS Cuaca Realtime',
            'summary' => 'Stasiun cuaca mandiri yang mengukur suhu, kelembapan, hujan, angin, dan tekanan udara, lalu memberi peringatan saat cuaca ekstrem.',
            'catalog' => 'https://katalog.inaproc.id/mebidang-berkah-solution/early-warning-system-ews-alat-pendeteksin-cuaca-realtime',
            'price' => 44000000,
            'price_tax' => 48840000,
            'photos' => [
                ['cuaca-karang-gading.webp', 'Desa Karang Gading, Labuhan Deli'],
                ['cuaca-sibolangit.webp', 'Kantor Camat Sibolangit'],
                ['cuaca-lubuk-pakam.webp', 'Kantor BPBD, Lubuk Pakam'],
            ],
            'levels' => [
                ['normal', 'Normal', 'Cuaca stabil', 'Kondisi cuaca stabil, tidak ada tindakan khusus.'],
                ['watch', 'Waspada', 'Perubahan cuaca terdeteksi', 'Mulai terdeteksi perubahan cuaca, petugas memantau lebih ketat.'],
                ['alert', 'Siaga', 'Potensi cuaca ekstrem (contoh: hujan tinggi / angin kencang)', 'Potensi cuaca ekstrem (hujan tinggi / angin kencang), notifikasi dikirim dan alarm dapat aktif.'],
                ['warning', 'Bahaya', 'Cuaca ekstrem terjadi (contoh: hujan tinggi / angin kencang)', 'Cuaca ekstrem terjadi, sirine dan lampu aktif, notifikasi darurat dikirim.'],
            ],
            'groups' => [
                'Sensor' => [
                    ['Sensor Suhu & Kelembapan', 'SHT20 / DHT22 Industrial', 'Mengukur suhu udara (°C) dan kelembapan relatif (%RH). Sensor dipasang di dalam radiation shield agar tidak terkena panas matahari langsung dan hujan.'],
                    ['Sensor Curah Hujan', 'Rain Gauge – Tipping Bucket', 'Mengukur curah hujan (mm) dengan mekanisme tipping bucket: setiap jungkitan bucket = satu satuan curah hujan dan dihitung oleh controller.'],
                    ['Sensor Kecepatan Angin', 'Anemometer', 'Mengukur kecepatan angin (m/s) dengan mangkok putar (cup anemometer); putaran diubah menjadi sinyal pulsa/analog.'],
                    ['Sensor Arah Angin', 'Wind Vane', 'Mengukur arah datang angin (0–360°) dengan sirip penunjuk arah.'],
                    ['Sensor Tekanan Udara', 'BMP280 / BME280', 'Mengukur tekanan udara (hPa). Modul BMP280/BME280 biasanya dipasang di dalam box panel atau pada board controller.'],
                ],
                'Controller & komunikasi' => [
                    ['IoT Controller', 'ESP32 / Industrial IoT Controller', 'Otak sistem: membaca semua sensor, menjalankan logika ambang batas (threshold) level peringatan, mengaktifkan sirine/lampu, dan mengirim data ke server.'],
                    ['Modul 4G LTE', 'SIM7600 / setara', 'Modul komunikasi seluler 4G LTE (SIM7600 atau setara) untuk mengirim data ke server/cloud memakai kartu SIM.'],
                    ['Antena Outdoor High Gain', '', 'Antena luar penguat sinyal seluler agar pengiriman data stabil di lokasi dengan sinyal lemah.'],
                ],
                'Energi mandiri' => [
                    ['Solar Panel', '100–150 WP', 'Panel surya 100–150 WP sebagai sumber listrik utama, mengisi baterai di siang hari.'],
                    ['Battery', 'VRLA / Lithium', 'Menyimpan energi dari panel surya agar sistem tetap menyala pada malam hari dan saat mendung.'],
                    ['Charge Controller', '', 'Mengatur pengisian dari panel surya ke baterai agar tidak overcharge / overdischarge.'],
                    ['Power Management System', '', 'Mengatur pembagian daya ke controller, modem, sensor, sirine dan lampu, termasuk proteksi tegangan.'],
                ],
                'Proteksi & instalasi' => [
                    ['Tiang Weather Station', '3–6 meter', 'Tiang penyangga setinggi 3–6 meter dengan lengan silang tempat sensor, panel surya dan box panel dipasang.'],
                    ['Box Panel Outdoor', 'IP65 / IP66', 'Box panel outdoor tahan debu dan air (IP65/IP66) untuk melindungi controller, baterai dan perangkat elektronik.'],
                    ['Grounding & Lightning Protection', '', 'Sistem pembumian dan penangkal petir untuk melindungi perangkat dari sambaran petir dan lonjakan tegangan.'],
                    ['Waterproof Enclosure & Connector', '', 'Enclosure dan konektor kedap air (cable gland) agar sambungan kabel sensor tidak kemasukan air.'],
                ],
                'Alarm & output' => [
                    ['Sirine Warning', '', 'Sirine peringatan yang berbunyi otomatis saat level Siaga/Bahaya tercapai.'],
                    ['Lampu Indikator Cuaca Ekstrem', '', 'Lampu indikator yang menyala saat cuaca ekstrem sebagai peringatan visual bagi warga sekitar.'],
                    ['Display Lokal', 'Opsional', 'Layar lokal (opsional) untuk menampilkan data cuaca langsung di lokasi.'],
                ],
                'Fitur utama' => [
                    ['Monitoring cuaca real-time', '', 'Data cuaca dapat dipantau secara langsung (real-time) dari dashboard.'],
                    ['Pengiriman data otomatis ke server/cloud', '', 'Data sensor dikirim otomatis berkala ke server/cloud lewat jaringan 4G.'],
                    ['Sistem peringatan dini berbasis threshold', '', 'Sistem membandingkan data sensor dengan ambang batas dan menentukan level peringatan secara otomatis.'],
                    ['Alarm lokal saat kondisi ekstrem', '', 'Sirine dan lampu di lokasi aktif otomatis saat kondisi ekstrem terdeteksi.'],
                    ['Dashboard monitoring berbasis web', '', 'Dashboard berbasis web untuk melihat data dan status semua lokasi.'],
                    ['Penyimpanan histori data', '', 'Data tersimpan di database sehingga riwayat cuaca dapat dilihat kembali.'],
                    ['Akses via perangkat mobile', '', 'Dashboard dapat diakses dari HP/tablet melalui browser.'],
                ],
                'Dashboard web' => [
                    ['Grafik parameter cuaca', 'Multi sensor', 'Grafik tren suhu, kelembapan, curah hujan, angin dan tekanan udara dari beberapa sensor.'],
                    ['Status indikator warna', '', 'Status tiap lokasi ditampilkan dengan warna sesuai level peringatan.'],
                    ['Monitoring multi lokasi', '', 'Banyak titik EWS dapat dipantau dalam satu dashboard / peta.'],
                    ['Data historis & export', '', 'Data lama dapat dilihat dan diunduh (export) untuk laporan.'],
                ],
                'Notifikasi' => [
                    ['WhatsApp Gateway', '', 'Peringatan dikirim otomatis ke nomor/grup WhatsApp petugas.'],
                    ['SMS Alert', 'Backup', 'SMS sebagai cadangan bila WhatsApp/internet tidak tersedia.'],
                    ['Email Notification', '', 'Peringatan dan laporan dikirim melalui email.'],
                ],
                'Teknologi' => [
                    ['Microcontroller', 'ESP32', 'ESP32: mikrokontroler dengan WiFi bawaan, hemat daya, cocok untuk perangkat IoT lapangan.'],
                    ['Communication', '4G LTE / WiFi', 'Pengiriman data utama lewat 4G LTE, WiFi sebagai alternatif.'],
                    ['Protocol', 'MQTT / REST API', 'MQTT (ringan, real-time) dan REST API (integrasi dengan aplikasi lain).'],
                    ['Database', 'Cloud (MySQL / Firebase)', 'Penyimpanan data di cloud menggunakan MySQL atau Firebase.'],
                    ['Frontend', 'Web Dashboard Responsive', 'Dashboard web responsif yang menyesuaikan layar komputer maupun HP.'],
                ],
            ],
        ],
        'tornado' => [
            'icon' => 'tornado',
            'name' => 'EWS Angin Puting Beliung',
            'summary' => 'Pendeteksi potensi puting beliung dari kombinasi kecepatan angin, arah angin, dan penurunan tekanan udara.',
            'catalog' => 'https://katalog.inaproc.id/mebidang-berkah-solution/early-warning-system-ews-alat-pendeteksi-tornado',
            'price' => 44000000,
            'price_tax' => 48840000,
            'photos' => [
                ['tornado-durin-tonggal.webp', 'Desa Durin Tonggal, Pancur Batu'],
                ['tornado-jati-kesuma.webp', 'Desa Jati Kesuma, Namorambe'],
                ['tornado-patumbak.webp', 'Desa Patumbak 1, Patumbak'],
                ['tornado-paya-bakung.webp', 'Desa Paya Bakung, Hamparan Perak'],
                ['tornado-sei-mencirim.webp', 'Desa Sei Mencirim, Sunggal'],
            ],
            'levels' => [
                ['watch', 'Waspada', 'Angin > 20 km/jam', 'Angin mulai kencang, petugas memantau lebih ketat.'],
                ['alert', 'Siaga', 'Angin > 40 km/jam + tekanan turun', 'Angin kencang disertai penurunan tekanan; notifikasi dikirim dan alarm dapat aktif.'],
                ['warning', 'Bahaya', 'Angin > 60 km/jam + tekanan drop signifikan', 'Potensi puting beliung tinggi; sirine dan lampu merah aktif, notifikasi darurat dikirim. Sistem memakai kombinasi parameter, bukan satu sensor saja.'],
            ],
            'groups' => [
                'Sensor' => [
                    ['Anemometer', 'High speed wind sensor, ultrasonik', 'Mengukur kecepatan angin secara ultrasonik (tanpa bagian berputar) sehingga tetap akurat dan awet saat angin sangat kencang.'],
                    ['Wind Direction Sensor', 'Ultrasonik', 'Mengukur arah datang angin (0–360°). Perubahan arah yang cepat dan berputar menjadi indikasi pusaran angin.'],
                    ['Barometric Pressure Sensor', 'BME280 / setara', 'Mengukur tekanan udara (hPa). Penurunan tekanan mendadak dipakai bersama data angin untuk menentukan level Siaga/Bahaya.'],
                    ['Rain Gauge', 'Tipping bucket', 'Mengukur curah hujan (mm) dengan mekanisme tipping bucket 0,2 mm, output RS485 Modbus; hujan lebat sering menyertai angin puting beliung.'],
                    ['Temperature & Humidity Sensor', '', 'Mengukur suhu (°C) dan kelembapan (%RH) udara; perubahan drastis menjadi data pendukung analisis cuaca ekstrem.'],
                ],
                'Controller & komunikasi' => [
                    ['IoT Controller', 'ESP32 / Industrial IoT Controller', 'Membaca semua sensor, menjalankan logika deteksi (EWS engine), mengaktifkan sirine dan lampu, serta mengirim data ke server.'],
                    ['Modul 4G LTE', 'SIM7600 / setara', 'Modul seluler 4G LTE untuk mengirim data dan peringatan ke server/cloud memakai kartu SIM.'],
                    ['Antena Outdoor', '', 'Antena luar penguat sinyal seluler agar pengiriman data stabil di lokasi dengan sinyal lemah.'],
                ],
                'Energi mandiri' => [
                    ['Solar Panel', '100 WP', 'Panel surya 100 WP sebagai sumber listrik utama yang mengisi baterai di siang hari.'],
                    ['Battery Backup', '', 'Baterai cadangan yang menjaga sistem tetap menyala pada malam hari, saat mendung, dan saat cuaca buruk.'],
                    ['Charge Controller', '', 'Mengatur pengisian dari panel surya ke baterai agar tidak overcharge / overdischarge.'],
                ],
                'Proteksi & instalasi' => [
                    ['Tiang Sensor', '4–6 meter', 'Tiang penyangga setinggi 4–6 meter agar sensor angin berada di atas hambatan (bangunan/pohon) dan pembacaan lebih akurat.'],
                    ['Box Panel Outdoor', 'IP65 / IP66', 'Box panel tahan debu dan air untuk melindungi controller, modem dan baterai.'],
                    ['Grounding & Lightning Protection', '', 'Sistem pembumian dan penangkal petir untuk melindungi perangkat dari sambaran petir dan lonjakan tegangan.'],
                ],
                'Alarm & output' => [
                    ['Sirine High Power', '', 'Sirine berdaya tinggi yang berbunyi keras saat status Siaga/Bahaya agar terdengar oleh warga dalam radius luas.'],
                    ['Lampu Warning', 'Merah / Kuning', 'Lampu peringatan visual: kuning untuk Waspada/Siaga, merah untuk Bahaya.'],
                ],
                'Fitur utama' => [
                    ['Monitoring kondisi cuaca real-time', '', 'Data angin, tekanan, hujan, suhu dan kelembapan dipantau langsung dari dashboard.'],
                    ['Analisis perubahan parameter ekstrem', '', 'Sistem menganalisis lonjakan kecepatan angin dan penurunan tekanan dalam waktu singkat.'],
                    ['Deteksi potensi angin puting beliung', '', 'Kombinasi angin kencang dan tekanan turun digunakan untuk mendeteksi potensi puting beliung lebih awal.'],
                    ['Alarm otomatis saat kondisi bahaya', '', 'Sirine dan lampu di lokasi aktif otomatis tanpa perlu operator saat status Bahaya.'],
                    ['Dashboard monitoring berbasis web', '', 'Dashboard web untuk melihat data dan status semua lokasi.'],
                    ['Notifikasi ke pengguna', 'WA / SMS / Email', 'Peringatan dikirim otomatis ke petugas melalui WhatsApp, SMS dan email.'],
                ],
                'Dashboard web' => [
                    ['Grafik kecepatan angin', '', 'Grafik tren kecepatan angin (km/jam) untuk melihat lonjakan angin.'],
                    ['Grafik tekanan udara', '', 'Grafik tren tekanan udara (hPa) untuk melihat penurunan tekanan mendadak.'],
                    ['Status level peringatan', '', 'Status tiap lokasi ditampilkan dengan warna sesuai level Waspada/Siaga/Bahaya.'],
                    ['Monitoring multi lokasi', '', 'Banyak titik EWS dapat dipantau dalam satu dashboard / peta.'],
                ],
                'Notifikasi' => [
                    ['WhatsApp Gateway', '', 'Peringatan dikirim otomatis ke nomor/grup WhatsApp petugas.'],
                    ['SMS', 'Backup', 'SMS sebagai cadangan bila WhatsApp/internet tidak tersedia.'],
                    ['Email Alert', '', 'Peringatan dan laporan dikirim melalui email.'],
                ],
                'Teknologi' => [
                    ['Microcontroller', 'ESP32', 'Mikrokontroler dengan WiFi bawaan, hemat daya, cocok untuk perangkat IoT lapangan.'],
                    ['Communication', '4G LTE', 'Pengiriman data lewat jaringan seluler 4G LTE.'],
                    ['Protocol', 'MQTT / REST API', 'MQTT (ringan, real-time) dan REST API (integrasi dengan aplikasi lain).'],
                    ['Database', 'Cloud', 'Penyimpanan data di server cloud.'],
                    ['Frontend', 'Web Responsive', 'Dashboard web yang menyesuaikan layar komputer maupun HP.'],
                ],
            ],
        ],
        'pasang-surut' => [
            'icon' => 'tide',
            'name' => 'EWS Pasang Surut & Rob',
            'summary' => 'Pemantau tinggi muka air laut dengan sensor radar non-kontak untuk peringatan dini banjir rob di pantai dan muara.',
            'catalog' => 'https://katalog.inaproc.id/mebidang-berkah-solution/early-warning-system-ews-alat-pendeteksi-dini-pasang-surut-area-pantai-muara',
            'price' => 61000000,
            'price_tax' => 67710000,
            'photos' => [
                ['pasang-surut-paluh-kurau.webp', 'Desa Paluh Kurau, Hamparan Perak'],
                ['pasang-surut-paluh-sibaji.webp', 'Desa Paluh Sibaji, Pantai Labu'],
            ],
            'levels' => [
                ['normal', 'Normal', 'Air stabil', 'Tinggi air dalam batas normal.'],
                ['watch', 'Waspada', 'Pasang meningkat', 'Air pasang mulai naik, petugas memantau lebih ketat.'],
                ['alert', 'Siaga', 'Potensi rob', 'Air mendekati batas rob; notifikasi dikirim dan alarm dapat aktif.'],
                ['warning', 'Bahaya', 'Banjir rob / gelombang tinggi', 'Banjir rob atau gelombang tinggi terjadi; sirine dan lampu aktif, notifikasi darurat dikirim.'],
            ],
            'groups' => [
                'Sensor' => [
                    ['Sensor Radar Water Level', 'Non-contact, industrial grade', 'Mengukur tinggi muka air laut tanpa menyentuh air (gelombang radar dipantulkan permukaan air). Lebih akurat dan lebih tahan dibanding ultrasonik di area laut karena tidak terpengaruh suhu, angin, dan uap garam.'],
                ],
                'Controller & komunikasi' => [
                    ['IoT Controller / Gateway', 'ESP32 Industrial / IoT Gateway', 'Membaca data sensor, menjalankan logika level peringatan, mengaktifkan sirine/lampu, dan mengirim data ke server.'],
                    ['Modul 4G LTE', 'SIM7600 / setara', 'Modul seluler 4G LTE untuk mengirim data ke server/cloud memakai kartu SIM.'],
                    ['Antena High Gain Outdoor', '', 'Antena luar penguat sinyal agar pengiriman data stabil di pesisir/muara yang sinyalnya lemah.'],
                ],
                'Energi mandiri' => [
                    ['Solar Panel', '100–200 WP', 'Panel surya sebagai sumber listrik utama yang mengisi baterai di siang hari.'],
                    ['Battery', 'VRLA / Lithium', 'Menyimpan energi agar sistem tetap menyala pada malam hari dan saat cuaca buruk.'],
                    ['Solar Charge Controller', 'MPPT', 'Mengatur pengisian panel surya ke baterai dengan teknik MPPT agar daya panel terserap maksimal.'],
                    ['Power Management System', '', 'Mengatur pembagian daya ke controller, modem, sensor, sirine dan lampu, termasuk proteksi tegangan.'],
                ],
                'Proteksi & instalasi' => [
                    ['Box Panel Outdoor', 'IP66 (anti air & anti korosi)', 'Box panel tahan air dan korosi air laut untuk melindungi controller, modem, dan baterai.'],
                    ['Tiang Mounting', 'Stainless / Galvanized', 'Tiang dan lengan penyangga yang menjulur ke atas air sebagai tempat sensor radar, panel surya, dan box panel; bahan stainless/galvanis agar tahan karat.'],
                    ['Grounding & Lightning Protection', '', 'Sistem pembumian dan penangkal petir untuk melindungi perangkat dari petir dan lonjakan tegangan.'],
                    ['Waterproof Connector & Cable', '', 'Konektor dan kabel kedap air agar sambungan sensor tidak kemasukan air laut.'],
                ],
                'Alarm & output' => [
                    ['Sirine Outdoor High Power', '', 'Sirine berdaya tinggi yang berbunyi saat level Siaga/Bahaya agar terdengar warga pesisir.'],
                    ['Lampu Rotari / LED Warning', '', 'Lampu putar/LED peringatan visual yang menyala saat air pasang mencapai level bahaya.'],
                    ['Display Status Lokal', '', 'Layar di lokasi untuk menampilkan tinggi air dan status level secara langsung.'],
                ],
                'Fitur utama' => [
                    ['Monitoring pasang surut air laut real-time', '', 'Tinggi muka air laut dipantau langsung dari dashboard.'],
                    ['Pengukuran tinggi muka air presisi tinggi', '', 'Sensor radar industrial mengukur tinggi air dengan ketelitian tinggi (milimeter).'],
                    ['Data dikirim ke server/cloud otomatis', '', 'Data sensor dikirim otomatis berkala ke server/cloud lewat jaringan 4G.'],
                    ['Notifikasi dini berbasis threshold', '', 'Sistem membandingkan tinggi air dengan ambang batas dan mengirim peringatan otomatis.'],
                    ['Alarm lokal (sirine & lampu)', '', 'Sirine dan lampu di lokasi aktif otomatis saat level Siaga/Bahaya.'],
                    ['Dashboard monitoring berbasis web', '', 'Dashboard web untuk melihat data dan status semua titik.'],
                    ['Penyimpanan histori data', '', 'Data tersimpan di database sehingga riwayat pasang surut dapat dilihat kembali.'],
                ],
                'Dashboard web' => [
                    ['Grafik pasang surut', 'Time-series', 'Grafik tinggi muka air terhadap waktu untuk melihat pola pasang dan surut.'],
                    ['Status level warna', 'Hijau–Kuning–Oranye–Merah', 'Status tiap titik ditampilkan dengan warna sesuai level peringatan.'],
                    ['Monitoring multi titik lokasi', '', 'Banyak titik EWS dapat dipantau dalam satu dashboard / peta.'],
                    ['Data historis & analitik', '', 'Data lama dapat dilihat, dianalisis, dan diunduh untuk laporan.'],
                ],
                'Notifikasi' => [
                    ['WhatsApp Gateway', '', 'Peringatan dikirim otomatis ke nomor/grup WhatsApp petugas.'],
                    ['SMS Alert', 'Backup jaringan', 'SMS sebagai cadangan bila WhatsApp/internet tidak tersedia.'],
                    ['Email Notification', '', 'Peringatan dan laporan dikirim melalui email.'],
                ],
                'Teknologi' => [
                    ['Sensor', 'Radar Level Sensor (Industrial)', 'Sensor radar industrial untuk pengukuran tinggi muka air non-kontak.'],
                    ['Controller', 'ESP32 / IoT Gateway', 'Pengendali utama sistem di lapangan.'],
                    ['Communication', '4G LTE', 'Pengiriman data lewat jaringan seluler 4G LTE.'],
                    ['Protocol', 'MQTT / HTTP API', 'MQTT (ringan, real-time) dan HTTP API (integrasi dengan aplikasi lain).'],
                    ['Database', 'Cloud (MySQL / Firebase)', 'Penyimpanan data di cloud menggunakan MySQL atau Firebase.'],
                    ['Dashboard', 'Web Responsive', 'Dashboard web yang menyesuaikan layar komputer maupun HP.'],
                ],
            ],
        ],
        'sungai' => [
            'icon' => 'river',
            'name' => 'EWS Ketinggian Air Sungai',
            'summary' => 'Pemantau tinggi muka air sungai dengan peringatan bertingkat sebelum air meluap ke permukiman.',
            'catalog' => 'https://katalog.inaproc.id/mebidang-berkah-solution/early-warning-system-ews-alat-pendeteksi-dini-ketinggian-air-sungai-dengan-aplikasi-monitoring-realtime',
            'price' => 44000000,
            'price_tax' => 48840000,
            'photos' => [
                ['sungai-rumah-gerat.webp', 'Desa Rumah Gerat, Biru-Biru'],
                ['sungai-tanjung-selamat.webp', 'Desa Tanjung Selamat, Sunggal'],
                ['sungai-durin-serugun.webp', 'Desa Durin Serugun, Sibolangit'],
                ['sungai-naga-timbul.webp', 'Desa Naga Timbul, Tanjung Morawa'],
            ],
            'levels' => [
                ['normal', 'Aman', 'Air normal', 'Tinggi air dalam batas normal.'],
                ['watch', 'Waspada', 'Ketinggian meningkat', 'Air mulai naik, petugas memantau lebih ketat.'],
                ['alert', 'Siaga', 'Mendekati banjir', 'Air mendekati batas tanggul; notifikasi dikirim dan alarm dapat aktif.'],
                ['warning', 'Bahaya', 'Banjir / meluap', 'Sungai meluap; sirine dan lampu merah aktif, notifikasi darurat dikirim.'],
            ],
            'groups' => [
                'Sensor' => [
                    ['Sensor Level Air – Radar', 'Radar water level', 'Sensor non-kontak yang lebih akurat dan stabil dari ultrasonik (tidak terpengaruh suhu, hujan, dan angin).'],
                ],
                'Controller & komunikasi' => [
                    ['IoT Controller', 'NodeMCU ESP8266 / ESP32', 'Mikrokontroler WiFi yang membaca sensor, menjalankan logika level peringatan, menyalakan alarm, dan mengirim data ke server.'],
                    ['Modul Komunikasi', 'GSM / LTE (SIM800L / Modul 4G)', 'Modul seluler untuk mengirim data dan SMS lewat kartu SIM saat tidak ada WiFi di lokasi sungai.'],
                ],
                'Daya & proteksi' => [
                    ['Box Panel Outdoor', 'IP65 Waterproof', 'Box tahan air untuk melindungi controller, modul komunikasi, dan baterai.'],
                    ['Solar Panel', '', 'Panel surya sumber listrik utama di lokasi sungai yang tidak ada PLN.'],
                    ['Battery Backup System', '', 'Baterai yang menyimpan energi agar sistem tetap menyala malam hari dan saat mendung/hujan.'],
                    ['Charge Controller', '', 'Mengatur pengisian dari panel surya ke baterai dan mencegah baterai overcharge/overdischarge.'],
                    ['Step Down Converter', 'DC-DC', 'Menurunkan tegangan baterai 12V ke 5V/3,3V untuk controller dan sensor.'],
                    ['Proteksi Petir', 'Penangkal petir + grounding', 'Melindungi perangkat di tiang dari sambaran petir langsung.'],
                    ['Surge Protection', 'SPD', 'Melindungi rangkaian dari lonjakan tegangan akibat petir atau gangguan listrik.'],
                ],
                'Alarm & output' => [
                    ['Sirine / Alarm Banjir', '', 'Sirine yang berbunyi saat level Siaga/Bahaya agar warga di sekitar sungai segera waspada.'],
                    ['Lampu Indikator', 'Hijau – Kuning – Merah', 'Lampu bertingkat yang menunjukkan status: hijau aman, kuning waspada/siaga, merah bahaya.'],
                    ['Display Lokal', 'LCD / LED Panel', 'Menampilkan tinggi air dan status level langsung di lokasi.'],
                ],
                'Fitur utama' => [
                    ['Monitoring ketinggian air real-time', '', 'Tinggi muka air sungai dipantau langsung dari dashboard.'],
                    ['Pengiriman data ke server/cloud', '', 'Data sensor dikirim otomatis berkala ke server lewat WiFi/GSM/LTE.'],
                    ['Notifikasi otomatis saat threshold tercapai', '', 'Saat tinggi air melewati ambang batas, sistem otomatis mengirim peringatan.'],
                    ['Sistem alarm lokal (sirine & lampu)', '', 'Sirine dan lampu aktif otomatis sesuai level.'],
                    ['Dashboard monitoring berbasis web', '', 'Dashboard web untuk melihat data dan status semua titik.'],
                    ['Akses via mobile (browser)', '', 'Dashboard dapat dibuka dari browser HP tanpa instal aplikasi.'],
                    ['Logging & histori data', '', 'Data tersimpan sehingga riwayat tinggi air dapat dilihat kembali.'],
                ],
                'Dashboard web' => [
                    ['Grafik ketinggian air', '', 'Grafik tinggi muka air terhadap waktu.'],
                    ['Status level (warna indikator)', '', 'Status tiap titik ditampilkan dengan warna sesuai level.'],
                    ['Notifikasi real-time', '', 'Peringatan muncul langsung di dashboard saat level berubah.'],
                    ['Multi lokasi monitoring', '', 'Banyak titik sungai dipantau dalam satu dashboard / peta.'],
                    ['Data historis', '', 'Data lama dapat dilihat dan diunduh untuk laporan.'],
                ],
                'Notifikasi' => [
                    ['WhatsApp Gateway / SMS Alert', '', 'Peringatan dikirim otomatis ke WhatsApp/SMS petugas dan warga.'],
                    ['Email Notification', '', 'Peringatan dan laporan dikirim melalui email.'],
                    ['Alarm lokal', '', 'Sirine dan lampu di lokasi sebagai peringatan langsung ke warga.'],
                ],
                'Teknologi' => [
                    ['Microcontroller', 'ESP8266 / ESP32', 'Pengendali utama sistem di lapangan.'],
                    ['Communication', 'WiFi / GSM / LTE', 'Jalur pengiriman data: WiFi bila tersedia, GSM/LTE sebagai jaringan seluler.'],
                    ['Backend', 'REST API / MQTT', 'Server menerima data lewat REST API atau MQTT dan menjalankan logika notifikasi.'],
                    ['Database', 'MySQL / Firebase', 'Penyimpanan data pengukuran dan histori.'],
                    ['Frontend', 'Web Dashboard (Responsive)', 'Tampilan dashboard web yang menyesuaikan layar komputer maupun HP.'],
                ],
            ],
        ],
    ];
}
