# AGENTS.md

Aturan untuk agent dan kontributor yang mengubah plugin Shortsmith.

## Kode

Setiap perubahan wajib reusable, maintainable, readable, dan tidak lebih kompleks dari fungsinya.

- **Pakai ulang dulu.** Cek `includes/` sebelum menulis helper baru. Contoh yang sudah ada: `Admin::badge()`, `Settings::get()`, `Http`, `Logger`, `Languages`, `Db::table()`.
- **Satu tanggung jawab per class/fungsi.** Logika yang dipakai dua tempat atau lebih pindah ke satu fungsi bersama, bukan disalin.
- **Perbaiki di akar.** Kalau fungsi bersama salah, perbaiki fungsinya sekali, jangan tambah guard di tiap pemanggil.
- **Sederhana.** Tanpa abstraksi, interface, atau dependensi baru yang belum dibutuhkan. Fungsi pendek, early return, nama jelas.
- **Readable.** Nama variabel dan fungsi deskriptif. Komentar menjelaskan *kenapa*, bukan *apa*. Ikuti gaya file sekitar (WordPress Coding Standards, namespace `Shortsmith`, file `class-*.php`).
- **Batas kepercayaan tetap dijaga.** Input `$_POST`/`$_GET` disanitasi, AJAX lewat `Ajax::guard()` (capability + nonce), output di-escape (`esc_html`, `esc_attr`, `esc_url`), SQL lewat `$wpdb->prepare`.
- **Perubahan skema DB** lewat file baru di `migrations/`, bukan edit tabel langsung.
- **Setelah ubah kode:** jalankan `php tests/run.php` dan `graphify update .`.

## Desain (admin UI)

Tampilan harus konsisten di semua halaman admin.

- **Token, bukan nilai mentah.** Warna, radius, dan shadow pakai variabel `--ss-*` di `.ss-wrap` (`assets/admin.css`). Tambah token baru di sana kalau perlu, jangan hardcode hex di komponen.
- **Palet:** plum `--ss-plum` (tinta dan permukaan gelap), violet `--ss-accent` (aksi utama), dan spektrum `--ss-spectrum` (coral, saffron, teal, violet). Spektrum hanya untuk garis header dan progress bar, jangan dipakai sebagai dekorasi lain.
- **Permukaan plum** khusus untuk tempat aksi dijalankan atau disimpan (`.ss-job`, `.ss-savebar`). Di sana tombol utama berwarna saffron. Komponen baru di permukaan gelap cukup menimpa token `--ss-*`, bukan menulis ulang style.
- **Kartu datar** tanpa bayangan. Hierarki lewat permukaan dan ukuran judul, bukan shadow atau gradient.
- **Komponen yang ada dipakai ulang:** `.ss-card`, `.ss-card__head`, `.ss-hero`, `.ss-actions`, `.ss-help`, `.ss-muted`, `.ss-progress`, badge via `Admin::badge()` / `status_badge()` / `level_badge()`.
- **Tone badge terbatas:** `neutral`, `info`, `success`, `warn`, `danger`. Status selalu ada teks, tidak hanya warna.
- **Prefix class `ss-`** dengan pola BEM (`.ss-block__elem--mod`). Semua style di-scope ke `.ss-wrap` agar tidak bocor ke admin WP.
- **Aksesibilitas:** kontras teks minimal WCAG AA (4.5:1), fokus terlihat lewat `:focus-visible` (jangan `outline: none` tanpa pengganti), semua kontrol bisa dipakai keyboard, target sentuh minimal 44px di mobile, tanpa overflow horizontal.
- **Data punya tiga status:** kosong, memuat, dan error, semua terlihat.
- **Bahasa UI:** label Indonesia, istilah teknis boleh Inggris dalam kurung. Tanpa tombol mati atau tautan ke mana-mana.
