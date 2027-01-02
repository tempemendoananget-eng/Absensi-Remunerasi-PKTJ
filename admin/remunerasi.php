<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/apel_upacara_helper.php';
include '../config/tarif_potongan.php';

wajibAksesMenu($koneksi, 'remunerasi');
$tarif_p2    = getTarifPotonganP2($koneksi);
$trf_telat   = $tarif_p2['telat_jam'];
$trf_tk      = $tarif_p2['tk_hari'];
$trf_apel    = $tarif_p2['apel'];
$trf_upacara = $tarif_p2['upacara'];
$is_super_admin = isSuperAdmin($koneksi);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_super_admin) {
    if (isset($_POST['ajax_simpan_baris']) || isset($_POST['ajax_simpan_remun'])) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'msg' => 'Hanya Super Admin yang dapat mengubah data remunerasi.']);
        exit;
    }
    wajibSuperAdminAksi($koneksi, "remunerasi.php");
}
date_default_timezone_set('Asia/Jakarta');

function tambahKolomJikaBelumAda($koneksi, string $tabel, string $kolom, string $definisi): void {
    $cek = mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

// 1. Pastikan seluruh tabel & kolom pendukung SKPK, Bobot Status Kepegawaian, Apel, dan Upacara tersedia
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'tampil_p2_pegawai', "TINYINT(1) NOT NULL DEFAULT 0");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'bobot_default_pns', "DECIMAL(5,2) NOT NULL DEFAULT 100.00");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'bobot_default_cpns', "DECIMAL(5,2) NOT NULL DEFAULT 80.00");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'bobot_default_pppk', "DECIMAL(5,2) NOT NULL DEFAULT 20.00");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'bobot_default_blu', "DECIMAL(5,2) NOT NULL DEFAULT 100.00");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'api_url_ekinerja', "VARCHAR(255) DEFAULT 'https://kinerja.pktj.ac.id/api/rekap_nilai.php'");
tambahKolomJikaBelumAda($koneksi, 'pengaturan', 'api_token_ekinerja', "VARCHAR(255) DEFAULT NULL");

tambahKolomJikaBelumAda($koneksi, 'jabatan', 'kelas_jabatan', "VARCHAR(50) DEFAULT NULL AFTER `nama_jabatan`");
tambahKolomJikaBelumAda($koneksi, 'absensi', 'status_kerja', "VARCHAR(50) DEFAULT NULL");
tambahKolomJikaBelumAda($koneksi, 'pegawai', 'status_kepegawaian', "ENUM('PNS','CPNS','PPPK','BLU') NOT NULL DEFAULT 'PNS'");
tambahKolomJikaBelumAda($koneksi, 'pegawai', 'kategori_pegawai', "ENUM('Tendik','Dosen') NOT NULL DEFAULT 'Tendik'");
tambahKolomJikaBelumAda($koneksi, 'pegawai', 'bobot_pedoman', "DECIMAL(5,2) NOT NULL DEFAULT 100.00");
tambahKolomJikaBelumAda($koneksi, 'pegawai', 'is_tugas_belajar', "TINYINT(1) NOT NULL DEFAULT 0");
tambahKolomJikaBelumAda($koneksi, 'pegawai', 'is_ketua_tim', "TINYINT(1) NOT NULL DEFAULT 0");

siapkanSkemaApelUpacara($koneksi);

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengaturan_remunerasi_periode` (
    `periode` VARCHAR(7) PRIMARY KEY,
    `nomor_sk` VARCHAR(100) DEFAULT 'KP-PKTJ ... Tahun 2026',
    `tanggal_sk` DATE DEFAULT NULL,
    `status_arsip` ENUM('Draft','Diarsipkan') NOT NULL DEFAULT 'Draft',
    `diarsipkan_pada` DATETIME DEFAULT NULL,
    `diarsipkan_oleh` VARCHAR(100) DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `penilaian_remunerasi_pegawai` (
    `id_nilai` INT AUTO_INCREMENT PRIMARY KEY,
    `periode` VARCHAR(7) NOT NULL,
    `id_pegawai` INT NOT NULL,
    `nilai_kinerja` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `pot_disiplin_cuti` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `absen_apel` INT NOT NULL DEFAULT 0,
    `absen_upacara` INT NOT NULL DEFAULT 0,
    `absen_apel_upacara` INT NOT NULL DEFAULT 0,
    `pot_apel_upacara` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `bobot_pedoman_periode` DECIMAL(6,2) DEFAULT NULL,
    `catatan` VARCHAR(255) DEFAULT NULL,
    UNIQUE KEY `uniq_periode_pegawai` (`periode`, `id_pegawai`)
)");
tambahKolomJikaBelumAda($koneksi, 'penilaian_remunerasi_pegawai', 'absen_apel', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAda($koneksi, 'penilaian_remunerasi_pegawai', 'absen_upacara', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAda($koneksi, 'penilaian_remunerasi_pegawai', 'absen_apel_upacara', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAda($koneksi, 'penilaian_remunerasi_pegawai', 'pot_apel_upacara', "DECIMAL(6,2) NOT NULL DEFAULT 0.00");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `arsip_remunerasi` (
    `id_arsip` INT AUTO_INCREMENT PRIMARY KEY,
    `periode` VARCHAR(7) NOT NULL,
    `id_pegawai` INT NOT NULL,
    `nip` VARCHAR(50) NOT NULL,
    `nama_pegawai` VARCHAR(150) NOT NULL,
    `nama_jabatan` VARCHAR(150) NOT NULL,
    `kelas_jabatan` VARCHAR(50) DEFAULT NULL,
    `nilai_kinerja` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `jam_terlambat` INT NOT NULL DEFAULT 0,
    `pot_terlambat` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `pot_disiplin_cuti` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `pot_apel_upacara` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `bobot_pedoman` DECIMAL(6,2) NOT NULL DEFAULT 100.00,
    `persen_capaian_p2` DECIMAL(6,2) NOT NULL DEFAULT 100.00,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_arsip_periode_pegawai` (`periode`, `id_pegawai`)
)");

$q_set = mysqli_query($koneksi, "SELECT * FROM pengaturan LIMIT 1");
$set_tema = ($q_set and mysqli_num_rows($q_set) > 0) ? mysqli_fetch_assoc($q_set) : [];
$tampil_p2_pegawai = (int)($set_tema['tampil_p2_pegawai'] ?? 0);
$bobot_def_pns     = (float)($set_tema['bobot_default_pns'] ?? 100.00);
$bobot_def_cpns    = (float)($set_tema['bobot_default_cpns'] ?? 80.00);
$bobot_def_pppk    = (float)($set_tema['bobot_default_pppk'] ?? 20.00);
$bobot_def_blu     = (float)($set_tema['bobot_default_blu'] ?? 100.00);
$api_url_ekinerja  = $set_tema['api_url_ekinerja'] ?? 'https://kinerja.pktj.ac.id/api/rekap_nilai.php';
$api_tok_ekinerja  = $set_tema['api_token_ekinerja'] ?? '';
$warna_bg = !empty($set_tema['warna_latar']) ? $set_tema['warna_latar'] : (!empty($set_tema['warna_bg']) ? $set_tema['warna_bg'] : '#f8f9fa');

function getBobotDefaultByStatus(string $status_kepegawaian, float $pns, float $cpns, float $pppk, float $blu): float {
    $st = strtoupper(trim($status_kepegawaian));
    if ($st === 'PPPK') return $pppk;
    if ($st === 'CPNS') return $cpns;
    if ($st === 'BLU')  return $blu;
    return $pns;
}

$periode = $_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $periode)) {
    $periode = date('Y-m');
}
[$tahun_sel, $bulan_sel] = explode('-', $periode);
$tahun_num = (int)$tahun_sel;
$bulan_num = (int)$bulan_sel;
$periode_esc = mysqli_real_escape_string($koneksi, $periode);

$q_cek_arsip = mysqli_query($koneksi, "SELECT * FROM pengaturan_remunerasi_periode WHERE periode='$periode_esc' LIMIT 1");
$cfg = ($q_cek_arsip and mysqli_num_rows($q_cek_arsip) > 0) ? mysqli_fetch_assoc($q_cek_arsip) : [
    'nomor_sk'        => 'KP-PKTJ ... Tahun ' . $tahun_sel,
    'tanggal_sk'      => date('Y-m-d'),
    'status_arsip'    => 'Draft',
    'diarsipkan_pada' => null,
    'diarsipkan_oleh' => null
];
$is_period_archived = (($cfg['status_arsip'] ?? 'Draft') === 'Diarsipkan');
$is_archived = $is_period_archived || !$is_super_admin;

// Simpan Pengaturan Tarif Potongan P2 (%) Dinamis (berlaku ke seluruh rekap & portal pegawai)
if (isset($_POST['simpan_tarif_potongan'])) {
    $new_trf_telat = min(100, max(0, (float)str_replace(',', '.', $_POST['tarif_pot_telat_jam'] ?? '0.50')));
    $new_trf_tk    = min(100, max(0, (float)str_replace(',', '.', $_POST['tarif_pot_tk_hari'] ?? '4.50')));
    $new_trf_apel  = min(100, max(0, (float)str_replace(',', '.', $_POST['tarif_pot_apel'] ?? '0.50')));
    $new_trf_upc   = min(100, max(0, (float)str_replace(',', '.', $_POST['tarif_pot_upacara'] ?? '1.00')));

    $cek_row_tf = mysqli_query($koneksi, "SELECT id FROM pengaturan WHERE id=1 LIMIT 1");
    if ($cek_row_tf && mysqli_num_rows($cek_row_tf) > 0) {
        mysqli_query($koneksi, "UPDATE pengaturan SET
            tarif_pot_telat_jam='$new_trf_telat',
            tarif_pot_tk_hari='$new_trf_tk',
            tarif_pot_apel='$new_trf_apel',
            tarif_pot_upacara='$new_trf_upc'
            WHERE id=1");
    } else {
        mysqli_query($koneksi, "INSERT INTO pengaturan (id, tarif_pot_telat_jam, tarif_pot_tk_hari, tarif_pot_apel, tarif_pot_upacara)
            VALUES (1, '$new_trf_telat', '$new_trf_tk', '$new_trf_apel', '$new_trf_upc')");
    }
    $_SESSION['flash_sukses'] = "Pengaturan tarif potongan P2 berhasil diperbarui (Telat/PC: <b>" . number_format($new_trf_telat, 2, ',', '.') . "%/jam</b>, TK: <b>" . number_format($new_trf_tk, 2, ',', '.') . "%/hr</b>, Apel: <b>" . number_format($new_trf_apel, 2, ',', '.') . "%</b>, Upacara: <b>" . number_format($new_trf_upc, 2, ',', '.') . "%</b>). Seluruh menu otomatis menyesuaikan.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Simpan Settingan Bobot Pedoman per Status Pegawai (PNS = 100%, PPPK = 20%, dll.)
if (isset($_POST['simpan_setting_bobot']) && !$is_archived) {
    $new_pns  = min(100, max(0, (float)($_POST['bobot_default_pns'] ?? 100)));
    $new_cpns = min(100, max(0, (float)($_POST['bobot_default_cpns'] ?? 80)));
    $new_pppk = min(100, max(0, (float)($_POST['bobot_default_pppk'] ?? 20)));
    $new_blu  = min(100, max(0, (float)($_POST['bobot_default_blu'] ?? 100)));
    $terapkan_semua = isset($_POST['terapkan_ke_periode_ini']) ? 1 : 0;

    $cek_row_pg = mysqli_query($koneksi, "SELECT id FROM pengaturan WHERE id=1 LIMIT 1");
    if ($cek_row_pg and mysqli_num_rows($cek_row_pg) > 0) {
        mysqli_query($koneksi, "UPDATE pengaturan SET 
            bobot_default_pns='$new_pns',
            bobot_default_cpns='$new_cpns',
            bobot_default_pppk='$new_pppk',
            bobot_default_blu='$new_blu'
            WHERE id=1");
    } else {
        mysqli_query($koneksi, "INSERT INTO pengaturan (id, bobot_default_pns, bobot_default_cpns, bobot_default_pppk, bobot_default_blu)
                                VALUES (1, '$new_pns', '$new_cpns', '$new_pppk', '$new_blu')");
    }

    // Perbarui master bobot_pedoman di tabel pegawai sesuai status_kepegawaian
    mysqli_query($koneksi, "UPDATE pegawai SET bobot_pedoman = CASE 
        WHEN status_kepegawaian = 'PPPK' THEN '$new_pppk'
        WHEN status_kepegawaian = 'CPNS' THEN '$new_cpns'
        WHEN status_kepegawaian = 'BLU'  THEN '$new_blu'
        ELSE '$new_pns'
    END");

    if ($terapkan_semua === 1) {
        $qp_all = mysqli_query($koneksi, "SELECT id_pegawai, status_kepegawaian, is_tugas_belajar FROM pegawai");
        if ($qp_all) {
            while ($rp = mysqli_fetch_assoc($qp_all)) {
                $idp = (int)$rp['id_pegawai'];
                $b_val = ((int)($rp['is_tugas_belajar'] ?? 0) === 1)
                    ? 100.00
                    : getBobotDefaultByStatus($rp['status_kepegawaian'] ?? 'PNS', $new_pns, $new_cpns, $new_pppk, $new_blu);

                mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai (periode, id_pegawai, bobot_pedoman_periode)
                                        VALUES ('$periode_esc', '$idp', '$b_val')
                                        ON DUPLICATE KEY UPDATE bobot_pedoman_periode='$b_val'");
            }
        }
        $_SESSION['flash_sukses'] = "Settingan bobot (<b>PNS: {$new_pns}%</b>, <b>PPPK: {$new_pppk}%</b>) berhasil disimpan dan diterapkan ke seluruh pegawai pada periode <b>$periode</b>.";
    } else {
        $_SESSION['flash_sukses'] = "Settingan default bobot pedoman (<b>PNS: {$new_pns}%</b>, <b>PPPK: {$new_pppk}%</b>) berhasil disimpan.";
    }

    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Tarik Nilai Kinerja Otomatis via API kinerja.pktj.ac.id
if (isset($_POST['tarik_api_ekinerja']) && !$is_archived) {
    $url_api   = trim($_POST['api_url_ekinerja'] ?? $api_url_ekinerja);
    $token_api = trim($_POST['api_token_ekinerja'] ?? $api_tok_ekinerja);

    $url_esc = mysqli_real_escape_string($koneksi, $url_api);
    $tok_esc = mysqli_real_escape_string($koneksi, $token_api);
    mysqli_query($koneksi, "UPDATE pengaturan SET api_url_ekinerja='$url_esc', api_token_ekinerja='$tok_esc' WHERE id=1");

    if ($url_api === '' || !function_exists('curl_init')) {
        $_SESSION['flash_error'] = "URL API E-Kinerja kosong atau ekstensi PHP cURL belum aktif di server.";
    } else {
        $sep = (strpos($url_api, '?') !== false) ? '&' : '?';
        $endpoint = $url_api . $sep . "bulan=" . urlencode($bulan_sel) . "&tahun=" . urlencode($tahun_sel);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        if ($token_api !== '') {
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer " . $token_api,
                "Accept: application/json"
            ]);
        }
        $resp = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $http_code >= 400) {
            $_SESSION['flash_error'] = "Gagal terhubung ke API E-Kinerja (HTTP $http_code). " . htmlspecialchars($curl_err) . " — Gunakan opsi <b>Upload Export CSV/Excel E-Kinerja</b> jika API belum dibuka.";
        } else {
            $json = json_decode($resp, true);
            $rows_api = $json['data'] ?? (is_array($json) ? $json : []);
            $jml_sync = 0;

            foreach ($rows_api as $item) {
                $nip_item = trim((string)($item['nip'] ?? ($item['NIP'] ?? '')));
                $val_item = $item['nilai_kinerja'] ?? ($item['nilai'] ?? ($item['skor'] ?? null));
                if ($nip_item === '' || $val_item === null) continue;

                $nip_safe = mysqli_real_escape_string($koneksi, preg_replace('/\s+/', '', $nip_item));
                $qp = mysqli_query($koneksi, "SELECT id_pegawai, kategori_pegawai, status_kepegawaian, bobot_pedoman FROM pegawai WHERE REPLACE(nip, ' ', '')='$nip_safe' LIMIT 1");
                if ($qp && $rp = mysqli_fetch_assoc($qp)) {
                    $id_p = (int)$rp['id_pegawai'];
                    $max_plafon = (($rp['kategori_pegawai'] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
                    $n_kin = min($max_plafon, max(0, (float)str_replace(',', '.', (string)$val_item)));
                    $b_def = getBobotDefaultByStatus($rp['status_kepegawaian'] ?? 'PNS', $bobot_def_pns, $bobot_def_cpns, $bobot_def_pppk, $bobot_def_blu);

                    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                            (periode, id_pegawai, nilai_kinerja, bobot_pedoman_periode)
                                            VALUES ('$periode_esc', '$id_p', '$n_kin', '$b_def')
                                            ON DUPLICATE KEY UPDATE
                                                nilai_kinerja='$n_kin',
                                                bobot_pedoman_periode=COALESCE(bobot_pedoman_periode, '$b_def')");
                    $jml_sync++;
                }
            }
            $_SESSION['flash_sukses'] = "Sinkronisasi dari <b>kinerja.pktj.ac.id</b> selesai: <b>$jml_sync pegawai</b> berhasil diperbarui.";
        }
    }
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// 2. Unduh Template CSV Input Massal
if (isset($_GET['download_template_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=Template_Input_SKPK_{$periode}.csv");
    $out = fopen('php://output', 'w');
    fputcsv($out, ['NIP', 'NAMA_PEGAWAI', 'STATUS_KEPEGAWAIAN', 'NILAI_KINERJA_PERSEN', 'POT_DISIPLIN_CUTI_PERSEN', 'ABSEN_APEL_0.5%', 'ABSEN_UPACARA_1%', 'BOBOT_PEDOMAN_PERSEN']);

    $q_tpl = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nip, p.nama, p.status_kepegawaian, p.bobot_pedoman, n.nilai_kinerja, n.pot_disiplin_cuti, n.absen_apel, n.absen_upacara, n.bobot_pedoman_periode
                                     FROM pegawai p
                                     LEFT JOIN penilaian_remunerasi_pegawai n ON p.id_pegawai = n.id_pegawai AND n.periode = '$periode_esc'
                                     ORDER BY p.nama ASC");
    if ($q_tpl) {
        while ($rt = mysqli_fetch_assoc($q_tpl)) {
            $st_kep = $rt['status_kepegawaian'] ?? 'PNS';
            $b_def  = getBobotDefaultByStatus($st_kep, $bobot_def_pns, $bobot_def_cpns, $bobot_def_pppk, $bobot_def_blu);
            $b_out  = ($rt['bobot_pedoman_periode'] !== null) ? $rt['bobot_pedoman_periode'] : $b_def;

            fputcsv($out, [
                $rt['nip'],
                $rt['nama'],
                $st_kep,
                $rt['nilai_kinerja'] ?? '0.00',
                $rt['pot_disiplin_cuti'] ?? '0.00',
                $rt['absen_apel'] ?? '0',
                $rt['absen_upacara'] ?? '0',
                $b_out
            ]);
        }
    }
    fclose($out);
    exit;
}

// 3. Proses Import Massal CSV (Mendukung format Template SIAP PKTJ maupun Export CSV dari kinerja.pktj.ac.id)
if (isset($_POST['import_csv_skpk']) && !$is_archived) {
    if (!empty($_FILES['file_csv']['tmp_name'])) {
        $handle = fopen($_FILES['file_csv']['tmp_name'], 'r');
        $row_idx = 0;
        $berhasil = 0;
        $first_line = fgets($handle);
        $delim = (substr_count($first_line, ';') > substr_count($first_line, ',')) ? ';' : ',';
        rewind($handle);

        $idx_nip = 0;
        $idx_kin = 3;
        $idx_dis = 4;
        $idx_ap  = 5;
        $idx_up  = 6;
        $idx_bob = 7;
        $mode_ekinerja_saja = false;

        while (($data = fgetcsv($handle, 2000, $delim)) !== false) {
            $row_idx++;
            if ($row_idx === 1) {
                foreach ($data as $ci => $col_name) {
                    $cn = strtolower(trim(preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $col_name)));
                    if (strpos($cn, 'nip') !== false) $idx_nip = $ci;
                    elseif (strpos($cn, 'kinerja') !== false || strpos($cn, 'nilai') !== false || strpos($cn, 'capaian') !== false) $idx_kin = $ci;
                    elseif (strpos($cn, 'disiplin') !== false || strpos($cn, 'cuti') !== false) $idx_dis = $ci;
                    elseif (strpos($cn, 'apel') !== false) $idx_ap = $ci;
                    elseif (strpos($cn, 'upacara') !== false) $idx_up = $ci;
                    elseif (strpos($cn, 'bobot') !== false) $idx_bob = $ci;
                }
                if (count($data) <= 4) {
                    $mode_ekinerja_saja = true;
                }
                continue;
            }

            $nip_csv = trim(preg_replace('/[^0-9]/', '', (string)($data[$idx_nip] ?? '')));
            if ($nip_csv === '') continue;

            $nip_safe = mysqli_real_escape_string($koneksi, $nip_csv);
            $qp = mysqli_query($koneksi, "SELECT id_pegawai, kategori_pegawai, status_kepegawaian FROM pegawai WHERE REPLACE(nip, ' ', '')='$nip_safe' LIMIT 1");
            if ($qp && $rp = mysqli_fetch_assoc($qp)) {
                $id_p = (int)$rp['id_pegawai'];
                $max_plafon = (($rp['kategori_pegawai'] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
                $b_def = getBobotDefaultByStatus($rp['status_kepegawaian'] ?? 'PNS', $bobot_def_pns, $bobot_def_cpns, $bobot_def_pppk, $bobot_def_blu);

                $n_kin = min($max_plafon, max(0, (float)str_replace(',', '.', $data[$idx_kin] ?? 100)));

                if ($mode_ekinerja_saja) {
                    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                            (periode, id_pegawai, nilai_kinerja, bobot_pedoman_periode)
                                            VALUES ('$periode_esc', '$id_p', '$n_kin', '$b_def')
                                            ON DUPLICATE KEY UPDATE
                                                nilai_kinerja='$n_kin',
                                                bobot_pedoman_periode=COALESCE(bobot_pedoman_periode, '$b_def')");
                } else {
                    $p_dis = min(100, max(0, (float)str_replace(',', '.', $data[$idx_dis] ?? 0)));
                    $j_ap  = max(0, (int)($data[$idx_ap] ?? 0));
                    $j_up  = max(0, (int)($data[$idx_up] ?? 0));
                    $j_tot = $j_ap + $j_up;
                    $p_au  = round(($j_ap * $trf_apel) + ($j_up * $trf_upacara), 2);
                    $b_ped = isset($data[$idx_bob]) && $data[$idx_bob] !== ''
                        ? min(100, max(0, (float)str_replace(',', '.', $data[$idx_bob])))
                        : $b_def;

                    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                            (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara, bobot_pedoman_periode)
                                            VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$j_ap', '$j_up', '$j_tot', '$p_au', '$b_ped')
                                            ON DUPLICATE KEY UPDATE
                                                nilai_kinerja='$n_kin',
                                                pot_disiplin_cuti='$p_dis',
                                                absen_apel='$j_ap',
                                                absen_upacara='$j_up',
                                                absen_apel_upacara='$j_tot',
                                                pot_apel_upacara='$p_au',
                                                bobot_pedoman_periode='$b_ped'");
                }
                $berhasil++;
            }
        }
        fclose($handle);
        $_SESSION['flash_sukses'] = "Import massal berhasil memperbarui data penilaian untuk <b>$berhasil pegawai</b>.";
    } else {
        $_SESSION['flash_error'] = "Pilih file CSV terlebih dahulu.";
    }
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Toggle Izin Tampil Pengurang P2 di Portal Pegawai
if (isset($_POST['toggle_p2_pegawai'])) {
    $nilai_baru = ((int)($_POST['nilai_tampil_p2'] ?? 0) === 1) ? 1 : 0;
    $cek_row_pg = mysqli_query($koneksi, "SELECT id FROM pengaturan WHERE id=1 LIMIT 1");
    if ($cek_row_pg and mysqli_num_rows($cek_row_pg) > 0) {
        mysqli_query($koneksi, "UPDATE pengaturan SET tampil_p2_pegawai='$nilai_baru' WHERE id=1");
    } else {
        mysqli_query($koneksi, "INSERT INTO pengaturan (id, tampil_p2_pegawai) VALUES (1, '$nilai_baru')");
    }
    $_SESSION['flash_sukses'] = ($nilai_baru === 1)
        ? "Tampilan Pengurang P2 pada Portal Pegawai berhasil <b>DIBUKA</b>."
        : "Tampilan Pengurang P2 pada Portal Pegawai berhasil <b>DITUTUP</b>.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Simpan Nomor & Tanggal SKPK
if (isset($_POST['simpan_meta_sk']) && !$is_archived) {
    $no_sk  = mysqli_real_escape_string($koneksi, trim($_POST['nomor_sk'] ?? ''));
    $tgl_sk = mysqli_real_escape_string($koneksi, $_POST['tanggal_sk'] ?? date('Y-m-d'));
    mysqli_query($koneksi, "INSERT INTO pengaturan_remunerasi_periode (periode, nomor_sk, tanggal_sk, status_arsip)
                            VALUES ('$periode_esc', '$no_sk', '$tgl_sk', 'Draft')
                            ON DUPLICATE KEY UPDATE nomor_sk='$no_sk', tanggal_sk='$tgl_sk'");
    $_SESSION['flash_sukses'] = "Nomor & Tanggal SKPK periode <b>$periode</b> berhasil disimpan.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Buka Kunci Arsip
if (isset($_POST['buka_arsip'])) {
    mysqli_query($koneksi, "UPDATE pengaturan_remunerasi_periode SET status_arsip='Draft', diarsipkan_pada=NULL, diarsipkan_oleh=NULL WHERE periode='$periode_esc'");
    $_SESSION['flash_sukses'] = "Arsip SKPK periode <b>$periode</b> dibuka kembali ke mode <b>Draft</b>.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// Endpoint AJAX Auto-Save per Baris SKPK
if (isset($_POST['ajax_autosave_skpk']) && !$is_archived) {
    header('Content-Type: application/json; charset=UTF-8');
    $id_p = (int)($_POST['id_pegawai'] ?? 0);
    if ($id_p <= 0) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $max_plafon = (($_POST['kategori'] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
    $n_kin = min($max_plafon, max(0, (float)($_POST['nilai_kinerja'] ?? 0)));
    $p_dis = min(100, max(0, (float)($_POST['pot_disiplin_cuti'] ?? 0)));
    $j_ap  = max(0, (int)($_POST['absen_apel'] ?? 0));
    $j_up  = max(0, (int)($_POST['absen_upacara'] ?? 0));
    $j_tot = $j_ap + $j_up;
    $p_au  = round(($j_ap * $trf_apel) + ($j_up * $trf_upacara), 2);
    $b_ped = min(100, max(0, (float)($_POST['bobot_pedoman_periode'] ?? 100)));

    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                            (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara, bobot_pedoman_periode)
                            VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$j_ap', '$j_up', '$j_tot', '$p_au', '$b_ped')
                            ON DUPLICATE KEY UPDATE
                                nilai_kinerja='$n_kin',
                                pot_disiplin_cuti='$p_dis',
                                absen_apel='$j_ap',
                                absen_upacara='$j_up',
                                absen_apel_upacara='$j_tot',
                                pot_apel_upacara='$p_au',
                                bobot_pedoman_periode='$b_ped'");
    echo json_encode(['ok' => true, 'waktu' => date('H:i:s')]);
    exit;
}

// Simpan Input Manual dari Tabel
if (isset($_POST['simpan_nilai_skpk']) && !$is_archived) {
    $kin_arr    = $_POST['nilai_kinerja'] ?? [];
    $dis_arr    = $_POST['pot_disiplin_cuti'] ?? [];
    $apel_arr   = $_POST['absen_apel'] ?? [];
    $upc_arr    = $_POST['absen_upacara'] ?? [];
    $bobot_arr  = $_POST['bobot_pedoman_periode'] ?? [];
    $kat_arr    = $_POST['kategori_pegawai_hidden'] ?? [];

    foreach ($kin_arr as $id_peg_raw => $n_kin_raw) {
        $id_p = (int)$id_peg_raw;
        $max_plafon = (($kat_arr[$id_peg_raw] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
        $n_kin = min($max_plafon, max(0, (float)$n_kin_raw));
        $p_dis = min(100, max(0, (float)($dis_arr[$id_peg_raw] ?? 0)));
        $j_ap  = max(0, (int)($apel_arr[$id_peg_raw] ?? 0));
        $j_up  = max(0, (int)($upc_arr[$id_peg_raw] ?? 0));
        $j_tot = $j_ap + $j_up;
        $p_au  = round(($j_ap * $trf_apel) + ($j_up * $trf_upacara), 2);
        $b_ped = min(100, max(0, (float)($bobot_arr[$id_peg_raw] ?? 100)));

        mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara, bobot_pedoman_periode)
                                VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$j_ap', '$j_up', '$j_tot', '$p_au', '$b_ped')
                                ON DUPLICATE KEY UPDATE
                                    nilai_kinerja='$n_kin',
                                    pot_disiplin_cuti='$p_dis',
                                    absen_apel='$j_ap',
                                    absen_upacara='$j_up',
                                    absen_apel_upacara='$j_tot',
                                    pot_apel_upacara='$p_au',
                                    bobot_pedoman_periode='$b_ped'");
    }
    $_SESSION['flash_sukses'] = "Perubahan Nilai Kinerja & Unsur Pengurang SKPK berhasil disimpan.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

// 4. Sinkronisasi Otomatis Jadwal & Log Finger/Web Apel (0,5%) + Upacara (1,0%)
$set_au_rem = getPengaturanApelUpacara($koneksi);
$metode_global_rem = $set_au_rem['metode_absen'];
$jadwal_au_list = [];
$q_jad_au = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$periode_esc' ORDER BY tanggal ASC");
if ($q_jad_au) {
    while ($rj = mysqli_fetch_assoc($q_jad_au)) {
        $jadwal_au_list[] = $rj;
    }
}
$jml_jadwal_apel    = 0;
$jml_jadwal_upacara = 0;
foreach ($jadwal_au_list as $j_item) {
    if ($j_item['jenis'] === 'Upacara') $jml_jadwal_upacara++;
    else $jml_jadwal_apel++;
}

$override_au_map = [];
$absensi_au_map  = [];
$libur_shift_rem_map = [];
if (!empty($jadwal_au_list)) {
    $ids_j_str = implode(',', array_column($jadwal_au_list, 'id_jadwal'));
    $q_ov_au = mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_jadwal IN ($ids_j_str)");
    if ($q_ov_au) {
        while ($rov = mysqli_fetch_assoc($q_ov_au)) {
            $override_au_map[(int)$rov['id_jadwal']][(int)$rov['id_pegawai']] = $rov;
        }
    }

    $tgl_au_in = "'" . implode("','", array_unique(array_column($jadwal_au_list, 'tanggal'))) . "'";
    $q_ab_au = mysqli_query($koneksi, "SELECT * FROM absensi WHERE tanggal IN ($tgl_au_in) AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))");
    if ($q_ab_au) {
        while ($rab = mysqli_fetch_assoc($q_ab_au)) {
            $absensi_au_map[$rab['tanggal']][(int)$rab['id_pegawai']] = $rab;
        }
    }
    $q_ls_r1 = @mysqli_query($koneksi, "SELECT id_pegawai, tanggal FROM jadwal_shift_pegawai WHERE is_libur=1 AND tanggal IN ($tgl_au_in)");
    if ($q_ls_r1) {
        while ($rlr1 = mysqli_fetch_assoc($q_ls_r1)) $libur_shift_rem_map[$rlr1['tanggal']][(int)$rlr1['id_pegawai']] = true;
    }
    $q_ls_r2 = @mysqli_query($koneksi, "SELECT id_pegawai, tanggal FROM jadwal_libur_shift WHERE tanggal IN ($tgl_au_in)");
    if ($q_ls_r2) {
        while ($rlr2 = mysqli_fetch_assoc($q_ls_r2)) $libur_shift_rem_map[$rlr2['tanggal']][(int)$rlr2['id_pegawai']] = true;
    }
}

$nilai_map = [];
$q_np = mysqli_query($koneksi, "SELECT * FROM penilaian_remunerasi_pegawai WHERE periode='$periode_esc'");
if ($q_np) {
    while ($rn = mysqli_fetch_assoc($q_np)) {
        $nilai_map[(int)$rn['id_pegawai']] = $rn;
    }
}

// Standar Jam Kerja BLU
$jam_masuk_std  = '07:30:00';
$jam_pulang_std = '16:00:00';
$jam_masuk_jum  = '07:30:00';
$jam_pulang_jum = '16:30:00';
$kat_blu_std    = ((int)($set_tema['mode_ramadhan'] ?? 0) === 1) ? 'Ramadhan' : 'Normal';

$q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_blu_std' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jk or mysqli_num_rows($q_jk) == 0) {
    $q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja LIMIT 1");
}
if ($q_jk and mysqli_num_rows($q_jk) > 0) {
    $jk = mysqli_fetch_assoc($q_jk);
    $jam_masuk_std  = $jk['jam_masuk_senin_kamis']  ?? ($jk['jam_masuk_sen_kam']  ?? ($jk['jam_masuk']  ?? '07:30:00'));
    $jam_pulang_std = $jk['jam_pulang_senin_kamis'] ?? ($jk['jam_pulang_sen_kam'] ?? ($jk['jam_pulang'] ?? '16:00:00'));
    $jam_masuk_jum  = !empty($jk['jam_masuk_jumat'])  ? $jk['jam_masuk_jumat']  : $jam_masuk_std;
    $jam_pulang_jum = !empty($jk['jam_pulang_jumat']) ? $jk['jam_pulang_jumat'] : $jam_pulang_std;
    $tol_std_rem    = (int)($jk['toleransi_telat'] ?? ($jk['toleransi'] ?? 0)) * 60;
} else {
    $tol_std_rem = 0;
}

$jk_wfa_rem = null;
$q_wfa_rem = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_wfa_rem && mysqli_num_rows($q_wfa_rem) > 0) {
    $jk_wfa_rem = mysqli_fetch_assoc($q_wfa_rem);
}

include_once '../config/jadwal_shift_helper.php';
$peta_sh_rem          = muatPetaJadwalShift($koneksi, "tanggal LIKE '$periode_esc%'");
$map_jadwal_shift_rem = $peta_sh_rem['kerja'];
$map_libur_shift_rem  = $peta_sh_rem['libur'];

$map_hl_blu = [];
$q_hl_blu = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal LIKE '$periode_esc%'");
if ($q_hl_blu) {
    while ($rhl_b = mysqli_fetch_assoc($q_hl_blu)) {
        $map_hl_blu[$rhl_b['tanggal']] = true;
    }
}

$jumlah_hari_bulan  = cal_days_in_month(CAL_GREGORIAN, $bulan_num, $tahun_num);
$batas_tgl_hitung   = ($periode === date('Y-m')) ? date('Y-m-d') : sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $jumlah_hari_bulan);
$hari_kerja_standar = 0;
for ($d = 1; $d <= $jumlah_hari_bulan; $d++) {
    $tgl_cek = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
    if ($tgl_cek > $batas_tgl_hitung) break;
    if (date('N', strtotime($tgl_cek)) <= 5 and !isset($map_hl_blu[$tgl_cek])) {
        $hari_kerja_standar++;
    }
}
$detik_per_hari_std = ($kat_blu_std === 'Ramadhan') ? 23400 : 27000;

$hasil_skpk = [];
$sql_scope_remun = sqlFilterUnitPegawai($koneksi, 'p');

if ($is_period_archived) {
    $q_ars = mysqli_query($koneksi, "SELECT a.* FROM arsip_remunerasi a LEFT JOIN pegawai p ON a.id_pegawai = p.id_pegawai WHERE a.periode='$periode_esc' $sql_scope_remun ORDER BY a.nama_pegawai ASC");
    if ($q_ars) {
        while ($ra = mysqli_fetch_assoc($q_ars)) {
            $hasil_skpk[] = [
                'id_pegawai'         => (int)$ra['id_pegawai'],
                'nama'               => $ra['nama_pegawai'],
                'nip'                => $ra['nip'],
                'jabatan'            => $ra['nama_jabatan'],
                'kelas_jabatan'      => $ra['kelas_jabatan'] ?? '-',
                'status_kepegawaian' => 'PNS',
                'kategori_pegawai'   => 'Tendik',
                'is_tugas_belajar'   => 0,
                'nilai_kinerja'      => (float)$ra['nilai_kinerja'],
                'jam_terlambat'      => (int)$ra['jam_terlambat'],
                'pot_terlambat'      => (float)$ra['pot_terlambat'],
                'pot_disiplin_cuti'  => (float)$ra['pot_disiplin_cuti'],
                'absen_apel'         => 0,
                'absen_upacara'      => 0,
                'pot_apel_upacara'   => (float)$ra['pot_apel_upacara'],
                'bobot_pedoman'      => (float)$ra['bobot_pedoman'],
                'persen_capaian_p2'  => (float)$ra['persen_capaian_p2']
            ];
        }
    }
} else {
    $q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, j.kelas_jabatan 
                                     FROM pegawai p 
                                     LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
                                     WHERE 1=1 $sql_scope_remun 
                                     ORDER BY p.nama ASC");
    if ($q_peg) {
        while ($p = mysqli_fetch_assoc($q_peg)) {
            $id_p     = (int)$p['id_pegawai'];
            $is_tubel = (int)($p['is_tugas_belajar'] ?? 0) === 1;
            $is_katim = (int)($p['is_ketua_tim'] ?? 0) === 1;
            $kat_peg  = $p['kategori_pegawai'] ?? 'Tendik';
            $st_kep   = $p['status_kepegawaian'] ?? 'PNS';
            $kelas_jab = $is_tubel ? '7' : ($is_katim ? '12' : ($p['kelas_jabatan'] ?? '-'));

            $q_abs = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_p' AND tanggal LIKE '$periode_esc%' AND tanggal <= '$batas_tgl_hitung' AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))");
            $wfo = 0; $wfh = 0; $dd = 0; $dl = 0; $cuti = 0; $sakit = 0;
            $detik_telat_pc = 0;
            $tgl_valid_rem  = [];

            if ($q_abs) {
                while ($a = mysqli_fetch_assoc($q_abs)) {
                    $st = !empty($a['status_kerja']) ? $a['status_kerja'] : ($a['status'] ?? '');
                    $hari_abs = date('N', strtotime($a['tanggal']));
                    $sh_rem   = $map_jadwal_shift_rem[$id_p][$a['tanggal']] ?? null;
                    if ($sh_rem) {
                        $jm_target = ($hari_abs == 5 && !empty($sh_rem['jam_masuk_jumat'])) ? $sh_rem['jam_masuk_jumat'] : $sh_rem['jam_masuk_sen_kam'];
                        $jp_target = ($hari_abs == 5 && !empty($sh_rem['jam_pulang_jumat'])) ? $sh_rem['jam_pulang_jumat'] : $sh_rem['jam_pulang_sen_kam'];
                        $tol_rem_d = ((int)($sh_rem['toleransi_telat'] ?? ($sh_rem['toleransi'] ?? 0))) * 60;
                    } elseif (in_array($st, ['WFH', 'WFA']) && $jk_wfa_rem !== null) {
                        $wfa_jms   = $jk_wfa_rem['jam_masuk_senin_kamis'] ?? ($jk_wfa_rem['jam_masuk_sen_kam'] ?? ($jk_wfa_rem['jam_masuk'] ?? $jam_masuk_std));
                        $wfa_jps   = $jk_wfa_rem['jam_pulang_senin_kamis'] ?? ($jk_wfa_rem['jam_pulang_sen_kam'] ?? ($jk_wfa_rem['jam_pulang'] ?? $jam_pulang_std));
                        $jm_target = ($hari_abs == 5 && !empty($jk_wfa_rem['jam_masuk_jumat'])) ? $jk_wfa_rem['jam_masuk_jumat'] : $wfa_jms;
                        $jp_target = ($hari_abs == 5 && !empty($jk_wfa_rem['jam_pulang_jumat'])) ? $jk_wfa_rem['jam_pulang_jumat'] : $wfa_jps;
                        $tol_rem_d = ((int)($jk_wfa_rem['toleransi_telat'] ?? ($jk_wfa_rem['toleransi'] ?? 0))) * 60;
                    } else {
                        $jm_target = ($hari_abs == 5) ? $jam_masuk_jum : $jam_masuk_std;
                        $jp_target = ($hari_abs == 5) ? $jam_pulang_jum : $jam_pulang_std;
                        $tol_rem_d = $tol_std_rem;
                    }

                    if ($st == 'WFO' or $st == 'Hadir') { $wfo++; $tgl_valid_rem[$a['tanggal']] = true; }
                    elseif ($st == 'WFH' or $st == 'WFA') {
                        if (!empty($a['jam_masuk'])) { $wfh++; $tgl_valid_rem[$a['tanggal']] = true; }
                    }
                    elseif ($st == 'Dinas Dalam') { $dd++; $tgl_valid_rem[$a['tanggal']] = true; }
                    elseif ($st == 'Dinas Luar') { $dl++; $tgl_valid_rem[$a['tanggal']] = true; }
                    elseif ($st == 'Cuti' or $st == 'Izin') { $cuti++; $tgl_valid_rem[$a['tanggal']] = true; }
                    elseif ($st == 'Sakit') { $sakit++; $tgl_valid_rem[$a['tanggal']] = true; }

                    if ($st == 'WFO' or $st == 'Hadir' or (in_array($st, ['WFH', 'WFA']) && !empty($a['jam_masuk']))) {
                        $batas_m_rem = strtotime($jm_target) + $tol_rem_d;
                        if (!empty($a['jam_masuk']) and strtotime($a['jam_masuk']) > $batas_m_rem) {
                            $detik_telat_pc += (strtotime($a['jam_masuk']) - $batas_m_rem);
                        }
                        $jam_keluar_val = !empty($a['jam_keluar']) ? $a['jam_keluar'] : ($a['jam_pulang'] ?? '');
                        $is_lh_rem = ($sh_rem && ((int)($sh_rem['lintas_hari'] ?? 0) === 1 || strtotime($jp_target) < strtotime($jm_target)));
                        if (!empty($jam_keluar_val) && !$is_lh_rem && strtotime($jam_keluar_val) < strtotime($jp_target)) {
                            $detik_telat_pc += (strtotime($jp_target) - strtotime($jam_keluar_val));
                        }
                    }
                }
            }

            $res_hk_rem = hitungHariWajibDanTkPegawai($tahun_num, $bulan_num, $batas_tgl_hitung, $p['tipe_kerja'] ?? 'Reguler', $id_p, $map_hl_blu, $map_libur_shift_rem, $map_jadwal_shift_rem, $tgl_valid_rem);
            $h_total    = $wfo + $wfh + $dd + $dl;
            $tk         = $is_tubel ? 0 : $res_hk_rem['tk'];

            $jam_terlambat = ($is_tubel || $detik_telat_pc < 3600) ? 0 : (int)floor($detik_telat_pc / 3600);
            $pot_terlambat = $is_tubel ? 0.00 : round(($jam_terlambat * $trf_telat) + ($tk * $trf_tk), 2);

            $saved = $nilai_map[$id_p] ?? null;

            if (!empty($jadwal_au_list)) {
                $auto_absen_apel    = 0;
                $auto_absen_upacara = 0;

                if (!$is_tubel) {
                    foreach ($jadwal_au_list as $j_au) {
                        $id_j  = (int)$j_au['id_jadwal'];
                        $tgl_j = $j_au['tanggal'];
                        if ($tgl_j > $batas_tgl_hitung) continue;

                        $jns_j = $j_au['jenis'];
                        $bts_j = $j_au['batas_jam_finger'] ?: '08:15:00';
                        $ov_row_rem = $override_au_map[$id_j][$id_p] ?? null;
                        $ab_j       = $absensi_au_map[$tgl_j][$id_p] ?? null;
                        $is_lsh_rem = isset($libur_shift_rem_map[$tgl_j][$id_p]) || isset($map_libur_shift_rem[$id_p][$tgl_j]);
                        $jm_sh_rem  = ambilJamMasukShiftTanggal($map_jadwal_shift_rem, $id_p, $tgl_j);
                        $eval_rem   = evaluasiKehadiranApelUpacara($j_au, $ov_row_rem, $ab_j, $metode_global_rem, $is_tubel, null, $is_lsh_rem, $jm_sh_rem);
                        $is_potong_au = $eval_rem['is_potong'];

                        if ($is_potong_au) {
                            if ($jns_j === 'Upacara') $auto_absen_upacara++;
                            else $auto_absen_apel++;
                        }
                    }
                }
                $absen_apel    = $auto_absen_apel;
                $absen_upacara = $auto_absen_upacara;
            } else {
                $absen_apel    = $is_tubel ? 0 : ($saved ? (int)($saved['absen_apel'] ?? 0) : 0);
                $absen_upacara = $is_tubel ? 0 : ($saved ? (int)($saved['absen_upacara'] ?? 0) : 0);
            }

            $bobot_default_status = getBobotDefaultByStatus($st_kep, $bobot_def_pns, $bobot_def_cpns, $bobot_def_pppk, $bobot_def_blu);
            $nilai_kinerja     = $is_tubel ? 100.00 : ($saved ? (float)$saved['nilai_kinerja'] : 0.00);
            $pot_disiplin_cuti = $is_tubel ? 0.00   : ($saved ? (float)$saved['pot_disiplin_cuti'] : 0.00);
            $pot_apel_upacara  = $is_tubel ? 0.00   : round(($absen_apel * $trf_apel) + ($absen_upacara * $trf_upacara), 2);
            $bobot_pedoman     = $is_tubel ? 100.00 : (($saved && $saved['bobot_pedoman_periode'] !== null) ? (float)$saved['bobot_pedoman_periode'] : $bobot_default_status);

            $total_pengurang   = $pot_terlambat + $pot_disiplin_cuti + $pot_apel_upacara;
            $basis_kinerja_p2  = ($nilai_kinerja > 0) ? $nilai_kinerja : 100.00;
            $skor_bersih       = max(0, $basis_kinerja_p2 - $total_pengurang);
            $persen_capaian_p2 = $is_tubel ? 100.00 : round(($skor_bersih * $bobot_pedoman) / 100, 2);

            $hasil_skpk[] = [
                'id_pegawai'         => $id_p,
                'nama'               => $p['nama'],
                'nip'                => $p['nip'],
                'jabatan'            => $p['nama_jabatan'] ?? '-',
                'kelas_jabatan'      => $kelas_jab,
                'status_kepegawaian' => $st_kep,
                'kategori_pegawai'   => $kat_peg,
                'is_tugas_belajar'   => $is_tubel ? 1 : 0,
                'nilai_kinerja'      => $nilai_kinerja,
                'jam_terlambat'      => $jam_terlambat,
                'tk_hari'            => $tk,
                'pot_terlambat'      => $pot_terlambat,
                'pot_disiplin_cuti'  => $pot_disiplin_cuti,
                'absen_apel'         => $absen_apel,
                'absen_upacara'      => $absen_upacara,
                'pot_apel_upacara'   => $pot_apel_upacara,
                'bobot_pedoman'      => $bobot_pedoman,
                'persen_capaian_p2'  => $persen_capaian_p2
            ];
        }
    }
}

// Proses Pengarsipan
if (isset($_POST['arsipkan_periode']) && !$is_archived) {
    $oleh_arsip = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? ($_SESSION['nip'] ?? 'Admin'));
    mysqli_query($koneksi, "INSERT INTO pengaturan_remunerasi_periode (periode, status_arsip, diarsipkan_pada, diarsipkan_oleh)
                            VALUES ('$periode_esc', 'Diarsipkan', NOW(), '$oleh_arsip')
                            ON DUPLICATE KEY UPDATE status_arsip='Diarsipkan', diarsipkan_pada=NOW(), diarsipkan_oleh='$oleh_arsip'");

    foreach ($hasil_skpk as $r) {
        $nip_e = mysqli_real_escape_string($koneksi, $r['nip']);
        $nam_e = mysqli_real_escape_string($koneksi, $r['nama']);
        $jab_e = mysqli_real_escape_string($koneksi, $r['jabatan']);
        $kls_e = mysqli_real_escape_string($koneksi, $r['kelas_jabatan']);

        mysqli_query($koneksi, "INSERT INTO arsip_remunerasi (
            periode, id_pegawai, nip, nama_pegawai, nama_jabatan, kelas_jabatan,
            nilai_kinerja, jam_terlambat, pot_terlambat, pot_disiplin_cuti, pot_apel_upacara, bobot_pedoman, persen_capaian_p2
        ) VALUES (
            '$periode_esc', '{$r['id_pegawai']}', '$nip_e', '$nam_e', '$jab_e', '$kls_e',
            '{$r['nilai_kinerja']}', '{$r['jam_terlambat']}', '{$r['pot_terlambat']}', '{$r['pot_disiplin_cuti']}',
            '{$r['pot_apel_upacara']}', '{$r['bobot_pedoman']}', '{$r['persen_capaian_p2']}'
        ) ON DUPLICATE KEY UPDATE
            nip='$nip_e', nama_pegawai='$nam_e', nama_jabatan='$jab_e', kelas_jabatan='$kls_e',
            nilai_kinerja='{$r['nilai_kinerja']}', jam_terlambat='{$r['jam_terlambat']}', pot_terlambat='{$r['pot_terlambat']}',
            pot_disiplin_cuti='{$r['pot_disiplin_cuti']}', pot_apel_upacara='{$r['pot_apel_upacara']}',
            bobot_pedoman='{$r['bobot_pedoman']}', persen_capaian_p2='{$r['persen_capaian_p2']}'");
    }

    $_SESSION['flash_sukses'] = "Lampiran SKPK periode <b>$periode</b> berhasil <b>DIARSIPKAN</b> dan dikunci.";
    header("Location: remunerasi.php?periode=" . urlencode($periode));
    exit;
}

$nama_bulan_indo = [
    '01' => 'JANUARI', '02' => 'FEBRUARI', '03' => 'MARET', '04' => 'APRIL',
    '05' => 'MEI', '06' => 'JUNI', '07' => 'JULI', '08' => 'AGUSTUS',
    '09' => 'SEPTEMBER', '10' => 'OKTOBER', '11' => 'NOVEMBER', '12' => 'DESEMBER'
];
$label_bulan_upper = ($nama_bulan_indo[$bulan_sel] ?? $bulan_sel) . ' ' . $tahun_sel;

if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Lampiran_SKPK_{$nama_bulan_indo[$bulan_sel]}_{$tahun_sel}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Penilaian Kinerja (SKPK) & Remunerasi - SIAP PKTJ</title>
    <?php if (!isset($_GET['export'])) { ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php } else { ?>
    <style>
        body { background-color: #ffffff; font-family: Arial, sans-serif; font-size: 10pt; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #64748b; padding: 5px 7px; vertical-align: middle; }
        th { background-color: #e2e8f0; font-weight: bold; }
        .text-nip, .nip { mso-number-format: "\@"; }
    </style>
    <?php } ?>
    <style>
        .step-badge { width: 24px; height: 24px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: bold; font-size: 12px; }

        /* Gaya Matrix Wrapper & Sticky Columns disamakan persis dengan Rekap Absensi */
        .matrix-wrapper {
            overflow-x: auto;
            overflow-y: auto;
            max-height: 72vh;
            position: relative;
        }
        .tabel-skpk {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 12.5px;
            background: #fff;
        }
        .tabel-skpk th, .tabel-skpk td {
            border-right: 1px solid #dee2e6;
            border-bottom: 1px solid #dee2e6;
            padding: 6px 8px;
            vertical-align: middle;
        }
        .tabel-skpk thead th {
            background-color: #f8f9fa;
            font-weight: bold;
            text-align: center;
            position: sticky;
            top: 0;
            z-index: 3;
            border-top: 1px solid #dee2e6;
        }
        .tabel-skpk thead tr:nth-child(2) th {
            top: 34px;
        }

        /* Kolom NO & NAMA Pegawai Terkunci (Freeze Column) saat geser ke samping */
        .sticky-col-no {
            position: sticky;
            left: 0;
            background: #fff;
            z-index: 2;
            min-width: 42px;
            width: 42px;
            text-align: center;
        }
        .sticky-col-nama {
            position: sticky;
            left: 42px;
            background: #fff;
            z-index: 2;
            min-width: 220px;
            border-right: 2px solid #cbd5e1 !important;
        }
        .tabel-skpk thead th.sticky-col-no,
        .tabel-skpk thead th.sticky-col-nama {
            background: #f8f9fa;
            z-index: 5;
        }
        .tabel-skpk tbody tr:hover td.sticky-col-no,
        .tabel-skpk tbody tr:hover td.sticky-col-nama {
            background-color: #f1f5f9;
        }

        @media print {
            @page { size: landscape; margin: 10mm; }
            .no-print { display: none !important; }
            .col-md-10 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; padding: 0 !important; }
            .print-only { display: block !important; }
            .matrix-wrapper { max-height: none !important; overflow: visible !important; }
            .sticky-col-no, .sticky-col-nama, .tabel-skpk thead th { position: static !important; }
            .tabel-skpk { width: 100%; border-collapse: collapse; font-size: 11px; }
            .tabel-skpk th, .tabel-skpk td { border: 1px solid #000 !important; padding: 4px 6px !important; }
            input.form-control-sm { border: none !important; background: transparent !important; padding: 0 !important; width: auto !important; font-weight: bold; }
        }
    </style>
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php if (!isset($_GET['export'])) { include 'sidebar.php'; } ?>

        <div class="<?= isset($_GET['export']) ? 'col-12' : 'col-md-10 p-4'; ?>" style="min-width: 0;">
            <?php if (!isset($_GET['export']) && $is_super_admin) { ?>
            <div class="d-flex flex-column flex-xl-row justify-content-between align-items-xl-center mb-3 gap-2 no-print">
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <h4 class="fw-bold mb-0">Penilaian Kinerja (SKPK) &amp; Capaian P2</h4>
                        <?php if ($is_period_archived) { ?>
                            <span class="badge bg-dark">DIARSIPKAN (<?= htmlspecialchars($cfg['diarsipkan_pada'] ?? ''); ?>)</span>
                        <?php } else { ?>
                            <span class="badge bg-warning text-dark">DRAFT AKTIF</span>
                        <?php } ?>
                    </div>
                    <small class="text-muted">
                        Periode: <strong><?= htmlspecialchars($label_bulan_upper); ?></strong> &bull;
                        Hari Kerja: <strong><?= $hari_kerja_standar; ?> Hari</strong> &bull;
                        Jadwal Terhubung: <strong><?= $jml_jadwal_apel; ?>x Apel (0,5%)</strong> &amp; <strong><?= $jml_jadwal_upacara; ?>x Upacara (1,0%)</strong>
                    </small>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <form method="GET" class="d-flex align-items-center gap-1 m-0">
                        <input type="month" name="periode" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($periode); ?>">
                        <button type="submit" class="btn btn-outline-primary btn-sm fw-bold">Pilih</button>
                    </form>
                    <button type="button" class="btn btn-outline-secondary btn-sm fw-bold text-nowrap" data-bs-toggle="collapse" data-bs-target="#panelKontrolRemun" aria-expanded="false">
                        <i class="bi bi-sliders me-1"></i>Pengaturan &amp; Import
                    </button>
                    <?php if (!$is_super_admin) { ?>
                        <span class="badge bg-info text-dark align-self-center px-3 py-2">Mode Pantau (Pimpinan &mdash; Hanya Baca)</span>
                    <?php } ?>
                    <a href="remunerasi.php?periode=<?= urlencode($periode); ?>&export=excel" class="btn btn-success btn-sm fw-bold px-3 text-nowrap">
                        <i class="bi bi-file-earmark-excel me-1"></i> Download Excel
                    </a>
                    <div class="btn-group btn-group-sm">
                        <?php if (bolehAksesMenu($koneksi, 'input_nilai_kinerja')) { ?>
                        <a href="input_nilai_kinerja.php?periode=<?= urlencode($periode); ?>" class="btn btn-primary fw-bold px-3 text-nowrap">
                            Input Nilai Kinerja
                        </a>
                        <?php } ?>
                        <button type="button" class="btn btn-outline-dark dropdown-toggle fw-bold px-3 text-nowrap" data-bs-toggle="dropdown" aria-expanded="false">
                            Aksi &amp; Export
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <?php if (bolehAksesMenu($koneksi, 'rekap_apel')) { ?>
                            <li><a class="dropdown-item" href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>"><i class="bi bi-flag me-2 text-info"></i>Kelola Jadwal Apel &amp; Upacara</a></li>
                            <?php } ?>
                            <li><a class="dropdown-item" href="remunerasi.php?periode=<?= urlencode($periode); ?>&export=excel"><i class="bi bi-file-earmark-excel me-2 text-success"></i>Export Excel SKPK</a></li>
                            <li><button type="button" class="dropdown-item" onclick="window.print()"><i class="bi bi-printer me-2"></i>Cetak Lampiran SKPK</button></li>
                        </ul>
                    </div>
                    <?php if ($is_super_admin) { ?>
                        <?php if (!$is_archived) { ?>
                            <form method="POST" class="m-0" onsubmit="return confirm('Arsipkan dan kunci Lampiran SKPK periode <?= htmlspecialchars($label_bulan_upper); ?>?');">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" name="arsipkan_periode" class="btn btn-dark btn-sm fw-bold px-3 text-nowrap">Arsipkan SKPK</button>
                            </form>
                        <?php } else { ?>
                            <form method="POST" class="m-0" onsubmit="return confirm('Buka kunci arsip periode ini?');">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" name="buka_arsip" class="btn btn-outline-danger btn-sm fw-bold px-3 text-nowrap">Buka Kunci Arsip</button>
                            </form>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show no-print"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show no-print"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <!-- Alur Kerja Admin 4 Langkah (Bisa Dilipat agar Tabel Langsung Lega) -->
            <div class="collapse no-print" id="panelKontrolRemun">
            <div class="row g-3 mb-4 no-print">
                <div class="col-md-6 col-xl-3">
                    <div class="card border-0 shadow-sm rounded-3 h-100">
                        <div class="card-header bg-white fw-bold d-flex align-items-center gap-2 py-2">
                            <span class="step-badge bg-primary text-white">1</span>
                            <span>Periode &amp; Nomor SKPK</span>
                        </div>
                        <div class="card-body d-flex flex-column gap-2">
                            <form method="GET" class="input-group input-group-sm">
                                <input type="month" name="periode" class="form-control" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" class="btn btn-primary fw-bold px-3">Pilih</button>
                            </form>
                            <form method="POST" class="d-flex flex-column flex-grow-1 gap-2">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <div>
                                    <label class="form-label small text-muted mb-0">Nomor SKPK</label>
                                    <input type="text" name="nomor_sk" class="form-control form-control-sm" placeholder="Contoh: KP-PKTJ ... Tahun <?= $tahun_sel; ?>" value="<?= htmlspecialchars($cfg['nomor_sk'] ?? ''); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                </div>
                                <div>
                                    <label class="form-label small text-muted mb-0">Tanggal SKPK</label>
                                    <input type="date" name="tanggal_sk" class="form-control form-control-sm" value="<?= htmlspecialchars($cfg['tanggal_sk'] ?? date('Y-m-d')); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                </div>
                                <button type="submit" name="simpan_meta_sk" class="btn btn-outline-dark btn-sm w-100 fw-semibold mt-auto" <?= $is_archived ? 'disabled' : ''; ?>>
                                    Simpan Nomor &amp; Tanggal SK
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Langkah 2: Settingan % Bobot Pedoman (PNS 100%, PPPK 20%) -->
                <div class="col-md-6 col-xl-3">
                    <div class="card border-0 shadow-sm rounded-3 h-100">
                        <div class="card-header bg-white fw-bold d-flex align-items-center gap-2 py-2">
                            <span class="step-badge bg-warning text-dark">2</span>
                            <span>Setting % Bobot Pegawai</span>
                        </div>
                        <div class="card-body d-flex flex-column">
                            <form method="POST" class="d-flex flex-column flex-grow-1">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-bold mb-0">PNS (%)</label>
                                        <input type="number" step="0.01" min="0" max="100" name="bobot_default_pns" id="set_bobot_pns" class="form-control form-control-sm text-center fw-bold" value="<?= number_format($bobot_def_pns, 0, '.', ''); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-bold mb-0 text-primary">PPPK (%)</label>
                                        <input type="number" step="0.01" min="0" max="100" name="bobot_default_pppk" id="set_bobot_pppk" class="form-control form-control-sm text-center fw-bold border-primary" value="<?= number_format($bobot_def_pppk, 0, '.', ''); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small text-muted mb-0">CPNS (%)</label>
                                        <input type="number" step="0.01" min="0" max="100" name="bobot_default_cpns" id="set_bobot_cpns" class="form-control form-control-sm text-center" value="<?= number_format($bobot_def_cpns, 0, '.', ''); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small text-muted mb-0">BLU (%)</label>
                                        <input type="number" step="0.01" min="0" max="100" name="bobot_default_blu" id="set_bobot_blu" class="form-control form-control-sm text-center" value="<?= number_format($bobot_def_blu, 0, '.', ''); ?>" <?= $is_archived ? 'disabled' : ''; ?>>
                                    </div>
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="terapkan_ke_periode_ini" id="terapkan_ke_periode_ini" value="1" checked <?= $is_archived ? 'disabled' : ''; ?>>
                                    <label class="form-check-label small" for="terapkan_ke_periode_ini">Terapkan ke semua pegawai bulan ini</label>
                                </div>
                                <button type="submit" name="simpan_setting_bobot" class="btn btn-warning text-dark btn-sm w-100 fw-bold mt-auto" <?= $is_archived ? 'disabled' : ''; ?>>
                                    Simpan &amp; Terapkan Bobot
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Langkah 3: Tarik / Import Nilai Kinerja dari kinerja.pktj.ac.id -->
                <div class="col-md-6 col-xl-3">
                    <div class="card border-0 shadow-sm rounded-3 h-100">
                        <div class="card-header bg-white fw-bold d-flex align-items-center gap-2 py-2">
                            <span class="step-badge bg-success text-white">3</span>
                            <span>Tarik Nilai E-Kinerja</span>
                        </div>
                        <div class="card-body d-flex flex-column gap-2">
                            <div class="small text-muted">Import CSV dari <strong>kinerja.pktj.ac.id</strong> atau Template SIAP:</div>
                            <form method="POST" enctype="multipart/form-data" class="d-flex flex-column gap-2">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <input type="file" name="file_csv" accept=".csv" class="form-control form-control-sm" <?= $is_archived ? 'disabled' : 'required'; ?>>
                                <button type="submit" name="import_csv_skpk" class="btn btn-success btn-sm w-100 fw-bold" <?= $is_archived ? 'disabled' : ''; ?>>
                                    <i class="bi bi-upload me-1"></i> Upload &amp; Import CSV
                                </button>
                            </form>
                            <div class="d-flex gap-2 mt-auto pt-1">
                                <a href="remunerasi.php?periode=<?= urlencode($periode); ?>&download_template_csv=1" class="btn btn-outline-success btn-sm flex-fill fw-semibold" style="font-size:11.5px;">
                                    Template CSV
                                </a>
                                <button type="button" class="btn btn-outline-primary btn-sm flex-fill fw-semibold" style="font-size:11.5px;" onclick="document.getElementById('modalApiEkinerja').style.display='flex'" <?= $is_archived ? 'disabled' : ''; ?>>
                                    Tarik API
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Langkah 4: Koneksi & Publikasi -->
                <div class="col-md-6 col-xl-3">
                    <div class="card border-0 shadow-sm rounded-3 h-100">
                        <div class="card-header bg-white fw-bold d-flex align-items-center gap-2 py-2">
                            <span class="step-badge bg-dark text-white">4</span>
                            <span>Koneksi &amp; Publikasi</span>
                        </div>
                        <div class="card-body d-flex flex-column gap-2">
                            <div class="p-2 rounded-2 bg-light border d-flex justify-content-between align-items-center">
                                <span class="small text-muted">Portal P2 Pegawai</span>
                                <span class="badge <?= ($tampil_p2_pegawai === 1) ? 'bg-success' : 'bg-secondary'; ?>">
                                    <?= ($tampil_p2_pegawai === 1) ? 'Dibuka' : 'Ditutup'; ?>
                                </span>
                            </div>
                            <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>" class="btn btn-outline-info text-dark btn-sm w-100 fw-semibold">
                                Atur Jadwal Apel &amp; Upacara (<?= count($jadwal_au_list); ?>)
                            </a>
                            <a href="sanggah_apel_upacara.php" class="btn btn-outline-secondary btn-sm w-100 fw-semibold">
                                Verifikasi Sanggah Apel
                            </a>
                            <form method="POST" class="mt-auto">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <input type="hidden" name="nilai_tampil_p2" value="<?= ($tampil_p2_pegawai === 1) ? 0 : 1; ?>">
                                <button type="submit" name="toggle_p2_pegawai" class="btn btn-sm w-100 fw-bold <?= ($tampil_p2_pegawai === 1) ? 'btn-outline-danger' : 'btn-outline-primary'; ?>">
                                    <?= ($tampil_p2_pegawai === 1) ? 'Tutup Tampilan P2 Pegawai' : 'Buka Tampilan P2 Pegawai'; ?>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
                <!-- Langkah 5: Pengaturan Tarif Potongan P2 (%) Dinamis -->
                <div class="col-12">
                    <div class="card border-0 shadow-sm rounded-3 border-start border-4 border-danger">
                        <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                            <span class="d-flex align-items-center gap-2">
                                <span class="step-badge bg-danger text-white">5</span>
                                <span>Pengaturan Tarif Potongan P2 (%) — Berlaku Otomatis ke Seluruh Menu</span>
                            </span>
                            <small class="text-muted fw-normal">Arsip SKPK bulan lalu yang sudah dikunci tidak ikut berubah</small>
                        </div>
                        <div class="card-body py-2 px-3">
                            <form method="POST" class="row g-2 align-items-end">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <div class="col-6 col-md-3 col-xl-2">
                                    <label class="form-label small fw-bold mb-0">Telat / Pulang Cepat (%/jam)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="tarif_pot_telat_jam" class="form-control form-control-sm text-center fw-bold" value="<?= number_format($trf_telat, 2, '.', ''); ?>" required>
                                </div>
                                <div class="col-6 col-md-3 col-xl-2">
                                    <label class="form-label small fw-bold mb-0 text-danger">Tanpa Keterangan / TK (%/hr)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="tarif_pot_tk_hari" class="form-control form-control-sm text-center fw-bold border-danger" value="<?= number_format($trf_tk, 2, '.', ''); ?>" required>
                                </div>
                                <div class="col-6 col-md-3 col-xl-2">
                                    <label class="form-label small fw-bold mb-0">Tidak Ikut Apel (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="tarif_pot_apel" class="form-control form-control-sm text-center fw-bold" value="<?= number_format($trf_apel, 2, '.', ''); ?>" required>
                                </div>
                                <div class="col-6 col-md-3 col-xl-2">
                                    <label class="form-label small fw-bold mb-0">Tidak Ikut Upacara (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="tarif_pot_upacara" class="form-control form-control-sm text-center fw-bold" value="<?= number_format($trf_upacara, 2, '.', ''); ?>" required>
                                </div>
                                <div class="col-12 col-xl-4">
                                    <button type="submit" name="simpan_tarif_potongan" class="btn btn-danger btn-sm w-100 fw-bold">
                                        <i class="bi bi-save me-1"></i>Simpan Tarif Potongan P2
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            </div>
            <?php } ?>

            <!-- Kop Lampiran SKPK (Cetak / Export) -->
            <div class="print-only mb-3" style="<?= isset($_GET['export']) ? '' : 'display:none;'; ?>">
                <div class="text-end" style="font-size: 12px;">
                    <strong>Lampiran Keputusan Direktur Politeknik Keselamatan Transportasi Jalan</strong><br>
                    Nomor : <?= htmlspecialchars($cfg['nomor_sk'] ?? 'KP-PKTJ ... Tahun ' . $tahun_sel); ?><br>
                    Tanggal : <?= htmlspecialchars($cfg['tanggal_sk'] ?? date('Y-m-d')); ?>
                </div>
                <div class="text-center fw-bold mt-2" style="font-size: 13px;">
                    PENILAIAN KINERJA PEGAWAI BULAN <?= htmlspecialchars($label_bulan_upper); ?> BAGI PEJABAT PENGELOLA DAN PEGAWAI BADAN LAYANAN UMUM<br>
                    POLITEKNIK KESELAMATAN TRANSPORTASI JALAN
                </div>
            </div>

            <!-- Tabel Utama Input & Live Kalkulasi -->
            <div class="card border-0 shadow-sm">
                <?php if ($is_super_admin) { ?>
                <form method="POST">
                    <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                <?php } ?>
                    <?php if (!isset($_GET['export'])) { ?>
                    <div class="card-header bg-white py-2 no-print">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="fw-bold">Tabel Penilaian Kinerja &amp; Unsur Pengurang (<?= htmlspecialchars($label_bulan_upper); ?>)</span>
                                <select id="filterStatusSkpk" class="form-select form-select-sm" style="width: 155px;" onchange="filterSkpkTabel()">
                                    <option value="ALL">Semua Status</option>
                                    <option value="PNS">PNS</option>
                                    <option value="CPNS">CPNS</option>
                                    <option value="PPPK">PPPK</option>
                                    <option value="BLU">BLU / Non-ASN</option>
                                    <option value="TUBEL">Tugas Belajar</option>
                                </select>
                                <input type="text" id="cariPegawaiSkpk" class="form-control form-control-sm" style="width: 210px;" placeholder="Cari Nama / NIP pegawai..." oninput="filterSkpkTabel()">
                            </div>
                            <?php if (!$is_super_admin) { ?>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <form method="GET" class="d-flex align-items-center gap-1 m-0">
                                        <input type="month" name="periode" class="form-control form-control-sm" style="width: 150px;" value="<?= htmlspecialchars($periode); ?>">
                                        <button type="submit" class="btn btn-primary btn-sm fw-bold">Pilih</button>
                                    </form>
                                    <a href="remunerasi.php?periode=<?= urlencode($periode); ?>&export=excel" class="btn btn-success btn-sm fw-bold text-nowrap">
                                        <i class="bi bi-file-earmark-excel me-1"></i> Excel
                                    </a>
                                    <button type="button" class="btn btn-outline-dark btn-sm fw-bold text-nowrap" onclick="window.print()">
                                        <i class="bi bi-printer me-1"></i> Cetak
                                    </button>
                                </div>
                            <?php } elseif (!$is_archived) { ?>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span id="statusAutoSaveSkpk" class="badge bg-success-subtle text-success border border-success-subtle py-2 px-2">
                                        <i class="bi bi-cloud-check me-1"></i>Auto-Save Aktif
                                    </span>
                                    <button type="button" class="btn btn-outline-warning text-dark btn-sm fw-semibold" onclick="terapkanBobotStatusLive()">
                                        Terapkan Bobot PNS (<?= number_format($bobot_def_pns, 0); ?>%) / PPPK (<?= number_format($bobot_def_pppk, 0); ?>%)
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="resetSemuaKinerjaNol()">Reset Kinerja ke 0%</button>
                                    <button type="submit" name="simpan_nilai_skpk" class="btn btn-primary btn-sm fw-bold px-3">Simpan Semua Perubahan</button>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>
                    <div class="card-body p-0">
                        <div class="matrix-wrapper">
                            <table class="table table-hover align-middle mb-0 tabel-skpk" id="tabelSkpk" border="1">
                                <thead>
                                    <tr>
                                        <th rowspan="2" class="sticky-col-no">NO</th>
                                        <th rowspan="2" class="sticky-col-nama">NAMA</th>
                                        <?php if (isset($_GET['export'])) { ?>
                                            <th rowspan="2">NIP</th>
                                            <th rowspan="2">STATUS</th>
                                        <?php } ?>
                                        <th rowspan="2" style="min-width: 190px;">NAMA JABATAN</th>
                                        <th rowspan="2" style="min-width: 65px;">KELAS</th>
                                        <th rowspan="2" style="min-width: 115px;">NILAI KINERJA (%)</th>
                                        <th colspan="3">UNSUR PENGURANG</th>
                                        <th rowspan="2" style="min-width: 100px;">% BOBOT PEDOMAN</th>
                                        <th rowspan="2" style="min-width: 120px;">P2 AKHIR (%)</th>
                                    </tr>
                                    <tr>
                                        <th style="min-width: 130px;">Terlambat &amp; TK (<?= number_format($tarif_p2['telat_jam'], 2, ',', '.'); ?>%/jam &amp; <?= number_format($tarif_p2['tk_hari'], 2, ',', '.'); ?>%/hr)</th>
                                        <th style="min-width: 125px;">Hukuman Disiplin + Cuti (%)</th>
                                        <th style="min-width: 185px;">Apel (<?= number_format($tarif_p2['apel'], 2, ',', '.'); ?>%) &amp; Upacara (<?= number_format($tarif_p2['upacara'], 2, ',', '.'); ?>%)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($hasil_skpk)) { ?>
                                        <?php $no = 1; foreach ($hasil_skpk as $r) {
                                            $id_p = $r['id_pegawai'];
                                            $tubel = ((int)$r['is_tugas_belajar'] === 1);
                                            $st_kep = $r['status_kepegawaian'] ?? 'PNS';
                                            $max_plafon = ($r['kategori_pegawai'] === 'Dosen') ? 200 : 150;
                                            $badge_st = ($st_kep === 'PPPK') ? 'bg-info text-dark' : (($st_kep === 'CPNS') ? 'bg-secondary' : 'bg-light text-dark border');
                                        ?>
                                            <tr class="baris-pegawai" data-pegawai="<?= $id_p; ?>" data-pot-telat="<?= $r['pot_terlambat']; ?>" data-tubel="<?= $tubel ? 1 : 0; ?>" data-status-peg="<?= htmlspecialchars($st_kep); ?>">
                                                <td class="sticky-col-no"><?= $no++; ?></td>
                                                <td class="sticky-col-nama kolom-nama">
                                                    <strong><?= htmlspecialchars($r['nama']); ?></strong>
                                                    <?php if (!isset($_GET['export'])) { ?>
                                                        <br><small class="text-muted no-print"><?= htmlspecialchars($r['nip']); ?></small>
                                                        <span class="badge <?= $badge_st; ?> no-print ms-1" style="font-size:10px;"><?= htmlspecialchars($st_kep); ?></span>
                                                    <?php } ?>
                                                    <?php if ($tubel) { ?>
                                                        <span class="badge bg-warning text-dark no-print">Tugas Belajar S-2/S-3</span>
                                                    <?php } ?>
                                                </td>
                                                <?php if (isset($_GET['export'])) { ?>
                                                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['nip']); ?></td>
                                                    <td align="center"><?= htmlspecialchars($st_kep); ?><?= $tubel ? ' (Tubel)' : ''; ?></td>
                                                <?php } ?>
                                                <td><?= htmlspecialchars($r['jabatan']); ?></td>
                                                <td class="text-center fw-bold"><?= htmlspecialchars($r['kelas_jabatan']); ?></td>
                                                <td class="text-center">
                                                    <input type="hidden" name="kategori_pegawai_hidden[<?= $id_p; ?>]" value="<?= htmlspecialchars($r['kategori_pegawai']); ?>">
                                                    <?php if (isset($_GET['export']) || $is_archived || $tubel) { ?>
                                                        <strong><?= number_format($r['nilai_kinerja'], 2, ',', '.'); ?>%</strong>
                                                        <?php if ($tubel) { ?>
                                                            <input type="hidden" name="nilai_kinerja[<?= $id_p; ?>]" value="100">
                                                        <?php } ?>
                                                    <?php } else { ?>
                                                        <input type="number" step="0.01" min="0" max="<?= $max_plafon; ?>"
                                                               name="nilai_kinerja[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center fw-bold mx-auto inp-kinerja"
                                                               style="max-width: 90px;"
                                                               value="<?= number_format($r['nilai_kinerja'], 2, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center text-danger fw-semibold">
                                                    <?= number_format($r['pot_terlambat'], 2, ',', '.'); ?>%
                                                    <?php if (!isset($_GET['export']) && ($r['jam_terlambat'] > 0 || ($r['tk_hari'] ?? 0) > 0)) { ?>
                                                        <br><small class="text-muted no-print">(<?= $r['jam_terlambat']; ?>j telat<?php if (!empty($r['tk_hari'])) echo ' &bull; ' . (int)$r['tk_hari'] . ' hr TK'; ?>)</small>
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (isset($_GET['export']) || $is_archived || $tubel) { ?>
                                                        <?= number_format($r['pot_disiplin_cuti'], 2, ',', '.'); ?>%
                                                        <?php if ($tubel) { ?>
                                                            <input type="hidden" name="pot_disiplin_cuti[<?= $id_p; ?>]" value="0">
                                                        <?php } ?>
                                                    <?php } else { ?>
                                                        <input type="number" step="0.01" min="0" max="100"
                                                               name="pot_disiplin_cuti[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center mx-auto inp-disiplin"
                                                               style="max-width: 85px;"
                                                               value="<?= number_format($r['pot_disiplin_cuti'], 2, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (isset($_GET['export']) || $is_archived || $tubel) { ?>
                                                        <strong><?= number_format($r['pot_apel_upacara'], 2, ',', '.'); ?>%</strong>
                                                        <?php if ($tubel) { ?>
                                                            <input type="hidden" name="absen_apel[<?= $id_p; ?>]" value="0">
                                                            <input type="hidden" name="absen_upacara[<?= $id_p; ?>]" value="0">
                                                        <?php } ?>
                                                    <?php } else { ?>
                                                        <div class="d-flex justify-content-center gap-1 mb-1">
                                                            <div class="input-group input-group-sm" style="width: 78px;" title="Tidak ikut Apel (x 0,5%)">
                                                                <input type="number" min="0" max="30"
                                                                       name="absen_apel[<?= $id_p; ?>]"
                                                                       class="form-control text-center px-1 inp-apel"
                                                                       value="<?= (int)$r['absen_apel']; ?>">
                                                                <span class="input-group-text px-1">A</span>
                                                            </div>
                                                            <div class="input-group input-group-sm" style="width: 78px;" title="Tidak ikut Upacara (x 1,0%)">
                                                                <input type="number" min="0" max="30"
                                                                       name="absen_upacara[<?= $id_p; ?>]"
                                                                       class="form-control text-center px-1 inp-upacara"
                                                                       value="<?= (int)$r['absen_upacara']; ?>">
                                                                <span class="input-group-text px-1">U</span>
                                                            </div>
                                                        </div>
                                                        <small class="text-muted no-print lbl-pot-apel">
                                                            = <strong><?= number_format($r['pot_apel_upacara'], 2, ',', '.'); ?>%</strong>
                                                            <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>" class="text-decoration-none ms-1" title="Lihat Matriks Finger Apel & Upacara">[detail]</a>
                                                        </small>
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (isset($_GET['export']) || $is_archived || $tubel) { ?>
                                                        <?= number_format($r['bobot_pedoman'], 0); ?>%
                                                        <?php if ($tubel) { ?>
                                                            <input type="hidden" name="bobot_pedoman_periode[<?= $id_p; ?>]" value="100">
                                                        <?php } ?>
                                                    <?php } else { ?>
                                                        <input type="number" step="0.01" min="0" max="100"
                                                               name="bobot_pedoman_periode[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center mx-auto inp-bobot"
                                                               style="max-width: 80px;"
                                                               value="<?= number_format($r['bobot_pedoman'], 0, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <span class="badge bg-primary fs-6 lbl-p2-akhir">
                                                        <?= number_format($r['persen_capaian_p2'], 2, ',', '.'); ?>%
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php } ?>
                                    <?php } else { ?>
                                        <tr>
                                            <td colspan="<?= isset($_GET['export']) ? 12 : 10; ?>" class="text-center py-4 text-muted">Belum ada data pegawai pada periode ini.</td>
                                        </tr>
                                    <?php } ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php if ($is_super_admin) { ?></form><?php } ?>
            </div>
        </div>
    </div>
</div>

<?php if (!isset($_GET['export'])) { ?>
<!-- Modal Tarik API dari kinerja.pktj.ac.id -->
<div id="modalApiEkinerja" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card border-0 shadow-lg rounded-4" style="width:100%; max-width:480px;">
        <div class="card-header bg-primary text-white fw-bold d-flex justify-content-between align-items-center rounded-top-4 py-3">
            <span>Tarik Nilai Kinerja dari kinerja.pktj.ac.id</span>
            <button type="button" class="btn-close btn-close-white" onclick="document.getElementById('modalApiEkinerja').style.display='none'"></button>
        </div>
        <form method="POST">
            <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
            <div class="card-body">
                <div class="alert alert-info py-2 px-3 small mb-3">
                    Masukkan URL Endpoint API JSON dari <strong>kinerja.pktj.ac.id</strong> yang mengembalikan array <code>{"data": [{"nip": "...", "nilai_kinerja": 98.5}]}</code>.
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">URL Endpoint API E-Kinerja</label>
                    <input type="url" name="api_url_ekinerja" class="form-control form-control-sm" value="<?= htmlspecialchars($api_url_ekinerja); ?>" placeholder="https://kinerja.pktj.ac.id/api/rekap_nilai.php" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Bearer Token / API Key (Opsional)</label>
                    <input type="text" name="api_token_ekinerja" class="form-control form-control-sm" value="<?= htmlspecialchars($api_tok_ekinerja); ?>" placeholder="Token autentikasi API">
                </div>
            </div>
            <div class="card-footer bg-white d-flex justify-content-end gap-2 rounded-bottom-4 py-3">
                <button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('modalApiEkinerja').style.display='none'">Batal</button>
                <button type="submit" name="tarik_api_ekinerja" class="btn btn-primary btn-sm fw-bold">Tarik &amp; Sinkronkan Nilai</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function formatIdNumber(num) {
    return num.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function hitungUlangBaris(tr) {
    if (!tr || tr.getAttribute('data-tubel') === '1') return;

    const potTelat = parseFloat(tr.getAttribute('data-pot-telat') || '0') || 0;
    const inpKin   = tr.querySelector('.inp-kinerja');
    const inpDis   = tr.querySelector('.inp-disiplin');
    const inpApel  = tr.querySelector('.inp-apel');
    const inpUpc   = tr.querySelector('.inp-upacara');
    const inpBobot = tr.querySelector('.inp-bobot');
    const lblPotAu = tr.querySelector('.lbl-pot-apel strong');
    const lblP2    = tr.querySelector('.lbl-p2-akhir');

    const nKin   = inpKin ? (parseFloat(inpKin.value) || 0) : 100;
    const pDis   = inpDis ? (parseFloat(inpDis.value) || 0) : 0;
    const jApel  = inpApel ? (parseInt(inpApel.value, 10) || 0) : 0;
    const jUpc   = inpUpc ? (parseInt(inpUpc.value, 10) || 0) : 0;
    const bPed   = inpBobot ? (parseFloat(inpBobot.value) || 0) : 100;

    const potAu  = (jApel * <?= json_encode($trf_apel); ?>) + (jUpc * <?= json_encode($trf_upacara); ?>);
    if (lblPotAu) {
        lblPotAu.textContent = formatIdNumber(potAu) + '%';
    }

    const totalPengurang = potTelat + pDis + potAu;
    const basisKinerja   = (nKin > 0) ? nKin : 100;
    const skorBersih     = Math.max(0, basisKinerja - totalPengurang);
    const p2Akhir        = (skorBersih * bPed) / 100;

    if (lblP2) {
        lblP2.textContent = formatIdNumber(p2Akhir) + '%';
    }
}

function resetSemuaKinerjaNol() {
    if (!confirm('Ubah seluruh nilai kinerja pada periode ini menjadi 0,00% (kecuali Tugas Belajar)?')) return;
    document.querySelectorAll('.baris-pegawai').forEach((tr) => {
        const inpKin = tr.querySelector('.inp-kinerja');
        if (inpKin && !inpKin.readOnly && !inpKin.disabled) {
            inpKin.value = '0.00';
            hitungUlangBaris(tr);
        }
    });
    const badge = document.getElementById('statusAutoSaveSkpk');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Klik Simpan Semua Perubahan untuk menyimpan 0%';
    }
}

function terapkanBobotStatusLive() {
    const bPns  = parseFloat(document.getElementById('set_bobot_pns')?.value || '100') || 0;
    const bPppk = parseFloat(document.getElementById('set_bobot_pppk')?.value || '20') || 0;
    const bCpns = parseFloat(document.getElementById('set_bobot_cpns')?.value || '80') || 0;
    const bBlu  = parseFloat(document.getElementById('set_bobot_blu')?.value || '100') || 0;

    document.querySelectorAll('.baris-pegawai').forEach((tr) => {
        if (tr.getAttribute('data-tubel') === '1') return;
        const stPeg = (tr.getAttribute('data-status-peg') || 'PNS').toUpperCase();
        const inpBobot = tr.querySelector('.inp-bobot');
        if (!inpBobot) return;

        let targetBobot = bPns;
        if (stPeg === 'PPPK') targetBobot = bPppk;
        else if (stPeg === 'CPNS') targetBobot = bCpns;
        else if (stPeg === 'BLU') targetBobot = bBlu;

        inpBobot.value = targetBobot;
        hitungUlangBaris(tr);
    });
    const badge = document.getElementById('statusAutoSaveSkpk');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Klik Simpan Semua Perubahan untuk simpan massal';
    }
}

function autoSaveBarisSkpk(tr) {
    if (!tr || tr.getAttribute('data-tubel') === '1') return;
    const pid = tr.getAttribute('data-pegawai');
    if (!pid) return;
    const badge = document.getElementById('statusAutoSaveSkpk');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Menyimpan...';
    }
    const fd = new FormData();
    fd.append('ajax_autosave_skpk', '1');
    fd.append('periode', '<?= htmlspecialchars($periode, ENT_QUOTES, "UTF-8"); ?>');
    fd.append('id_pegawai', pid);
    fd.append('kategori', tr.querySelector('input[name^="kategori_pegawai_hidden"]')?.value || 'Tendik');
    fd.append('nilai_kinerja', tr.querySelector('.inp-kinerja')?.value || '0');
    fd.append('pot_disiplin_cuti', tr.querySelector('.inp-disiplin')?.value || '0');
    fd.append('absen_apel', tr.querySelector('.inp-apel')?.value || '0');
    fd.append('absen_upacara', tr.querySelector('.inp-upacara')?.value || '0');
    fd.append('bobot_pedoman_periode', tr.querySelector('.inp-bobot')?.value || '100');

    fetch('remunerasi.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => {
            if (!badge) return;
            if (d && d.ok) {
                badge.className = 'badge bg-success-subtle text-success border border-success-subtle py-2 px-2';
                badge.innerHTML = '<i class="bi bi-cloud-check me-1"></i>Tersimpan otomatis (' + d.waktu + ')';
            } else {
                badge.className = 'badge bg-danger-subtle text-danger border border-danger-subtle py-2 px-2';
                badge.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Gagal auto-save';
            }
        })
        .catch(() => {
            if (badge) {
                badge.className = 'badge bg-danger-subtle text-danger border border-danger-subtle py-2 px-2';
                badge.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Koneksi terganggu';
            }
        });
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.baris-pegawai').forEach((tr) => {
        ['.inp-kinerja', '.inp-disiplin', '.inp-apel', '.inp-upacara', '.inp-bobot'].forEach((sel) => {
            const el = tr.querySelector(sel);
            if (el) {
                el.addEventListener('input', () => hitungUlangBaris(tr));
                el.addEventListener('change', () => autoSaveBarisSkpk(tr));
            }
        });
    });

});
function filterSkpkTabel() {
    const q = (document.getElementById('cariPegawaiSkpk')?.value || '').toLowerCase();
    const stF = document.getElementById('filterStatusSkpk')?.value || 'ALL';
    document.querySelectorAll('.baris-pegawai').forEach((tr) => {
        const teks = tr.textContent.toLowerCase();
        const stB = (tr.getAttribute('data-status-peg') || 'PNS').toUpperCase();
        const isTubel = tr.getAttribute('data-tubel') === '1';
        let okSt = true;
        if (stF === 'TUBEL') okSt = isTubel;
        else if (stF === 'BLU') okSt = (stB === 'BLU' || stB === 'NON-ASN' || stB === 'KONTRAK');
        else if (stF !== 'ALL') okSt = (stB === stF);
        tr.style.display = (teks.includes(q) && okSt) ? '' : 'none';
    });
}
</script>
<?php } ?>
</body>
</html>