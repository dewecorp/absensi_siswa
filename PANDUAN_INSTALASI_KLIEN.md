# Panduan Instalasi SIMAD untuk Klien

Panduan ini untuk Anda yang mendapat salinan SIMAD dan memasangnya sendiri di hosting.

---

## 1. Yang Anda Butuhkan

1. File SIMAD (folder aplikasi atau ZIP dari penyedia).
2. Hosting dengan PHP 8.1+ dan MySQL/MariaDB.
3. Akses cPanel / File Manager.
4. Akses database (buat database + user di cPanel).

---

## 2. Langkah Instalasi

### a. Upload Aplikasi

1. Buka **cPanel → File Manager**.
2. Upload ZIP SIMAD ke folder `public_html` (atau subdomain).
3. **Extract** ZIP di tempat yang sama.

### b. Buat Database

1. Buka **cPanel → MySQL Databases**.
2. Buat database baru, contoh: `klien_simad`.
3. Buat user database + password, lalu masukkan user ke database (All Privileges).

### c. Isi Koneksi Database

File koneksi ada di `config/database.php`.

Di hosting, isi environment variable `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME` bila tersedia, atau sesuaikan langsung di file tersebut bila hosting tidak mendukung env var.

### d. Impor Database

1. Buka **phpMyAdmin** di cPanel.
2. Pilih database yang tadi dibuat.
3. Menu **Import** → pilih file `.sql` yang diberikan penyedia → **Go**.

### e. Atur Hak Akses Folder

Pastikan folder ini bisa ditulis (0644 untuk file, 0755 untuk folder, 0775 bila diperlukan):

```
cache/
uploads/
```

---

## 3. Yang Terjadi Otomatis Saat Pertama Dibuka

Setelah aplikasi dibuka pertama kali di domain Anda:

| Hal | Status |
|---|---|
| Data contoh guru, siswa, alumni | Otomatis dibersihkan |
| Identitas profil madrasah lama | Otomatis dikosongkan |
| Data program kerja, template, pengaturan lain | **Tetap ada** |
| Lisensi | Masih belum aktif, tunggu aktivasi |

Pembersihan hanya berjalan **satu kali** dan hanya jika **belum ada lisensi terdaftar** di database Anda.

Setelah selesai, akan ada catatan di log server:

```
[SIMAD HOSTING INIT] Data contoh dibersihkan: ...
```

---

## 4. Aktivasi Lisensi

1. Login admin di halaman login.
2. Masuk ke menu **Lisensi**.
3. Masukkan **License Key** dari penyedia.
4. Klik **Aktivasi**.

Setelah aktivasi berhasil, data Anda **tidak akan pernah dihapus otomatis**.

---

## 5. Isi Data Madrasah

Menu **Profil Madrasah**:

- Nama Madrasah
- NSM / NPSN
- Alamat
- Logo
- Kepala Madrasah & NIP
- Tahun Ajaran aktif

Ini wajib sebelum pakai aplikasi, karena banyak laman menampilkan identitas ini.

---

## 6. Isi Data Awal

Urutan pengisian yang disarankan:

1. **Profil Madrasah** — identitas sekolah.
2. **Data Kelas** — buat daftar kelas (Kelas 1, Kelas 2, dst.).
3. **Data Guru** — tambah manual atau impor Excel (template tersedia di halaman Data Guru).
4. **Data Siswa** — tambah manual atau impor Excel per kelas (template tersedia di halaman Data Siswa).
5. **Pengaturan lainnya** — sesuai kebutuhan madrasah.

---

## 7. Pertanyaan Umum

**Apakah data lama (contoh) hilang?**
Ya, data contoh guru/siswa/alumni dan profil madrasah lama dibersihkan otomatis saat pertama dibuka di hosting.

**Apakah data saya bisa hilang nanti?**
Tidak. Setelah lisensi terdaftar, sistem tidak pernah lagi menghapus data otomatis.

**Kalau saya pindah domain/hosting?**
Ikuti prosedur migrasi dari penyedia. Pembersihan otomatis tidak berjalan pada instalasi yang sudah punya lisensi.

**Kalau ada masalah?**
Hubungi penyedia SIMAD Anda.
