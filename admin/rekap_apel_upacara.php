<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/apel_upacara_helper.php';
include '../config/tarif_potongan.php';
$tarif_p2_au = getTarifPotonganP2($koneksi);
$trf_apel_au = $tarif_p2_au['apel'];
$trf_upc_au  = $tarif_p2_au['upacara'];

wajibAksesMenu($koneksi, 'rekap_apel');
$is_super_admin = isSuperAdmin($koneksi);
if (($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['hapus_jadwal'])) && !$is_super_admin) {
    if (isset($_POST['ajax_autosave_apel'])) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'msg' => 'Hanya Super Admin yang dapat mengubah data apel/upacara.']);
        exit;
    }
    wajibSuperAdminAksi($koneksi, "rekap_apel_upacara.php");
}
date_default_timezone_set('Asia/Jakarta');

function tambahKolomJikaBelumAdaApel($koneksi, string $tabel, string $kolom, string $definisi): void {
    $cek = mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

// Helper konversi indeks kolom (0 -> A, 25 -> Z, 26 -> AA) untuk rumus Excel
function indeksKeHurufKolom(int $idx): string {
    $huruf = '';
    $idx++;
    while ($idx > 0) {
        $sisa = ($idx - 1) % 26;
        $huruf = chr(65 + $sisa) . $huruf;
        $idx = intdiv($idx - 1, 26);
    }
    return $huruf;
}

// Helper membaca file Excel (.xlsx / .xls) dengan dukungan sel merge pada header
function bacaFileExcelKeArray(string $filePath, string $ext): array {
    $rows = [];
    $ext = strtolower($ext);

    if ($ext === 'xlsx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filePath) === true) {
            $sharedStrings = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $xmlSs = @simplexml_load_string($ssXml);
                if ($xmlSs && isset($xmlSs->si)) {
                    foreach ($xmlSs->si as $si) {
                        $txt = '';
                        if (isset($si->t)) {
                            $txt = (string)$si->t;
                        } elseif (isset($si->r)) {
                            foreach ($si->r as $r) {
                                $txt .= (string)$r->t;
                            }
                        }
                        $sharedStrings[] = $txt;
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml !== false) {
                $xmlSheet = @simplexml_load_string($sheetXml);
                if ($xmlSheet && isset($xmlSheet->sheetData->row)) {
                    foreach ($xmlSheet->sheetData->row as $row) {
                        $rowArr = [];
                        foreach ($row->c as $c) {
                            $ref = (string)$c['r'];
                            $colLetters = preg_replace('/[0-9]/', '', $ref);
                            $colIdx = 0;
                            for ($i = 0; $i < strlen($colLetters); $i++) {
                                $colIdx = $colIdx * 26 + (ord($colLetters[$i]) - 64);
                            }
                            $colIdx = max(0, $colIdx - 1);

                            $type = (string)$c['t'];
                            $val  = isset($c->v) ? (string)$c->v : '';
                            if ($type === 's' && isset($sharedStrings[(int)$val])) {
                                $val = $sharedStrings[(int)$val];
                            } elseif ($type === 'inlineStr' && isset($c->is->t)) {
                                $val = (string)$c->is->t;
                            }
                            $rowArr[$colIdx] = trim($val);
                        }
                        if (!empty($rowArr)) {
                            $maxCol = max(array_keys($rowArr));
                            $fullRow = [];
                            for ($k = 0; $k <= $maxCol; $k++) {
                                $fullRow[] = $rowArr[$k] ?? '';
                            }
                            $rows[] = $fullRow;
                        }
                    }
                }
            }
            $zip->close();
        }
        return $rows;
    }

    // Jika file .xls berupa HTML Table (hasil unduh template / export Excel)
    $content = file_get_contents($filePath);
    if ($content !== false && (stripos($content, '<table') !== false || stripos($content, '<tr') !== false)) {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $content);
        $grid = [];
        $rIdx = 0;
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $cIdx = 0;
            foreach ($tr->childNodes as $cell) {
                if ($cell->nodeName !== 'td' && $cell->nodeName !== 'th') continue;
                while (isset($grid[$rIdx][$cIdx])) {
                    $cIdx++;
                }
                $colspan = max(1, (int)$cell->getAttribute('colspan'));
                $rowspan = max(1, (int)$cell->getAttribute('rowspan'));
                $val = trim(preg_replace('/\s+/', ' ', $cell->textContent));
                for ($rs = 0; $rs < $rowspan; $rs++) {
                    for ($cs = 0; $cs < $colspan; $cs++) {
                        $grid[$rIdx + $rs][$cIdx + $cs] = ($rs === 0 && $cs === 0) ? $val : '';
                    }
                }
                $cIdx += $colspan;
            }
            $rIdx++;
        }
        foreach ($grid as $gRow) {
            ksort($gRow);
            $rows[] = array_values($gRow);
        }
        return $rows;
    }

    return $rows;
}

// 1 & 2. Siapkan skema terpadu Apel & Upacara (jadwal_apel_upacara, log_apel_upacara_pegawai, sanggah_apel_upacara)
siapkanSkemaApelUpacara($koneksi);

// 3. Pastikan kolom rincian apel & upacara tersedia pada penilaian_remunerasi_pegawai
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
tambahKolomJikaBelumAdaApel($koneksi, 'penilaian_remunerasi_pegawai', 'absen_apel', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAdaApel($koneksi, 'penilaian_remunerasi_pegawai', 'absen_upacara', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAdaApel($koneksi, 'penilaian_remunerasi_pegawai', 'absen_apel_upacara', "INT NOT NULL DEFAULT 0");
tambahKolomJikaBelumAdaApel($koneksi, 'penilaian_remunerasi_pegawai', 'pot_apel_upacara', "DECIMAL(6,2) NOT NULL DEFAULT 0.00");

$set_au            = getPengaturanApelUpacara($koneksi);
$metode_global     = $set_au['metode_absen'];
$wajib_data_dukung = $set_au['wajib_data_dukung'];
$jam_buka_web      = $set_au['jam_buka_web'];
$wajib_lokasi_web  = $set_au['wajib_lokasi_web'];
$id_lokasi_wajib   = $set_au['id_lokasi_wajib'];

// Ambil daftar kampus dari Master Lokasi
$list_kampus_au = [];
$q_kps_au = @mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY 1 ASC");
if ($q_kps_au) {
    while ($rk = mysqli_fetch_assoc($q_kps_au)) {
        $kid = (int)($rk['id_lokasi'] ?? ($rk['id'] ?? 0));
        $knm = $rk['nama_lokasi'] ?? ($rk['nama'] ?? 'Kampus');
        $krad = (int)($rk['radius'] ?? ($rk['radius_meter'] ?? 100));
        if ($kid > 0) $list_kampus_au[] = ['id' => $kid, 'nama' => $knm, 'radius' => $krad];
    }
}

$q_set = mysqli_query($koneksi, "SELECT * FROM pengaturan LIMIT 1");
$set_tema = ($q_set && mysqli_num_rows($q_set) > 0) ? mysqli_fetch_assoc($q_set) : [];
$warna_bg = !empty($set_tema['warna_latar']) ? $set_tema['warna_latar'] : (!empty($set_tema['warna_bg']) ? $set_tema['warna_bg'] : '#f8f9fa');

$periode = $_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $periode)) {
    $periode = date('Y-m');
}
[$tahun_sel, $bulan_sel] = explode('-', $periode);
$periode_esc = mysqli_real_escape_string($koneksi, $periode);

$nama_bulan_id = [
    '01' => 'JANUARI', '02' => 'FEBRUARI', '03' => 'MARET', '04' => 'APRIL',
    '05' => 'MEI', '06' => 'JUNI', '07' => 'JULI', '08' => 'AGUSTUS',
    '09' => 'SEPTEMBER', '10' => 'OKTOBER', '11' => 'NOVEMBER', '12' => 'DESEMBER'
];
$teks_bulan = $nama_bulan_id[$bulan_sel] ?? $bulan_sel;

// Ambil Daftar Jadwal Apel & Upacara bulan terpilih
$jadwal_list = [];
$q_jad = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$periode_esc' ORDER BY tanggal ASC, id_jadwal ASC");
if ($q_jad) {
    while ($rj = mysqli_fetch_assoc($q_jad)) {
        $jadwal_list[] = $rj;
    }
}

// A. Unduh Template Excel (.xls) Persis Format Sheet SKEMARAJA DAN FINGERPRINT
if (isset($_GET['download_template_apel'])) {
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=FINGER_APEL_DAN_UPACARA_{$teks_bulan}_{$tahun_sel}.xls");

    $ov_tpl = [];
    if (!empty($jadwal_list)) {
        $ids_j_tpl = implode(',', array_column($jadwal_list, 'id_jadwal'));
        $q_ov_tpl = mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_jadwal IN ($ids_j_tpl)");
        if ($q_ov_tpl) {
            while ($rov = mysqli_fetch_assoc($q_ov_tpl)) {
                $ov_tpl[(int)$rov['id_jadwal']][(int)$rov['id_pegawai']] = $rov['status_kehadiran'];
            }
        }
    }

    $kolom_jadwal_tpl = !empty($jadwal_list) ? $jadwal_list : [
        ['id_jadwal' => 0, 'tanggal' => "{$periode}-02", 'jenis' => 'Apel']
    ];
    $jml_tgl = count($kolom_jadwal_tpl);

    echo '<table border="1" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:11pt;">';
    echo '<thead>';
    echo '<tr style="font-weight:bold;text-align:center;background-color:#f2f2f2;">';
    echo '<th rowspan="2" width="45">NO</th>';
    echo '<th rowspan="2" width="110">BULAN</th>';
    echo '<th rowspan="2" width="280">NAMA</th>';
    echo '<th colspan="' . $jml_tgl . '">KETERANGAN</th>';
    echo '<th rowspan="2" width="140">Jumlah pengurangan apel (%)</th>';
    echo '</tr>';
    echo '<tr style="font-weight:bold;text-align:center;background-color:#f2f2f2;">';
    foreach ($kolom_jadwal_tpl as $jt) {
        $tgl_angka = (int)date('d', strtotime($jt['tanggal']));
        $label_jns = ($jt['jenis'] === 'Upacara') ? ' (Upacara 1%)' : '';
        echo '<th width="95">' . $tgl_angka . $label_jns . '</th>';
    }
    echo '</tr>';
    echo '</thead><tbody>';

    $q_ptpl = mysqli_query($koneksi, "SELECT id_pegawai, nip, nama FROM pegawai ORDER BY nama ASC");
    if ($q_ptpl) {
        $no_urut = 1;
        $baris_excel = 3;
        while ($rp = mysqli_fetch_assoc($q_ptpl)) {
            $id_p = (int)$rp['id_pegawai'];
            echo '<tr>';
            echo '<td align="center">' . $no_urut++ . '</td>';
            echo '<td align="center">' . htmlspecialchars($teks_bulan) . '</td>';
            echo '<td>' . htmlspecialchars($rp['nama']) . '</td>';

            $bagian_rumus = [];
            foreach ($kolom_jadwal_tpl as $idx_k => $jt) {
                $col_letter = indeksKeHurufKolom(3 + $idx_k);
                $bobot_str  = ($jt['jenis'] === 'Upacara') ? '1' : '0.5';
                $bagian_rumus[] = 'IF(' . $col_letter . $baris_excel . '="WFO",' . $bobot_str . ',0)';

                $st_now = $ov_tpl[(int)$jt['id_jadwal']][$id_p] ?? 'Otomatis';
                if ($st_now === 'Tidak Hadir') {
                    $isi_sel = 'WFO';
                } elseif ($st_now === 'Izin/Tugas') {
                    $isi_sel = 'DINAS LUAR';
                } else {
                    $isi_sel = 'h';
                }
                echo '<td align="center">' . htmlspecialchars($isi_sel) . '</td>';
            }

            $rumus_total = '=' . implode('+', $bagian_rumus);
            echo '<td align="center" style="font-weight:bold;">' . $rumus_total . '</td>';
            echo '</tr>';
            $baris_excel++;
        }
    }
    echo '</tbody></table>';
    exit;
}

// B. Proses Upload / Import File Excel (.xlsx / .xls) Format SKEMARAJA
if (isset($_POST['import_excel_apel'])) {
    if (!empty($_FILES['file_apel']['tmp_name'])) {
        $tmp_file  = $_FILES['file_apel']['tmp_name'];
        $orig_name = $_FILES['file_apel']['name'] ?? '';
        $ext       = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

        if (!in_array($ext, ['xlsx', 'xls'])) {
            $_SESSION['flash_error'] = "Format file harus Excel (<b>.xlsx</b> atau <b>.xls</b>).";
            header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
            exit;
        }

        $rows = bacaFileExcelKeArray($tmp_file, $ext);
        if (count($rows) < 2) {
            $_SESSION['flash_error'] = "File Excel kosong atau tidak terbaca.";
            header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
            exit;
        }

        $idx_header_nama = 0;
        $col_nama = 2;
        foreach ($rows as $r_idx => $r_vals) {
            foreach ($r_vals as $c_i => $c_v) {
                $v_up = strtoupper(trim($c_v));
                if ($v_up === 'NAMA' || $v_up === 'NAMA PEGAWAI' || $v_up === 'NAMA_PEGAWAI') {
                    $idx_header_nama = $r_idx;
                    $col_nama = $c_i;
                    break 2;
                }
            }
        }

        $idx_baris_tgl = isset($rows[$idx_header_nama + 1]) ? ($idx_header_nama + 1) : $idx_header_nama;
        $row_tgl_vals  = $rows[$idx_baris_tgl];
        $start_row_data = $idx_baris_tgl + 1;

        $kolom_jadwal_map = [];
        for ($c_i = $col_nama + 1; $c_i < count($row_tgl_vals); $c_i++) {
            $hdr_tgl_raw = strtoupper(trim($row_tgl_vals[$c_i] ?? ''));
            $hdr_atas_raw = strtoupper(trim($rows[$idx_header_nama][$c_i] ?? ''));

            if (strpos($hdr_tgl_raw, 'PENGURANGAN') !== false || strpos($hdr_atas_raw, 'PENGURANGAN') !== false) {
                continue;
            }

            if (preg_match('/^(\d{1,2})\b/', $hdr_tgl_raw, $m_tgl) || preg_match('/TGL[_\s]*(\d{1,2})/', $hdr_tgl_raw, $m_tgl)) {
                $tgl_angka_hdr = str_pad($m_tgl[1], 2, '0', STR_PAD_LEFT);
                $tgl_penuh = "{$periode}-{$tgl_angka_hdr}";
                $jenis_hdr = (strpos($hdr_tgl_raw, 'UPACARA') !== false || strpos($hdr_tgl_raw, '1%') !== false) ? 'Upacara' : 'Apel';

                $q_cek_j = mysqli_query($koneksi, "SELECT id_jadwal FROM jadwal_apel_upacara WHERE tanggal='$tgl_penuh' LIMIT 1");
                if ($q_cek_j && $rj_found = mysqli_fetch_assoc($q_cek_j)) {
                    $kolom_jadwal_map[$c_i] = (int)$rj_found['id_jadwal'];
                } elseif (checkdate((int)$bulan_sel, (int)$tgl_angka_hdr, (int)$tahun_sel)) {
                    mysqli_query($koneksi, "INSERT INTO jadwal_apel_upacara (periode, tanggal, jenis, keterangan, batas_jam_finger)
                                            VALUES ('$periode_esc', '$tgl_penuh', '$jenis_hdr', 'Import Excel', '08:15:00')");
                    $kolom_jadwal_map[$c_i] = (int)mysqli_insert_id($koneksi);
                }
            }
        }

        $peg_by_nama = [];
        $peg_by_nip  = [];
        $q_all_p = mysqli_query($koneksi, "SELECT id_pegawai, nip, nama FROM pegawai");
        if ($q_all_p) {
            while ($rp = mysqli_fetch_assoc($q_all_p)) {
                $peg_by_nip[trim($rp['nip'])] = (int)$rp['id_pegawai'];
                $peg_by_nama[strtoupper(trim($rp['nama']))] = (int)$rp['id_pegawai'];
            }
        }

        $jml_pegawai_diimport = 0;
        for ($r_i = $start_row_data; $r_i < count($rows); $r_i++) {
            $row = $rows[$r_i];
            $nama_in = strtoupper(trim($row[$col_nama] ?? ''));
            $kandidat_nip = trim($row[0] ?? '');
            if ($nama_in === '' && $kandidat_nip === '') continue;

            $id_p = $peg_by_nama[$nama_in] ?? ($peg_by_nip[$kandidat_nip] ?? 0);
            if ($id_p <= 0) continue;

            foreach ($kolom_jadwal_map as $c_idx => $id_j) {
                $raw_val = strtoupper(trim($row[$c_idx] ?? ''));

                $daftar_tidak_hadir = ['WFO', 'TIDAK HADIR', 'TH', 'TK', 'ALPA', '0', ''];
                $daftar_izin_tugas  = ['DINAS LUAR', 'DL', 'DINAS DALAM', 'DD', 'CUTI', 'SAKIT', 'NGAWAS', 'OFF', 'I', 'IZIN', 'SI', 'M', 'TUBEL'];

                if (in_array($raw_val, $daftar_tidak_hadir, true)) {
                    $status_simpan = 'Tidak Hadir';
                    $cat_simpan = ($raw_val === 'WFO') ? 'WFO (Tidak Apel/Upacara)' : 'Import Excel';
                } elseif (in_array($raw_val, $daftar_izin_tugas, true)) {
                    $status_simpan = 'Izin/Tugas';
                    $cat_simpan = $raw_val;
                } else {
                    $status_simpan = 'Hadir';
                    $cat_simpan = $raw_val;
                }

                $cat_esc = mysqli_real_escape_string($koneksi, $cat_simpan);
                mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai (id_jadwal, id_pegawai, status_kehadiran, catatan)
                                        VALUES ('$id_j', '$id_p', '$status_simpan', '$cat_esc')
                                        ON DUPLICATE KEY UPDATE status_kehadiran='$status_simpan', catatan='$cat_esc'");
            }
            $jml_pegawai_diimport++;
        }

        $_SESSION['flash_sukses'] = "Import Excel berhasil untuk <b>$jml_pegawai_diimport pegawai</b> dan otomatis tersinkron ke <b>Remunerasi (SKPK)</b>.";
    } else {
        $_SESSION['flash_error'] = "Silakan pilih file Excel (.xlsx / .xls) terlebih dahulu.";
    }
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// C0. Simpan Pengaturan Sistem Absen Apel & Upacara (Web / Finger / Web & Finger)
if (isset($_POST['simpan_pengaturan_apel'])) {
    $m_post = $_POST['metode_absen_global'] ?? 'Web & Finger';
    if (!in_array($m_post, ['Finger', 'Web', 'Web & Finger'], true)) {
        $m_post = 'Web & Finger';
    }
    $wajib_post  = isset($_POST['wajib_data_dukung']) ? 1 : 0;
    $wajib_lok_p = isset($_POST['wajib_lokasi_web']) ? 1 : 0;
    $id_lok_wjb  = (int)($_POST['id_lokasi_wajib'] ?? 0);
    $jam_bw_p    = trim($_POST['jam_buka_web'] ?? '06:30');
    if (strlen($jam_bw_p) === 5) $jam_bw_p .= ':00';
    $jam_bw_esc  = mysqli_real_escape_string($koneksi, $jam_bw_p);
    $m_esc       = mysqli_real_escape_string($koneksi, $m_post);
    mysqli_query($koneksi, "UPDATE pengaturan_apel_upacara SET metode_absen='$m_esc', wajib_data_dukung='$wajib_post', jam_buka_web='$jam_bw_esc', wajib_lokasi_web='$wajib_lok_p', id_lokasi_wajib='$id_lok_wjb' WHERE id=1");
    $_SESSION['flash_sukses'] = "Sistem absensi Apel & Upacara berhasil diatur ke mode <b>$m_post</b> (Jam buka Web: " . substr($jam_bw_p, 0, 5) . ").";
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// C1. Verifikasi Data Dukung Absen Web Pegawai
if (isset($_POST['aksi_verif']) || isset($_POST['verifikasi_web_apel'])) {
    $id_log_v = (int)($_POST['id_log'] ?? 0);
    $aksi_v   = (($_POST['aksi_verif'] ?? '') === 'Tolak') ? 'Ditolak' : 'Disetujui';
    if ($id_log_v > 0) {
        if ($aksi_v === 'Ditolak') {
            mysqli_query($koneksi, "UPDATE log_apel_upacara_pegawai SET status_verif='Ditolak', status_kehadiran='Tidak Hadir' WHERE id_log='$id_log_v'");
            $_SESSION['flash_sukses'] = "Data dukung absen Web ditolak; status kehadiran otomatis menjadi <b>Tidak Hadir</b>.";
        } else {
            mysqli_query($koneksi, "UPDATE log_apel_upacara_pegawai SET status_verif='Disetujui' WHERE id_log='$id_log_v'");
            $_SESSION['flash_sukses'] = "Data dukung absen Web berhasil disetujui.";
        }
    }
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// C2. Proses Persetujuan / Penolakan Sanggah Apel & Upacara
if (isset($_POST['aksi_sanggah_au']) || isset($_POST['proses_sanggah_au'])) {
    $id_sg_au   = (int)($_POST['id_sanggah_au'] ?? 0);
    $aksi_sg_au = (($_POST['aksi_sanggah_au'] ?? '') === 'Tolak') ? 'Ditolak' : 'Disetujui';
    $cat_adm    = trim($_POST['catatan_admin_au'] ?? '');
    $cat_esc    = mysqli_real_escape_string($koneksi, $cat_adm);
    $adm_nama   = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? 'Admin');

    $q_sg_row = mysqli_query($koneksi, "SELECT s.*, j.periode AS periode_jadwal, j.tanggal AS tanggal_jadwal, j.jenis AS jenis_jadwal
        FROM sanggah_apel_upacara s
        INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
        WHERE s.id_sanggah_au='$id_sg_au' LIMIT 1");
    if ($q_sg_row && $rsg = mysqli_fetch_assoc($q_sg_row)) {
        $id_j_sg  = (int)$rsg['id_jadwal'];
        $id_p_sg  = (int)$rsg['id_pegawai'];
        $per_sg   = $rsg['periode_jadwal'] ?: $periode;
        $jns_au   = $rsg['jenis_jadwal'] ?: 'Apel';
        $tgl_au   = !empty($rsg['tanggal_jadwal']) ? date('d/m/Y', strtotime($rsg['tanggal_jadwal'])) : '';
        $cat_au_t = ($cat_adm !== '') ? " Catatan Admin: {$cat_adm}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi_sg_au === 'Disetujui') {
            $st_us_sg = mysqli_real_escape_string($koneksi, $rsg['status_usulan']);
            $fl_sg    = mysqli_real_escape_string($koneksi, $rsg['file_dukung'] ?? '');
            $ket_log  = mysqli_real_escape_string($koneksi, 'Sanggah Disetujui (' . ($rsg['jenis_kendala'] ?? '') . ')');

            mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai
                (id_jadwal, id_pegawai, status_kehadiran, catatan, metode_absen, file_dukung, status_verif)
                VALUES
                ('$id_j_sg', '$id_p_sg', '$st_us_sg', '$ket_log', 'Sanggah', '$fl_sg', 'Disetujui')
                ON DUPLICATE KEY UPDATE
                    status_kehadiran='$st_us_sg',
                    catatan='$ket_log',
                    metode_absen='Sanggah',
                    file_dukung=IF('$fl_sg'!='', '$fl_sg', file_dukung),
                    status_verif='Disetujui'");

            mysqli_query($koneksi, "UPDATE sanggah_apel_upacara SET status='Disetujui', catatan_admin='$cat_esc', diproses_oleh='$adm_nama' WHERE id_sanggah_au='$id_sg_au'");
            sinkronApelPegawaiKeRemunerasi($koneksi, $id_p_sg, $per_sg, $metode_global);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_p_sg,
                "sg_au_{$id_sg_au}_Disetujui",
                "Sanggah {$jns_au} Disetujui ✓",
                "Pengajuan sanggah {$jns_au} tanggal {$tgl_au} telah disetujui oleh Admin dan otomatis disinkronkan ke Rekap & Remunerasi.{$cat_au_t}",
                'success',
                'apel_upacara.php#sanggah'
            );
            $_SESSION['flash_sukses'] = "Sanggah Apel/Upacara disetujui dan otomatis memperbarui Rekap & Remunerasi pegawai.";
        } else {
            mysqli_query($koneksi, "UPDATE sanggah_apel_upacara SET status='Ditolak', catatan_admin='$cat_esc', diproses_oleh='$adm_nama' WHERE id_sanggah_au='$id_sg_au'");
            sinkronApelPegawaiKeRemunerasi($koneksi, $id_p_sg, $per_sg, $metode_global);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_p_sg,
                "sg_au_{$id_sg_au}_Ditolak",
                "Sanggah {$jns_au} Ditolak",
                "Pengajuan sanggah {$jns_au} tanggal {$tgl_au} ditolak oleh Admin.{$cat_au_t}",
                'danger',
                'apel_upacara.php#sanggah'
            );
            $_SESSION['flash_sukses'] = "Pengajuan sanggah Apel/Upacara ditolak.";
        }
    }
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// C. Tambah Tanggal Apel / Upacara Manual
if (isset($_POST['tambah_jadwal'])) {
    $tgl_j = mysqli_real_escape_string($koneksi, $_POST['tanggal'] ?? '');
    $jns_j = ($_POST['jenis'] === 'Upacara') ? 'Upacara' : 'Apel';
    $ket_j = mysqli_real_escape_string($koneksi, trim($_POST['keterangan'] ?? ''));
    $bts_j = mysqli_real_escape_string($koneksi, $_POST['batas_jam_finger'] ?? '08:15:00');
    $mtd_j = $_POST['metode_absen_jadwal'] ?? 'Ikuti Pengaturan';
    $is_on_j = ((int)($_POST['is_online_jadwal'] ?? 0) === 1) ? 1 : 0;
    if (!in_array($mtd_j, ['Ikuti Pengaturan', 'Finger', 'Web', 'Web & Finger'], true)) {
        $mtd_j = 'Ikuti Pengaturan';
    }
    if ($is_on_j === 1 && $mtd_j === 'Finger') {
        $mtd_j = 'Web';
    }
    $mtd_j_esc = mysqli_real_escape_string($koneksi, $mtd_j);
    if (strlen($bts_j) === 5) $bts_j .= ':00';

    if ($tgl_j !== '') {
        $per_tgl = substr($tgl_j, 0, 7);
        mysqli_query($koneksi, "INSERT INTO jadwal_apel_upacara (periode, tanggal, jenis, keterangan, batas_jam_finger, metode_absen, is_online)
                                VALUES ('$per_tgl', '$tgl_j', '$jns_j', '$ket_j', '$bts_j', '$mtd_j_esc', '$is_on_j')
                                ON DUPLICATE KEY UPDATE keterangan='$ket_j', batas_jam_finger='$bts_j', metode_absen='$mtd_j_esc', is_online='$is_on_j'");
        $lbl_mode_j = $is_on_j ? ' (Mode Online / Zoom — Bebas GPS)' : '';
        $_SESSION['flash_sukses'] = "Jadwal <b>$jns_j</b> tanggal <b>$tgl_j</b>{$lbl_mode_j} berhasil ditambahkan.";
    }
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// C1. Alihkan Mode Jadwal Offline <-> Online / Zoom (1 Klik)
if (isset($_GET['toggle_online_jadwal'])) {
    if (!$is_super_admin) {
        wajibSuperAdminAksi($koneksi, "rekap_apel_upacara.php?periode=" . urlencode($periode));
    }
    $id_j_tog = (int)$_GET['toggle_online_jadwal'];
    $q_jt = mysqli_query($koneksi, "SELECT is_online, metode_absen, jenis, tanggal FROM jadwal_apel_upacara WHERE id_jadwal='$id_j_tog' LIMIT 1");
    if ($q_jt && $r_jt = mysqli_fetch_assoc($q_jt)) {
        $new_on = ((int)($r_jt['is_online'] ?? 0) === 1) ? 0 : 1;
        $upd_mtd = ($new_on === 1 && ($r_jt['metode_absen'] ?? '') === 'Finger') ? ", metode_absen='Web'" : "";
        mysqli_query($koneksi, "UPDATE jadwal_apel_upacara SET is_online='$new_on'{$upd_mtd} WHERE id_jadwal='$id_j_tog'");
        $_SESSION['flash_sukses'] = "Jadwal <b>{$r_jt['jenis']} ({$r_jt['tanggal']})</b> diubah ke mode <b>" . ($new_on ? 'Online / Zoom (Bebas GPS & Link Chat Aktif)' : 'Offline di Kampus') . "</b>.";
    }
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// D. Hapus Tanggal Apel / Upacara
if (isset($_GET['hapus_jadwal'])) {
    $id_j_del = (int)$_GET['hapus_jadwal'];
    mysqli_query($koneksi, "DELETE FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_j_del'");
    mysqli_query($koneksi, "DELETE FROM jadwal_apel_upacara WHERE id_jadwal='$id_j_del'");
    $_SESSION['flash_sukses'] = "Jadwal Apel/Upacara berhasil dihapus.";
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// D1. Acak Ulang Token QR Dinamis (AJAX)
if (isset($_GET['rotate_qr'])) {
    header('Content-Type: application/json');
    $id_j_qr = (int)$_GET['rotate_qr'];
    $tok_baru = pastikanTokenQrJadwal($koneksi, $id_j_qr, true);
    echo json_encode(['ok' => true, 'token' => $tok_baru]);
    exit;
}

// Endpoint AJAX Auto-Save Status Sel Apel & Upacara
if (isset($_POST['ajax_autosave_apel'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $id_j   = (int)($_POST['id_jadwal'] ?? 0);
    $id_p   = (int)($_POST['id_pegawai'] ?? 0);
    $st_val = trim((string)($_POST['status_val'] ?? ''));
    if ($id_j <= 0 || $id_p <= 0 || !in_array($st_val, ['Otomatis', 'Hadir', 'Tidak Hadir', 'Izin/Tugas'], true)) {
        echo json_encode(['ok' => false]);
        exit;
    }
    if ($st_val === 'Otomatis') {
        mysqli_query($koneksi, "DELETE FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_j' AND id_pegawai='$id_p'");
    } else {
        $st_esc = mysqli_real_escape_string($koneksi, $st_val);
        mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai (id_jadwal, id_pegawai, status_kehadiran)
                                VALUES ('$id_j', '$id_p', '$st_esc')
                                ON DUPLICATE KEY UPDATE status_kehadiran='$st_esc'");
    }
    $q_pj = mysqli_query($koneksi, "SELECT periode FROM jadwal_apel_upacara WHERE id_jadwal='$id_j' LIMIT 1");
    $per_sync = ($q_pj && $rpj = mysqli_fetch_assoc($q_pj)) ? ($rpj['periode'] ?: $periode) : $periode;
    if (function_exists('sinkronApelPegawaiKeRemunerasi')) {
        sinkronApelPegawaiKeRemunerasi($koneksi, $id_p, $per_sync, $metode_global);
    }
    echo json_encode(['ok' => true, 'waktu' => date('H:i:s')]);
    exit;
}

// E. Simpan Perubahan Manual dari Dropdown Tabel & Sinkronkan ke SKPK
if (isset($_POST['simpan_dan_sinkron_skpk'])) {
    $override_arr = $_POST['status_sel'] ?? [];
    foreach ($override_arr as $id_jadwal_raw => $peg_list) {
        $id_j = (int)$id_jadwal_raw;
        foreach ($peg_list as $id_peg_raw => $st_val) {
            $id_p = (int)$id_peg_raw;
            if (!in_array($st_val, ['Otomatis', 'Hadir', 'Tidak Hadir', 'Izin/Tugas'])) continue;
            if ($st_val === 'Otomatis') {
                mysqli_query($koneksi, "DELETE FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_j' AND id_pegawai='$id_p'");
            } else {
                $st_esc = mysqli_real_escape_string($koneksi, $st_val);
                mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai (id_jadwal, id_pegawai, status_kehadiran)
                                        VALUES ('$id_j', '$id_p', '$st_esc')
                                        ON DUPLICATE KEY UPDATE status_kehadiran='$st_esc'");
            }
        }
    }
    $_SESSION['flash_sukses'] = "Status kehadiran Apel & Upacara disimpan dan <b>otomatis disinkronkan ke Penilaian Kinerja (SKPK)</b>.";
    header("Location: rekap_apel_upacara.php?periode=" . urlencode($periode));
    exit;
}

// Muat ulang jadwal & override terbaru untuk tampilan matriks
$jadwal_list = [];
$q_jad = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$periode_esc' ORDER BY tanggal ASC, id_jadwal ASC");
if ($q_jad) {
    while ($rj = mysqli_fetch_assoc($q_jad)) {
        $jadwal_list[] = $rj;
    }
}

$override_map = [];
$list_web_dukung = [];
if (!empty($jadwal_list)) {
    $jadwal_by_id = [];
    foreach ($jadwal_list as $j_it) {
        $jadwal_by_id[(int)$j_it['id_jadwal']] = $j_it;
    }
    $ids_j = implode(',', array_column($jadwal_list, 'id_jadwal'));
    $q_ov = mysqli_query($koneksi, "SELECT l.*, p.nama AS nama_pegawai, p.nip, p.foto_wajah_master FROM log_apel_upacara_pegawai l INNER JOIN pegawai p ON l.id_pegawai = p.id_pegawai WHERE l.id_jadwal IN ($ids_j) ORDER BY l.jam_absen_web DESC, p.nama ASC");
    if ($q_ov) {
        while ($rov = mysqli_fetch_assoc($q_ov)) {
            $override_map[(int)$rov['id_jadwal']][(int)$rov['id_pegawai']] = $rov;
            if (($rov['metode_absen'] ?? '') === 'Web' || !empty($rov['file_dukung'])) {
                $rov['jadwal_info'] = $jadwal_by_id[(int)$rov['id_jadwal']] ?? [];
                $list_web_dukung[] = $rov;
            }
        }
    }
}

$list_sanggah_au = [];
$q_sg_adm = mysqli_query($koneksi, "SELECT s.*, p.nama AS nama_pegawai, p.nip, j.tanggal, j.jenis
    FROM sanggah_apel_upacara s
    INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
    INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
    WHERE j.periode = '$periode_esc'
    ORDER BY FIELD(s.status, 'Menunggu', 'Disetujui', 'Ditolak'), s.created_at DESC");
if ($q_sg_adm) {
    while ($rsga = mysqli_fetch_assoc($q_sg_adm)) {
        $list_sanggah_au[] = $rsga;
    }
}

include_once '../config/jadwal_shift_helper.php';
$absensi_tgl_map    = [];
$libur_shift_au_map = [];
$kerja_shift_au_map = [];
if (!empty($jadwal_list)) {
    $tgl_in = "'" . implode("','", array_unique(array_column($jadwal_list, 'tanggal'))) . "'";
    $q_ab = mysqli_query($koneksi, "SELECT * FROM absensi WHERE tanggal IN ($tgl_in)");
    if ($q_ab) {
        while ($rab = mysqli_fetch_assoc($q_ab)) {
            $absensi_tgl_map[$rab['tanggal']][(int)$rab['id_pegawai']] = $rab;
        }
    }
    $peta_sh_au         = muatPetaJadwalShift($koneksi, "tanggal IN ($tgl_in)");
    $kerja_shift_au_map = $peta_sh_au['kerja'];
    foreach ($peta_sh_au['libur'] as $pid_ls => $tgl_arr_ls) {
        foreach ($tgl_arr_ls as $t_ls => $_v) {
            $libur_shift_au_map[$t_ls][$pid_ls] = true;
        }
    }
}

$pegawai_list = [];
$sql_scope_au = sqlFilterUnitPegawai($koneksi, 'p');
$q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE 1=1 $sql_scope_au ORDER BY p.nama ASC");
if ($q_peg) {
    while ($rp = mysqli_fetch_assoc($q_peg)) {
        $pegawai_list[] = $rp;
    }
}

$rekap_matriks = [];
foreach ($pegawai_list as $p) {
    $id_p = (int)$p['id_pegawai'];
    $is_tubel = ((int)($p['is_tugas_belajar'] ?? 0) === 1);
    $absen_apel = 0;
    $absen_upacara = 0;
    $sel_hari = [];

    foreach ($jadwal_list as $j) {
        $id_j  = (int)$j['id_jadwal'];
        $tgl   = $j['tanggal'];
        $jenis = $j['jenis'];

        $ov_data  = $override_map[$id_j][$id_p] ?? null;
        $ab       = $absensi_tgl_map[$tgl][$id_p] ?? null;
        $is_lsh   = isset($libur_shift_au_map[$tgl][$id_p]);
        $jm_sh_au = ambilJamMasukShiftTanggal($kerja_shift_au_map, $id_p, $tgl);
        $eval     = evaluasiKehadiranApelUpacara($j, $ov_data, $ab, $metode_global, $is_tubel, null, $is_lsh, $jm_sh_au);

        $tampil_teks = $eval['teks'];
        $is_potong   = $eval['is_potong'];
        $ov_status   = $eval['override'];

        if ($is_potong) {
            if ($jenis === 'Upacara') $absen_upacara++;
            else $absen_apel++;
        }

        $sel_hari[$id_j] = [
            'teks'      => $tampil_teks,
            'is_potong' => $is_potong,
            'override'  => $ov_status
        ];
    }

    $pot_apel    = round($absen_apel * $trf_apel_au, 2);
    $pot_upacara = round($absen_upacara * $trf_upc_au, 2);
    $total_pot   = round($pot_apel + $pot_upacara, 2);

    $rekap_matriks[] = [
        'id_pegawai'    => $id_p,
        'nama'          => $p['nama'],
        'nip'           => $p['nip'],
        'sel_hari'      => $sel_hari,
        'absen_apel'    => $absen_apel,
        'absen_upacara' => $absen_upacara,
        'pot_apel'      => $pot_apel,
        'pot_upacara'   => $pot_upacara,
        'total_pot'     => $total_pot
    ];

    $total_absen_gabungan = $absen_apel + $absen_upacara;
    $nk_init_au = $is_tubel ? 100.00 : 0.00;
    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                            (periode, id_pegawai, nilai_kinerja, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara)
                            VALUES ('$periode_esc', '$id_p', '$nk_init_au', '$absen_apel', '$absen_upacara', '$total_absen_gabungan', '$total_pot')
                            ON DUPLICATE KEY UPDATE
                                absen_apel='$absen_apel',
                                absen_upacara='$absen_upacara',
                                absen_apel_upacara='$total_absen_gabungan',
                                pot_apel_upacara='$total_pot'");
}

$is_excel = (isset($_GET['export']) && $_GET['export'] === 'excel');
if ($is_excel) {
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Rekap_Apel_Upacara_{$teks_bulan}_{$tahun_sel}.xls");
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
    <title>Rekap Finger Apel & Upacara - SIAP PKTJ</title>
    <?php if (!$is_excel) { ?>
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
        body { font-family: Arial, sans-serif; }

        /* Gaya Matrix Wrapper, Sticky Header & Freeze Column persis Rekap Absensi */
        .matrix-wrapper {
            overflow-x: auto;
            overflow-y: auto;
            max-height: 72vh;
            position: relative;
        }
        .tabel-apel {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: #fff;
            font-size: 12px;
        }
        .tabel-apel th, .tabel-apel td {
            border-right: 1px solid #dee2e6;
            border-bottom: 1px solid #dee2e6;
            padding: 6px 8px;
            vertical-align: middle;
            white-space: nowrap;
        }
        .tabel-apel thead th {
            background-color: #f8f9fa;
            font-weight: bold;
            text-align: center;
            position: sticky;
            top: 0;
            z-index: 3;
            border-top: 1px solid #dee2e6;
        }
        .tabel-apel thead tr:nth-child(2) th {
            top: 31px;
        }

        /* Kolom NO & NAMA PEGAWAI / NIP Terkunci (Freeze Column) saat geser ke samping */
        .sticky-col-no {
            position: sticky;
            left: 0;
            background: #fff;
            z-index: 2;
            min-width: 42px;
            width: 42px;
            text-align: center;
            border-left: 1px solid #dee2e6;
        }
        .sticky-col-nama {
            position: sticky;
            left: 42px;
            background: #fff;
            z-index: 2;
            min-width: 230px;
            border-right: 2px solid #cbd5e1 !important;
        }
        .tabel-apel thead th.sticky-col-no,
        .tabel-apel thead th.sticky-col-nama {
            background-color: #f8f9fa;
            z-index: 5;
        }

        .sel-potong { background-color: #f8d7da !important; color: #842029; font-weight: bold; }
        .sel-aman { background-color: #ffffff; }
        .badge-pot-total { background-color: #b7e1cd; color: #0f5132; font-weight: bold; }

        @media print {
            @page { size: landscape; margin: 8mm; }
            .no-print { display: none !important; }
            .col-md-10 { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
            .matrix-wrapper { max-height: none !important; overflow: visible !important; }
            .sticky-col-no, .sticky-col-nama, .tabel-apel thead th { position: static !important; }
            .tabel-apel th, .tabel-apel td { border: 1px solid #333 !important; }
            select.form-select-sm { display: none !important; }
        }
    </style>
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php if (!$is_excel) { include 'sidebar.php'; } ?>

        <div class="<?= $is_excel ? 'col-12' : 'col-md-10 p-4'; ?>" style="min-width: 0;">
            <?php if (!$is_excel && $is_super_admin) { ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2 no-print">
                <div>
                    <h4 class="fw-bold mb-1">Rekap Finger Apel &amp; Upacara (Terhubung SKPK)</h4>
                    <small class="text-muted">
                        Ketentuan Potongan: <strong>Apel = 0,50% / WFO</strong> &bull; <strong>Upacara = 1,00% / WFO</strong> &bull; Otomatis tersinkron ke menu <strong>Remunerasi (SKPK)</strong>
                    </small>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <form method="GET" class="d-flex align-items-center gap-1 m-0">
                        <input type="month" name="periode" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($periode); ?>">
                        <button type="submit" class="btn btn-outline-primary btn-sm fw-bold">Pilih</button>
                    </form>
                    <button type="button" class="btn btn-outline-secondary btn-sm fw-bold text-nowrap" data-bs-toggle="collapse" data-bs-target="#panelKontrolApel" aria-expanded="<?= empty($jadwal_list) ? 'true' : 'false'; ?>">
                        <i class="bi bi-sliders me-1"></i>Pengaturan &amp; Jadwal
                    </button>
                    <a href="sanggah_apel_upacara.php?periode=<?= urlencode($periode); ?>" class="btn btn-warning text-dark btn-sm fw-bold px-3">
                        <i class="bi bi-exclamation-triangle me-1"></i>Verifikasi Sanggah Apel
                    </a>
                    <a href="remunerasi.php?periode=<?= urlencode($periode); ?>" class="btn btn-primary btn-sm fw-bold px-3">Lihat Hasil di SKPK &rarr;</a>
                    <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>&export=excel" class="btn btn-success btn-sm fw-bold px-3">Export Excel</a>
                    <button onclick="window.print()" class="btn btn-dark btn-sm fw-bold px-3">Cetak</button>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show no-print"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show no-print"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <!-- Pengaturan Sistem Absen Apel & Upacara (Web vs Finger) - Bisa Dilipat -->
            <div class="collapse <?= empty($jadwal_list) ? 'show' : ''; ?> no-print" id="panelKontrolApel">
            <div class="card border-0 shadow-sm mb-3 no-print">
                <div class="card-body py-2 px-3">
                    <form method="POST" class="row g-2 align-items-center">
                        <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                        <div class="col-md-2">
                            <span class="fw-bold small text-primary"><i class="bi bi-sliders me-1"></i>Sistem Absen:</span>
                        </div>
                        <div class="col-md-2">
                            <select name="metode_absen_global" class="form-select form-select-sm fw-semibold">
                                <option value="Web & Finger" <?= $metode_global === 'Web & Finger' ? 'selected' : ''; ?>>Web &amp; Finger</option>
                                <option value="Web" <?= $metode_global === 'Web' ? 'selected' : ''; ?>>Web Saja</option>
                                <option value="Finger" <?= $metode_global === 'Finger' ? 'selected' : ''; ?>>Finger Saja</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select name="id_lokasi_wajib" class="form-select form-select-sm fw-semibold" title="Pilih lokasi kampus wajib absen apel">
                                <option value="0" <?= $id_lokasi_wajib === 0 ? 'selected' : ''; ?>>Semua Kampus (Master Lokasi)</option>
                                <?php foreach ($list_kampus_au as $kps): ?>
                                    <option value="<?= $kps['id']; ?>" <?= $id_lokasi_wajib === $kps['id'] ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($kps['nama']); ?> (<?= $kps['radius']; ?>m)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <div class="input-group input-group-sm" title="Jam mulai dibukanya absen Hadir via Web">
                                <span class="input-group-text">Buka</span>
                                <input type="time" name="jam_buka_web" class="form-control" value="<?= htmlspecialchars(substr($jam_buka_web, 0, 5)); ?>">
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="wajibLokWeb" name="wajib_lokasi_web" value="1" <?= $wajib_lokasi_web ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="wajibLokWeb">Wajib GPS</label>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="wajibDukungSwitch" name="wajib_data_dukung" value="1" <?= $wajib_data_dukung ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="wajibDukungSwitch">Wajib Bukti Izin</label>
                            </div>
                        </div>
                        <div class="col-md-2 text-end">
                            <button type="submit" name="simpan_pengaturan_apel" class="btn btn-primary btn-sm fw-bold w-100">Simpan Sistem</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Panel Kontrol 3 Langkah -->
            <div class="row g-3 mb-4 no-print">
                <!-- 1. Pilih Bulan -->
                <div class="col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">1. Pilih Bulan &amp; Tahun</div>
                        <div class="card-body">
                            <form method="GET" class="d-flex gap-2 mb-2">
                                <input type="month" name="periode" class="form-control form-control-sm" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Pilih</button>
                            </form>
                            <div class="small text-muted">
                                Jam finger, <code>h</code>, <code>i</code>, <code>DINAS LUAR</code>, <code>CUTI</code>, <code>SAKIT</code>, <code>ngawas</code> &amp; <code>OFF</code> bebas potongan (0%).
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2. Tambah Tanggal Pelaksanaan -->
                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">2. Tambah Tanggal Apel (<?= number_format($trf_apel_au, 2, ',', '.'); ?>%) / Upacara (<?= number_format($trf_upc_au, 2, ',', '.'); ?>%)</div>
                        <div class="card-body">
                            <form method="POST" class="row g-2 align-items-end">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <div class="col-md-4">
                                    <label class="form-label small mb-1 fw-semibold">Tanggal</label>
                                    <input type="date" name="tanggal" class="form-control form-control-sm" value="<?= htmlspecialchars($periode . '-01'); ?>" required>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label small mb-1 fw-semibold">Jenis Kegiatan</label>
                                    <select name="jenis" class="form-select form-select-sm">
                                        <option value="Apel">Apel (Potongan <?= number_format($trf_apel_au, 2, ',', '.'); ?>%)</option>
                                        <option value="Upacara">Upacara (Potongan <?= number_format($trf_upc_au, 2, ',', '.'); ?>%)</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small mb-1 fw-semibold">Batas Jam</label>
                                    <input type="time" name="batas_jam_finger" class="form-control form-control-sm" value="08:15">
                                </div>
                                <div class="col-md-5">
                                    <input type="text" name="keterangan" class="form-control form-control-sm" placeholder="Keterangan (misal: Apel Zoom)">
                                </div>
                                <div class="col-md-4">
                                    <select name="is_online_jadwal" class="form-select form-select-sm" title="Pilih Online / Zoom agar pegawai bebas radius GPS & bisa absen via Link Chat Zoom/WA">
                                        <option value="0">Offline (Kampus)</option>
                                        <option value="1">Online / Zoom</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <select name="metode_absen_jadwal" class="form-select form-select-sm" title="Metode absen khusus jadwal ini">
                                        <option value="Ikuti Pengaturan">Ikuti Sistem</option>
                                        <option value="Web & Finger">Web &amp; Finger</option>
                                        <option value="Web">Web Saja</option>
                                        <option value="Finger">Finger Saja</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <button type="submit" name="tambah_jadwal" class="btn btn-primary btn-sm w-100 fw-bold">+ Tambah Jadwal Apel / Upacara</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- 3. Import / Template Excel -->
                <div class="col-lg-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">3. Import / Template Excel SKEMARAJA</div>
                        <div class="card-body">
                            <form method="POST" enctype="multipart/form-data" class="d-flex gap-2 mb-2">
                                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                <input type="file" name="file_apel" class="form-control form-control-sm" accept=".xlsx,.xls" required>
                                <button type="submit" name="import_excel_apel" class="btn btn-success btn-sm fw-bold px-3">Import</button>
                            </form>
                            <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>&download_template_apel=1" class="btn btn-outline-secondary btn-sm w-100 fw-semibold">
                                &darr; Download Template Excel (<?= $teks_bulan; ?> <?= $tahun_sel; ?>)
                            </a>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            $cnt_sg_wait_banner = 0;
            foreach ($list_sanggah_au as $sga_b) {
                if (($sga_b['status'] ?? '') === 'Menunggu') $cnt_sg_wait_banner++;
            }
            if ($cnt_sg_wait_banner > 0) { ?>
            <div class="alert alert-warning border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
                <span><i class="bi bi-exclamation-triangle-fill me-1"></i>Terdapat <strong><?= $cnt_sg_wait_banner; ?> pengajuan Sanggah Apel &amp; Upacara</strong> yang menunggu verifikasi pada periode <?= htmlspecialchars($periode); ?>.</span>
                <a href="sanggah_apel_upacara.php?periode=<?= urlencode($periode); ?>&status=Menunggu" class="btn btn-dark btn-sm fw-bold px-3">Verifikasi Sanggah &rarr;</a>
            </div>
            <?php } ?>

            <?php if (!empty($list_web_dukung)) { ?>
            <!-- Daftar Absen Web & Data Dukung Pegawai -->
            <div class="card border-0 shadow-sm mb-4 no-print">
                <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-cloud-check me-1"></i>Data Dukung Absen Web Apel &amp; Upacara (<?= count($list_web_dukung); ?>)</h6>
                    <small class="text-muted">Otomatis terhitung pada rekap di bawah; Admin dapat menyetujui atau menolak.</small>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 260px; overflow-y: auto;">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 12px;">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Pegawai</th>
                                    <th>Jadwal</th>
                                    <th>Status</th>
                                    <th>Waktu Kirim</th>
                                    <th>Foto Master vs Live / Berkas</th>
                                    <th>Verifikasi</th>
                                    <th class="text-end pe-3">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($list_web_dukung as $wd) {
                                    $ji = $wd['jadwal_info'] ?? [];
                                    $sv = $wd['status_verif'] ?? 'Disetujui';
                                ?>
                                <tr>
                                    <td class="ps-3">
                                        <strong><?= htmlspecialchars($wd['nama_pegawai']); ?></strong>
                                        <div class="text-muted"><?= htmlspecialchars($wd['nip']); ?></div>
                                    </td>
                                    <td>
                                        <span class="badge <?= ($ji['jenis'] ?? 'Apel') === 'Upacara' ? 'bg-danger' : 'bg-primary'; ?>"><?= htmlspecialchars($ji['jenis'] ?? 'Apel'); ?></span>
                                        <?= !empty($ji['tanggal']) ? date('d/m/Y', strtotime($ji['tanggal'])) : '-'; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-info text-dark"><?= htmlspecialchars($wd['status_kehadiran']); ?></span>
                                        <?php if (!empty($wd['catatan'])) { ?><div class="text-muted"><?= htmlspecialchars($wd['catatan']); ?></div><?php } ?>
                                    </td>
                                    <td><?= !empty($wd['jam_absen_web']) ? date('d/m H:i', strtotime($wd['jam_absen_web'])) : '-'; ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <?php
                                            $fm_master = $wd['foto_wajah_master'] ?? '';
                                            if (!empty($fm_master) && file_exists("../assets/uploads/wajah_master/" . $fm_master)) {
                                            ?>
                                                <a href="../assets/uploads/wajah_master/<?= urlencode($fm_master); ?>" target="_blank" title="Foto Wajah Master">
                                                    <img src="../assets/uploads/wajah_master/<?= htmlspecialchars($fm_master); ?>" alt="Master" class="rounded border" style="width:36px; height:36px; object-fit:cover;">
                                                </a>
                                            <?php } ?>
                                            <?php if (!empty($wd['file_dukung'])) {
                                                $ext_wd = strtolower(pathinfo($wd['file_dukung'], PATHINFO_EXTENSION));
                                                if (in_array($ext_wd, ['jpg', 'jpeg', 'png'], true)) { ?>
                                                    <a href="../uploads/data_dukung/<?= urlencode($wd['file_dukung']); ?>" target="_blank" title="Foto Live / Bukti (Klik perbesar)">
                                                        <img src="../uploads/data_dukung/<?= htmlspecialchars($wd['file_dukung']); ?>" alt="Live" class="rounded border border-primary" style="width:36px; height:36px; object-fit:cover;">
                                                    </a>
                                                <?php } else { ?>
                                                    <a href="../uploads/data_dukung/<?= urlencode($wd['file_dukung']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11px;">Lihat Berkas</a>
                                                <?php }
                                            } else { echo '<span class="text-muted">-</span>'; } ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="badge <?= $sv === 'Disetujui' ? 'bg-success' : ($sv === 'Ditolak' ? 'bg-danger' : 'bg-warning text-dark'); ?>">
                                            <?= htmlspecialchars($sv); ?>
                                        </span>
                                    </td>
                                    <td class="text-end pe-3">
                                        <form method="POST" class="d-inline-flex gap-1">
                                            <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                            <input type="hidden" name="id_log" value="<?= (int)$wd['id_log']; ?>">
                                            <button type="submit" name="aksi_verif" value="Setujui" class="btn btn-success btn-sm py-0 px-2" style="font-size:11px;">Setujui</button>
                                            <button type="submit" name="aksi_verif" value="Tolak" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:11px;">Tolak</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php } ?>
            </div>
            <?php } ?>

            <!-- Tabel Rekap Matriks Apel & Upacara dengan Matrix Scroll & Freeze Column -->
            <?php if ($is_super_admin) { ?>
            <form method="POST">
                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
            <?php } ?>
                <div class="card border-0 shadow-sm bg-white">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h6 class="fw-bold mb-0">REKAP FINGER APEL DAN UPACARA &mdash; BULAN <?= $teks_bulan; ?> <?= $tahun_sel; ?></h6>
                            <small class="text-muted">Geser tabel ke samping untuk melihat seluruh tanggal pelaksanaan (kolom No &amp; Nama terkunci otomatis).</small>
                        </div>
                        <?php if (!$is_excel && !$is_super_admin) { ?>
                        <div class="d-flex align-items-center gap-2 flex-wrap no-print">
                            <form method="GET" class="d-flex align-items-center gap-1 m-0">
                                <input type="month" name="periode" class="form-control form-control-sm" style="width: 150px;" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" class="btn btn-primary btn-sm fw-bold">Pilih</button>
                            </form>
                            <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>&export=excel" class="btn btn-success btn-sm fw-bold text-nowrap">Export Excel</a>
                            <button type="button" onclick="window.print()" class="btn btn-dark btn-sm fw-bold text-nowrap">Cetak</button>
                        </div>
                        <?php } elseif (!$is_excel && $is_super_admin && !empty($jadwal_list)) { ?>
                        <div class="d-flex align-items-center gap-2 flex-wrap no-print">
                            <span id="statusAutoSaveApel" class="badge bg-success-subtle text-success border border-success-subtle py-2 px-2">
                                <i class="bi bi-cloud-check me-1"></i>Auto-Save Aktif
                            </span>
                            <button type="submit" name="simpan_dan_sinkron_skpk" class="btn btn-primary btn-sm fw-bold px-4">
                                Simpan Perubahan &amp; Sinkron SKPK
                            </button>
                        </div>
                        <?php } ?>
                    </div>

                    <div class="card-body p-0">
                        <div class="matrix-wrapper">
                            <table class="tabel-apel">
                                <thead>
                                    <tr>
                                        <th rowspan="2" class="sticky-col-no">NO</th>
                                        <th rowspan="2" class="sticky-col-nama">NAMA PEGAWAI / NIP</th>
                                        <th rowspan="2" style="min-width:95px;">BULAN</th>
                                        <?php if (!empty($jadwal_list)) { ?>
                                            <th colspan="<?= count($jadwal_list); ?>">TANGGAL PELAKSANAAN APEL &amp; UPACARA</th>
                                        <?php } else { ?>
                                            <th>TANGGAL PELAKSANAAN</th>
                                        <?php } ?>
                                        <th colspan="2" style="background:#fef3c7;">APEL (<?= number_format($trf_apel_au, 2, ',', '.'); ?>%)</th>
                                        <th colspan="2" style="background:#fee2e2;">UPACARA (<?= number_format($trf_upc_au, 2, ',', '.'); ?>%)</th>
                                        <th rowspan="2" style="background:#dcfce7;min-width:110px;">TOTAL<br>POTONGAN (%)</th>
                                    </tr>
                                    <tr>
                                        <?php if (!empty($jadwal_list)) {
                                            foreach ($jadwal_list as $j) {
                                                $id_j = (int)$j['id_jadwal'];
                                                $tgl_d = date('d/m', strtotime($j['tanggal']));
                                                $is_upc = ($j['jenis'] === 'Upacara');
                                                $bg_hdr = $is_upc ? 'background:#fee2e2;color:#991b1b;' : 'background:#fef3c7;color:#92400e;';
                                                $is_on_hdr = ((int)($j['is_online'] ?? 0) === 1);
                                                $tok_qr_j = (!$is_excel && $is_super_admin) ? pastikanTokenQrJadwal($koneksi, $id_j, false) : '';
                                                $qr_btn = (!$is_excel && $is_super_admin)
                                                    ? " <button type='button' class='btn btn-dark btn-sm py-0 px-1 no-print' style='font-size:10px;' onclick=\"bukaModalQrApel({$id_j}, '" . htmlspecialchars(addslashes($j['jenis'] . ' ' . $tgl_d)) . "', '" . htmlspecialchars($tok_qr_j) . "', " . ($is_on_hdr ? 'true' : 'false') . ")\" title='Tampilkan QR Code & Link Chat Zoom'><i class='bi bi-qr-code'></i></button>"
                                                    : '';
                                                $tog_on_lnk = (!$is_excel && $is_super_admin)
                                                    ? " <a href='rekap_apel_upacara.php?periode=" . urlencode($periode) . "&toggle_online_jadwal={$id_j}' class='badge " . ($is_on_hdr ? 'bg-info text-dark' : 'bg-light text-secondary border') . " text-decoration-none no-print' style='font-size:9px;' title='Klik untuk ubah mode Offline / Online Zoom'>" . ($is_on_hdr ? 'Zoom' : 'Kampus') . "</a>"
                                                    : ($is_on_hdr ? " <span class='badge bg-info text-dark' style='font-size:9px;'>Zoom</span>" : '');
                                                $hapus_lnk = (!$is_excel && $is_super_admin)
                                                    ? " <a href='rekap_apel_upacara.php?periode=" . urlencode($periode) . "&hapus_jadwal={$id_j}' onclick=\"return confirm('Hapus jadwal tanggal {$tgl_d}?')\" class='text-danger text-decoration-none fw-bold no-print' title='Hapus Tanggal'>&times;</a>"
                                                    : '';
                                                echo "<th style='min-width:138px;{$bg_hdr}'>{$tgl_d}<br><small>{$j['jenis']}</small>{$tog_on_lnk}{$qr_btn}{$hapus_lnk}</th>";
                                            }
                                        } else {
                                            echo "<th class='text-muted fw-normal'>Belum ada jadwal ditambahkan</th>";
                                        } ?>
                                        <th style="background:#fef3c7;min-width:65px;">WFO</th>
                                        <th style="background:#fef3c7;min-width:75px;">Pot (%)</th>
                                        <th style="background:#fee2e2;min-width:65px;">WFO</th>
                                        <th style="background:#fee2e2;min-width:75px;">Pot (%)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if (!empty($rekap_matriks)) {
                                    $no = 1;
                                    foreach ($rekap_matriks as $rm) {
                                        $id_p = $rm['id_pegawai'];
                                        echo "<tr>";
                                        echo "<td class='sticky-col-no'>{$no}</td>";
                                        echo "<td class='sticky-col-nama text-start'><strong>" . htmlspecialchars($rm['nama']) . "</strong><br><small class='text-muted'>" . htmlspecialchars($rm['nip']) . "</small></td>";
                                        echo "<td class='text-center'>{$teks_bulan}</td>";

                                        if (!empty($jadwal_list)) {
                                            foreach ($jadwal_list as $j) {
                                                $id_j = (int)$j['id_jadwal'];
                                                $sel  = $rm['sel_hari'][$id_j];
                                                $cls_sel = $sel['is_potong'] ? 'sel-potong' : 'sel-aman';
                                                $ov_cur  = $sel['override'];

                                                echo "<td class='text-center {$cls_sel}'>";
                                                echo "<div>" . htmlspecialchars($sel['teks']) . "</div>";
                                                if (!$is_excel && $is_super_admin) {
                                                    echo "<select name='status_sel[{$id_j}][{$id_p}]' onchange=\"ubahStatusApelSel(this, {$id_j}, {$id_p})\" class='form-select form-select-sm mt-1 py-0 px-1 no-print' style='font-size:10px;'>";
                                                    echo "<option value='Otomatis'" . ($ov_cur === 'Otomatis' ? ' selected' : '') . ">Auto</option>";
                                                    echo "<option value='Hadir'" . ($ov_cur === 'Hadir' ? ' selected' : '') . ">Hadir (0%)</option>";
                                                    echo "<option value='Izin/Tugas'" . ($ov_cur === 'Izin/Tugas' ? ' selected' : '') . ">Izin/DL (0%)</option>";
                                                    echo "<option value='Tidak Hadir'" . ($ov_cur === 'Tidak Hadir' ? ' selected' : '') . ">WFO (Potong)</option>";
                                                    echo "</select>";
                                                }
                                                echo "</td>";
                                            }
                                        } else {
                                            echo "<td class='text-center text-muted'>-</td>";
                                        }

                                        echo "<td class='text-center'>{$rm['absen_apel']}</td>";
                                        echo "<td class='text-center'>" . number_format($rm['pot_apel'], 2, ',', '.') . "%</td>";
                                        echo "<td class='text-center'>{$rm['absen_upacara']}</td>";
                                        echo "<td class='text-center'>" . number_format($rm['pot_upacara'], 2, ',', '.') . "%</td>";
                                        echo "<td class='text-center badge-pot-total'>" . number_format($rm['total_pot'], 2, ',', '.') . "%</td>";
                                        echo "</tr>";
                                        $no++;
                                    }
                                } else {
                                    $colspan_kosong = 8 + max(1, count($jadwal_list));
                                    echo "<tr><td colspan='{$colspan_kosong}' class='text-center py-4 text-muted'>Belum ada data pegawai.</td></tr>";
                                } ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php if ($is_super_admin) { ?></form><?php } ?>
        </div>
    </div>
</div>

<?php if (!$is_excel) { ?>
<!-- Modal QR Code Dinamis Apel & Upacara -->
<div class="modal fade" id="modalQrApel" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-qr-code-scan me-2"></i>QR Code Dinamis Apel / Upacara</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center">
                <div class="fw-bold fs-6 mb-1" id="qrJudulJadwal">-</div>
                <div id="qrBadgeOnline" class="d-none mb-2">
                    <span class="badge bg-info text-dark"><i class="bi bi-camera-video-fill me-1"></i>Mode Apel Online / Zoom (Bebas Radius GPS)</span>
                </div>
                <small class="text-muted d-block mb-3" id="qrSubInfo">
                    Peserta di <b>Laptop</b> dapat scan QR di layar. Peserta yang <b>Zoom menggunakan HP</b> cukup klik <b>Link Presensi di Chat Zoom</b> atau ketik <b>Kode Token</b> di bawah.
                </small>
                <div id="qrCanvasContainer" class="d-inline-block p-3 bg-white border rounded shadow-sm mb-3"></div>
                <div class="bg-light border rounded p-2 mb-3 text-start">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="small text-muted fw-semibold">Kode Token (Ketik di HP):</span>
                        <button type="button" class="btn btn-outline-dark btn-sm py-0 px-2" style="font-size:11px;" onclick="salinTeksQr('token', this)">Salin Token</button>
                    </div>
                    <div class="fw-bold text-primary font-monospace fs-6 text-center py-1 bg-white border rounded mb-2" id="qrTokenText" style="letter-spacing:1.5px;">-</div>
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="small text-muted fw-semibold">Link Presensi (Tempel di Chat Zoom):</span>
                        <button type="button" class="btn btn-primary btn-sm py-0 px-2 fw-semibold" style="font-size:11px;" onclick="salinTeksQr('link', this)">
                            <i class="bi bi-clipboard-check me-1"></i>Salin Link Chat Zoom
                        </button>
                    </div>
                    <input type="text" id="qrLinkInput" class="form-control form-control-sm bg-white text-muted" style="font-size:11px;" readonly>
                </div>
                <div class="d-flex justify-content-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-success btn-sm fw-semibold" onclick="downloadQrApel()">
                        <i class="bi bi-download me-1"></i>Download QR (PNG)
                    </button>
                    <button type="button" class="btn btn-outline-danger btn-sm fw-semibold" onclick="acakUlangQrApel()" title="Klik setelah apel selesai agar link di Chat Zoom otomatis hangus">
                        <i class="bi bi-arrow-clockwise me-1"></i>Acak Ulang / Tutup Link
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
let qrJadwalAktifId = 0;
function renderQrApel(idJadwal, token) {
    var box = document.getElementById('qrCanvasContainer');
    var tokEl = document.getElementById('qrTokenText');
    var lnkEl = document.getElementById('qrLinkInput');
    if (!box) return;
    box.innerHTML = '';
    if (tokEl) tokEl.textContent = token;
    var urlQr = new URL('../Pegawai/apel_upacara.php?qr_id=' + idJadwal + '&qr_token=' + encodeURIComponent(token), window.location.href).href;
    if (lnkEl) lnkEl.value = urlQr;
    if (typeof QRCode !== 'undefined') {
        new QRCode(box, { text: urlQr, width: 210, height: 210 });
    } else {
        box.innerHTML = '<div class="small text-break p-2">' + urlQr + '</div>';
    }
}
function bukaModalQrApel(idJadwal, label, token, isOnline) {
    qrJadwalAktifId = idJadwal;
    document.getElementById('qrJudulJadwal').textContent = label;
    var bdgOn = document.getElementById('qrBadgeOnline');
    if (bdgOn) {
        if (isOnline) bdgOn.classList.remove('d-none');
        else bdgOn.classList.add('d-none');
    }
    renderQrApel(idJadwal, token);
    new bootstrap.Modal(document.getElementById('modalQrApel')).show();
}
function salinTeksQr(jenis, btnEl) {
    var val = (jenis === 'token')
        ? (document.getElementById('qrTokenText')?.textContent || '').trim()
        : (document.getElementById('qrLinkInput')?.value || '').trim();
    if (!val) return;
    var selesai = function() {
        if (!btnEl) return;
        var asli = btnEl.innerHTML;
        btnEl.innerHTML = '✓ Tersalin!';
        setTimeout(function() { btnEl.innerHTML = asli; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(val).then(selesai).catch(function() {
            var inp = document.getElementById('qrLinkInput');
            if (inp && jenis === 'link') { inp.select(); document.execCommand('copy'); selesai(); }
        });
    } else {
        var tmp = document.createElement('textarea');
        tmp.value = val;
        document.body.appendChild(tmp);
        tmp.select();
        document.execCommand('copy');
        document.body.removeChild(tmp);
        selesai();
    }
}
function downloadQrApel() {
    var box = document.getElementById('qrCanvasContainer');
    var judul = (document.getElementById('qrJudulJadwal')?.textContent || 'QR_Apel').trim();
    if (!box) return;
    var srcCanvas = box.querySelector('canvas');
    var srcImg = box.querySelector('img');

    var ekspor = function(sumber, w, h) {
        var pad = 28;
        var out = document.createElement('canvas');
        out.width = w + (pad * 2);
        out.height = h + (pad * 2) + 34;
        var ctx = out.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, out.width, out.height);
        ctx.fillStyle = '#0f172a';
        ctx.font = 'bold 15px sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText(judul, out.width / 2, 24);
        ctx.drawImage(sumber, pad, 38, w, h);

        var a = document.createElement('a');
        a.download = 'QR_' + judul.replace(/[^a-zA-Z0-9_-]+/g, '_') + '.png';
        a.href = out.toDataURL('image/png');
        a.click();
    };

    if (srcCanvas) {
        ekspor(srcCanvas, srcCanvas.width || 220, srcCanvas.height || 220);
    } else if (srcImg && srcImg.src) {
        var im = new Image();
        im.onload = function() { ekspor(im, im.width || 220, im.height || 220); };
        im.src = srcImg.src;
    }
}
function acakUlangQrApel() {
    if (!qrJadwalAktifId) return;
    fetch('rekap_apel_upacara.php?rotate_qr=' + qrJadwalAktifId)
        .then(r => r.json())
        .then(d => {
            if (d && d.ok && d.token) {
                renderQrApel(qrJadwalAktifId, d.token);
            }
        });
}
function ubahStatusApelSel(selEl, idJadwal, idPegawai) {
    const td = selEl.closest('td');
    const st = selEl.value;
    if (td) {
        if (st === 'Tidak Hadir') { td.classList.remove('sel-aman'); td.classList.add('sel-potong'); }
        else if (st === 'Hadir' || st === 'Izin/Tugas') { td.classList.remove('sel-potong'); td.classList.add('sel-aman'); }
    }
    const badge = document.getElementById('statusAutoSaveApel');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Menyimpan...';
    }
    const fd = new FormData();
    fd.append('ajax_autosave_apel', '1');
    fd.append('id_jadwal', idJadwal);
    fd.append('id_pegawai', idPegawai);
    fd.append('status_val', st);
    fetch('rekap_apel_upacara.php', { method: 'POST', body: fd })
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
</script>
<?php } ?>
</body>
</html>