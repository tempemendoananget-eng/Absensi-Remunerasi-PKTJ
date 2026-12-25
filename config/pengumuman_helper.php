<?php
/**
 * Helper Pengumuman & Informasi Pegawai — SIAP PKTJ
 */

if (!function_exists('siapkanTabelPengumuman')) {
    function siapkanTabelPengumuman($koneksi) {
        @mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengumuman_pegawai` (
            `id_pengumuman` INT AUTO_INCREMENT PRIMARY KEY,
            `judul` VARCHAR(180) NOT NULL,
            `isi` TEXT NOT NULL,
            `prioritas` ENUM('info','warning','danger') NOT NULL DEFAULT 'info',
            `target_pegawai` VARCHAR(30) NOT NULL DEFAULT 'SEMUA',
            `tanggal_mulai` DATE NOT NULL,
            `tanggal_selesai` DATE DEFAULT NULL,
            `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
            `is_aktif` TINYINT(1) NOT NULL DEFAULT 1,
            `file_lampiran` VARCHAR(255) DEFAULT NULL,
            `link_lampiran` VARCHAR(500) DEFAULT NULL,
            `dibuat_oleh` VARCHAR(100) DEFAULT 'Admin',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_pengumuman_aktif_tgl` (`is_aktif`, `tanggal_mulai`, `tanggal_selesai`)
        )");

        @mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengumuman_dibaca` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `id_pengumuman` INT NOT NULL,
            `id_pegawai` INT NOT NULL,
            `dibaca_pada` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_peng_peg` (`id_pengumuman`, `id_pegawai`)
        )");
    }
}

if (!function_exists('pegawaiCocokTargetPengumuman')) {
    function pegawaiCocokTargetPengumuman(array $pegawai, string $target): bool {
        $t = strtoupper(trim($target));
        if ($t === '' || $t === 'SEMUA') return true;
        $st_kep = strtoupper(trim($pegawai['status_kepegawaian'] ?? 'PNS'));
        $tipe   = strtoupper(trim($pegawai['tipe_kerja'] ?? 'REGULER'));

        if ($t === 'PNS') return in_array($st_kep, ['PNS', 'CPNS'], true);
        if ($t === 'PPPK') return ($st_kep === 'PPPK');
        if ($t === 'BLU') return in_array($st_kep, ['BLU', 'NON-ASN', 'KONTRAK'], true);
        if ($t === 'SHIFT') return ($tipe === 'SHIFT');
        if ($t === 'REGULER') return ($tipe !== 'SHIFT');
        return true;
    }
}

if (!function_exists('ambilPengumumanUntukPegawai')) {
    function ambilPengumumanUntukPegawai($koneksi, array $pegawai, bool $hanya_tayang = true, int $limit = 0): array {
        siapkanTabelPengumuman($koneksi);
        $id_peg = (int)($pegawai['id_pegawai'] ?? 0);
        $today  = date('Y-m-d');

        $where = "p.is_aktif = 1";
        if ($hanya_tayang) {
            $where .= " AND p.tanggal_mulai <= '$today' AND (p.tanggal_selesai IS NULL OR p.tanggal_selesai = '' OR p.tanggal_selesai >= '$today')";
        }

        $sql = "SELECT p.*, IF(d.id IS NULL, 0, 1) AS sudah_dibaca
                FROM pengumuman_pegawai p
                LEFT JOIN pengumuman_dibaca d ON p.id_pengumuman = d.id_pengumuman AND d.id_pegawai = '$id_peg'
                WHERE $where
                ORDER BY p.is_pinned DESC, p.tanggal_mulai DESC, p.id_pengumuman DESC";
        $q = @mysqli_query($koneksi, $sql);
        $hasil = [];
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                if (!pegawaiCocokTargetPengumuman($pegawai, $r['target_pegawai'] ?? 'SEMUA')) {
                    continue;
                }
                $hasil[] = $r;
                if ($limit > 0 && count($hasil) >= $limit) break;
            }
        }
        return $hasil;
    }
}

if (!function_exists('hitungPengumumanBelumDibaca')) {
    function hitungPengumumanBelumDibaca($koneksi, array $pegawai): int {
        $list = ambilPengumumanUntukPegawai($koneksi, $pegawai, true, 0);
        $cnt = 0;
        foreach ($list as $it) {
            if ((int)($it['sudah_dibaca'] ?? 0) === 0) $cnt++;
        }
        return $cnt;
    }
}

if (!function_exists('tandaiPengumumanDibaca')) {
    function tandaiPengumumanDibaca($koneksi, int $id_pengumuman, int $id_pegawai): void {
        if ($id_pengumuman <= 0 || $id_pegawai <= 0) return;
        siapkanTabelPengumuman($koneksi);
        @mysqli_query($koneksi, "INSERT IGNORE INTO pengumuman_dibaca (id_pengumuman, id_pegawai) VALUES ('$id_pengumuman', '$id_pegawai')");
    }
}

if (!function_exists('kirimNotifPengumuman')) {
    function kirimNotifPengumuman($koneksi, int $id_pengumuman, string $judul, string $isi, string $prioritas, string $target): int {
        include_once __DIR__ . '/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        $tipe_n = in_array($prioritas, ['info', 'warning', 'danger'], true) ? $prioritas : 'info';
        $ringkas = trim(preg_replace('/\s+/', ' ', strip_tags($isi)));
        if (strlen($ringkas) > 160) $ringkas = substr($ringkas, 0, 157) . '...';

        $q_peg = @mysqli_query($koneksi, "SELECT id_pegawai, status_kepegawaian, tipe_kerja FROM pegawai WHERE status_akun IS NULL OR status_akun = '' OR status_akun = 'Disetujui'");
        $terkirim = 0;
        if ($q_peg) {
            while ($pg = mysqli_fetch_assoc($q_peg)) {
                if (!pegawaiCocokTargetPengumuman($pg, $target)) continue;
                tambahNotifJikaBelumAda(
                    $koneksi,
                    (int)$pg['id_pegawai'],
                    "pengumuman_{$id_pengumuman}",
                    "Pengumuman: " . $judul,
                    $ringkas,
                    $tipe_n,
                    "pengumuman.php?id={$id_pengumuman}"
                );
                $terkirim++;
            }
        }
        return $terkirim;
    }
}
?>
