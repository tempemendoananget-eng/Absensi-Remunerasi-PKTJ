<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'input_nilai_kinerja');
$is_super_admin = isSuperAdmin($koneksi);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_super_admin) {
    if (isset($_POST['ajax_autosave_kinerja'])) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'msg' => 'Hanya Super Admin yang dapat mengubah nilai kinerja.']);
        exit;
    }
    wajibSuperAdminAksi($koneksi, "input_nilai_kinerja.php");
}
date_default_timezone_set('Asia/Jakarta');

function tambahKolomJikaBelumAdaKinerja($koneksi, string $tabel, string $kolom, string $definisi): void {
    $cek = mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

// Helper membaca file Excel (.xlsx / .xls) tanpa library tambahan
function bacaExcelNilaiKinerja(string $filePath, string $ext): array {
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

    $content = file_get_contents($filePath);
    if ($content !== false && (stripos($content, '<table') !== false || stripos($content, '<tr') !== false)) {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $content);
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $rowArr = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell->nodeName === 'td' || $cell->nodeName === 'th') {
                    $rowArr[] = trim(preg_replace('/\s+/', ' ', $cell->textContent));
                }
            }
            if (!empty($rowArr)) {
                $rows[] = $rowArr;
            }
        }
    }
    return $rows;
}

// Pastikan kolom pendukung pada tabel pegawai & penilaian tersedia
tambahKolomJikaBelumAdaKinerja($koneksi, 'pegawai', 'kategori_pegawai', "ENUM('Tendik','Dosen') NOT NULL DEFAULT 'Tendik'");
tambahKolomJikaBelumAdaKinerja($koneksi, 'pegawai', 'bobot_pedoman', "DECIMAL(5,2) NOT NULL DEFAULT 100.00");
tambahKolomJikaBelumAdaKinerja($koneksi, 'pegawai', 'is_tugas_belajar', "TINYINT(1) NOT NULL DEFAULT 0");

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
tambahKolomJikaBelumAdaKinerja($koneksi, 'penilaian_remunerasi_pegawai', 'bobot_pedoman_periode', "DECIMAL(6,2) DEFAULT NULL");
tambahKolomJikaBelumAdaKinerja($koneksi, 'penilaian_remunerasi_pegawai', 'catatan', "VARCHAR(255) DEFAULT NULL");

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
$teks_bulan = ($nama_bulan_id[$bulan_sel] ?? $bulan_sel) . ' ' . $tahun_sel;

// Cek apakah periode sudah diarsipkan di menu Remunerasi
$q_cek_arsip = mysqli_query($koneksi, "SELECT status_arsip FROM pengaturan_remunerasi_periode WHERE periode='$periode_esc' LIMIT 1");
$cfg_arsip = ($q_cek_arsip && mysqli_num_rows($q_cek_arsip) > 0) ? mysqli_fetch_assoc($q_cek_arsip) : ['status_arsip' => 'Draft'];
$is_archived = (($cfg_arsip['status_arsip'] ?? 'Draft') === 'Diarsipkan') || !$is_super_admin;

// 1. Unduh Template Excel (.xls) Input Nilai Kinerja
if (isset($_GET['download_template_kinerja'])) {
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=Template_Nilai_Kinerja_{$nama_bulan_id[$bulan_sel]}_{$tahun_sel}.xls");

    echo '<table border="1" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:10.5pt;">';
    echo '<thead><tr style="background-color:#e9ecef;font-weight:bold;text-align:center;">';
    echo '<th>NO</th>';
    echo '<th>NIP</th>';
    echo '<th>NAMA_PEGAWAI</th>';
    echo '<th>KATEGORI</th>';
    echo '<th>NILAI_KINERJA_PERSEN</th>';
    echo '<th>POT_DISIPLIN_CUTI_PERSEN</th>';
    echo '<th>BOBOT_PEDOMAN_PERSEN</th>';
    echo '<th>CATATAN_PENILAIAN</th>';
    echo '</tr></thead><tbody>';

    $q_tpl = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nip, p.nama, p.kategori_pegawai, p.bobot_pedoman, p.is_tugas_belajar,
                                            n.nilai_kinerja, n.pot_disiplin_cuti, n.bobot_pedoman_periode, n.catatan
                                     FROM pegawai p
                                     LEFT JOIN penilaian_remunerasi_pegawai n ON p.id_pegawai = n.id_pegawai AND n.periode = '$periode_esc'
                                     ORDER BY p.nama ASC");
    if ($q_tpl) {
        $no_t = 1;
        while ($rt = mysqli_fetch_assoc($q_tpl)) {
            $tubel = ((int)($rt['is_tugas_belajar'] ?? 0) === 1);
            $nk = $tubel ? 100.00 : (float)($rt['nilai_kinerja'] ?? 0.00);
            $pd = $tubel ? 0.00 : (float)($rt['pot_disiplin_cuti'] ?? 0.00);
            $bp = $tubel ? 100.00 : (float)($rt['bobot_pedoman_periode'] ?? ($rt['bobot_pedoman'] ?? 100.00));
            $cat = $tubel ? 'Tugas Belajar S-2/S-3 (Otomatis 100%)' : ($rt['catatan'] ?? '');

            echo '<tr>';
            echo '<td align="center">' . $no_t++ . '</td>';
            echo '<td style="mso-number-format:\@;">' . htmlspecialchars($rt['nip']) . '</td>';
            echo '<td>' . htmlspecialchars($rt['nama']) . '</td>';
            echo '<td align="center">' . htmlspecialchars($rt['kategori_pegawai'] ?? 'Tendik') . '</td>';
            echo '<td align="center">' . number_format($nk, 2, '.', '') . '</td>';
            echo '<td align="center">' . number_format($pd, 2, '.', '') . '</td>';
            echo '<td align="center">' . number_format($bp, 2, '.', '') . '</td>';
            echo '<td>' . htmlspecialchars($cat) . '</td>';
            echo '</tr>';
        }
    }
    echo '</tbody></table>';
    exit;
}

// 2. Proses Upload File Excel (.xlsx / .xls) Nilai Kinerja
if (isset($_POST['import_excel_kinerja']) && !$is_archived) {
    if (!empty($_FILES['file_kinerja']['tmp_name'])) {
        $tmp_file  = $_FILES['file_kinerja']['tmp_name'];
        $orig_name = $_FILES['file_kinerja']['name'] ?? '';
        $ext       = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

        if (!in_array($ext, ['xlsx', 'xls'])) {
            $_SESSION['flash_error'] = "Format file harus Excel (<b>.xlsx</b> atau <b>.xls</b>).";
            header("Location: input_nilai_kinerja.php?periode=" . urlencode($periode));
            exit;
        }

        $rows = bacaExcelNilaiKinerja($tmp_file, $ext);
        if (count($rows) < 2) {
            $_SESSION['flash_error'] = "File Excel kosong atau tidak terbaca. Gunakan <b>Template Excel</b> yang tersedia.";
            header("Location: input_nilai_kinerja.php?periode=" . urlencode($periode));
            exit;
        }

        // Deteksi baris header secara otomatis (mendukung Template Sistem di baris 1 maupun Ekspor ECC di baris 9)
        $header_row_idx = 0;
        $c_nip   = false;
        $c_nama  = false;
        $c_kin   = false;
        $c_dis   = false;
        $c_bobot = false;
        $c_cat   = false;
        $c_pred  = false;

        $batas_scan = min(25, count($rows));
        for ($hi = 0; $hi < $batas_scan; $hi++) {
            $kandidat_hdr = array_map(fn($v) => strtoupper(trim((string)$v)), $rows[$hi]);
            $idx_nip_k = array_search('NIP', $kandidat_hdr);
            $idx_kin_k = false;
            $idx_nam_k = false;
            foreach ($kandidat_hdr as $idx_h => $lbl_h) {
                if ($lbl_h === '') continue;
                if (strpos($lbl_h, 'KINERJA') !== false && strpos($lbl_h, 'PREDIKAT') === false) {
                    $idx_kin_k = $idx_h;
                }
                if ($lbl_h === 'NAMA_PEGAWAI' || $lbl_h === 'NAMA' || strpos($lbl_h, 'NAMA LENGKAP') !== false || strpos($lbl_h, 'NAMA PEGAWAI') !== false) {
                    $idx_nam_k = $idx_h;
                }
            }
            if ($idx_nip_k !== false && ($idx_kin_k !== false || $idx_nam_k !== false)) {
                $header_row_idx = $hi;
                $c_nip  = $idx_nip_k;
                $c_nama = $idx_nam_k;
                $c_kin  = $idx_kin_k;
                foreach ($kandidat_hdr as $idx_h => $lbl_h) {
                    if ($lbl_h === '') continue;
                    if (strpos($lbl_h, 'DISIPLIN') !== false || strpos($lbl_h, 'CUTI') !== false) $c_dis = $idx_h;
                    elseif (strpos($lbl_h, 'BOBOT') !== false || strpos($lbl_h, 'PEDOMAN') !== false) $c_bobot = $idx_h;
                    elseif (strpos($lbl_h, 'CATATAN') !== false || strpos($lbl_h, 'KETERANGAN') !== false) $c_cat = $idx_h;
                    elseif (strpos($lbl_h, 'PREDIKAT') !== false) $c_pred = $idx_h;
                }
                break;
            }
        }

        if ($c_nip === false) $c_nip = 1;
        if ($c_nama === false) $c_nama = 2;
        if ($c_kin === false) $c_kin = 4;

        $normalisasiNama = function(string $nama): string {
            $s = strtoupper(trim($nama));
            // Hapus gelar belakang setelah koma (misal: ", S.T., M.T.")
            if (strpos($s, ',') !== false) {
                $s = explode(',', $s)[0];
            }
            // Hapus gelar depan umum
            $s = preg_replace('/^(DRG\.|DRS\.|DR\.|IR\.|PROF\.|APT\.|H\.|HJ\.)\s+/i', '', $s);
            // Hapus tanda baca & spasi berlebih
            $s = preg_replace('/[^A-Z0-9\s]/', ' ', $s);
            $s = trim(preg_replace('/\s+/', ' ', $s));
            return $s;
        };

        $peg_map_nip      = [];
        $peg_map_nama     = [];
        $peg_map_norm     = [];
        $peg_list_all     = [];
        $qp_all = mysqli_query($koneksi, "SELECT id_pegawai, nip, nama, kategori_pegawai, is_tugas_belajar, bobot_pedoman FROM pegawai");
        if ($qp_all) {
            while ($rp = mysqli_fetch_assoc($qp_all)) {
                $nip_clean = preg_replace('/\D/', '', trim((string)$rp['nip']));
                if ($nip_clean !== '') $peg_map_nip[$nip_clean] = $rp;
                $peg_map_nip[trim((string)$rp['nip'])] = $rp;
                $peg_map_nama[strtoupper(trim((string)$rp['nama']))] = $rp;
                $norm_db = $normalisasiNama((string)$rp['nama']);
                if ($norm_db !== '') $peg_map_norm[$norm_db] = $rp;
                $peg_list_all[] = ['norm' => $norm_db, 'data' => $rp];
            }
        }

        $berhasil = 0;
        $via_nip  = 0;
        $via_nama = 0;
        $tidak_cocok = [];

        for ($i = $header_row_idx + 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $nip_raw   = trim((string)($r[$c_nip] ?? ''));
            $nip_clean = preg_replace('/\D/', '', $nip_raw);
            $nama_raw  = trim((string)($r[$c_nama] ?? ''));
            $nama_up   = strtoupper($nama_raw);
            if ($nip_raw === '' && $nama_up === '') continue;

            $peg_info = null;
            if ($nip_clean !== '' && isset($peg_map_nip[$nip_clean])) {
                $peg_info = $peg_map_nip[$nip_clean];
                $via_nip++;
            } elseif ($nip_raw !== '' && isset($peg_map_nip[$nip_raw])) {
                $peg_info = $peg_map_nip[$nip_raw];
                $via_nip++;
            } elseif ($nama_up !== '' && isset($peg_map_nama[$nama_up])) {
                $peg_info = $peg_map_nama[$nama_up];
                $via_nama++;
            } else {
                $norm_in = $normalisasiNama($nama_raw);
                if ($norm_in !== '' && isset($peg_map_norm[$norm_in])) {
                    $peg_info = $peg_map_norm[$norm_in];
                    $via_nama++;
                } elseif ($norm_in !== '') {
                    // Fallback fuzzy matching kemiripan nama >= 85%
                    $best_pct = 0;
                    $best_peg = null;
                    foreach ($peg_list_all as $cand) {
                        if ($cand['norm'] === '') continue;
                        similar_text($norm_in, $cand['norm'], $pct);
                        if ($pct > $best_pct) {
                            $best_pct = $pct;
                            $best_peg = $cand['data'];
                        }
                    }
                    if ($best_pct >= 85 && $best_peg !== null) {
                        $peg_info = $best_peg;
                        $via_nama++;
                    }
                }
            }

            if (!$peg_info) {
                if ($nama_raw !== '' || $nip_raw !== '') {
                    $tidak_cocok[] = htmlspecialchars($nama_raw ?: $nip_raw) . ($nip_raw !== '' ? " ({$nip_raw})" : '');
                }
                continue;
            }

            $id_p = (int)$peg_info['id_pegawai'];
            if ((int)($peg_info['is_tugas_belajar'] ?? 0) === 1) continue; // Tubel dikunci 100%

            $max_plafon = (($peg_info['kategori_pegawai'] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
            $n_kin_raw  = str_replace(['%', ' '], '', (string)($r[$c_kin] ?? '100'));
            $n_kin      = min($max_plafon, max(0, (float)str_replace(',', '.', $n_kin_raw)));

            $p_dis = ($c_dis !== false)
                ? min(100, max(0, (float)str_replace(',', '.', (string)($r[$c_dis] ?? 0))))
                : 0.00;
            $b_ped = ($c_bobot !== false)
                ? min(100, max(0, (float)str_replace(',', '.', (string)($r[$c_bobot] ?? 100))))
                : (float)($peg_info['bobot_pedoman'] ?? 100.00);
            $cat_val = ($c_cat !== false)
                ? trim((string)($r[$c_cat] ?? ''))
                : (($c_pred !== false && !empty($r[$c_pred])) ? 'ECC: ' . trim((string)$r[$c_pred]) : '');
            $cat_s = mysqli_real_escape_string($koneksi, $cat_val);

            $set_update = "nilai_kinerja='$n_kin'";
            if ($c_dis !== false)   $set_update .= ", pot_disiplin_cuti='$p_dis'";
            if ($c_bobot !== false) $set_update .= ", bobot_pedoman_periode='$b_ped'";
            if ($cat_val !== '')    $set_update .= ", catatan='$cat_s'";

            mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                    (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, bobot_pedoman_periode, catatan)
                                    VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$b_ped', '$cat_s')
                                    ON DUPLICATE KEY UPDATE $set_update");
            $berhasil++;
        }

        $msg_ok = "Import Excel berhasil untuk <b>$berhasil pegawai</b> (Cocok NIP: <b>$via_nip</b>, Cocok Nama/Normalisasi: <b>$via_nama</b>) dan langsung tersinkron ke <b>Remunerasi (SKPK)</b>.";
        if (!empty($tidak_cocok)) {
            $preview_skip = implode(', ', array_slice($tidak_cocok, 0, 8));
            $sisa_skip = count($tidak_cocok) > 8 ? ' dan ' . (count($tidak_cocok) - 8) . ' lainnya' : '';
            $msg_ok .= "<br><small class='text-muted'>Dilewati (" . count($tidak_cocok) . " belum terdaftar di Data Pegawai): {$preview_skip}{$sisa_skip}.</small>";
        }
        $_SESSION['flash_sukses'] = $msg_ok;
    } else {
        $_SESSION['flash_error'] = "Silakan pilih file Excel (.xlsx / .xls) terlebih dahulu.";
    }
    header("Location: input_nilai_kinerja.php?periode=" . urlencode($periode));
    exit;
}

// 3. Simpan Input Manual dari Form Tabel & Sinkronkan ke Remunerasi
// Endpoint AJAX Auto-Save per Baris Pegawai
if (isset($_POST['ajax_autosave_kinerja']) && !$is_archived) {
    header('Content-Type: application/json; charset=UTF-8');
    $id_p = (int)($_POST['id_pegawai'] ?? 0);
    if ($id_p <= 0) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $is_tubel   = ((int)($_POST['tubel'] ?? 0) === 1);
    $max_plafon = (($_POST['kategori'] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;
    $n_kin      = $is_tubel ? 100.00 : min($max_plafon, max(0, (float)($_POST['nilai_kinerja'] ?? 100)));
    $p_dis      = $is_tubel ? 0.00   : min(100, max(0, (float)($_POST['pot_disiplin_cuti'] ?? 0)));
    $b_ped      = $is_tubel ? 100.00 : min(100, max(0, (float)($_POST['bobot_pedoman_periode'] ?? 100)));
    $cat_s      = mysqli_real_escape_string($koneksi, trim((string)($_POST['catatan'] ?? '')));

    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                            (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, bobot_pedoman_periode, catatan)
                            VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$b_ped', '$cat_s')
                            ON DUPLICATE KEY UPDATE
                                nilai_kinerja='$n_kin',
                                pot_disiplin_cuti='$p_dis',
                                bobot_pedoman_periode='$b_ped',
                                catatan='$cat_s'");
    echo json_encode(['ok' => true, 'waktu' => date('H:i:s')]);
    exit;
}

if (isset($_POST['simpan_nilai_kinerja']) && !$is_archived) {
    $kin_arr   = $_POST['nilai_kinerja'] ?? [];
    $dis_arr   = $_POST['pot_disiplin_cuti'] ?? [];
    $bobot_arr = $_POST['bobot_pedoman_periode'] ?? [];
    $cat_arr   = $_POST['catatan'] ?? [];
    $kat_arr   = $_POST['kategori_hidden'] ?? [];
    $tubel_arr = $_POST['tubel_hidden'] ?? [];

    foreach ($kin_arr as $id_peg_raw => $n_kin_raw) {
        $id_p = (int)$id_peg_raw;
        $is_tubel = ((int)($tubel_arr[$id_peg_raw] ?? 0) === 1);
        $max_plafon = (($kat_arr[$id_peg_raw] ?? 'Tendik') === 'Dosen') ? 200.00 : 150.00;

        $n_kin = $is_tubel ? 100.00 : min($max_plafon, max(0, (float)$n_kin_raw));
        $p_dis = $is_tubel ? 0.00   : min(100, max(0, (float)($dis_arr[$id_peg_raw] ?? 0)));
        $b_ped = $is_tubel ? 100.00 : min(100, max(0, (float)($bobot_arr[$id_peg_raw] ?? 100)));
        $cat_s = mysqli_real_escape_string($koneksi, trim($cat_arr[$id_peg_raw] ?? ''));

        mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai 
                                (periode, id_pegawai, nilai_kinerja, pot_disiplin_cuti, bobot_pedoman_periode, catatan)
                                VALUES ('$periode_esc', '$id_p', '$n_kin', '$p_dis', '$b_ped', '$cat_s')
                                ON DUPLICATE KEY UPDATE
                                    nilai_kinerja='$n_kin',
                                    pot_disiplin_cuti='$p_dis',
                                    bobot_pedoman_periode='$b_ped',
                                    catatan='$cat_s'");
    }

    $_SESSION['flash_sukses'] = "Nilai Kinerja, Potongan Disiplin/Cuti, dan Bobot Pedoman berhasil disimpan dan <b>otomatis tersinkron ke Remunerasi (SKPK)</b>.";
    header("Location: input_nilai_kinerja.php?periode=" . urlencode($periode));
    exit;
}

// Ambil seluruh data pegawai + nilai kinerja tersimpan untuk periode terpilih
$data_kinerja = [];
$sql_scope_kin = sqlFilterUnitPegawai($koneksi, 'p');
$q_list = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nip, p.nama, p.kategori_pegawai, p.bobot_pedoman, p.is_tugas_belajar, p.is_ketua_tim,
                                         j.nama_jabatan, j.kelas_jabatan,
                                         n.nilai_kinerja, n.pot_disiplin_cuti, n.pot_apel_upacara, n.bobot_pedoman_periode, n.catatan
                                  FROM pegawai p
                                  LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
                                  LEFT JOIN penilaian_remunerasi_pegawai n ON p.id_pegawai = n.id_pegawai AND n.periode = '$periode_esc'
                                  WHERE 1=1 $sql_scope_kin
                                  ORDER BY p.nama ASC");
if ($q_list) {
    while ($row = mysqli_fetch_assoc($q_list)) {
        $is_tubel = ((int)($row['is_tugas_belajar'] ?? 0) === 1);
        $is_katim = ((int)($row['is_ketua_tim'] ?? 0) === 1);
        $kelas = $is_tubel ? '7' : ($is_katim ? '12' : ($row['kelas_jabatan'] ?? '-'));

        $nk = $is_tubel ? 100.00 : (float)($row['nilai_kinerja'] ?? 0.00);
        $pd = $is_tubel ? 0.00   : (float)($row['pot_disiplin_cuti'] ?? 0.00);
        $bp = $is_tubel ? 100.00 : (($row['bobot_pedoman_periode'] !== null) ? (float)$row['bobot_pedoman_periode'] : (float)($row['bobot_pedoman'] ?? 100.00));

        $data_kinerja[] = [
            'id_pegawai'        => (int)$row['id_pegawai'],
            'nip'               => $row['nip'],
            'nama'              => $row['nama'],
            'jabatan'           => $row['nama_jabatan'] ?? '-',
            'kelas_jabatan'     => $kelas,
            'kategori_pegawai'  => $row['kategori_pegawai'] ?? 'Tendik',
            'is_tugas_belajar'  => $is_tubel ? 1 : 0,
            'nilai_kinerja'     => $nk,
            'pot_disiplin_cuti' => $pd,
            'pot_apel_upacara'  => (float)($row['pot_apel_upacara'] ?? 0.00),
            'bobot_pedoman'     => $bp,
            'catatan'           => $row['catatan'] ?? ''
        ];
    }
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Input Nilai Kinerja Pegawai - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .matrix-wrapper {
            overflow-x: auto;
            overflow-y: auto;
            max-height: 72vh;
            position: relative;
        }
        .tabel-kinerja {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: #fff;
        }
        .tabel-kinerja th, .tabel-kinerja td {
            vertical-align: middle;
            font-size: 13px;
            border-right: 1px solid #dee2e6;
            border-bottom: 1px solid #dee2e6;
        }
        .tabel-kinerja thead th {
            background-color: #f8f9fa;
            position: sticky;
            top: 0;
            z-index: 3;
            border-top: 1px solid #dee2e6;
        }
        .sticky-col-no {
            position: sticky;
            left: 0;
            background: #fff;
            z-index: 2;
            min-width: 45px;
            width: 45px;
            text-align: center;
        }
        .sticky-col-nama {
            position: sticky;
            left: 45px;
            background: #fff;
            z-index: 2;
            min-width: 220px;
            border-right: 2px solid #cbd5e1 !important;
        }
        .tabel-kinerja thead th.sticky-col-no,
        .tabel-kinerja thead th.sticky-col-nama {
            background: #f8f9fa;
            z-index: 5;
        }
    </style>
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <?php if ($is_super_admin) { ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h4 class="fw-bold mb-0">Input Nilai Kinerja &amp; Disiplin Pegawai</h4>
                        <?php if ($is_archived) { ?>
                            <span class="badge bg-dark">DIARSIPKAN (TERKUNCI)</span>
                        <?php } else { ?>
                            <span class="badge bg-success">TERHUBUNG OTOMATIS KE REMUNERASI</span>
                        <?php } ?>
                    </div>
                    <small class="text-muted">
                        Periode: <strong><?= htmlspecialchars($teks_bulan); ?></strong> &bull;
                        Plafon Kinerja: <strong>Tendik Maks. 150%</strong> | <strong>Dosen Maks. 200%</strong> | <strong>Tugas Belajar 100%</strong>
                    </small>
                </div>
                <div class="d-flex gap-2">
                    <a href="remunerasi.php?periode=<?= urlencode($periode); ?>" class="btn btn-primary btn-sm fw-bold px-3">
                        Lihat Hasil di Remunerasi (SKPK) &rarr;
                    </a>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <?php if ($is_archived) { ?>
                <div class="alert alert-warning">
                    Periode <strong><?= htmlspecialchars($teks_bulan); ?></strong> berstatus <strong>Diarsipkan</strong> di menu Remunerasi. Buka kunci arsip di halaman Remunerasi jika ingin mengubah nilai kinerja.
                </div>
            <?php } ?>

            <!-- Panel Filter Periode & Upload Excel -->
            <div class="row g-3 mb-4">
                <div class="col-lg-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">1. Pilih Periode Penilaian</div>
                        <div class="card-body">
                            <form method="GET" class="d-flex gap-2 mb-2">
                                <input type="month" name="periode" class="form-control form-control-sm" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Tampilkan</button>
                            </form>
                            <div class="small text-muted">
                                Setiap perubahan nilai langsung masuk ke kolom <strong>Nilai Kinerja (%)</strong> dan <strong>Unsur Pengurang</strong> di Lampiran SKPK.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">2. Input Massal via Excel (.xlsx / .xls)</div>
                        <div class="card-body">
                            <div class="small text-muted mb-2">
                                Mendukung upload langsung file ekspor <b>ECC PKTJ</b> (<code>Rekap Kinerja Pegawai</code>) maupun <b>Template Excel</b> sistem. Pencocokan otomatis memprioritaskan <b>NIP</b>, lalu normalisasi nama (mengabaikan perbedaan gelar/tanda baca).
                            </div>
                            <div class="d-flex flex-wrap gap-2 align-items-center">
                                <a href="input_nilai_kinerja.php?periode=<?= urlencode($periode); ?>&download_template_kinerja=1" class="btn btn-outline-success btn-sm fw-semibold">
                                    1. Unduh Template Excel (.xls)
                                </a>
                                <form method="POST" enctype="multipart/form-data" class="d-flex gap-2 flex-grow-1">
                                    <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                    <input type="file" name="file_kinerja" accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel" class="form-control form-control-sm" <?= $is_archived ? 'disabled' : 'required'; ?>>
                                    <button type="submit" name="import_excel_kinerja" class="btn btn-success btn-sm fw-bold text-nowrap" <?= $is_archived ? 'disabled' : ''; ?>>
                                        2. Upload Excel
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Input Nilai Kinerja Pegawai -->
            <?php } ?>
            <div class="card border-0 shadow-sm">
                <?php if ($is_super_admin) { ?>
                <form method="POST">
                    <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                <?php } ?>
                    <div class="card-header bg-white py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-bold">Daftar Penilaian Kinerja — <?= htmlspecialchars($teks_bulan); ?></span>
                            <input type="text" id="cariPegawaiKinerja" class="form-control form-control-sm" style="width: 220px;" placeholder="Cari Nama / NIP...">
                            <select id="filterKategoriKinerja" class="form-select form-select-sm" style="width: 150px;">
                                <option value="">Semua Kategori</option>
                                <option value="Tendik">Tendik (Maks 150%)</option>
                                <option value="Dosen">Dosen (Maks 200%)</option>
                            </select>
                        </div>
                        <?php if (!$is_super_admin) { ?>
                            <form method="GET" class="d-flex align-items-center gap-1 m-0">
                                <input type="month" name="periode" class="form-control form-control-sm" style="width: 150px;" value="<?= htmlspecialchars($periode); ?>">
                                <button type="submit" class="btn btn-primary btn-sm fw-bold">Tampilkan</button>
                            </form>
                        <?php } elseif (!$is_archived) { ?>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <span id="statusAutoSaveKinerja" class="badge bg-success-subtle text-success border border-success-subtle py-2 px-2">
                                    <i class="bi bi-cloud-check me-1"></i>Auto-Save Aktif
                                </span>
                                <button type="button" class="btn btn-outline-danger btn-sm" onclick="resetSemuaNilaiNol()">Reset Kinerja ke 0%</button>
                                <button type="submit" name="simpan_nilai_kinerja" class="btn btn-primary btn-sm fw-bold px-3">
                                    Simpan &amp; Sinkronkan ke Remunerasi
                                </button>
                            </div>
                        <?php } ?>
                    </div>
                    <div class="card-body p-0">
                        <div class="matrix-wrapper">
                            <table class="table table-hover align-middle mb-0 tabel-kinerja">
                                <thead class="table-light text-center">
                                    <tr>
                                        <th width="45" class="sticky-col-no">NO</th>
                                        <th style="min-width: 220px;" class="sticky-col-nama">NAMA PEGAWAI</th>
                                        <th>JABATAN &amp; KELAS</th>
                                        <th width="105">KATEGORI</th>
                                        <th width="145">NILAI KINERJA (%)</th>
                                        <th width="150">POT. HUKDIS + CUTI (%)</th>
                                        <th width="135">% BOBOT PEDOMAN</th>
                                        <th style="min-width: 180px;">CATATAN PENILAIAN</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($data_kinerja)) { ?>
                                        <?php $no = 1; foreach ($data_kinerja as $dk) {
                                            $id_p = $dk['id_pegawai'];
                                            $tubel = ($dk['is_tugas_belajar'] === 1);
                                            $is_dosen = ($dk['kategori_pegawai'] === 'Dosen');
                                            $max_plafon = $is_dosen ? 200 : 150;
                                        ?>
                                            <tr class="baris-kinerja" data-pegawai="<?= $id_p; ?>" data-kategori="<?= htmlspecialchars($dk['kategori_pegawai']); ?>">
                                                <td class="text-center sticky-col-no"><?= $no++; ?></td>
                                                <td class="kolom-nama-kinerja sticky-col-nama">
                                                    <strong><?= htmlspecialchars($dk['nama']); ?></strong>
                                                    <br><small class="text-muted"><?= htmlspecialchars($dk['nip']); ?></small>
                                                    <?php if ($tubel) { ?>
                                                        <span class="badge bg-warning text-dark">Tugas Belajar S-2/S-3</span>
                                                    <?php } ?>
                                                </td>
                                                <td>
                                                    <div><?= htmlspecialchars($dk['jabatan']); ?></div>
                                                    <small class="text-muted">Kelas Jabatan: <strong><?= htmlspecialchars($dk['kelas_jabatan']); ?></strong></small>
                                                </td>
                                                <td class="text-center">
                                                    <span class="badge <?= $is_dosen ? 'bg-info text-dark' : 'bg-secondary'; ?>">
                                                        <?= htmlspecialchars($dk['kategori_pegawai']); ?>
                                                    </span>
                                                    <div class="small text-muted mt-1">Maks. <?= $max_plafon; ?>%</div>
                                                </td>
                                                <td class="text-center">
                                                    <input type="hidden" name="kategori_hidden[<?= $id_p; ?>]" value="<?= htmlspecialchars($dk['kategori_pegawai']); ?>">
                                                    <input type="hidden" name="tubel_hidden[<?= $id_p; ?>]" value="<?= $tubel ? 1 : 0; ?>">
                                                    <?php if ($is_archived || $tubel) { ?>
                                                        <strong><?= number_format($dk['nilai_kinerja'], 2, ',', '.'); ?>%</strong>
                                                        <input type="hidden" name="nilai_kinerja[<?= $id_p; ?>]" value="<?= number_format($dk['nilai_kinerja'], 2, '.', ''); ?>">
                                                    <?php } else { ?>
                                                        <input type="number" step="0.01" min="0" max="<?= $max_plafon; ?>"
                                                               name="nilai_kinerja[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center fw-bold mx-auto inp-nk"
                                                               style="max-width: 110px;"
                                                               value="<?= number_format($dk['nilai_kinerja'], 2, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($is_archived || $tubel) { ?>
                                                        <?= number_format($dk['pot_disiplin_cuti'], 2, ',', '.'); ?>%
                                                        <input type="hidden" name="pot_disiplin_cuti[<?= $id_p; ?>]" value="<?= number_format($dk['pot_disiplin_cuti'], 2, '.', ''); ?>">
                                                    <?php } else { ?>
                                                        <input type="number" step="0.01" min="0" max="100"
                                                               name="pot_disiplin_cuti[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center mx-auto"
                                                               style="max-width: 105px;"
                                                               value="<?= number_format($dk['pot_disiplin_cuti'], 2, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($is_archived || $tubel) { ?>
                                                        <?= number_format($dk['bobot_pedoman'], 0); ?>%
                                                        <input type="hidden" name="bobot_pedoman_periode[<?= $id_p; ?>]" value="<?= number_format($dk['bobot_pedoman'], 0, '.', ''); ?>">
                                                    <?php } else { ?>
                                                        <input type="number" step="1" min="0" max="100"
                                                               name="bobot_pedoman_periode[<?= $id_p; ?>]"
                                                               class="form-control form-control-sm text-center mx-auto"
                                                               style="max-width: 95px;"
                                                               value="<?= number_format($dk['bobot_pedoman'], 0, '.', ''); ?>">
                                                    <?php } ?>
                                                </td>
                                                <td>
                                                    <?php if ($is_archived || $tubel) { ?>
                                                        <small class="text-muted"><?= htmlspecialchars($tubel ? 'Tugas Belajar (100%)' : ($dk['catatan'] ?: '-')); ?></small>
                                                        <input type="hidden" name="catatan[<?= $id_p; ?>]" value="<?= htmlspecialchars($dk['catatan']); ?>">
                                                    <?php } else { ?>
                                                        <input type="text" name="catatan[<?= $id_p; ?>]" class="form-control form-control-sm"
                                                               placeholder="Catatan SKP / Hukdis / Cuti..."
                                                               value="<?= htmlspecialchars($dk['catatan']); ?>">
                                                    <?php } ?>
                                                </td>
                                            </tr>
                                        <?php } ?>
                                    <?php } else { ?>
                                        <tr><td colspan="8" class="text-center py-4 text-muted">Belum ada data pegawai.</td></tr>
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
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function filterTabelKinerja() {
    const q = (document.getElementById('cariPegawaiKinerja')?.value || '').toLowerCase();
    const kat = document.getElementById('filterKategoriKinerja')?.value || '';
    document.querySelectorAll('.baris-kinerja').forEach(tr => {
        const nama = tr.querySelector('.kolom-nama-kinerja')?.textContent.toLowerCase() || '';
        const katRow = tr.dataset.kategori || '';
        const cocokNama = nama.includes(q);
        const cocokKat = (kat === '' || katRow === kat);
        tr.style.display = (cocokNama && cocokKat) ? '' : 'none';
    });
}
document.getElementById('cariPegawaiKinerja')?.addEventListener('input', filterTabelKinerja);
document.getElementById('filterKategoriKinerja')?.addEventListener('change', filterTabelKinerja);

function resetSemuaNilaiNol() {
    if (!confirm('Ubah seluruh nilai kinerja pada periode ini menjadi 0,00% (kecuali Tugas Belajar)?')) return;
    document.querySelectorAll('.inp-nk').forEach(inp => {
        if (!inp.readOnly && !inp.disabled) {
            inp.value = '0.00';
        }
    });
    const badge = document.getElementById('statusAutoSaveKinerja');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Klik Simpan untuk menyimpan nilai 0%';
    }
}

function autoSaveBarisKinerja(tr) {
    if (!tr) return;
    const pid = tr.getAttribute('data-pegawai');
    if (!pid) return;
    const badge = document.getElementById('statusAutoSaveKinerja');
    if (badge) {
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle py-2 px-2';
        badge.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Menyimpan...';
    }
    const fd = new FormData();
    fd.append('ajax_autosave_kinerja', '1');
    fd.append('periode', '<?= htmlspecialchars($periode, ENT_QUOTES, "UTF-8"); ?>');
    fd.append('id_pegawai', pid);
    fd.append('kategori', tr.querySelector('input[name^="kategori_hidden"]')?.value || 'Tendik');
    fd.append('tubel', tr.querySelector('input[name^="tubel_hidden"]')?.value || '0');
    fd.append('nilai_kinerja', tr.querySelector('input[name^="nilai_kinerja"]')?.value || '100');
    fd.append('pot_disiplin_cuti', tr.querySelector('input[name^="pot_disiplin_cuti"]')?.value || '0');
    fd.append('bobot_pedoman_periode', tr.querySelector('input[name^="bobot_pedoman_periode"]')?.value || '100');
    fd.append('catatan', tr.querySelector('input[name^="catatan"]')?.value || '');

    fetch('input_nilai_kinerja.php', { method: 'POST', body: fd })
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

document.querySelectorAll('.baris-kinerja').forEach(tr => {
    tr.querySelectorAll('input[type="number"], input[type="text"]').forEach(inp => {
        inp.addEventListener('change', () => autoSaveBarisKinerja(tr));
    });
});
</script>
</body>
</html>