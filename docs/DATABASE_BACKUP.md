# Backup MySQL dan MariaDB ke Google Drive

`php artisan db:backup` membuat satu full dump database MySQL atau MariaDB default Laravel. Setiap arsip berdiri sendiri. Format nama mengikuti waktu Asia/Jakarta, misalnya `coffe-shop_2026-12-17_10-55-01.sql.gz`.

## Alur dan batasan

1. Command memvalidasi koneksi, konfigurasi, zlib dan executable, lalu menggunakan `flock` untuk mencegah eksekusi bersamaan pada host yang sama.
2. `DatabaseBackupService` menjalankan `mysqldump` atau `mariadb-dump` lewat Laravel Process (Symfony Process). Kredensial dibaca dari koneksi Laravel dan ditulis ke option file privat sementara. SQL ditulis ke disk dengan `--result-file`.
3. Opsi `--single-transaction --quick --routines --triggers --events --hex-blob --no-tablespaces` mencakup tabel, data, indeks, constraint, auto increment, view, procedure, function, trigger, event dan data biner. Khusus client MySQL, command menambahkan `--set-gtid-purged=OFF`. Gunakan InnoDB untuk snapshot konsisten. Hindari migrasi atau DDL selama backup. Dump tidak mencakup akun server, grant, konfigurasi server, berkas aplikasi atau riwayat GTID.
4. SQL diperiksa sampai penanda akhir dump. Kompresi dan validasi gzip berjalan bertahap. SHA-256 hasil dekompresi wajib cocok dengan SQL. Hanya arsip lengkap yang dipindah ke `pending`.
5. `GoogleDriveBackupService` membuat folder dengan Rclone, menjalankan `copyto --immutable --checksum`, lalu membaca ukuran dan MD5 melalui `lsjson --stat --hash`. Tanpa MD5, arsip diunduh kembali untuk perbandingan SHA-256.
6. Backup baru diproses lebih dulu, disusul arsip tertunda untuk database yang sama. File lokal dihapus setelah verifikasi atau dipindah ke `verified` jika penghapusan lokal dimatikan. Kegagalan menghasilkan exit code 1. Exit code 0 berarti semua arsip yang diproses lolos verifikasi.

Sediakan ruang untuk SQL, gzip, arsip tertunda dan kemungkinan download verifikasi. Lokasi kerja adalah `storage/app/backups`. Jangan arahkan web server ke direktori tersebut. File kosong `backup.lock` boleh tetap ada. Sistem operasi melepas kuncinya ketika proses berakhir.

## Dependency dan instalasi Windows

Gunakan PHP CLI sesuai Composer (minimal 8.3), PDO MySQL, zlib, client yang sesuai dengan server (MySQL 8.x/9.x atau MariaDB 10.11), dan Rclone. Symfony Process sudah tersedia melalui Laravel.

Jalankan PowerShell dari root repository dengan akun yang akan menjalankan scheduler.

```powershell
php -v
php -m | Select-String 'pdo_mysql|zlib'
& 'E:/laragon/bin/mysql/mysql-9.7.0-winx64/bin/mysqldump.exe' --version
winget install --id Rclone.Rclone --exact --source winget
rclone version
(Get-Command rclone).Source
```

Buka PowerShell baru jika alias belum muncul. Sebelum backup pertama, siapkan direktori privat pada NTFS. Jalankan hanya untuk folder backup khusus milik akun tersebut.

```powershell
$dir = New-Item -ItemType Directory -Force storage/app/backups
$user = [Security.Principal.WindowsIdentity]::GetCurrent().Name
icacls $dir.FullName /inheritance:r /grant:r "${user}:(OI)(CI)F"
icacls $dir.FullName
```

## Google Cloud dan OAuth

1. Buat project khusus di [Google Cloud Console](https://console.cloud.google.com/). Aktifkan [Google Drive API](https://console.cloud.google.com/apis/library/drive.googleapis.com).
2. Di Google Auth Platform isi Branding, support email dan kontak. Pilih External untuk akun pribadi. Tambahkan akun tujuan sebagai test user saat status Testing.
3. Di Data Access tambahkan `https://www.googleapis.com/auth/drive.file`. Di Clients buat OAuth Client bertipe **Desktop app**. Simpan Client ID dan Client Secret di pengelola rahasia. Pisahkan dari OAuth login website.
4. Jalankan `rclone config`. Pilih remote baru, nama `gdrive`, backend `drive`, isi Client ID dan Client Secret sendiri, pilih scope `drive.file`. Kosongkan service account. Lewati advanced config, gunakan browser, izinkan akses, pilih tanpa Shared Drive untuk My Drive, lalu simpan.
5. Gunakan client ID dan akun yang sama untuk pemulihan di mesin lain. Scope ini membatasi akses ke berkas yang dibuat atau diotorisasi untuk aplikasi. Folder yang dibuat manual di web bisa tidak terlihat. Jangan mengganti client ID sebelum memastikan akses backup lama.

```sh
rclone config file
rclone listremotes
rclone mkdir gdrive:Laravel-Backups/coffe-shop
rclone lsf gdrive:Laravel-Backups/coffe-shop
```

Ubah `coffe-shop` sesuai database. Daftar kosong sebelum upload pertama wajar. OAuth External berstatus Testing dengan scope Drive biasanya kedaluwarsa dalam tujuh hari. Sebelum operasi rutin, periksa Audience, pindahkan ke In production sesuai persyaratan Google, lalu jalankan `rclone config reconnect gdrive:` dan uji lagi. [Panduan Rclone Drive](https://rclone.org/drive/).

## Konfigurasi Laravel

Aplikasi memakai koneksi MySQL aktif dari `config/database.php`. Pastikan akun MySQL dapat membaca semua objek. Periksa SELECT, SHOW VIEW, TRIGGER, EVENT serta akses definisi routine sesuai versi MySQL. Pastikan daftar objek sesuai inventaris DBA karena objek tanpa hak akses dapat tidak terlihat.

| Variabel | Default | Fungsi |
|---|---|---|
| BACKUP_ENABLED | false | Aktifkan scheduler. Eksekusi manual tetap tersedia. |
| BACKUP_SCHEDULE_TIME | 02:00 | Jam harian dalam format HH:mm |
| BACKUP_TIMEZONE | Asia/Jakarta | Jadwal dan nama arsip |
| BACKUP_MYSQLDUMP_PATH | mysqldump | Executable MySQL |
| BACKUP_RCLONE_PATH | rclone | Executable Rclone |
| BACKUP_RCLONE_CONFIG | kosong | Path absolut file konfigurasi Rclone. Jika kosong, gunakan konfigurasi default user OS. |
| BACKUP_RCLONE_REMOTE | gdrive | Nama remote tanpa titik dua |
| BACKUP_GOOGLE_DRIVE_FOLDER | Laravel-Backups | Satu nama folder induk |
| BACKUP_DELETE_LOCAL_AFTER_UPLOAD | true | Hapus salinan lokal setelah lolos verifikasi |
| BACKUP_UPLOAD_RETRIES | 3 | Maksimum percobaan tingkat operasi Rclone, termasuk percobaan pertama |
| BACKUP_PROCESS_TIMEOUT | 3600 | Batas detik per proses dump atau transfer |
| BACKUP_RETENTION_DAYS | 30 | Acuan kebijakan saja. Tidak ada penghapusan otomatis di Drive. |

Contoh penyesuaian Windows pada `.env` lokal.

```dotenv
BACKUP_ENABLED=true
BACKUP_MYSQLDUMP_PATH=E:/laragon/bin/mysql/mysql-9.7.0-winx64/bin/mysqldump.exe
BACKUP_RCLONE_PATH=rclone
```

Gunakan path absolut dari `Get-Command` jika PATH berbeda, dengan slash biasa dan tanda kutip untuk spasi.

## Operasi lokal

```powershell
php artisan config:clear
php artisan db:backup
php artisan schedule:list --timezone=Asia/Jakarta
php artisan schedule:work
```

`composer run dev` saat ini menjalankan server, queue dan Vite. Buka satu terminal terpisah untuk `schedule:work`. **Komputer harus menyala, tidak tidur, dan scheduler harus tetap aktif pada jam backup.** Jadwal yang terlewat tidak otomatis dijalankan ulang. Jalankan manual jika perlu. Scheduler juga menjalankan pekerjaan Midtrans dan Biteship setiap 10 menit. Hentikan dengan Ctrl+C.

Untuk tes jadwal lokal, gunakan waktu beberapa menit ke depan hanya di proses PowerShell tersebut, misalnya `$env:BACKUP_SCHEDULE_TIME='14:23'`. Pilih menit yang tidak bertepatan dengan integrasi lain. Setelah tes, hentikan worker, jalankan `Remove-Item Env:BACKUP_SCHEDULE_TIME` lalu cek jadwal lagi. Jika tersedia config cache, bersihkan dahulu di lokal.

## VPS Linux

Pada Debian 12 dengan MariaDB, gunakan paket `mariadb-client` dan jalankan restore dengan CLI `mariadb` versi yang sesuai. Untuk TokoKopi, gunakan pengaturan berikut pada `.env` production.

```dotenv
BACKUP_ENABLED=true
BACKUP_SCHEDULE_TIME=02:00
BACKUP_TIMEZONE=Asia/Jakarta
BACKUP_MYSQLDUMP_PATH=/usr/bin/mariadb-dump
BACKUP_RCLONE_PATH=/usr/local/bin/rclone
BACKUP_RCLONE_CONFIG=/var/lib/tokokopi-backup/rclone.conf
BACKUP_RCLONE_REMOTE=gdrive
BACKUP_GOOGLE_DRIVE_FOLDER=Laravel-Backups
```

Cron di `/etc/cron.d/laravel-scheduler` sudah menjalankan scheduler TokoKopi setiap menit sebagai `www-data`. Gunakan entri tersebut. Direktori konfigurasi Rclone dan direktori backup harus privat (0700), file konfigurasi 0600, pemilik `www-data`. Periksa ACL bawaan folder. Semua proses dengan UID yang sama berpotensi membaca token. Dari root proyek, verifikasi sebagai user cron.

```sh
sudo -u www-data /usr/bin/php8.4 artisan schedule:list --timezone=Asia/Jakarta
sudo -u www-data /usr/bin/php8.4 artisan db:backup
sudo -u www-data /usr/local/bin/rclone --config /var/lib/tokokopi-backup/rclone.conf lsf gdrive:Laravel-Backups/tokokopi/
```

Jika token kedaluwarsa, periksa status publikasi OAuth dan login ulang di komputer tepercaya. Transfer hanya remote `gdrive` melalui SSH ke file privat yang sama, lalu ulangi tes. Pantau hasil verifikasi di log karena cron tetap aktif saat autentikasi gagal.

### Instalasi pada VPS baru dengan MySQL

Pasang PHP CLI, ekstensi yang diperlukan aplikasi, Oracle MySQL client yang cocok dengan server, cron dan Rclone sesuai distribusi. Contoh Ubuntu dengan paket MySQL resmi tersedia.

```sh
sudo apt-get update
sudo apt-get install mysql-client rclone cron
command -v php mysqldump rclone
mysqldump --version
rclone version
php -m | grep -Ei 'pdo_mysql|zlib'
```

Jalankan sebagai user aplikasi. Buat direktori privat persisten di luar siklus penggantian release, pastikan `storage` dibagi antar-release pada host yang sama. Jalankan `rclone config` dengan akun OS tersebut. Pada VPS tanpa browser, jawab tidak untuk browser lokal dan ikuti petunjuk `rclone authorize` di komputer tepercaya. Alternatifnya, transfer konfigurasi khusus ini lewat SSH/SFTP dengan aman ke lokasi dari `rclone config file`. File harus dapat diperbarui oleh pemilik untuk refresh token.

```sh
cd /var/www/tokokopi
install -d -m 700 storage/app/backups
chmod 700 ~/.config/rclone
chmod 600 ~/.config/rclone/rclone.conf
rclone lsf gdrive:Laravel-Backups/coffe-shop
```

Setel path absolut executable, `BACKUP_ENABLED=true`, konfigurasi database produksi dan jadwal. Pisahkan folder induk produksi dari lokal jika nama database sama. Lalu jalankan:

```sh
php artisan config:cache
php artisan schedule:list --timezone=Asia/Jakarta
php artisan db:backup
```

Tambahkan satu entri `crontab -e` milik user aplikasi bila belum ada scheduler. Sesuaikan direktori dan lokasi PHP. Pastikan cron aktif.

```cron
* * * * * cd /var/www/tokokopi && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Gunakan satu host scheduler. Lock command menggunakan filesystem lokal. Untuk deployment multi-host pilih satu host khusus atau terapkan lock terdistribusi sebelum mengaktifkan lebih dari satu scheduler. Pastikan user cron memiliki HOME yang benar. Jangan jalankan `schedule:work` bersamaan dengan cron.

## Verifikasi dan restore

Gunakan direktori pemulihan privat yang kosong. Pilih nama aktual dari `rclone lsf`. Contoh PowerShell berikut menggunakan salinan pertama yang teruji.

```powershell
rclone lsf gdrive:Laravel-Backups/coffe-shop
$remote = 'gdrive:Laravel-Backups/coffe-shop/coffe-shop_2026-12-17_10-55-01.sql.gz'
$meta = rclone lsjson $remote --stat --hash | ConvertFrom-Json
rclone copyto $remote ./restore.sql.gz --immutable
if ($LASTEXITCODE -ne 0 -or !$meta.Hashes.md5 -or (Get-Item ./restore.sql.gz).Length -ne $meta.Size -or (Get-FileHash ./restore.sql.gz -Algorithm MD5).Hash -ne $meta.Hashes.md5) { throw 'Verifikasi gagal' }
php -r '$in=gzopen("restore.sql.gz","rb"); $out=fopen("restore.sql","xb"); if(!$in||!$out||stream_copy_to_stream($in,$out)===false) exit(1);'
if ($LASTEXITCODE -ne 0) { throw 'Dekompresi gagal' }
```

Di Linux gunakan direktori privat dan nama yang sesuai.

```sh
umask 077
folder=gdrive:Laravel-Backups/coffe-shop
file=coffe-shop_2026-12-17_10-55-01.sql.gz
rclone copyto "$folder/$file" "./$file" --immutable &&
rclone check "$folder" . --include "/$file" --one-way --download &&
mv -n "./$file" restore.sql.gz &&
gzip -t restore.sql.gz && gzip -dk restore.sql.gz
```

**Jangan impor ke database utama.** SQL dapat memuat DROP TABLE, trigger dan event. Gunakan instance MySQL terisolasi tanpa akses ke database produksi, nonaktifkan event scheduler pada instance uji, periksa SQL untuk referensi lintas skema, DEFINER, USE dan perintah berbahaya. Untuk pemulihan penuh gunakan nama database asli pada instance terpisah, terutama bila routine merujuk nama skema. Dump tidak membuat database. Gunakan charset dan collation sumber.

Dari direktori hasil ekstraksi, buka MySQL CLI dengan akun khusus di instance uji. Contoh menggunakan port uji 3307. Di Windows gunakan path lengkap ke `mysql.exe` jika perlu.

```sh
mysql --host=127.0.0.1 --port=3307 --user=restore_operator --password
```

Periksa host dan port sebelum membuat database baru. Bila database tujuan sudah ada, berhenti dan gunakan instance kosong.

```sql
SELECT @@hostname, @@port, @@event_scheduler;
CREATE DATABASE restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE restore_check;
SELECT DATABASE();
SOURCE restore.sql
SHOW FULL TABLES;
SHOW CREATE TABLE orders;
SELECT COUNT(*) FROM orders;
CHECKSUM TABLE orders EXTENDED;
SHOW TRIGGERS;
SHOW PROCEDURE STATUS WHERE Db = DATABASE();
SHOW FUNCTION STATUS WHERE Db = DATABASE();
SHOW EVENTS;
```

Pastikan tidak ada error saat impor. Bandingkan nama tabel, struktur, collation, index, foreign key, auto increment, jumlah record dan checksum dengan snapshot sumber. Tabel sesi dan cache dapat berubah setelah backup. Uji query view dan perilaku routine di lingkungan terisolasi. Bersihkan salinan SQL dan database uji setelah hasil diterima. Ulangi simulasi restore berkala.

## Log dan troubleshooting

```powershell
Get-Content storage/logs/backup-*.log -Tail 30
php artisan test --compact tests/Feature/DatabaseBackupTest.php
```

Di Linux gunakan `tail -n 30 storage/logs/backup-*.log`. Awalan timestamp log mengikuti timezone aplikasi (UTC saat ini). Field `at` pada awal dan akhir serta nama file menggunakan timezone backup. Pantau `Remote verified`, `Backup finished` dengan `success=true`, usia backup terakhir, jumlah pending, dan ruang penyimpanan. Periksa bila tidak ada backup terverifikasi dalam 24 jam ditambah waktu transfer.

| Gejala | Tindakan |
|---|---|
| OAuth gagal atau invalid_grant | Pastikan akun, client ID dan status publikasi benar. Jalankan `rclone config reconnect gdrive:` lalu uji akses. |
| Drive penuh | Tambah kapasitas atau tinjau arsip secara manual. Jangan hapus pending. Jalankan ulang command setelah ruang tersedia. |
| Remote tidak ditemukan | Jalankan `rclone listremotes` dan `rclone config file` sebagai user scheduler. Periksa PATH, HOME, serta scope. |
| Dump gagal | Periksa versi client, izin MySQL, koneksi, TLS, ruang disk, zlib dan hak tulis direktori. |
| Timeout atau koneksi putus | Periksa jaringan dan batas waktu. Rclone mencoba ulang. Arsip valid yang belum terverifikasi akan diproses pada eksekusi berikutnya. |
| Konflik nama, ukuran atau checksum | Pertahankan kedua salinan. Bandingkan hash dan nama di Drive. Periksa file duplikat. Jangan paksa overwrite. |
| Backup sedang berjalan | Periksa proses aktif dan log. Jangan hapus lock aktif. Setelah crash periksa file sementara termasuk option file rahasia yang mungkin tertinggal. |
| Jadwal salah | Periksa timezone, config cache, status cron dan scheduler ganda. Jalankan `php artisan schedule:list --timezone=Asia/Jakarta`. |

## Keamanan dan retensi

- Jangan commit `.env`, JSON OAuth, `OAuthBackup.txt`, `rclone.conf`, token atau dump. Simpan credential di luar repository. Rclone membutuhkan akses tulis privat ke konfigurasinya untuk refresh token. Jangan mencetak isi konfigurasi ke log.
- Gzip hanya kompresi. Lindungi akun Google dengan MFA. MD5 memeriksa integritas transfer, tanpa menjamin keaslian terhadap pihak yang menguasai akun.
- Untuk produksi, evaluasi [Rclone Crypt](https://rclone.org/crypt/) di atas folder Drive terpisah. Simpan password, salt dan konfigurasi untuk pemulihan di brankas terpisah. Uji dekripsi dan restore di mesin lain sebelum beralih. Remote Crypt dapat memerlukan download verifikasi karena hash plaintext tidak tersedia. Crypt belum diaktifkan.
- Retensi 30 hari hanya acuan. Tidak ada command penghapusan remote. Tinjau kapasitas secara berkala, batasi tindakan manual pada folder aplikasi dan pertahankan salinan yang telah terbukti dapat dipulihkan.
