# SIAP PKTJ — Sistem Informasi Absensi Pegawai

Dokumentasi teknis arsitektur sistem, struktur database, penyimpanan berkas, serta alur sinkronisasi modul pada aplikasi **SIAP PKTJ**.

---

## 1. Teknologi & Lingkungan Sistem
* **Backend:** PHP Native (ekstensi `mysqli`, `gd` untuk kompresi otomatis foto/bukti unggahan)
* **Database:** MySQL / MariaDB
* **Frontend:** Bootstrap 5.3, Bootstrap Icons, Vanilla JavaScript
* **Fitur Perangkat:** HTML5 Geolocation API (validasi radius GPS Haversine) & WebRTC Camera API (`scan_muka.js` untuk verifikasi wajah masuk/pulang)
* **Zona Waktu:** `Asia/Jakarta` (WIB)

---

## 2. Struktur Direktori & Penyimpanan Berkas
Aplikasi menggunakan pola **Hybrid Storage**: file fisik disimpan pada folder server yang terproteksi (`index.html`), sedangkan nama file unik disimpan pada kolom `VARCHAR(255)` di database.

```text
siap-pktj/
├── auth/
│   └── login.php                     # Autentikasi sesi Admin & Pegawai
├── config/
│   └── koneksi.php                   # Koneksi database MySQLi ($koneksi)
├── pegawai/
│   ├── dashboard.php                 # Portal utama pegawai: Absensi WFO, Pengajuan Rentang Tanggal, Rekap Bulanan
│   ├── sanggah.php                   # Pengajuan sanggah/koreksi jam kehadiran dengan kompresi bukti otomatis
│   ├── riwayat_absensi.php           # Riwayat lengkap kehadiran pegawai & unduh berkas dukung
│   ├── navbar_pegawai.php            # Navigasi portal pegawai
│   └── scan_muka.js                  # Modul pemindaian wajah kamera (master, masuk, pulang)
├── admin/ (atau root admin)
│   ├── rekap_absensi.php             # Rekapitulasi kehadiran harian/bulanan seluruh pegawai (Reguler & Shift)
│   ├── rekap_bulanan.php             # Rekapitulasi kehadiran & potongan P2/kinerja BLU
│   └── rekap_apel_upacara.php        # Rekapitulasi presensi apel pagi & upacara bendera
├── assets/
│   └── uploads/
│       ├── wajah_master/             # Foto referensi wajah awal pegawai (master_{id}_{timestamp}.jpg)
│       └── absensi/                  # Foto bukti scan wajah masuk & pulang
└── uploads/
    ├── data_dukung/                  # Lampiran surat tugas/cuti/sakit/WFA/WFH (dukung_{id}_{status}_{timestamp}.ext)
    └── sanggah/                      # Lampiran bukti kendala sanggah (sanggah_{id}_{timestamp}.ext)