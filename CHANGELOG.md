# Changelog

Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [0.15.1] - 2026-12-22

### Fixed
- Pesan "Bahasa gagal dibuat" pada hasil dry-run menyuruh memakai tombol yang tidak ada. Kini mengarahkan ke **Dry-run** atau **Buat artikel (AI)**.

### Added
- Jawaban AI yang tidak bisa dibaca kini dicatat utuh di halaman Log (event `output_invalid`), beserta alasan JSON-nya rusak.

## [0.15.0] - 2026-12-22

### Added
- Setiap rilis di GitHub otomatis mendapat `shortsmith.zip` yang siap dipasang.

### Fixed
- **Memasang versi baru kini mengganti versi lama**, apa pun nama folder di dalam zip (termasuk zip "Source code" dari GitHub). Sebelumnya terpasang sebagai plugin kedua.
- Bila ada beberapa Shortsmith aktif, hanya versi terbaru yang dibiarkan aktif. Sebelumnya yang berjalan adalah versi terlama.
- Menghapus salinan lama tidak lagi bisa menghapus pengaturan dan daftar video yang masih dipakai.

## [0.14.5] - 2026-12-22

### Changed
- Hasil dry-run tertutup dari awal, termasuk panel tiap bahasa, supaya daftar video tidak panjang.

## [0.14.4] - 2026-12-22

### Changed
- **Hasil dry-run per bahasa** tampil sebagai panel terpisah yang bisa dibuka-tutup: jumlah kata, hasil quality gate, data SEO, isi artikel, dan FAQ.

## [0.14.3] - 2026-12-22

### Fixed
- Daftar video tidak diperbarui selama job berjalan bila halaman WordPress butuh lebih dari 3 detik untuk dimuat. Daftar kini juga selalu diperbarui saat job selesai.
- Ringkasan job membedakan artikel yang diperbarui penuh (`refreshed`) dan sebagian (`refreshed_partly`, ada bahasa yang gagal).

## [0.14.2] - 2026-12-22

### Fixed
- Artikel ganda bila proses mati tepat setelah artikel dibuat. Artikel yang sudah ada kini dipakai, tidak ditulis ulang.
- Video tidak bisa dibuatkan artikel lagi setelah artikelnya dihapus permanen di WordPress.
- **Perbarui artikel lama** dan **Lengkapi bahasa** berhenti di video yang sama bila video itu selalu gagal. Kini yang terakhir dicoba pindah ke belakang.
- Membatalkan job dari antrean membuat video berstatus Menunggu, lalu diterbitkan oleh run berikutnya.
- Jawaban AI dengan JSON rusak langsung dianggap gagal. Kini diminta ulang sekali.
- Gangguan sementara Supadata (429 atau 5xx) membuat video menunggu tindakan manual. Kini dicoba ulang otomatis.
- Artikel dari cron tidak punya penulis. Kini memakai administrator pertama.
- Batas terbit harian di atas 5 menjadwalkan sebagian artikel lewat tengah malam.
- Status job tetap menampilkan langkah terakhir setelah prosesnya mati.
- Server SMTP yang tidak merespons menahan job sampai 5 menit per email (sekarang 20 detik).
- Tanggal terjadwal yang diubah di WordPress tidak ikut berubah di daftar video.

## [0.14.1] - 2026-12-22

### Fixed
- **Status video mengikuti artikelnya di WordPress.** Artikel yang diterbitkan, dijadwalkan, dijadikan draft, atau dibuang lewat WordPress kini langsung memindahkan video ke tab yang benar. Artikel terjadwal juga pindah ke **Terbit** saat tayang. Video lama yang statusnya salah dikoreksi sekali saat pembaruan.

## [0.14.0] - 2026-12-22

### Added
- **Antrean job.** Klik saat job lain berjalan tidak lagi ditolak: job masuk antrean dan berjalan otomatis satu per satu. Daftarnya tampil di kartu Job, dengan tombol **Batalkan**. Job yang sama tidak masuk dua kali.
- Log setiap satu bahasa selesai ditulis, dan status saat AI merevisi draf.

### Changed
- Masuk antrean: Proses sekarang, Dry-run, Buat artikel, Lengkapi bahasa, Perbarui artikel, dan jadwal mingguan. **Ambil data YouTube** langsung jalan, atau antre bila ada job lain.
- Langsung tanpa antrean: Tandai Shorts atau bukan Shorts, Tarik ke draft, Simpan dan ambil transkrip, Perbaiki bahasa. Hanya video yang artikelnya sedang ditulis yang belum bisa ditandai.
- Menandai video bukan Shorts juga membatalkan job video itu di antrean.
- Job yang mati di tengah jalan menahan job lain paling lama 10 menit (sebelumnya 40 menit), lalu antrean lanjut sendiri.

### Fixed
- Jadwal mingguan terlewat satu minggu bila saat itu ada job lain berjalan.
- Alasan penolakan tidak terlihat karena langsung tertimpa status job.

## [0.13.0] - 2026-12-22

### Added
- Kolom Artikel punya tautan **Edit** dan **Lihat** per bahasa. Artikel draft atau terjadwal memakai **Pratinjau**. Semua terbuka di tab baru.

### Changed
- **Tandai bukan Shorts** kini ada di semua video, termasuk yang sudah punya artikel. Setelah konfirmasi, artikelnya ditarik ke draft (tidak dihapus) dan video pindah ke tab **Dilewati**. **Tandai sebagai Shorts** mengembalikan video ke tab Draft tanpa membuat artikel ganda.

## [0.12.0] - 2026-12-22

### Changed
- **Judul artikel tidak lagi menyalin judul video (prompt 3.1).** AI menulis judul baru dari isi artikel dan focus keyword. Quality gate membandingkannya dengan judul video (huruf besar, tanda baca, emoji, dan hashtag diabaikan). Jika terlalu mirip, AI merevisi sekali; jika masih mirip, artikel disimpan sebagai draft.
- Artikel AI lama bisa diberi judul baru lewat **Perbarui artikel lama**. Slug dan URL tetap. Mode tanpa AI tetap memakai judul video.
- **Judul artikel tanpa hashtag dan emoji**, di mode AI maupun tanpa AI. Hashtag di akhir judul dihapus; di tengah kalimat hanya tanda # yang dihapus. `C#` dan nomor seri seperti `#3` tetap.

## [0.11.0] - 2026-12-22

### Changed
- **Halaman Video live tanpa reload.** Daftar, jumlah per tab, dan pemakaian token diperbarui sendiri: tiap 3 detik saat job berjalan, tiap 15 detik saat idle (termasuk run dari cron). Hanya baris yang berubah yang diganti, jadi transkrip yang sedang diketik tidak hilang.
- Filter, nomor halaman, dan aksi per video (tarik ke draft, tandai Shorts, simpan dan ambil transkrip) berjalan tanpa memuat ulang halaman.

## [0.10.0] - 2026-12-22

### Added
- Tombol **Tandai bukan Shorts** di daftar video: memindahkan video ke tab **Dilewati**. Di tab itu ada **Tandai sebagai Shorts** untuk mengembalikannya ke antrean. Pilihan manual tidak ditimpa pemeriksaan otomatis.

### Changed
- Setelah aksi di daftar video, halaman kembali ke tab dan nomor halaman yang sama.

## [0.9.0] - 2026-12-22

### Added
- Tombol **Ambil data YouTube** di kartu Job: memperbarui daftar video dari semua channel dan memeriksa ulang mana yang Shorts, langsung tanpa menunggu cron. Tidak membuat artikel dan tidak memakai kredit Supadata atau token AI.
- Penjelasan fungsi tiap tombol utama di kartu Job.

### Fixed
- Warna hover tombol kuning (Proses sekarang, Simpan pengaturan) hilang karena token warnanya menunjuk ke dirinya sendiri. Hover tombol lain di permukaan gelap kini lebih jelas.

## [0.8.1] - 2026-12-22

### Fixed
- **Deteksi Shorts memakai jawaban YouTube, bukan durasi saja.** Plugin memeriksa `youtube.com/shorts/ID`: Shorts terbuka langsung, video biasa dialihkan ke `/watch`. Video horizontal di bawah 3 menit tidak lagi dianggap Shorts. Tanpa kuota API tambahan. Jika YouTube tidak memberi jawaban jelas, plugin memakai durasi dan orientasi video, lalu memeriksa ulang di run berikutnya.
- Video lama yang belum punya artikel diperiksa ulang (maks 50 per run) dan dipindah ke status yang benar (migrasi `2026_12_22_000008_add_is_short`).

## [0.8.0] - 2026-12-22

### Added
- **Banyak channel.** Kolom Channel YouTube menerima satu channel per baris: ID berawalan UC, @handle, atau URL channel. Channel ID lama tetap berlaku. Channel yang gagal dilaporkan lewat log dan email tanpa menghentikan channel lain.
- **Tes YouTube** menampilkan hasil per channel.

### Changed
- Video yang dilewati (bukan Shorts) tidak lagi muncul di tab **Semua**, hanya di tab **Dilewati**.

## [0.7.0] - 2026-12-21

### Added
- **Prompt 3.0 (SEO).** Tiap artikel punya focus keyword (di judul, kalimat pertama, minimal satu `<h2>`, meta description, dan penutup), judul 50-65 karakter, slug 3-6 kata, meta description 120-155 karakter. Hierarki wajib: paragraf pembuka tanpa heading, 4-6 bagian `<h2>` (120-250 kata), `<h3>` hanya di dalam `<h2>`, `<h2>` penutup berisi langkah lanjut.
- **Pengembangan isi.** Transkrip Shorts yang pendek boleh dikembangkan dengan pengetahuan umum yang akurat dan masih satu topik (definisi, latar belakang, langkah rinci, kesalahan umum, contoh), supaya panjang minimum tercapai tanpa pengisi. Mengarang angka, harga, versi, kutipan, atau klaim tentang isi video tetap dilarang.
- Deskripsi dan tag video dari YouTube Data API disimpan (migrasi `2026_12_21_000007_add_video_description_and_tags`) dan dikirim ke AI sebagai konteks. Video lama mengambilnya sekali saat diproses.
- **Meta SEO** ditulis ke Yoast (`_yoast_wpseo_metadesc`, `_yoast_wpseo_focuskw`) dan Rank Math (`rank_math_description`, `rank_math_focus_keyword`).
- **Schema VideoObject** (tanggal upload, durasi, thumbnail, embed) di samping FAQPage, juga lewat Yoast dan Rank Math. `hreflang="x-default"` saat tanpa Polylang.
- **Tautan internal "Baca juga"**: maksimal 3 artikel Shortsmith terbit dalam bahasa yang sama, utamakan tag yang sama.
- **Perbarui artikel lama ke prompt terbaru** (kartu Job dan per video): menulis ulang judul, isi, ringkasan, FAQ, dan meta SEO di tempat. Slug, status, tanggal, kategori, tag, dan tautan terjemahan tidak berubah. Versi baru hanya dipakai bila lolos quality gate.
- **Batas token AI per bulan** (tab AI, 0 = tanpa batas). Pemakaian token bulan ini tampil di kartu Job.
- Glosarium per bahasa: baris berawalan `[en]`, `[id]`, dst hanya berlaku untuk bahasa itu.
- Teks tetap di artikel (judul FAQ, "Baca juga", catatan AI, label tombol putar video) untuk 18 bahasa.

### Changed
- **Satu panggilan AI per bahasa.** Bahasa pertama (bahasa transkrip bila termasuk target) ditulis dari transkrip, bahasa lain diadaptasi darinya. Output tidak lagi terpotong di banyak bahasa, dan perbaikan satu bahasa tidak menulis ulang semuanya. Bahasa tambahan yang gagal tidak menggagalkan video: video terbit dengan bahasa yang berhasil, sisanya bisa dilengkapi.
- Penulisan ulang otomatis kini memperbaiki draf sebelumnya (dikirim ke AI), bukan menulis dari nol.
- **Quality gate**: cek focus keyword di judul dan pembuka, isi wajib diawali paragraf, `<h4>`-`<h6>` ditolak. Jumlah kata untuk bahasa tanpa spasi (zh, ja, th) dihitung dari karakter. Bahasa isi dicek lewat aksara untuk ar, zh, ja, ko, th, ru, hi, dan dicek bukan bahasa Inggris untuk bahasa Latin lain.
- Video baru dicari lewat playlist upload (50 terbaru, YouTube Data API). RSS (maks 15) hanya cadangan. Tombol **Tes YouTube** ikut memakai playlist upload.
- Respons AI memakai `response_format: json_schema` (strict), turun ke `json_object` lalu teks biasa bila server tidak mendukung.
- Antrean panjang dipecah: setelah 120 detik dalam satu request, sisa video dilanjutkan di request latar belakang berikutnya (WP-CLI tetap sekali jalan).
- Deteksi judul mirip mengabaikan seri: judul dengan angka berbeda ("bagian 3" dan "bagian 4") bukan duplikat.
- Meta description dipotong di batas kata, bukan di tengah kata.
- `Faq_Schema` menjadi `Schema` (FAQPage dan VideoObject).

### Fixed
- Output AI yang terpotong karena batas token model kini dilaporkan dengan jelas (sebelumnya "bukan JSON valid").
- Error HTTP 429 (rate limit atau kuota) tidak lagi menghabiskan jatah 3 percobaan video.
- Artikel bahasa selain ID/EN tidak lagi memakai teks Inggris untuk judul FAQ dan catatan AI, dan tombol putar video tidak lagi selalu berlabel Indonesia.

## [0.6.1] - 2026-12-21

### Fixed
- **Video tertahan di status `processing`.** Jika PHP mati di tengah proses (timeout, fatal error), video kini dikembalikan ke `failed` di run berikutnya dan dicoba ulang. Kejadiannya dicatat dan dikirim ke email (`stuck_recovered`). Tombol proses ulang di halaman Video juga menerima status ini.
- **Kunci run atomik.** Kunci memakai `INSERT IGNORE` di tabel options (sebelumnya transient yang bisa lolos ganda dan kedaluwarsa setelah 30 menit di tengah run panjang). Kunci diperbarui tiap video dan dianggap basi setelah 40 menit tanpa detak. Status "sedang berjalan" di admin membaca kunci yang sama.
- Gagal simpan ke database (update status video, insert video baru, tulis log) tidak lagi diam: dilempar sebagai error atau dicatat dengan pesan MySQL. Log yang gagal ditulis ke tabel jatuh ke `error_log` PHP.

### Changed
- **Log lebih detail.** Error mencatat langkah yang gagal (`transcript`, `generate_ai`, `quality_gate`, `publish`, dst), kelas exception, kode HTTP, lokasi file:baris, dan potongan stack trace. Error HTTP menyebut host layanan (mis. `HTTP 429 dari api.openai.com`), dan tiap percobaan ulang HTTP dicatat (`http_retry`).
- Query lebih hemat: cek video baru di feed memakai satu query `IN (...)`, jadwal terbit memakai satu query `GROUP BY` (sebelumnya sampai 60 query), deteksi judul mirip tanpa N+1, lengkapi bahasa tidak lagi memuat transkrip dan payload 300 video sekaligus, skema pengaturan di-cache per request, dan migrator tidak memindai folder `migrations/` di setiap request.
- Migrasi `2026_12_21_000006_add_publish_at_and_log_date_indexes`: indeks `publish_at` (videos) dan `created_at` (logs).

## [0.6.0] - 2026-12-04

### Added
- **Ambil daftar model** di samping kolom model: memuat ID model dari `GET {base}/models` provider (memakai nilai form, tanpa menyimpan). Nama model tetap bisa diketik manual.
- **Prompt 2.0 (humanizer).** AI hanya merapikan transkrip menjadi artikel yang terdengar ditulis manusia: suara orang pertama, kalimat aktif, detail spesifik dari transkrip, dan larangan pola tulisan AI (formula "bukan X, tapi Y", penutup dramatis, kata AI berlebihan, bahasa promosi, em dash, sisa chatbot). Aturan diadaptasi dari [blader/humanizer](https://github.com/blader/humanizer) dan [article-writing-skills](https://github.com/IrtezaAsadRizvi/article-writing-skills) (keduanya MIT).
- **Panjang minimum SEO**: standar panjang tidak pernah di bawah 300 kata (default 600), termasuk untuk nilai lama yang tersimpan. Prompt meminta kata kunci utama di judul, meta description, pembuka, dan heading.

### Changed
- **Provider AI hanya OpenAI-compatible.** Pilihan "Gemini" kini memakai endpoint OpenAI-compatible Gemini (`https://generativelanguage.googleapis.com/v1beta/openai`), memakai Gemini API key dan model yang sudah tersimpan. Pilihan lain memakai base URL sendiri.
- **Transkrip Supadata selalu wajib.** AI tidak pernah membaca video. Tanpa transkrip, video berstatus `needs_transcript`. **Tes dengan video** kini mengambil transkrip Supadata dulu dan tersedia untuk semua provider.
- Tampilan admin memakai lebar penuh layar.
- Kolom "AI dan biaya" di daftar video menjadi "AI dan token".
- Versi plugin 0.5.0 menjadi 0.6.0, versi prompt 1.3 menjadi 2.0.

### Removed
- Pengaturan **Lampirkan video ke Gemini**, **Harga input**, dan **Harga output** (beserta estimasi biaya di log).
- Provider Gemini native (`Provider_Gemini`).

## [0.5.0] - 2026-12-02

### Added
- **Lengkapi bahasa yang belum ada.** Video yang baru punya artikel Indonesia (atau bahasa lain) kini bisa dilengkapi: tombol **Buat bahasa yang belum ada (EN, ...)** di tiap baris video, dan **Lengkapi bahasa yang belum ada** di kartu Job untuk semua video sekaligus (dibatasi "maks video per run"). Artikel yang sudah terbit dipakai sebagai sumber (adaptasi alami, bukan terjemahan kata per kata) dengan transkrip sebagai rujukan, sehingga fakta, struktur heading, dan FAQ tetap sama.
- Artikel bahasa tambahan mengikuti status artikel sumber (terbit, terjadwal pada waktu yang sama, atau draft). Jika gagal quality gate, artikel tambahan dibuat sebagai draft. Artikel dihubungkan sebagai terjemahan Polylang dan masuk hreflang. Status video dan artikel yang sudah ada tidak diubah, dan kegagalan hanya dicatat serta dikirim ke email.
- **Banyak bahasa.** Pengaturan baru **Bahasa artikel** (kode ISO dipisah koma, maksimal 6, default `id,en`). Run normal membuat semua bahasa target sekaligus. Prompt 1.3 membangun skema keluaran sesuai daftar bahasa.
- **Badge seragam di semua daftar**: status video berlabel Bahasa Indonesia dengan warna konsisten (Terbit, Terjadwal, Draft, Gagal, dan seterusnya), badge mode AI, badge transkrip, badge level log (Info, Peringatan, Error), dan **badge bahasa per artikel** (hijau terbit, biru terjadwal, kuning draft, garis putus-putus belum dibuat) yang bisa diklik untuk mengedit.
- Migrasi `2026_12_02_000005_add_posts_json`: kolom `posts_json` (bahasa => ID post) beserta pengisian dari data lama. Kolom `post_id_id` dan `post_id_en` tetap disinkronkan.
- Tes otomatis untuk daftar bahasa, parser banyak bahasa, dan prompt dinamis (total 97 asersi).

### Changed
- Versi plugin 0.4.0 menjadi 0.5.0, versi prompt 1.2 menjadi 1.3.
- Kolom Artikel di daftar video menampilkan semua bahasa target, termasuk yang belum ada. "Tarik ke draft" dan "Perbaiki bahasa (Polylang)" berlaku untuk semua bahasa video tersebut. Periksa Polylang memeriksa semua bahasa target.
- Hreflang manual memakai meta `_shortsmith_alts` (mendukung lebih dari dua bahasa). Data lama tetap terbaca.
- Pengaturan "Kode bahasa artikel Indonesia/Inggris" diganti nama menjadi "Slug Polylang untuk ..." dan hanya perlu diubah jika slug di Polylang berbeda; bila tidak cocok, bahasa dicocokkan otomatis lewat locale.
- Quality gate tidak memeriksa kecocokan bahasa untuk bahasa selain Indonesia dan Inggris (belum ada daftar kata umum untuk bahasa lain).

## [0.4.0] - 2026-12-02

### Added
- **Alur transkrip dulu.** Pipeline kini berjalan eksplisit dalam tiga langkah dan progresnya tampil di kartu Job: `[1/3]` ambil transkrip (Supadata) dan simpan, `[2/3]` AI menulis artikel dari transkrip (atau artikel langsung dari transkrip bila tanpa AI), `[3/3]` quality gate dan terbit. Jika Supadata dikonfigurasi, transkrip **wajib** ada sebelum AI berjalan. Bila gagal diambil, video berstatus `needs_transcript` dan email dikirim, AI tidak berjalan tanpa transkrip.
- **Struktur heading dan panjang artikel.** Prompt 1.2 mewajibkan paragraf pembuka tanpa heading, 3-5 bagian `<h2>` deskriptif (tidak ganda, maks 70 karakter), `<h3>` hanya di dalam bagian, penutup berupa kesimpulan, dan panjang minimum dibagi merata ke tiap bagian. Transkrip dijadikan sumber utama.
- **Quality gate struktur** (mode AI): tidak boleh ada `<h1>`, minimal 3 `<h2>` (2 jika standar panjang di bawah 200 kata), tidak ada `<h3>` sebelum `<h2>`, heading unik, tidak kosong, dan maks 100 karakter.
- **Penulisan ulang otomatis kini mencakup semua masalah gate** (panjang, heading, FAQ, bahasa), dengan daftar masalah sebagai catatan perbaikan untuk AI.
- Opsi **Lampirkan video ke Gemini** (selain transkrip). Matikan untuk menghemat token.
- **Integrasi Polylang yang diperkuat**: kode bahasa di pengaturan dicocokkan dengan bahasa Polylang yang benar-benar ada (lewat slug atau locale, mis. `en` cocok dengan `en_US`), diperiksa sebelum post dibuat, dan bahasa tiap post diverifikasi setelah diatur. Kategori, tag, dan thumbnail dibuat per bahasa. Masalah apa pun dikirim ke email.
- Tombol **Periksa Polylang** dan **Perbaiki bahasa artikel yang sudah terbit** (semua video, atau per video dari daftar) untuk memperbaiki artikel yang sudah terlanjur dibuat.
- Tes otomatis untuk struktur heading dan pencocokan bahasa Polylang (total 75 asersi).

### Changed
- Versi plugin 0.3.0 menjadi 0.4.0. Tidak ada migrasi database baru.
- **Tabel Video dan Log didesain ulang**: kolom berukuran tetap, header lengket, thumbnail, status dan catatan dalam satu sel, aksi tersusun rapi, serta baris detail untuk transkrip dan hasil dry-run.
- Filter video kini diproses di server (tautan, 20 video per halaman) dengan pager. Log mendapat filter level dengan hitungan, pencarian (pesan, event, ID video), 50 baris per halaman, dan detail konteks yang bisa dibuka.

### Fixed
- **Artikel Inggris tidak muncul di Polylang.** Jika kode bahasa Inggris di pengaturan tidak sama dengan slug bahasa di Polylang, post dibuat tanpa bahasa dan tidak tampil di front-end. Sekarang kode dicocokkan otomatis, dicek sebelum membuat post, dan diverifikasi sesudahnya. Kategori dan tag juga tidak lagi dipasang lintas bahasa.

## [0.3.0] - 2026-12-01

### Added
- Integrasi **Supadata REST API** untuk mengubah video YouTube menjadi teks. Transkrip diambil otomatis saat video diproses, **disimpan di database** (sekali per video, hemat kredit), lalu dipakai AI atau diterbitkan langsung. Mendukung respons langsung (200) dan job asinkron (202, di-poll sampai selesai). Tab baru **Transkrip (Supadata)** dengan mode `auto`/`native`/`generate` dan bahasa pilihan, tombol **Tes Supadata**, dan tombol **Ambil transkrip** per video.
- Opsi **Aktifkan AI**. Jika dimatikan, artikel dibuat langsung dari transkrip tanpa AI: satu artikel dalam bahasa video, tanpa FAQ, tanpa terjemahan.
- **Daftar video bisa langsung diproses**: tiap video punya tombol "Buat artikel (AI)", "Buat artikel tanpa AI", dan "Dry-run", dengan progres tampil di kartu Job. Transkrip bisa dilihat dan diedit per video.
- **Standar panjang minimum**: prompt meminta minimal N kata (default 200), dan jika artikel hasil AI masih kurang, AI diminta menulis ulang sekali secara otomatis sebelum quality gate.
- Migrasi `2026_12_01_000004_add_transcript_and_ai_mode`: kolom `transcript_lang`, `transcript_source`, `transcript_at`, dan `ai_mode`.
- Filter status di daftar video (Menunggu, Terbit, Terjadwal, Draft, Bermasalah, Dilewati) dan thumbnail video.
- Tes otomatis untuk Supadata dan artikel tanpa AI (total 61 asersi).

### Changed
- Tampilan admin kini **fullwidth**. Daftar video didesain ulang: thumbnail, judul, status, chip transkrip/AI, artikel, biaya, dan aksi tersusun rapi per baris.
- Tombol **Lihat** pada key (YouTube, AI, Supadata, SMTP) kini benar-benar menampilkan nilai tersimpan. Nilai diambil dari server saat diminta (tidak pernah dicetak di HTML halaman), dan chip menampilkan versi samar, mis. `AIza…x9f2`.
- Mode OpenAI-compatible tidak lagi bergantung pada transkrip manual: transkrip otomatis dari Supadata, tempel manual tetap tersedia sebagai cadangan. Gemini kini menerima video dan transkrip sekaligus.
- Default standar panjang minimum 120 menjadi 200 kata. Versi prompt 1.0 menjadi 1.1.
- Tombol "Proses ulang" digantikan tombol proses langsung di daftar video. Menyimpan transkrip manual tidak lagi otomatis memproses video.
- Publisher mendukung satu artikel (mode tanpa AI) maupun dua artikel (ID + EN).
- Daftar plugin tidak lagi menampilkan "Dibuat oleh rdp77" (kredit tetap ada di header plugin dan footer admin).
- Bagian `[Unreleased]` dihapus dari changelog; perubahan dicatat langsung per rilis.

### Fixed
- Tombol Lihat/Sembunyi pada kolom key tidak menampilkan apa pun karena nilai tersimpan tidak pernah dimasukkan ke input.

## [0.2.0] - 2026-12-01

### Added
- Halaman **Pengaturan** baru: tab (YouTube, AI, Jadwal, Notifikasi, Retensi), kartu, toggle, tombol lihat/sembunyi untuk key, field yang menyesuaikan provider dan SMTP, serta bar simpan yang selalu terlihat.
- **Tes koneksi AI**: pesan singkat ke provider untuk memastikan key, model, dan endpoint bekerja (model, balasan, latensi, token).
- **Tes dengan video** (Gemini): membuat artikel ID + EN dari satu video sungguhan dan menampilkan hasil serta quality gate, tanpa menyimpan apa pun. Kosongkan ID video untuk memakai video terbaru.
- **Tes YouTube** (feed RSS, API key, durasi, penanda Shorts) dan **tes email** (SMTP). Semua tes memakai nilai yang sedang ada di form, jadi tidak perlu menyimpan dulu.
- **Job**: tombol "Proses sekarang" dan "Dry-run sekarang" (memproses hari ini juga tanpa menunggu jadwal mingguan) dengan status, bar progres, dan log langsung. Jika WP-Cron tidak mengambil job dalam 20 detik, muncul tombol "Jalankan langsung di halaman ini".
- Halaman **Changelog** di admin, tombol "Lihat changelog", dan tautan Changelog serta Pengaturan di daftar plugin.
- Kredit pembuat: **rdp77** ([ravidwiputra.web.id](https://ravidwiputra.web.id)) di header plugin, footer admin, daftar plugin, dan README.
- Tes otomatis untuk renderer changelog (total 46 asersi).

### Changed
- Versi plugin 0.1.0 menjadi 0.2.0. Tidak ada migrasi database baru.
- Antarmuka `Provider` mendapat method `ping()`.
- Tombol email tes dipindah dari admin-post ke AJAX dan memakai nilai form. Filter alamat pengirim kini selalu terpasang dan memeriksa pengaturan saat email dikirim.
- Tombol "Proses ulang" hanya tampil untuk video yang belum punya artikel (failed, needs_transcript, dryrun, duplicate, skipped).

## [0.1.0] - 2026-11-30

Rilis pertama, mengacu pada PRD v0.3.

### Added
- Pipeline mingguan: RSS channel YouTube, filter Shorts (≤ 180 detik, via `videos.list` dengan API key), generate artikel Indonesia dan Inggris dari satu sumber, quality gate, lalu terbit otomatis.
- Provider AI dengan antarmuka tunggal: **Gemini** (membaca URL video langsung) dan **OpenAI-compatible** (`/chat/completions`, input transkrip).
- Output terstruktur per bahasa: judul, slug, meta description, ringkasan, isi 200-400 kata, 3-5 FAQ, tag. Prompt berversi (`Prompt::VERSION`), isi video diperlakukan sebagai data (mitigasi prompt injection), output disanitasi dengan `wp_kses_post`.
- FAQ tampil sebagai blok di akhir artikel dan sebagai schema `FAQPage` (JSON-LD). Disisipkan lewat filter Yoast SEO dan Rank Math bila aktif, atau dicetak lewat `wp_head`.
- Deteksi duplikasi tiga lapis: video ID di tabel plugin, post meta `_shortsmith_video_id`, dan kemiripan judul/slug hasil generate.
- Quality gate: panjang minimal, jumlah FAQ, bahasa isi, meta description, penolakan model/placeholder. Gagal gate berarti artikel dibuat sebagai draft.
- Antrean publish bertahap (maks N video per hari, sisanya berstatus terjadwal) dan jeda terbit opsional.
- Featured image dari thumbnail YouTube (diunduh ke media library), embed facade `youtube-nocookie`, catatan "dibuat dengan bantuan AI" (bisa dimatikan).
- Notifikasi error langsung lewat email dengan SMTP yang bisa diatur dan tombol email tes. Error identik dalam 1 jam digabung menjadi satu email dengan hitungan.
- Pemeriksaan video terbit tiap run: video dihapus/private atau judul berubah ditandai di log dan dinotifikasi, artikel dibiarkan.
- Heartbeat URL opsional untuk monitor eksternal, banner admin jika cron tidak berjalan lebih dari 8 hari.
- Cron pembersihan harian: data berat (payload, transkrip) dan log lama dihapus saat melebihi batas baris/umur, baris minimal tetap disimpan agar deteksi duplikasi tidak rusak.
- Halaman admin: Video (status, artikel, token, biaya, aksi), Pengaturan, Log. Mode dry-run, proses ulang, tarik ke draft, tempel transkrip manual.
- Perintah WP-CLI: `wp shortsmith run|migrate|status|cleanup`.
- Penyimpanan API key dan password SMTP terenkripsi (sodium secretbox).
- Sistem migrasi database berurutan (`/migrations`), dengan `up` dan `down`:
  - `2026_11_30_000001_create_videos_table`
  - `2026_11_30_000002_create_logs_table`
  - `2026_11_30_000003_add_prune_marker_and_status_index`
- Opsi hapus semua data saat uninstall (default: dipertahankan). Artikel tidak pernah dihapus.
- Test logika murni: `php tests/run.php` (39 asersi).

### Deviations dari PRD
- Penjadwalan memakai **WP-Cron single event** yang dijadwalkan ulang setelah tiap run, bukan Action Scheduler (menghindari bundling library). Disarankan `DISABLE_WP_CRON` plus cron server.
- Multibahasa: **Polylang** dan **hreflang manual**. WPML belum didukung.
- Test berupa runner PHP biasa, bukan PHPUnit.
- Tidak ada deteksi "video tanpa ucapan" (semua Shorts diasumsikan berisi ucapan).

### Known limitations
- Belum diuji pada instalasi WordPress sungguhan, YouTube Data API, maupun Gemini. Jalankan dry-run pada 5-10 Shorts sebelum mengaktifkan auto-publish.
- Integrasi schema dengan Yoast dan Rank Math belum diuji.
- Mode OpenAI-compatible hanya menerima transkrip yang ditempel manual (belum ada sumber transkrip otomatis).
- Hasil dry-run tidak bisa diterbitkan langsung; video harus diproses ulang (memanggil AI lagi).
- Video yang gagal diproses dicoba ulang otomatis maksimal 3 kali, setelah itu harus diproses ulang manual.
- Antarmuka hanya Bahasa Indonesia (belum memakai fungsi i18n).
- Model default `gemini-flash-latest` adalah alias; ganti ke nama model tetap bila ingin hasil yang stabil.
