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
SIMAD_FEATURE_CONFIG_REFRESH_MINUTES=5
```

Sebelum aktivasi, SIMAD berjalan penuh selama `SIMAD_FEATURE_TRIAL_DAYS` (default 30
hari). Hitung mundur dimulai saat aplikasi pertama kali berjalan di hosting (request
live non-lokal), bukan dari `installed_at` installer/localhost. Di localhost masa uji
tidak berjalan. Bila salinan proyek dari localhost/.test diunggah ke hosting, lisensi lokal
warisan proyek utama (baris `tb_app_license`, `cache/license_local.json`, cache
fitur/token) otomatis dikosongkan saat request hosting pertama; URL Superadmin
tetap dipertahankan. Deteksi hanya memakai asal lokal pada domain atau penanda
`bound_host` di store lokal (`cache/license_local.json`); instalasi hosting lama
tanpa penanda host tidak pernah direset otomatis dan identitas madrasah hanya
dibersihkan untuk salinan yang jelas berasal dari proyek lokal. Setelah masa uji habis, SIMAD masuk **mode baca saja**:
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

Halaman admin yang sedang login menarik konfigurasi baru secara otomatis paling sering
sekali per `SIMAD_FEATURE_CONFIG_REFRESH_MINUTES` (default 5 menit). Jadi perubahan paket
tetap berlaku tanpa cron. Isi `0` hanya bila ingin memaksa tarik konfigurasi di setiap
request (tidak disarankan). Cron tetap berguna untuk instalasi yang jarang dibuka.

## Manifest katalog Superadmin

Payload `features/sync` menyimpan `category`, `group`, dan `module` untuk tiap fitur.
`category` dan `group` mengikuti nama induk menu sidebar tempat fitur berada; `module`
menjelaskan bagian aplikasi. Field lama (`code`, `name`, `description`, `category`,
`version`, `status`) tetap dikirim agar integrasi Superadmin existing tidak putus.
Kode fitur tidak berubah; registri lokal menambah kolom kelompok secara otomatis saat
bootstrap, termasuk instalasi yang sudah berjalan.



CLI/cron:

```bash
php scripts/sync_features.php
```

Cron harian:

```cron
15 2 * * * /usr/bin/php /path/simad/scripts/sync_features.php >> /path/simad/cache/feature_sync.log 2>&1
```

## Update sistem

Admin memakai menu akun → **Aktifkan Update Sistem** → **Update Sistem** di header.
Halaman ini memeriksa commit terbaru GitHub dan menampilkan konfirmasi SweetAlert2
saat pembaruan tersedia. Update berjalan dari repo GitHub (`dewecorp/absensi_siswa`)
dengan backup `backups/source_backup.zip`, lalu otomatis dinonaktifkan kembali.
Folder `config`, `uploads`, dan `backups` tidak ditimpa.

## Menambah fitur baru

1. Tambahkan entri di `config/feature_manifest.php` dengan `code` permanen.
2. Pasang `category` dan `group` sesuai nama induk menu sidebar fitur tersebut.
3. Tambahkan pola path di `simad_feature_path_rules()` agar URL/API ikut dijaga.
4. Jalankan sinkronisasi. Fitur masuk katalog Superadmin sebagai **Belum Ditetapkan**.
5. Owner mengaktifkan dan mencentang fitur pada paket.

Jangan mengganti `code` saat hanya mengubah nama menu. Jangan menghapus kode lama;
identitas fitur harus stabil agar entitlement pelanggan tidak rusak.

## Tes

```bash
php features/tests/registry_test.php
php features/tests/gate_test.php
php features/tests/path_coverage_test.php
```
