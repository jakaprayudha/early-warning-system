# Panduan upload EWS Monitor ke Google Play Store

Panduan ini untuk menerbitkan aplikasi **EWS Monitor** (paket `com.ewsconnect.deliserdang`) di Google Play.
Aplikasinya berupa Trusted Web Activity (TWA): aplikasi ini membuka `https://deliserdang.ewsconnect.com/?page=mobile`.
Jadi perubahan tampilan dan fitur cukup di-deploy ke server, tanpa upload ulang ke Play Store.

> Aturan dan tampilan Play Console sering berubah. Kalau ada langkah yang berbeda,
> ikuti petunjuk di Play Console. Pesan peringatan di sana selalu menyebut syarat yang berlaku saat itu.

---

## 0. Yang harus siap sebelum mulai

| Kebutuhan | Status | Keterangan |
|---|---|---|
| Akun Google Play Console | ☐ | Biaya pendaftaran sekali bayar USD 25. Lihat langkah 1. |
| Kunci upload `android/keystore/ews-monitor-release.jks` + `android/keystore.properties` | ✅ ada di laptop | **Wajib dibackup** (mis. ke drive kantor terenkripsi). Kalau hilang, update aplikasi tidak bisa di-upload tanpa proses reset kunci ke Google. |
| Halaman **Kebijakan Privasi** (URL publik) | ✅ `https://deliserdang.ewsconnect.com/?page=privacy` | Isi `APP_OPERATOR_NAME` (nama instansi pengelola) dan `APP_CONTACT_EMAIL` di `.env` server agar nama & kontak pengelola tampil. Periksa isinya bersama instansi sebelum dipakai. |
| Halaman **Hapus Akun** (URL publik) | ✅ `https://deliserdang.ewsconnect.com/?page=delete-account` | Pengguna login, masukkan password dan ketik HAPUS, lalu akun langsung terhapus. Tautannya juga ada di tab Akun aplikasi dan layar awal aplikasi. |
| Akun demo untuk peninjau Google | ☐ | Akun aktif yang bisa login dan melihat data, sebaiknya akun petugas/titik terbatas, bukan admin. |
| Gambar toko | ☐ | Lihat langkah 5. |
| Surat penugasan/izin dari instansi | ☐ | Diperlukan karena aplikasi ini mewakili instansi pemerintah (lihat langkah 6). |

## 1. Buat akun Play Console

1. Buka <https://play.google.com/console/signup> dan login dengan akun Google milik **instansi**, bukan akun pribadi. Akun ini akan terus dipakai untuk update.
2. Pilih jenis akun:
   - **Organisasi (disarankan)**: perlu **nomor D-U-N-S** instansi (gratis, diurus lewat Dun & Bradstreet, bisa beberapa minggu), plus dokumen dan situs resmi. Aplikasi bisa langsung dirilis ke produksi.
   - **Pribadi**: lebih cepat dibuat. Tapi akun pribadi baru wajib menjalankan **uji tertutup minimal 12 penguji selama 14 hari berturut-turut** sebelum boleh rilis produksi (lihat langkah 8).
3. Bayar biaya pendaftaran, lalu selesaikan verifikasi identitas dan nomor telepon.

## 2. Buat aplikasi di Play Console

1. **Buat aplikasi** → nama: `EWS Monitor` (maks. 30 karakter), bahasa default: Indonesia, jenis: **Aplikasi**, gratis.
2. Centang pernyataan kebijakan developer dan hukum ekspor AS → **Buat aplikasi**.

## 3. Siapkan file AAB (Android App Bundle)

Play Store hanya menerima `.aab`, bukan `.apk`.

1. Buka `android/app/build.gradle`, lalu:
   - Naikkan `versionCode` setiap kali upload (mis. `2` → `3`). Angka yang sudah pernah di-upload tidak bisa dipakai lagi.
   - Ubah `versionName` (mis. `'1.0.2'`). Ini yang terlihat pengguna.
   - Pastikan `targetSdk` memenuhi syarat Play saat ini. Sekarang `35`. Untuk aplikasi baru, Google biasanya mewajibkan API terbaru mulai akhir Agustus tiap tahun. Kalau Play Console menolak dengan pesan *target API level*, ganti `targetSdk 35` menjadi `targetSdk 36` (`compileSdk` sudah 36), lalu build ulang.
2. Build:

   ```bash
   cd android
   JAVA_HOME="/Applications/Android Studio.app/Contents/jbr/Contents/Home" ./gradlew bundleRelease
   ```

3. Hasilnya ada di `android/app/build/outputs/bundle/release/app-release.aab`, sudah ditandatangani dengan kunci upload.

## 4. Upload rilis pertama (uji internal)

Mulai dari **uji internal** supaya bisa dicoba di HP sendiri dalam hitungan menit, tanpa menunggu review penuh.

1. Menu **Uji dan rilis → Pengujian → Uji internal** → tab **Penguji** → buat daftar email penguji (maks. 100) → simpan.
2. **Buat rilis baru**.
3. **Penandatanganan aplikasi Play (Play App Signing)**: pilih **Gunakan kunci yang dibuat Google** (default). Kunci kita (`ews-monitor-release.jks`) menjadi **kunci upload**, dan Google menandatangani ulang aplikasi untuk pengguna dengan kunci miliknya.
4. Upload `app-release.aab`, isi catatan rilis (mis. "Rilis pertama EWS Monitor"), lalu **Simpan → Tinjau rilis → Mulai peluncuran**.
5. Bagikan **link undangan** penguji (tab Penguji → "Salin link") ke HP penguji, terima undangan, lalu instal dari Play Store.

### ⚠️ Penting: tambahkan sidik jari kunci Google ke `assetlinks.json`

Karena Google menandatangani ulang aplikasinya, versi dari Play Store memakai **kunci yang berbeda** dari APK yang kita bagikan manual. Kalau sidik jari kunci Google tidak ditambahkan, aplikasi dari Play Store akan menampilkan **bilah alamat Chrome** di atas.

1. Play Console → **Uji dan rilis → Penyiapan → Integritas aplikasi → Penandatanganan aplikasi**.
2. Salin **SHA-256** dari bagian **Sertifikat kunci penandatanganan aplikasi** (*App signing key certificate*).
3. Tambahkan ke `public/.well-known/assetlinks.json`. Pertahankan sidik jari lama supaya APK yang dibagikan manual tetap jalan:

   ```json
   "sha256_cert_fingerprints": [
     "54:78:81:14:60:06:6D:23:C2:6D:64:1F:84:E6:70:E9:F9:6A:D5:2F:93:EF:7B:38:50:B8:F9:62:C9:12:91:4A",
     "XX:XX:...SHA-256 DARI PLAY CONSOLE..."
   ]
   ```

4. Deploy ke server, lalu cek `https://deliserdang.ewsconnect.com/.well-known/assetlinks.json` (harus 200 dan berisi kedua sidik jari).
5. Di HP: hapus data aplikasi atau instal ulang dari Play Store. Bilah alamat Chrome seharusnya hilang.

## 5. Isi halaman toko (Kehadiran di Play Store → Listingan toko utama)

| Isian | Saran |
|---|---|
| Nama aplikasi | `EWS Monitor` |
| Deskripsi singkat (≤ 80 karakter) | `Pantau EWS cuaca, sungai, pasang surut & tornado Deli Serdang secara realtime.` |
| Deskripsi lengkap (≤ 4000 karakter) | Jelaskan: status Normal/Waspada/Siaga/Awas tiap stasiun, grafik hari ini, peta, peringatan, scan QR alat, petunjuk arah ke stasiun, dan bahwa akun dibuat/disetujui admin EWS. |
| Ikon aplikasi | PNG 512×512, maks. 1 MB. Pakai `mobile/icons/icon-512.png`. |
| Grafis fitur | PNG/JPG 1024×500 (banner, tanpa teks penting di tepi). Perlu dibuat. |
| Screenshot ponsel | Minimal 2, sebaiknya 4–8 (mis. Beranda, Detail stasiun, Peta, Peringatan, Login). Ambil dari HP atau Chrome DevTools mode HP. Rasio maks. 2:1. |
| Kategori | **Cuaca** (atau Alat) |
| Kontak | Email resmi instansi (wajib), situs `https://deliserdang.ewsconnect.com` |

## 6. Isi bagian "Konten aplikasi" (Kebijakan → Konten aplikasi)

Semua bagian harus berstatus selesai sebelum rilis bisa ditinjau.

1. **Kebijakan privasi**: `https://deliserdang.ewsconnect.com/?page=privacy`
2. **Akses aplikasi**: pilih *Semua atau sebagian fungsi dibatasi*. Tambahkan petunjuk: "Buka aplikasi → Masuk → login dengan akun berikut", isi email dan password akun demo. Akun ini **jangan dihapus atau diganti password-nya** selama review dan setelahnya.
3. **Iklan**: Tidak ada iklan.
4. **Rating konten**: isi kuesioner IARC (kategori *Utilitas/Produktivitas/Lainnya*). Jawab "Tidak" untuk kekerasan, konten seksual, perjudian, dll. Biasanya hasilnya **Semua umur / 3+**.
5. **Target audiens**: pilih **18 tahun ke atas** (aplikasi untuk petugas dan perangkat desa, bukan anak-anak).
6. **Aplikasi berita**: Bukan.
7. **Keamanan data (Data safety)**: sesuaikan dengan isi aplikasi:
   - *Mengumpulkan data?* **Ya**. *Dibagikan ke pihak ketiga?* **Tidak**.
   - *Dienkripsi saat transit?* **Ya** (HTTPS).
   - *Pengguna bisa minta data dihapus?* **Ya**. URL hapus akun: `https://deliserdang.ewsconnect.com/?page=delete-account` (juga bisa dari dalam aplikasi: tab Akun → Hapus akun).
   - Jenis data:
     - **Info pribadi**: Nama, Alamat email, Nomor telepon, info pekerjaan/jabatan → tujuan *Fungsi aplikasi, Pengelolaan akun*.
     - **Lokasi**: Lokasi persis (opsional, hanya jika pengguna mencentang GPS saat login) → *Keamanan, pencegahan penipuan*.
     - **Info & performa aplikasi / ID perangkat**: alamat IP dan info perangkat untuk catatan sesi login → *Keamanan*.
8. **Aplikasi pemerintah**: kalau Play Console menanyakan apakah aplikasi ini mewakili instansi pemerintah, jawab sesuai kondisi. Siapkan **surat dari instansi (BPBD/Pemkab Deli Serdang)** yang menyatakan akun developer ini berwenang menerbitkan aplikasi atas nama instansi. Tanpa bukti ini, aplikasi bisa ditolak karena dianggap meniru instansi pemerintah.
9. **Izin**: aplikasi hanya meminta izin *Notifikasi*. Kamera dipakai oleh Chrome untuk scan QR, bukan oleh aplikasi, jadi tidak ada deklarasi izin sensitif.

## 7. Atur negara dan harga

**Uji dan rilis → Produksi → Negara/wilayah** → tambahkan **Indonesia** (atau semua negara). Aplikasi gratis.

## 8. Rilis ke produksi

- **Akun organisasi**: Produksi → **Buat rilis baru** → pilih AAB yang sama dari *Library app bundle* (atau upload versi baru) → **Kirim untuk ditinjau**. Review biasanya 1–7 hari, aplikasi baru bisa lebih lama.
- **Akun pribadi baru**:
  1. **Uji tertutup**: buat track, undang **minimal 12 penguji** (email Google). Mereka harus menerima undangan dan **memasang aplikasinya selama 14 hari berturut-turut**.
  2. Setelah 14 hari, menu **Dasbor → Ajukan akses produksi**, lalu isi kuesioner tentang hasil pengujian.
  3. Setelah disetujui, buat rilis produksi seperti di atas.

Setelah lolos review, aplikasi bisa dicari di Play Store dengan nama **EWS Monitor**.

## 9. Update di kemudian hari

- **Perubahan web (tampilan, fitur, data)**: cukup deploy ke server. **Tidak perlu** upload ke Play Store.
- **Perubahan Android** (ikon, nama, warna splash, domain, `targetSdk`, pustaka):
  1. Naikkan `versionCode` dan `versionName` di `android/app/build.gradle`.
  2. `./gradlew bundleRelease` dengan kunci upload yang sama.
  3. Play Console → Produksi → **Buat rilis baru** → upload AAB → kirim untuk ditinjau.
  4. HP pengguna mendapat update otomatis dari Play Store.

## 10. Catatan untuk pengguna APK manual

APK yang dibagikan manual (`ews-monitor-1.0.1.apk`) ditandatangani dengan kunci kita, sedangkan versi Play Store ditandatangani kunci Google. Karena kuncinya beda, **pengguna yang sudah memasang APK manual harus uninstall dulu**, lalu instal dari Play Store. Setelah itu update berjalan otomatis lewat Play Store. Data dan akun di server tidak hilang; cukup login ulang.

## Ringkasan perintah

```bash
# build AAB untuk Play Store
cd android && JAVA_HOME="/Applications/Android Studio.app/Contents/jbr/Contents/Home" ./gradlew bundleRelease
# → android/app/build/outputs/bundle/release/app-release.aab

# build APK untuk dibagikan manual
cd android && JAVA_HOME="/Applications/Android Studio.app/Contents/jbr/Contents/Home" ./gradlew assembleRelease
# → android/app/build/outputs/apk/release/app-release.apk
```
