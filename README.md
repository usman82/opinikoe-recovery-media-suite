![Opinikoe Recovery & Media Suite](.github/banner.jpg)

# Opinikoe Recovery & Media Suite

**Plugin WordPress Gratis & Open-Source Karya Anak Indonesia 🇮🇩** dari **[Opinikoe.id](https://www.opinikoe.id/)** (seperti saudara seperjuangannya, **Opinikoe SEO**).

[![License: MIT](https://img.shields.io/badge/License-MIT-emerald.svg)](LICENSE)
[![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-blue.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4--8.4-777BB4.svg)](https://www.php.net/)
[![Made in Indonesia](https://img.shields.io/badge/Made%20in-Indonesia%20%F0%9F%87%AE%F0%9F%87%A9-red.svg)](https://www.opinikoe.id/)

**Opinikoe Recovery & Media Suite** menggabungkan dua kebutuhan paling krusial bagi pengelola website WordPress ke dalam **1 plugin admin/operasional yang ringan (0 beban di frontend pengunjung)**:
1. **Disaster Recovery (`.wbr`)** — Full/Database/Files backup, Google Drive cloud sync, scheduled retention, protected restore dengan auto-rollback, dan domain migration.
2. **Media Auditor, Thumbnail Regenerator & Partial Media Backup** — Audit media tak terpakai sebelum backup agar ukuran `.wbr` jauh lebih hemat, regenerate thumbnails secara batch, serta backup & restore media secara parsial lengkap dengan auto-reconnect relasi artikel.

---

## Kenapa Memilih Opinikoe Recovery & Media Suite? (Kelebihan Dibanding Plugin Sejenis)

Banyak plugin backup atau media populer di WordPress memisahkan fitur-fitur ini ke 3–4 plugin berbeda, atau mengunci fitur penting di balik versi Pro/berbayar. Berikut keunggulan **Opinikoe Recovery & Media Suite**:

| Fitur / Aspek | Opinikoe Recovery & Media Suite | Plugin Sejenis (Umumnya) |
| :--- | :--- | :--- |
| **All-in-One Operations Suite** | **1 plugin** untuk Full Backup/Restore, Google Drive Sync, Media Audit, Regenerate Thumbnails, & Partial Media Restore | Harus pasang 3–4 plugin terpisah (Backup + Media Cleaner + Regenerate Thumbnails + Migration) |
| **Keamanan Storage (Anti-LiteSpeed/Nginx Leak)** | Otomatis simpan backup **di luar webroot** (`dirname(ABSPATH)/opinikoe-backups/<domain>/`), fallback suffix acak 12-karakter + **Live HTTP Exposure Probe** + tombol migrasi 1-klik | Sering menyimpan di `wp-content/uploads/` dan hanya mengandalkan `.htaccess` (rawan tembus HTTP 200 di LiteSpeed/Nginx) |
| **Multi-Site Google Drive Isolation** | Otomatis memisahkan subfolder per domain (`Opinikoe Disaster Recovery/<domain>/`) **dan** menyertakan nama domain di setiap file `.wbr`/`.zip` | Nama file generik (`backup-date.zip`), rawan tertukar antar-website di 1 akun Google Drive |
| **Pre-Backup Media Audit (Aman, List-Only)** | Audit gambar tak terpakai di konten, featured image, meta, & theme options sebelum full backup — **tanpa auto-hapus** agar tidak ada gambar hilang mendadak | Beberapa cleaner langsung menghapus file atau butuh versi berbayar untuk scan mendalam |
| **Partial Media Backup + Auto-Reconnect** | Backup gambar pilihan ke `.zip` + `manifest.json` (ID asli, alt text, caption, relasi post) & **otomatis menyambungkan kembali** ke artikel/featured image saat restore | Backup media biasa tidak memulihkan relasi ID/alt text/featured image |
| **Protected Restore + Auto-Rollback** | Validasi SHA-256 & Zip-Slip, **pre-restore snapshot otomatis**, serialized-safe URL search & replace, table prefix remapping, & auto-rollback jika gagal | Fitur migration/rollback umumnya berbayar atau rawan merusak data serialized |
| **Beban Frontend Pengunjung** | **0 KB** CSS/JS di frontend — seluruh proses hanya berjalan di area admin & WP-CLI | Beberapa plugin memuat hook/asset global |
| **Lisensi & Biaya** | **100% Gratis & Open-Source (MIT License)** tanpa paywall fitur inti | Scheduled cloud backup, migration, & WP-CLI sering terkunci di paket Pro |

---

## Lokasi Menu di WordPress
Setelah aktif, seluruh fitur tersedia di satu tempat:
**Tools → Opinikoe Recovery Suite** (`wp-admin/tools.php?page=opinikoe-recovery-suite`)

---

## Fitur Utama

### 1. Disaster Recovery (`.wbr`)
- **Portable `.wbr` Packages**: Arsip berbasis ZIP berisi `manifest.json`, `database.sql`, dan `wp-content/`, lengkap dengan sidecar checksum `.sha256`.
- **Backup Scopes & Exclusions**: Full (DB + Files), Database Only, atau Files Only dengan pola pengecualian yang bisa dikonfigurasi (`cache`, `node_modules`, `.git`, `*.log`, dll).
- **Composite-PK-Safe Streaming DB Dumper**: Keyset pagination untuk single-column PK dan `LIMIT/OFFSET` deterministik untuk tabel komposit/tanpa PK.
- **Google Drive Integration**: Scope minimal `drive.file`, enkripsi AES-256-CBC untuk kredensial/token, chunked resumable upload 8 MiB, dan staged cloud restore.
- **Scheduled Backups & Retention**: WP-Cron (`hourly`, `twicedaily`, `daily`, `weekly`) dengan pemangkasan otomatis lokal dan cloud.
- **WP-CLI Support**: `wp odr backup`, `wp odr list`, `wp odr verify`, `wp odr restore`, `wp odr prune`.

### 2. Media Auditor, Regenerator & Partial Backup
- **Audit Media Tidak Terpakai**: Batch-scanning Media Library terhadap konten artikel, featured image, galeri, post/term/user meta, dan opsi theme. Tersedia ekspor CSV.
- **Regenerate Thumbnails**: Regenerasi massal (semua gambar, khusus featured image, atau gambar terpilih dari hasil audit) dengan opsi skip ukuran yang sudah sesuai dan hapus ukuran lama yang tidak terdaftar.
- **Partial Media Backup & Restore**: Ekspor gambar terpilih/unused/semua beserta thumbnail dan `manifest.json` ke `.zip`, lalu restore parsial tanpa menimpa database penuh.

---

## Instalasi
1. Unduh file `opinikoe-recovery-media-suite.zip` dari halaman **Releases** (atau ZIP folder `opinikoe-recovery-media-suite/`).
2. Di WordPress Admin, buka **Plugins → Add New → Upload Plugin**, pilih file `.zip`, lalu klik **Install Now → Activate**.
3. Buka **Tools → Opinikoe Recovery Suite**.
4. *(Opsional)* Untuk memindahkan folder backup ke path khusus di luar webroot, definisikan di `wp-config.php`:
   ```php
   define('ODR_BACKUP_DIR', '/home/user/backups/opinikoe/');
   ```

## Setup Google OAuth (Opsional untuk Cloud Sync)
Tambahkan di `wp-config.php` atau isi langsung di **Tools → Opinikoe Recovery Suite → Cloud & Storage**:
```php
define('ODR_GOOGLE_CLIENT_ID', 'YOUR_CLIENT_ID.apps.googleusercontent.com');
define('ODR_GOOGLE_CLIENT_SECRET', 'YOUR_CLIENT_SECRET');
```
Authorized redirect URI:
`https://DOMAIN-ANDA/wp-admin/admin-post.php?action=odr_google_callback`

Untuk deployment multi-site tanpa setup Google Cloud per website, tersedia template Cloudflare Worker di [docs/oauth-gateway-worker.js](docs/oauth-gateway-worker.js).

---

## Persyaratan Sistem
- WordPress **6.0+**
- PHP **7.4 – 8.4** (`ZipArchive`, `cURL`, `OpenSSL`, dan `GD`/`Imagick` direkomendasikan)

## Lisensi
Dirilis secara gratis di bawah **MIT License** — silakan lihat file [LICENSE](LICENSE).

---

Dibuat dengan ❤️ oleh [Opinikoe.id](https://www.opinikoe.id/) & [kolabeli.id](https://kolabeli.id/) — *Karya Anak Indonesia untuk Ekosistem WordPress.*
