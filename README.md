<div align="center">
  <img src="image.png" alt="PT Tri Arta Konstruksi" width="84" />
  <h1>Sistem Inventaris & SCM Berbasis QR Code — PT Tri Arta Konstruksi</h1>
  <p>
    Aplikasi web manajemen rantai pasok (Supply Chain Management), pelacakan stok kemasan berbasis QR Code, dan pipeline proyek untuk operasional konstruksi lapangan olahraga.
  </p>

  <p>
    <img src="https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP" />
    <img src="https://img.shields.io/badge/PostgreSQL-3NF_Schema-4169E1?style=for-the-badge&logo=postgresql&logoColor=white" alt="PostgreSQL" />
    <img src="https://img.shields.io/badge/Docker-Ready-2496ED?style=for-the-badge&logo=docker&logoColor=white" alt="Docker" />
    <img src="https://img.shields.io/badge/QR_Code-Batch_Tracking-111111?style=for-the-badge" alt="QR Tracking" />
  </p>

  <p>
    <a href="https://portal.triartakonstruksi.com"><strong>Live Portal »</strong></a>
  </p>
</div>

---

## Ringkasan Proyek

**Portal SCM PT Tri Arta Konstruksi** dirancang untuk menggantikan pencatatan logistik gudang manual menjadi sistem terintegrasi berbasis basis data relasional **PostgreSQL** (`db_scm_tri_arta`). Sistem ini menghubungkan katalog material, pelacakan lokasi rak gudang per kemasan QR (`kemasan_qr`), pengajuan distribusi barang ke proyek (`barang_keluar`), serta persetujuan berjenjang (*role-based approval*) dengan *audit trail* terkunci.

### Fitur Utama
- **Manajemen Master Material & Kategori (`barang/`):** Pendataan katalog material konstruksi, pengaturan batas minimum stok (*restock alert*), pengelompokan kategori dinamis, serta penonaktifan item (`is_active`) tanpa merusak riwayat transaksi.
- **Pelacakan Kemasan Berbasis QR Code (`transaksi_qr/`):** Setiap batch kemasan memiliki identitas unik (`kode_qr`), nomor batch, lokasi rak (`section_gudang`), serta pemantauan `qty_awal` dan `qty_sisa` secara *real-time*.
- **Workflow Pengajuan & Validasi Barang Keluar:** Pemisahan antara pengajuan transaksi (`Pending Approval`) oleh staf lapangan/gudang dan validasi persetujuan (`Approved` / `Rejected`) oleh pimpinan berwenang dengan pemotongan stok transaksional (`FOR UPDATE`).
- **Kontrol Hak Akses 2 Tingkat (RBAC):** Pembagian otoritas antara **Approver Admin** (akses penuh master data, auto-approve transaksi, dan validasi pengeluaran barang) dan **Staf** (pemindaian QR, pengajuan distribusi, dan pemantauan stok).
- **Pipeline Proyek & Analitik (`leads/`):** Pencatatan proyek aktif sebagai tujuan alokasi distribusi material sekaligus pemantauan status proyek.

---

## Arsitektur Basis Data (PostgreSQL — 3NF)

Skema `db_scm_tri_arta` dimodelkan menggunakan notasi **Crow's Foot** dan dinormalisasi hingga **Bentuk Normal Ketiga (3NF)** ke dalam **8 entitas utama**:

| Kategori Entitas | Nama Tabel | Peran & Relasi Utama |
| :--- | :--- | :--- |
| **Master Referensi** | `kategori_material` | Pengelompokan jenis material (`nama_kategori` bersifat `UNIQUE`). |
| **Master Material** | `material` | Katalog barang induk, satuan, `total_stok`, dan `batas_minimum`. |
| **Kepegawaian & Akses** | `jabatan` | Definisi posisi dan tingkat wewenang (`role_akses`). |
| **Kepegawaian & Akses** | `staf` | Data pengguna sistem yang terhubung ke `jabatan`. |
| **Tujuan Distribusi** | `proyek` | Daftar proyek lapangan yang menerima pengiriman material. |
| **Entitas Lemah (QR)** | `kemasan_qr` | Unit kemasan/batch fisik milik `material` dengan identitas `kode_qr`. |
| **Transaksi Induk** | `barang_keluar` | Header pengajuan keluar (`id_staf_pemohon`, `id_staf_validator`, status approval). |
| **Entitas Lemah (Rincian)** | `detail_keluar` | Rincian item `kode_qr` dan `qty_keluar` dalam satu pengajuan transaksi. |

### Integritas & Validasi Level Database
- **Referential Integrity:** Seluruh relasi kunci asing menerapkan `ON UPDATE CASCADE ON DELETE RESTRICT` agar data master tidak dapat dihapus apabila sudah memiliki riwayat transaksi.
- **Business Rule Constraints:** Validasi `CHECK (total_stok >= 0)`, `CHECK (qty_sisa >= 0 AND qty_sisa <= qty_awal)`, serta `chk_approval_validator` yang mengunci aturan bahwa status `Pending Approval` wajib memiliki validator `NULL`, sedangkan status `Approved` atau `Rejected` wajib mencatat ID validator.

---

## Struktur Direktori

```text
proyek-basdat-tri-arta-kelompok4/
├── assets/                 # Aset statis, logo perusahaan, dan unggahan foto material
├── barang/                 # Modul CRUD master material & kategori (index, create, edit, delete)
├── config/                 # Koneksi PostgreSQL (db.php), otorisasi RBAC (auth.php), & QR helper
├── database/               # Skema DDL & seed PostgreSQL (db_scm_tri_arta.sql) serta diagram ERD
├── layout/                 # Komponen antarmuka global (header.php, footer.php)
├── leads/                  # Modul manajemen proyek & pipeline klien
├── transaksi_qr/           # Modul scan QR barang keluar, riwayat transaksi, & halaman approval
├── index.php               # Dashboard ringkasan stok, restock alert, & aktivitas gudang
├── login.php               # Halaman autentikasi pengguna
├── logout.php              # Pembersihan sesi pengguna
├── composer.json           # Dependensi PHP
├── Dockerfile              # Konfigurasi container untuk deployment produksi
└── manifest.json           # Konfigurasi Progressive Web App (PWA)
