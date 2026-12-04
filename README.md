# Shortsmith

Dibuat oleh **rdp77** ([ravidwiputra.web.id](https://ravidwiputra.web.id)).

Plugin WordPress pribadi yang menempa **YouTube Shorts milik sendiri** menjadi dua artikel (Indonesia dan Inggris) lengkap dengan FAQ dan schema, lalu menerbitkannya otomatis tiap minggu.

- PHP 8.1+, WordPress 6.0+
- Tanpa OAuth: hanya API key statis (YouTube Data API, Gemini, atau endpoint kompatibel OpenAI)

## Instalasi

1. Salin folder `shortsmith` ke `wp-content/plugins/` lalu aktifkan. Migrasi database berjalan otomatis saat aktivasi.
2. Buka **Shortsmith > Pengaturan** dan isi Channel ID, YouTube API key, serta API key provider AI.
3. Klik **Tes YouTube** dan **Tes koneksi AI** di tab masing-masing. Tes memakai nilai yang sedang ada di form, jadi bisa dicoba sebelum disimpan. Di tab AI ada juga **Tes dengan video** (Gemini) yang membuat artikel dari satu video tanpa menyimpan apa pun.
4. Isi SMTP dan email penerima di tab Notifikasi, lalu klik **Kirim email tes**.
5. Buka **Shortsmith > Video**, klik **Dry-run sekarang**, dan nilai hasilnya pada 5-10 Shorts sebelum mengaktifkan penerbitan otomatis (atau set Mode penerbitan ke "draft" dulu).
6. Untuk memproses hari ini juga tanpa menunggu jadwal mingguan, klik **Proses sekarang** di kartu Job (progres dan log tampil langsung). Jika WP-Cron tidak mengambil job, pakai **Jalankan langsung di halaman ini**.

Riwayat perubahan bisa dilihat di **Shortsmith > Changelog** atau di `CHANGELOG.md`.

## Cron (disarankan, aaPanel)

Matikan WP-Cron bawaan dan panggil dari cron server tiap 5 menit:

```php
// wp-config.php
define( 'DISABLE_WP_CRON', true );
```

```
*/5 * * * * curl -s https://domain-kamu.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

Isi **URL heartbeat** dengan monitor eksternal (mis. UptimeRobot heartbeat) agar cron yang mati terdeteksi dari luar.

## Transkrip (Supadata) dan mode tanpa AI

- Isi **Supadata API key** di tab Transkrip. Transkrip diambil lewat `GET /v1/transcript`, **disimpan di database** sekali per video, lalu dipakai AI atau diterbitkan langsung.
- Mode `auto` memakai caption YouTube dan jatuh ke transkrip AI Supadata bila tidak ada; `native` hanya caption (1 kredit); `generate` selalu AI (2 kredit per menit).
- **Aktifkan AI** (tab AI): jika dimatikan, transkrip langsung menjadi satu artikel dalam bahasa video, tanpa FAQ dan tanpa terjemahan.
- Di halaman **Video**, tiap video bisa diproses langsung: "Buat artikel (AI)", "Buat artikel tanpa AI", atau "Dry-run".
- **Standar panjang minimum** (default 200 kata): AI diminta mencapainya, dengan satu penulisan ulang otomatis jika kurang. Hasil yang tetap kurang disimpan sebagai draft.

## Banyak bahasa dan melengkapi bahasa yang belum ada

- **Pengaturan > Jadwal dan penerbitan > Bahasa artikel**: kode ISO dipisah koma (default `id,en`, maksimal 6). Run normal membuat semua bahasa target.
- Video yang baru punya sebagian bahasa (mis. hanya Indonesia) ditandai badge putus-putus di kolom Artikel. Klik **Buat bahasa yang belum ada (EN)** di baris video, atau **Lengkapi bahasa yang belum ada** di kartu Job untuk semua video.
- Bahasa tambahan dibuat dari artikel yang sudah terbit (adaptasi, bukan terjemahan kata per kata), mengikuti status artikel sumber, dan dihubungkan sebagai terjemahan Polylang. Jika gagal quality gate, hasilnya draft. Status video yang sudah terbit tidak berubah.
- Tiap bahasa harus ada di Polylang jika dipakai. Bahasa yang tidak ditemukan menghentikan proses sebelum post apa pun dibuat.

## Polylang

- Kode bahasa di pengaturan (default `id` dan `en`) dicocokkan dengan bahasa Polylang lewat slug atau locale. Jika bahasanya belum dibuat di Polylang, video berstatus `failed` dan email dikirim **sebelum** post apa pun dibuat.
- Bahasa tiap post diverifikasi setelah diatur, lalu kategori, tag, dan thumbnail dibuat per bahasa, dan kedua artikel dihubungkan sebagai terjemahan.
- **Pengaturan > Jadwal dan penerbitan > Uji Polylang**: "Periksa Polylang" menampilkan bahasa yang terdeteksi dan kondisi artikel terakhir. "Perbaiki bahasa artikel yang sudah terbit" mengatur ulang bahasa dan hubungan terjemahan artikel lama. Per video, tombolnya ada di daftar Video.
- Mode tanpa AI hanya menghasilkan satu artikel (bahasa transkrip), jadi tidak ada versi bahasa lain.

## Struktur artikel

Mode AI menghasilkan: paragraf pembuka tanpa heading, 3-5 bagian `<h2>` deskriptif, kesimpulan, FAQ 3-5 item, dan panjang minimum sesuai pengaturan. Quality gate memeriksa panjang, heading, FAQ, dan bahasa. Jika ada yang gagal, AI diminta menulis ulang sekali sebelum artikel diputuskan terbit atau menjadi draft.

## Alur

1. Scheduler (mingguan, zona waktu situs) mengambil RSS channel.
2. Video baru dicek durasinya, hanya Shorts (≤ 180 detik) yang lanjut.
3. Transkrip diambil lewat Supadata dan disimpan (wajib ada sebelum langkah berikutnya).
4. AI membuat JSON artikel ID + EN + FAQ (atau, jika AI nonaktif, transkrip langsung dijadikan artikel).
5. Quality gate. Lolos: terbit (atau terjadwal sesuai batas per hari). Gagal: draft + email.
6. Video yang sudah terbit dicek: dihapus/private/judul berubah ditandai di log + email.
7. Setiap error langsung dikirim lewat email. Cron pembersihan berjalan harian.

## Provider AI

| Provider | Input | Catatan |
|---|---|---|
| Gemini | URL video + transkrip | Fitur video YouTube berstatus preview, hanya video publik |
| OpenAI-compatible | Teks (transkrip) | Transkrip otomatis dari Supadata; tempel manual sebagai cadangan |

## Migrasi database

File di `migrations/` dijalankan berurutan menurut nama dan dicatat di option `shortsmith_migrations`. Untuk menambah migrasi, buat file baru, mis. `2026_12_15_000004_nama.php`:

```php
<?php
return [
	'up'   => static function (): void { /* ubah skema */ },
	'down' => static function (): void { /* batalkan */ },
];
```

Naikkan `SHORTSMITH_VERSION` dan catat di `CHANGELOG.md`. Migrasi tertunda dijalankan otomatis. WP-CLI:

```
wp shortsmith migrate              # jalankan yang tertunda
wp shortsmith migrate --rollback   # batalkan yang terakhir
```

## WP-CLI

```
wp shortsmith run [--dry-run] [--video=<id>]
wp shortsmith status
wp shortsmith cleanup
```

## Struktur

```
shortsmith.php            bootstrap
includes/                 kelas (autoload: Shortsmith\Quality_Gate => class-quality-gate.php)
migrations/               migrasi database berurutan
assets/                   facade embed + CSS admin
tests/run.php             test logika murni (php tests/run.php)
uninstall.php             pembersihan opsional
CHANGELOG.md
```

## Keamanan

- API key dan password SMTP disimpan terenkripsi dengan kunci turunan salt WordPress. Jika salt di `wp-config.php` berubah, isi ulang key.
- Semua aksi admin memakai nonce dan capability `manage_options`.
- Output AI disanitasi (`wp_kses_post`), JSON-LD di-escape, dan isi video diperlakukan sebagai data di prompt.

## Catatan penting

- Plugin ini belum diuji pada instalasi WordPress sungguhan. Lihat "Known limitations" di `CHANGELOG.md`.
- Auto-publish berarti kesalahan AI langsung terindeks. Pertimbangkan **Jeda terbit** 24 jam dan batas per hari.
