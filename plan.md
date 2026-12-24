# Rencana Finote

Proyek UAS Penerapan Kecerdasan Buatan, kelompok Huawei, Universitas Internasional Batam.

Selama pengembangan, rencana tiap versi disusun bersama Claude Code dalam bentuk daftar tugas, lalu hasilnya
dicatat di `README.md` dan pesan commit. Berkas ini merangkum semuanya sejak 23 Desember 2026.

## Tujuan

Orang yang uangnya tersebar di bank, dompet digital, tunai, dan utang teman bisa melihat semuanya di satu
tempat, mencatat dalam beberapa detik, dan tahu apa yang aman dibelanjakan.

## Batasan

- Gratis dijalankan: hanya layanan dengan paket gratis.
- Tidak menyambung ke rekening bank. Catatan dibuat sendiri oleh pengguna, atau oleh AI atas izinnya.
- PHP biasa tanpa framework, seperti versi semester 3.

## Titik awal

Versi pertama Finote dibuat tim Deadliners untuk mata kuliah Pemrograman Web di semester 3: PHP dan MySQL, hanya
jalan di laptop. Mulai 29 November 2026 aplikasinya dirancang ulang memakai AI coding tools.

## Tahap

| Versi | Rilis | Yang direncanakan | Selesai kalau | Status |
|---|---|---|---|---|
| 1.0 | 2 Des | Desain baru, database pindah ke Supabase, situs online di Render | Bisa dibuka siapa saja lewat internet | Selesai |
| 1.1 | 9 Des | Pemeriksaan keamanan, tetap masuk, reset kata sandi lewat email | Akun A tidak bisa melihat data akun B | Selesai |
| 1.2 | 18 Des | Masuk dengan Google, tampilan HP | Semua halaman pas di layar 390 px | Selesai |
| 1.3 | 19 Des | Bahasa Inggris dan Indonesia | Tidak ada teks yang belum diterjemahkan | Selesai |
| 1.4 | 21 Des | Aplikasi AI bisa membaca dan mencatat (MCP) | Mencatat lewat AI mengikuti aturan yang sama dengan lewat halaman | Selesai |
| 1.5 | 22 Des | Hapus semua data | Hanya data akun itu yang hilang | Selesai |
| 1.6 | 23 Des | Username, 20 mata uang dan 16 kripto, Dasbor baru, aplikasi HP | Pas di semua ukuran layar sampai 4K | Selesai |
| 1.7 | 23 Des | Aplikasi Windows sungguhan, halaman lebih ringan | Tidak membuka Edge atau Chrome | Selesai |
| 1.8 | 23 Des | Isian tidak pernah hilang | Tetap tersimpan, tepat sekali, saat sinyal putus atau server mati | Selesai |
| 1.9 | 24 Des | Tampilan lebih segar di semua halaman | Semua angka sama persis dengan versi 1.8, dan tidak ada halaman yang bergeser ke samping | Selesai |
| 1.9.1 | 24 Des | Klik catatan untuk melihat detailnya; saldo tidak bisa minus | Semua cara yang membuat saldo minus ditolak, termasuk lewat AI | Selesai |
| 1.10 | 24 Des | Halaman berubah di tempat tanpa dimuat ulang, catatan dari HP atau AI muncul sendiri, menu samping bisa dilipat | Hasilnya sama persis dengan halaman yang dimuat ulang | Selesai |

## Berikutnya

- [x] Wawancara dua calon pengguna, 24 Desember
- [ ] Dari wawancara itu: pengingat harian untuk mencatat, dan cara mencatat yang lebih singkat
- [ ] Wawancara berikutnya: `docs/1-wawancara.md` dan `docs/2-wawancara.md`
- [ ] Uji di HP sungguhan: `docs/3-uji-hp.md`
- [ ] Uji aplikasi Windows di laptop lain: `docs/4-uji-windows.md`
- [ ] Server dan database yang tidak tidur saat sepi
