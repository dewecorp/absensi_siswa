# SIMAD Feature Registry

Modul ini menghubungkan SIMAD Madrasah ke Superadmin untuk:

- mengirim manifest fitur bertanda tangan (`POST /api/v1/features/sync`),
- menarik konfigurasi paket bertanda tangan (`GET /api/v1/package/config`),
- menyimpan cache konfigurasi terverifikasi,
- memblokir fitur yang tidak termasuk paket di server (URL/API langsung),
- menyembunyikan menu sidebar yang fiturnya tidak termasuk paket,
- menampilkan halaman pemberitahuan upgrade tanpa menghapus data.

## Konfigurasi server

```env
SIMAD_FEATURE_SUPERADMIN=https://business.example.com
SIMAD_FEATURE_INSTALLATION_ID=INS-...
SIMAD_FEATURE_API_SECRET=<secret aktivasi>
SIMAD_FEATURE_ENFORCE=1
SIMAD_FEATURE_TRIAL_DAYS=30
SIMAD_FEATURE_LEGACY_ALLOW=0
SIMAD_FEATURE_CACHE_MAX_AGE_DAYS=30
```

Sebelum aktivasi, SIMAD berjalan penuh selama `SIMAD_FEATURE_TRIAL_DAYS` (default 30
hari) sejak tanggal instalasi. Setelah masa uji habis, SIMAD masuk **mode baca saja**:
halaman tetap bisa dibuka, data bisa dilihat/dicetak/diekspor, tetapi request tulis
(POST/PUT/PATCH/DELETE dan aksi tulis legacy lewat GET) diblokir sampai lisensi
diaktivasi. Halaman lisensi, bantuan, update center, dan login tetap dapat diakses.

`SIMAD_FEATURE_LEGACY_ALLOW=1` adalah escape hatch perilaku lama: instalasi tanpa
kredensial selalu diizinkan tanpa batas waktu. Default sekarang `0`.
Setelah kredensial diisi, gate bersifat fail-closed bila cache hilang, rusak, tanda
tangan tidak valid, atau melewati batas offline.

Fitur yang dinonaktifkan di Superadmin (`status = inactive`) atau dilepas dari paket
akan hilang dari konfigurasi bertanda tangan. Setelah SIMAD melakukan sinkronisasi,
halaman/API diblokir dan menu sidebar disembunyikan. Paket **Internal** juga mengikuti
centang fitur paket, tidak otomatis menerima semua fitur aktif, sehingga bisa dikurangi.

## Sinkronisasi

Manual dari admin: `admin/feature_registry.php` → **Sinkronisasi sekarang**.

CLI/cron:

```bash
php scripts/sync_features.php
```

Cron harian:

```cron
15 2 * * * /usr/bin/php /path/simad/scripts/sync_features.php >> /path/simad/cache/feature_sync.log 2>&1
```

## Update daring

Halaman admin: `admin/update_center.php` — **Periksa Pembaruan**, **Pasang Pembaruan**,
**Rollback**, riwayat, dan status backup terakhir.

CLI:

```bash
php scripts/update.php check
php scripts/update.php apply
php scripts/update.php rollback
php scripts/update.php history
```

Alur pemasangan:

1. Ambil rilis yang diizinkan dari `/api/v1/release/latest` (hak update + kebijakan).
2. Unduh ZIP dan verifikasi SHA-256 serta tanda tangan Ed25519 dengan
   `config/signing_public_keys.php`.
3. Backup file aplikasi dan database ke `backups/updates`.
4. Aktifkan `cache/maintenance.flag`, ekstrak paket ke `cache/updates`, jalankan migrasi
   bertahap, lalu salin file aplikasi.
5. Health check database/file/versi. Jika gagal, file dan database dipulihkan dari backup.
6. Catat hasil ke `simad_update_history` dan laporkan ke `/api/v1/update/report`.

File `config`, `uploads`, sesi, cache, dan data pelanggan tidak ditimpa atau dihapus.
Rilis tanpa tanda tangan valid selalu ditolak. Semua backup disimpan dan tidak
dihapus otomatis.

## Menambah fitur baru

1. Tambahkan entri di `config/feature_manifest.php` dengan `code` permanen.
2. Tambahkan pola path di `simad_feature_path_rules()` agar URL/API ikut dijaga.
3. Jalankan sinkronisasi. Fitur masuk katalog Superadmin sebagai **Belum Ditetapkan**.
4. Owner mengaktifkan dan mencentang fitur pada paket.

Jangan mengganti `code` saat hanya mengubah nama menu. Jangan menghapus kode lama;
identitas fitur harus stabil agar entitlement pelanggan tidak rusak.

## Tes

```bash
php features/tests/registry_test.php
php features/tests/gate_test.php
```
