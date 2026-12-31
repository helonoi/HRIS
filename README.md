# HRIS

Aplikasi HRIS dan payroll internal untuk satu perusahaan di Indonesia: data karyawan, kontrak,
absensi lewat HP, cuti, lembur, penggajian (PPh 21, BPJS, THR), dan laporan kepatuhan.

> **Status: fondasi.** Aplikasinya sudah bisa dijalankan, dan panel admin sudah punya login dua
> langkah. Halaman HRIS belum ada.

Kode di repo ini bisa dilihat publik, tetapi **bukan open source**. Tidak ada lisensi yang
mengizinkan pihak lain memakai, menyalin, atau mendistribusikannya.

## Aturan yang berlaku untuk semua orang dan agent

Repo ini publik. Commit, issue, komentar, dan log GitHub Actions bisa dibaca siapa saja, dan apa
pun yang pernah di-commit harus dianggap sudah terbuka selamanya.

1. **Tidak ada data orang sungguhan.** NIK, NPWP, nomor rekening, gaji, data kesehatan, dan foto
   tidak boleh masuk ke kode, tes, seeder, issue, screenshot, atau log. Pakai data fiktif.
2. **Tidak ada rahasia.** Password, token, dan kunci API tidak boleh di-commit. Bila terlanjur,
   ikuti langkah di [SECURITY.md](SECURITY.md).
3. **Tidak ada konfigurasi khusus perusahaan.** Komponen gaji, bank payroll, dan batas
   persetujuan diisi lewat aplikasi, bukan ditulis di repo.
4. **Angka regulasi tidak ditulis di kode.** Lihat [Data regulasi](#data-regulasi).
5. **Semua perubahan lewat pull request** yang disetujui manusia. Tidak ada push langsung ke
   `main`.

Celah keamanan dilaporkan secara privat, bukan lewat issue. Caranya ada di
[SECURITY.md](SECURITY.md).

## Teknologi

| Bagian | Pilihan |
| --- | --- |
| Backend | Laravel 13, PHP 8.5 |
| Panel admin | Filament 5 |
| Database | PostgreSQL 18 |
| Antrean dan cache | Redis 8 |
| Aplikasi HP | Flutter |
| Server | Ubuntu 26.04 |

## Isi repo saat ini

| Path | Isi |
| --- | --- |
| `app/`, `bootstrap/`, `config/`, `database/`, `public/`, `resources/`, `routes/`, `storage/` | Aplikasi Laravel 13. Kode tiap modul ada di `app/Modules/`; yang sudah ada `Core` (layanan bersama) dan `Organization` (struktur organisasi dan karyawan). Bagian panel admin yang dipakai bersama ada di `app/Filament/` |
| `tests/` | Tes aplikasi (Pest). Berjalan di PostgreSQL, bukan SQLite |
| `composer.json`, `composer.lock` | Daftar paket PHP dan versi yang dikunci |
| `phpstan.neon`, `pint.json`, `phpunit.xml` | Pengaturan Larastan (level 6), Pint, dan tes |
| `.env.example` | Contoh pengaturan untuk pengembangan lokal. Bukan nilai server |
| `.github/workflows/ci.yml` | Memeriksa aplikasi di setiap pull request: paket, migrasi, gaya kode, analisis statis, tes |
| `.github/workflows/gitleaks.yml` | Memindai rahasia di setiap pull request dan push ke `main` |
| `.github/workflows/pelemahan-tes.yml` | Menandai pull request yang menghapus, melewati, atau melonggarkan tes |
| `.github/pull_request_template.md` | Susunan ringkasan pull request |
| `.github/CODEOWNERS` | Path yang wajib direview pemilik kode |
| `.github/dependabot.yml` | Pembaruan otomatis untuk action di workflow, paket Composer, dan npm |
| `.github/labels.json` | Daftar label issue dan PR; disinkronkan oleh workflow `sinkron-label` |
| `.github/ISSUE_TEMPLATE/` | Templat issue: tugas teknis dan laporan bug |
| `CLAUDE.md` | Panduan yang dibaca agent Claude Code di setiap sesi: aturan, cara kerja, pembagian peran |
| `.claude/settings.json` | Izin dan larangan untuk agent Claude Code, dan model bawaan sesi lead (`opus`, keputusan A6) |
| `.claude/agents/` | Agent untuk fase 0 sampai 1: `backend-dev` (opus) dan `qa-tester` (sonnet) |
| `scripts/agent-guard.sh` | Menolak agent mengubah file yang hanya boleh diubah manusia |
| `scripts/git-hooks/pre-commit` | Menolak commit yang mengandung rahasia |
| `scripts/ekspor_parameter_regulasi.py` | Mengekspor parameter regulasi terverifikasi dari Notion |
| `scripts/periksa_pelemahan_tes.py` | Mencari pelemahan tes; dijalankan workflow `pelemahan-tes` |
| `scripts/sinkron_label.py` | Membuat dan memperbarui label repo dari `.github/labels.json` |
| `scripts/tests/` | Tes untuk skrip di `scripts/` |

## Menyiapkan clone

Butuh [gitleaks](https://github.com/gitleaks/gitleaks#installing) v8.19 atau lebih baru.
Aktifkan hook pre-commit sekali per clone:

```bash
git config core.hooksPath scripts/git-hooks
```

## Menjalankan aplikasi di komputer sendiri

Butuh PHP 8.5 (ekstensi `pdo_pgsql`, `sodium`, `intl`, `bcmath`, `zip`, `mbstring`, `dom`,
`xmlreader`, `fileinfo`, `iconv`), Composer 2, PostgreSQL 18, dan Redis 8. Tes juga butuh ekstensi
`pgsql`. Cara paling mudah untuk PostgreSQL dan Redis adalah Docker. Nama pengguna dan password di
bawah hanya untuk kontainer lokal dan sama dengan `.env.example`.

Jalankan PostgreSQL dan Redis:

```bash
docker run -d --name hris-pg -e POSTGRES_USER=hris -e POSTGRES_PASSWORD=hris_lokal -e POSTGRES_DB=hris -p 127.0.0.1:5432:5432 postgres:18
```

```bash
docker run -d --name hris-redis -p 127.0.0.1:6379:6379 redis:8
```

Buat database kedua khusus untuk tes. Tes mengosongkan database ini setiap kali dijalankan:

```bash
docker exec hris-pg createdb -U hris hris_test
```

Pasang paket dan siapkan pengaturan lokal. File `.env` tidak pernah di-commit:

```bash
composer install
```

```bash
cp .env.example .env
```

```bash
php artisan key:generate
```

Buat tabel, lalu jalankan aplikasinya di `http://localhost:8000`:

```bash
php artisan migrate
```

```bash
php artisan serve
```

## Masuk ke panel admin

Panel admin ada di `/admin`. Tidak ada pendaftaran mandiri, jadi pengguna pertama dibuat lewat
perintah ini:

```bash
php artisan make:filament-user
```

Ketik password saat diminta. Jangan memakai `--password`, karena isinya tersimpan di riwayat
terminal. Perintah ini tidak memeriksa panjang password, jadi pakai minimal 8 karakter.

Lalu jadikan akun itu system admin:

```bash
php artisan core:beri-system-admin nama@contoh.test
```

**Semua orang terkunci dari panel sampai perintah ini dijalankan**, juga di server yang sudah punya
akun. Akun tanpa peran ditolak dengan pesan yang sama dengan password salah, jadi periksa perannya dulu
sebelum mengganti password. System admin mengelola akun dan peran, tanpa akses ke data karyawan.

Segera login setelah itu. Selama login dua langkah belum dipasang, siapa pun yang tahu passwordnya bisa
memasangnya lebih dulu.

1. Login dengan email dan password. Halaman pemasangan login dua langkah terbuka sendiri.
2. Tekan "Aktifkan", lalu pindai kode QR dengan aplikasi authenticator di HP.
3. Isi kode 6 digit dan password.
4. Simpan delapan kode pemulihan di tempat aman. Masing-masing hanya berlaku sekali, dan dipakai bila
   HP hilang.

Kode diminta setiap kali login. Password dan kode pemulihan diganti di halaman profil.

Password yang salah dibatasi 5 kali per menit dan 20 kali per jam untuk satu akun, dari mana pun
asalnya. Satu alamat IP dibatasi 30 percobaan per menit. Tidak ada akun yang terkunci permanen; tunggu
sesuai angka di pesannya. Bila server memakai reverse proxy, isi `TRUSTED_PROXIES` seperti di bawah.
Tanpa itu, semua orang berbagi batas satu alamat IP.

Dua syarat di server:

- **Jam tersinkron.** Kode hanya diterima sekitar 30 detik sebelum dan sesudah waktunya. Periksa
  dengan `timedatectl`; "System clock synchronized" harus "yes".
- **`composer install` tanpa `--no-scripts`.** CSS, JavaScript, dan font panel dibuat oleh skrip itu.
  Tanpa skrip itu, halaman login tampil tanpa gaya dan tidak bisa dipakai. Skrip yang sama menghapus
  cache config, rute, dan view, jadi buat cache itu sesudahnya.

### Peran system admin

`core:beri-system-admin` aman dijalankan ulang: peran lain milik akun itu tidak berubah, dan izin system
admin kembali ke daftar di `app/Modules/Core/Enums/SystemRole.php`. Perubahan peran tercatat di `audits`. Perintah
`permission:assign-role`, `permission:create-role`, dan `permission:create-permission` dimatikan karena
tidak meninggalkan catatan.

### Menutup akun saat itu juga

Pakai ini bila seseorang harus langsung kehilangan akses, misalnya karena diberhentikan mendadak. Di panel, buka
**Pengguna**, tekan **Ubah** di baris orangnya, lalu **Tutup akun**. Cara ini yang dipakai sehari-hari, karena
pelakunya ikut tercatat di `audits`. Akun sendiri tidak bisa ditutup dari sana.

Izinnya bernama "Menutup dan membuka akun" dan dipegang system admin. Di server yang system admin-nya sudah ada,
jalankan `core:beri-system-admin` sekali lagi supaya izin baru ini ikut. Peran lain yang diberi izin ini juga butuh
"Melihat daftar" dan "Mengubah" pengguna, karena tombolnya ada di halaman ubah.

Bila tidak ada yang bisa masuk panel, tutup dari terminal server:

```bash
php artisan core:tutup-akun nama@contoh.test
```

Akun itu tidak bisa login lagi, dan sesinya yang masih terbuka berhenti di permintaan berikutnya. Pesan loginnya
sama dengan password salah. Peran dan datanya tidak berubah. Untuk membukanya lagi dengan peran yang sama:

```bash
php artisan core:buka-akun nama@contoh.test
```

Kedua perintah aman dijalankan ulang dan tercatat di `audits`, tetapi tanpa nama orang yang menjalankannya. Akun yang
dibuka lagi dalam 2 jam bisa langsung memakai sesi lamanya.

Akun karyawan yang keluar tertutup sendiri sehari sesudah hari terakhir kerjanya, menurut zona waktu cabangnya.
Penutupan itu terpisah dari kedua cara di atas: membatalkan tanggal keluarnya tidak membuka akun yang ditutup lewat
panel atau perintah, dan keduanya tidak membuka akun orang yang sudah keluar.

### Mereset login dua langkah

Pakai ini bila seseorang kehilangan HP dan kode pemulihannya. Yang masih punya dua kode pemulihan tidak butuh
reset: satu untuk login, dan satu lagi untuk mematikan login dua langkah lama di halaman profil. Sesudah itu
halaman pemasangan terbuka untuk HP barunya.

**Pastikan dulu bahwa pemintanya memang pemilik akun**, dengan bertemu langsung atau menelepon nomor yang sudah
dikenal. Perintah ini tidak bisa memeriksanya, dan orang yang mendapat password sementaranya menguasai akun itu.

Jalankan di terminal server:

```bash
php artisan core:reset-dua-langkah nama@contoh.test
```

Perintah menanyakan email akun Anda sendiri, alasan dari daftar, dan konfirmasi. Setelah itu login dua langkah
pengguna itu dicabut, password lamanya tidak berlaku, dan semua sesinya berakhir. Password sementara tampil sekali.

1. Sampaikan password sementara langsung ke pemiliknya. Jangan lewat grup chat, dan jangan disimpan di file.
2. Minta ia segera login dan memasang login dua langkah, seperti langkah di atas. Sebelum itu, siapa pun yang tahu
   password sementaranya bisa memasangnya lebih dulu.
3. Minta ia mengganti passwordnya di halaman profil.

Bila password sementaranya hilang, jalankan perintahnya sekali lagi. Akun yang ditutup tetap tertutup.

Reset tercatat di `audits` sebagai `login_dua_langkah_direset`, dengan alasan dan ID pelaku. Pelaku itu menurut
email yang diketik di terminal, jadi bukan bukti siapa yang sebenarnya menjalankannya.

## Alamat reverse proxy di server

`access_logs` dan `audits` mencatat IP pengguna, dan catatannya tidak bisa diperbaiki. Bila server
memakai reverse proxy, isi `TRUSTED_PROXIES` di `.env` server sebelum aplikasi dipakai. Tanpa itu,
yang tercatat adalah IP proxy.

- Isi dengan alamat IP atau CIDR milik proxy, dipisah koma. Contoh fiktif:
  `TRUSTED_PROXIES=192.0.2.10,2001:db8:a::/48`.
- Isi sesempit mungkin. Siapa pun di alamat itu bisa menentukan IP yang tercatat.
- Kosongkan bila tidak ada proxy, atau bila nginx langsung memanggil PHP-FPM tanpa proxy lain di
  depannya. PHP sudah menerima IP pengguna dalam keadaan itu.
- Proxy harus menambahkan alamat pengirim ke `X-Forwarded-For` atau menimpa isinya, bukan
  meneruskan header dari pengguna apa adanya.
- Nama host, salah ketik, dan nilai yang berarti "percaya siapa saja" (`*`, `**`, `REMOTE_ADDR`,
  `0.0.0.0/0`, `::/0`) ditolak: aplikasi membalas 500 dan semua perintah artisan gagal. Pesannya
  ada di keluaran perintah dan di `storage/logs/laravel.log`.

Perubahan `.env` baru berlaku setelah cache dibuat ulang. Bila nilainya ditolak, perintah ini keluar
dengan kode bukan 0 dan cache lama sudah terhapus, jadi perbaiki `.env` lalu jalankan lagi:

```bash
php artisan config:cache
```

Periksa daftar yang benar-benar dipakai. Daftar kosong berarti tidak ada proxy yang dipercaya:

```bash
php artisan config:show trustedproxy.proxies
```

Setelah ada halaman yang mencatat akses, buka halaman itu dari perangkat yang IP-nya diketahui.
Pastikan IP itu yang tercatat, bukan IP proxy:

```bash
php artisan tinker --execute='echo DB::table("access_logs")->latest("id")->value("ip_address");'
```

## Mengganti kunci berkas di server

Setiap berkas punya kunci sendiri, yang dibungkus dengan `FILES_KEY`. Bila `FILES_KEY` diganti, yang
dibungkus ulang hanya kunci itu. Isi berkas tidak dienkripsi ulang, dan aplikasi tetap bisa dipakai.

1. Buat kunci baru:

   ```bash
   php artisan key:generate --show
   ```

2. Di `.env` server, pindahkan isi `FILES_KEY` ke urutan pertama `FILES_PREVIOUS_KEYS` (dipisah koma,
   tanpa spasi), lalu isi `FILES_KEY` dengan kunci baru.
3. Buat ulang cache config, lalu segera mulai ulang PHP-FPM dan worker. Proses yang masih memakai
   config lama tidak bisa membuka berkas yang memakai kunci baru.

   ```bash
   php artisan config:cache
   ```

   ```bash
   php artisan queue:restart
   ```

4. Setelah semua proses dimulai ulang, bungkus ulang kuncinya:

   ```bash
   php artisan berkas:bungkus-ulang-kunci
   ```

5. Jalankan perintah itu lagi sampai yang dibungkus ulang dan yang gagal sama-sama 0. Putaran
   berikutnya menemukan berkas yang disimpan proses lama di tengah penggantian.
6. Keluarkan kunci lama dari `FILES_PREVIOUS_KEYS`, ulangi langkah 3, lalu jalankan perintahnya sekali
   lagi. Bila ada yang gagal, pasang kembali kunci lamanya.

- Perintahnya aman dihentikan dan dijalankan lagi.
- Kode keluar bukan 0 berarti kunci lama belum boleh dicabut. Berkas yang gagal disebut dengan id-nya.
- Simpan kunci lama di tempat terpisah selama masih ada backup yang memakainya. Tanpa kunci itu,
  berkas dari backup tidak bisa dibuka.
- Mengganti kunci tidak melindungi berkas yang salinannya sudah terlanjur diambil orang.

## Mengganti kunci data pribadi di server

NIK, nomor BPJS, dan nomor pribadi lain dienkripsi dengan `PII_KEY`. Pencariannya memakai index yang
dihitung dengan `PII_INDEX_KEY`. Ganti satu kunci setiap kali, dan mulai dari keadaan yang bersih:

```bash
php artisan data-pribadi:periksa
```

Perintah itu hanya membaca. Kode keluar bukan 0 berarti ada nilai yang tidak terbuka, salah format, atau
index-nya tidak cocok. Selesaikan dulu sebelum mengganti kunci.

### Mengganti `PII_KEY`

Aplikasi tetap bisa dipakai.

1. Buat kunci baru:

   ```bash
   php artisan key:generate --show
   ```

2. Di `.env` server, pindahkan isi `PII_KEY` ke urutan pertama `PII_PREVIOUS_KEYS` (dipisah koma, tanpa
   spasi), lalu isi `PII_KEY` dengan kunci baru.
3. Buat ulang cache config, lalu segera mulai ulang PHP-FPM dan worker. Proses yang masih memakai
   config lama tidak bisa membuka nilai yang memakai kunci baru.

   ```bash
   php artisan config:cache
   ```

   ```bash
   php artisan queue:restart
   ```

4. Setelah semua proses dimulai ulang, enkripsi ulang nilainya:

   ```bash
   php artisan data-pribadi:enkripsi-ulang
   ```

5. Jalankan perintah itu lagi sampai yang dienkripsi ulang dan yang gagal sama-sama 0.
6. Keluarkan kunci lama dari `PII_PREVIOUS_KEYS`, ulangi langkah 3, lalu jalankan
   `php artisan data-pribadi:periksa`. Bila ada yang tidak terbuka, pasang kembali kunci lamanya.

### Mengganti `PII_INDEX_KEY`

Aplikasi harus berhenti dulu. Selama ada dua kunci index, sebagian data tidak ditemukan dan nomor
ganda tidak tertolak.

1. Buat kunci baru:

   ```bash
   php artisan key:generate --show
   ```

2. Masuk ke mode pemeliharaan. Hentikan juga worker yang berjalan dengan `--force`, karena mode ini
   tidak menghentikannya.

   ```bash
   php artisan down
   ```

3. Simpan `PII_INDEX_KEY` yang lama di tempat aman, lalu ganti isinya di `.env` server. Tidak ada
   daftar kunci index lama.
4. Buat ulang cache config, lalu mulai ulang PHP-FPM dan worker seperti di atas.
5. Hitung ulang semua index, lalu periksa hasilnya:

   ```bash
   php artisan data-pribadi:hitung-ulang-index
   ```

   ```bash
   php artisan data-pribadi:periksa
   ```

6. Bila keduanya berhasil, buka kembali aplikasinya:

   ```bash
   php artisan up
   ```

- Enkripsi ulang aman dihentikan dan dijalankan lagi. Hitung ulang index yang terputus atau gagal tidak
  mengubah satu index pun. Bila gagal, pasang kembali kunci index yang lama dan ulangi langkah 4 sebelum
  membuka aplikasi.
- Baris yang gagal disebut dengan nama tabel, kolom, dan id-nya. "Ditolak database" bisa berarti datanya
  belum lengkap, misalnya karyawan lama tanpa kewarganegaraan. Lengkapi lewat aplikasi, lalu ulangi.
- Simpan kunci lama di tempat terpisah selama masih ada backup yang memakainya. Tanpa kunci itu, nomor
  di backup tidak bisa dibuka atau dicari.
- Mengganti kunci tidak melindungi data yang salinannya sudah terlanjur diambil orang.

## Pemeriksaan sebelum pull request

```bash
composer qa
```

Perintah ini menjalankan tiga pemeriksaan dan berhenti di yang pertama gagal:

1. **Pint** memeriksa gaya penulisan kode. Untuk merapikan otomatis: `vendor/bin/pint`.
2. **Larastan** (level 6) mencari kesalahan tanpa menjalankan kode.
3. **Pest** menjalankan tes di database `hris_test` dan Redis.

Workflow `ci` menjalankan hal yang sama di setiap pull request dengan PHP 8.5, PostgreSQL 18, dan
Redis 8, ditambah `composer validate`, `composer audit`, dan migrasi naik, turun, lalu naik lagi
di database kosong.

Workflow `pelemahan-tes` gagal bila pull request:

- menghapus file tes, atau memindahkannya sehingga tidak dijalankan;
- menambah `skip`, `todo`, `only`, `markTestSkipped`, atau `markTestIncomplete`;
- menambah baseline atau `ignoreErrors` PHPStan, atau menurunkan levelnya;
- mengubah `tests/Arch/` bersamaan dengan `app/`;
- mengubah `tests/Fixtures/payroll/`.

Bila perubahannya memang benar, jelaskan alasannya di pull request. Lead developer memasang label
`approved:test-change` setelah setuju. Untuk kasus uji payroll, labelnya `approved:accountant` setelah
disahkan akuntan. Pemeriksaan berjalan ulang sendiri begitu label dipasang. Untuk mencobanya di
komputer sendiri:

```bash
python3 scripts/periksa_pelemahan_tes.py
```

## Issue dan label

Tugas teknis dicatat di GitHub Issues (keputusan A5). Koordinasi internal dipisah dari repo publik
ini:

- **Docmost internal** untuk keputusan, catatan riset, dan ringkasan progres per modul. Halaman lama
  dari Notion diarsipkan di sana.
- **Board GitHub Projects privat** milik organisasi untuk tugas manusia (manajemen, HR, keuangan,
  legal). Tugas di board dibuat sebagai draft item. Jangan dikonversi menjadi issue di repo ini,
  karena isinya akan terbuka untuk umum.
- **Notion** hanya untuk database Parameter Regulasi, sumber skrip ekspor di bawah.

- Buat issue lewat templat **Tugas teknis** atau **Laporan bug**. Issue kosong dimatikan.
- Repo ini publik. Isi issue tidak boleh memuat data karyawan asli, rahasia, atau konfigurasi
  khusus perusahaan. Rujuk halaman Docmost bila perlu.
- **Agent hanya mengerjakan issue berlabel `agent:siap`.** Label ini dipasang lead developer
  setelah issue lengkap.
- Label lain: `agent:*` (pelaksana), `modul:*` (modul MVP), `pii`, `migration`, `regulasi`,
  `needs:*`, dan `approved:*`. Daftar lengkapnya di `.github/labels.json`.
- Untuk mengubah label, ubah `.github/labels.json` lewat pull request. Setelah digabung,
  workflow `sinkron-label` membuat atau memperbarui label. Label yang dihapus dari file tidak
  ikut terhapus di repo; hapus manual bila perlu.

## Data regulasi

Tarif pajak, batas upah, iuran BPJS, dan angka regulasi lain tidak boleh ditulis di kode dan
tidak boleh dikarang, baik oleh manusia maupun agent. Jalurnya hanya satu:

1. Akuntan atau konsultan hukum mencocokkan tiap baris di database Notion "Parameter Regulasi"
   dengan sumber resminya, lalu menandainya **Terverifikasi**.
2. Lead developer menjalankan skrip ekspor. Hanya baris Terverifikasi yang ikut.
3. Hasilnya masuk ke `database/data/regulasi/` lewat pull request yang direview manusia.
4. Kode aplikasi membaca nilai lewat kode parameter dan tanggal berlaku.

Folder `database/data/regulasi/` dan `tests/Fixtures/payroll/` dikunci untuk agent lewat
`.claude/settings.json`, `scripts/agent-guard.sh`, dan `CODEOWNERS`.

### Menjalankan skrip ekspor

Skrip ini dijalankan manusia. Butuh Python 3.10 atau lebih baru, tanpa paket tambahan.

Siapkan token integrasi Notion yang hanya punya akses baca ke database Parameter Regulasi.
Token dan ID database diberikan lewat variabel lingkungan, jangan ditulis ke file:

```bash
export NOTION_TOKEN=...
```

```bash
export NOTION_DATABASE_ID=...
```

Periksa dulu tanpa menulis file:

```bash
python3 scripts/ekspor_parameter_regulasi.py --periksa
```

Bila lolos, tulis filenya:

```bash
python3 scripts/ekspor_parameter_regulasi.py
```

Skrip menulis dua file:

- `database/data/regulasi/parameter_regulasi.json`: data parameter.
- `database/data/regulasi/INDEX.md`: daftar kode, supaya mudah dicari.

Periksa perubahannya, lalu ajukan lewat pull request.

### Mengimpor ke database

Aplikasi membaca parameter dari database, bukan langsung dari file. Setelah file data berubah, isi
tabelnya diganti dengan perintah ini:

```bash
php artisan regulasi:impor
```

Jalankan di setiap deploy, setelah `php artisan migrate`. Bila terlewat, aplikasi memakai angka
lama tanpa peringatan.

- Bila berhasil, perintah mencetak jumlah baris, jumlah kode, dan hash file.
- Bila file atau barisnya ditolak, perintah mencetak masalahnya dan keluar dengan kode bukan 0.
  Isi tabel tidak berubah.
- `--file=<jalur>` membaca file lain, misalnya untuk uji coba.

Di komputer sendiri, `php artisan db:seed` ikut mengimpor. Bila file data belum ada, seeder hanya
mencetak peringatan.

### Yang diperiksa skrip

Ekspor dibatalkan seluruhnya, tanpa menulis file, bila:

- tidak ada baris Terverifikasi;
- ada baris Terverifikasi yang kolom Kode, Nilai, Satuan, Berlaku sejak, Dasar hukum,
  Diverifikasi oleh, atau Tanggal verifikasi-nya kosong;
- Berlaku sampai lebih awal dari Berlaku sejak, atau Batas atas lebih kecil dari Batas bawah;
- kode yang sama punya masa berlaku yang bertumpuk.

### Bentuk file data

```json
{
  "skema": 1,
  "jumlah": 1,
  "parameter": [
    {
      "kode": "contoh.tarif",
      "parameter": "Contoh tarif (fiktif)",
      "kategori": "PPh 21",
      "nilai": "2.5",
      "satuan": "%",
      "batas_bawah": null,
      "batas_atas": null,
      "satuan_batas": null,
      "berlaku_sejak": "2027-01-01",
      "berlaku_sampai": null,
      "dasar_hukum": "Peraturan Contoh 1/2027",
      "sumber": "https://example.com/peraturan",
      "diverifikasi_oleh": ["00000000-0000-0000-0000-000000000001"],
      "tanggal_verifikasi": "2027-01-05"
    }
  ]
}
```

- **Angka ditulis sebagai teks desimal** (`"2.5"`, `"12345678"`), supaya tidak pernah melewati
  tipe float. Persen ditulis sebagai angka persen: `"4"` berarti 4%.
- **`diverifikasi_oleh` berisi ID pengguna Notion, bukan nama**, karena repo ini publik. Opsi
  `--sertakan-nama` menulis nama; pakai hanya bila disetujui.
- Urutannya tetap (menurut kode, lalu tanggal berlaku), sehingga perbedaan antar-ekspor mudah
  dibaca di pull request.

## Menjalankan tes skrip

```bash
python3 -m unittest discover -s scripts/tests
```

Semua kode dan angka di tes fiktif. Tes yang sama dijalankan otomatis di CI lewat workflow
`tes-skrip` pada setiap pull request dan push ke `main`.
