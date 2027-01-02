<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/tarif_potongan.php';
$tarif_p2_rk = getTarifPotonganP2($koneksi);
$trf_telat_rk = $tarif_p2_rk['telat_jam'];
$trf_tk_rk    = $tarif_p2_rk['tk_hari'];

wajibAksesMenu($koneksi, 'rekap_absensi');
$is_super_admin = isSuperAdmin($koneksi);

date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom & tabel pendukung tersedia otomatis
$kolom_abs_cek = [
    'status_kerja' => "VARCHAR(50) DEFAULT NULL",
    'status_waktu' => "VARCHAR(30) DEFAULT 'Tepat Waktu'",
    'jam_keluar'   => "TIME DEFAULT NULL",
    'keterangan'   => "TEXT DEFAULT NULL"
];
foreach ($kolom_abs_cek as $nk => $tk) {
    $cek_k = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE '$nk'");
    if ($cek_k and mysqli_num_rows($cek_k) == 0) {
        mysqli_query($koneksi, "ALTER TABLE absensi ADD COLUMN `$nk` $tk");
    }
}

$cek_tk_peg = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai LIKE 'tipe_kerja'");
if ($cek_tk_peg and mysqli_num_rows($cek_tk_peg) == 0) {
    mysqli_query($koneksi, "ALTER TABLE pegawai ADD COLUMN `tipe_kerja` VARCHAR(20) NOT NULL DEFAULT 'Reguler'");
}
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_libur_shift` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `keterangan` VARCHAR(100) DEFAULT 'Libur Shift',
    UNIQUE KEY `unik_peg_tgl` (`id_pegawai`, `tanggal`)
)");
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_shift_pegawai` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `id_jam` INT DEFAULT NULL,
    `is_libur` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `unik_pegawai_tanggal` (`id_pegawai`, `tanggal`)
)");

// Normalisasi otomatis status WFA yang masuk dari Portal Pegawai
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE UPPER(TRIM(COALESCE(status, ''))) = 'WFA' AND (status_kerja IS NULL OR TRIM(status_kerja) = '' OR UPPER(TRIM(status_kerja)) = 'HADIR')");
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE UPPER(TRIM(COALESCE(status_kerja, ''))) = 'WFA'");
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE (status_kerja IS NULL OR TRIM(status_kerja) = '' OR UPPER(TRIM(status_kerja)) IN ('HADIR','WFO')) AND (LOWER(COALESCE(keterangan, '')) LIKE '%wfa%' OR LOWER(COALESCE(keterangan, '')) LIKE '%work from anywhere%')");

// Helper menentukan status kehadiran terpadu (kebal perbedaan kolom status vs status_kerja dari portal pegawai)
function getStatusKehadiranTerpadu($row) {
    $sk = strtoupper(trim($row['status_kerja'] ?? ''));
    $st = strtoupper(trim($row['status'] ?? ''));

    if ($sk === 'WFA' || $st === 'WFA') return 'WFA';
    if ($sk === 'WFH' || $st === 'WFH') return 'WFH';
    if ($sk === 'DINAS LUAR' || $st === 'DINAS LUAR') return 'Dinas Luar';
    if ($sk === 'DINAS DALAM' || $st === 'DINAS DALAM') return 'Dinas Dalam';
    if ($sk === 'CUTI' || $st === 'CUTI') return 'Cuti';
    if ($sk === 'SAKIT' || $st === 'SAKIT') return 'Sakit';
    if ($sk === 'IZIN' || $st === 'IZIN') return 'Izin';
    if ($sk === 'WFO' || $sk === 'HADIR' || $st === 'HADIR' || $st === 'WFO') return 'WFO';

    return !empty($row['status_kerja']) ? trim($row['status_kerja']) : trim($row['status'] ?? '');
}

// Helper baca file .xlsx Digital Office Kemenhub secara native (tanpa Composer)
function colLettersToIndex($letters) {
    $letters = strtoupper($letters);
    $num = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $num = $num * 26 + (ord($letters[$i]) - 64);
    }
    return $num;
}

function bacaSheetPertamaXlsx($filePath) {
    if (!class_exists('ZipArchive')) return false;
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) return false;

    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        $sx = @simplexml_load_string($ssXml);
        if ($sx) {
            foreach ($sx->si as $si) {
                $txt = '';
                if (isset($si->t)) {
                    $txt .= (string)$si->t;
                }
                if (isset($si->r)) {
                    foreach ($si->r as $r) {
                        $txt .= (string)$r->t;
                    }
                }
                $sharedStrings[] = $txt;
            }
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheetXml === false) return false;

    $ws = @simplexml_load_string($sheetXml);
    if (!$ws || !isset($ws->sheetData)) return false;

    $grid = [];
    foreach ($ws->sheetData->row as $row) {
        $rIdx = (int)$row['r'];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
            if (!$m) continue;
            $cIdx = colLettersToIndex($m[1]);
            $type = (string)$c['t'];
            $val  = '';
            if ($type === 's') {
                $sIdx = (int)$c->v;
                $val  = $sharedStrings[$sIdx] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = (string)($c->is->t ?? '');
            } else {
                $val = (string)($c->v ?? '');
            }
            $grid[$rIdx][$cIdx] = trim($val);
        }
    }
    return $grid;
}

function parseTanggalHeaderIndo($teks) {
    $bulanMap = [
        'januari' => '01', 'februari' => '02', 'maret' => '03', 'april' => '04',
        'mei' => '05', 'juni' => '06', 'juli' => '07', 'agustus' => '08',
        'september' => '09', 'oktober' => '10', 'november' => '11', 'desember' => '12'
    ];
    if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/', trim($teks), $m)) {
        $bln = $bulanMap[strtolower($m[2])] ?? '';
        if ($bln !== '') {
            return sprintf('%04d-%s-%02d', (int)$m[3], $bln, (int)$m[1]);
        }
    }
    return '';
}

function simpanBarisAbsensiDinamis($koneksi, $id_pegawai, $tanggal, $jam_masuk_sql, $jam_keluar_sql, $st_utama, $st_kerja, $st_waktu, $ket) {
    $cols_ok = [];
    $cols_meta = [];
    $q_ca = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
    if ($q_ca) {
        while ($ca = mysqli_fetch_assoc($q_ca)) {
            $f = $ca['Field'];
            $cols_ok[] = $f;
            $cols_meta[$f] = $ca;
        }
    }

    $cek_ada = mysqli_query($koneksi, "SELECT 1 FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
    if ($cek_ada and mysqli_num_rows($cek_ada) > 0) {
        $set_parts = [
            "status='$st_utama'",
            "status_kerja='$st_kerja'",
            "status_waktu='$st_waktu'",
            "jam_masuk=$jam_masuk_sql",
            "keterangan='$ket'"
        ];
        if (in_array('jam_keluar', $cols_ok)) {
            $set_parts[] = "jam_keluar=$jam_keluar_sql";
        }
        if (in_array('jam_pulang', $cols_ok)) {
            $set_parts[] = "jam_pulang=$jam_keluar_sql";
        }
        if (in_array('status_verif', $cols_ok)) {
            $set_parts[] = "status_verif='Disetujui'";
        }
        if (in_array('catatan_verif', $cols_ok)) {
            $set_parts[] = "catatan_verif='Final Rekap / Digital Office'";
        }
        mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $set_parts) . " WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'");
    } else {
        $data_ins = [
            'id_pegawai'   => "'$id_pegawai'",
            'tanggal'      => "'$tanggal'",
            'jam_masuk'    => $jam_masuk_sql,
            'jam_keluar'   => $jam_keluar_sql,
            'jam_pulang'   => $jam_keluar_sql,
            'status'       => "'$st_utama'",
            'status_kerja' => "'$st_kerja'",
            'status_waktu' => "'$st_waktu'",
            'keterangan'   => "'$ket'"
        ];
        if (in_array('status_verif', $cols_ok)) {
            $data_ins['status_verif'] = "'Disetujui'";
        }
        if (in_array('catatan_verif', $cols_ok)) {
            $data_ins['catatan_verif'] = "'Final Rekap / Digital Office'";
        }

        foreach ($cols_meta as $f => $ca) {
            if (!isset($data_ins[$f]) and $ca['Null'] == 'NO' and $ca['Default'] === null and strpos($ca['Extra'], 'auto_increment') === false) {
                $tp = strtolower($ca['Type']);
                if (strpos($tp, 'int') !== false or strpos($tp, 'decimal') !== false or strpos($tp, 'float') !== false) $data_ins[$f] = "'0'";
                elseif (strpos($tp, 'date') !== false) $data_ins[$f] = "'$tanggal'";
                elseif (strpos($tp, 'time') !== false) $data_ins[$f] = "'00:00:00'";
                else $data_ins[$f] = "'-'";
            }
        }

        $cf = []; $vf = [];
        foreach ($data_ins as $k => $v) {
            if (in_array($k, $cols_ok)) {
                $cf[] = "`$k`";
                $vf[] = $v;
            }
        }
        mysqli_query($koneksi, "INSERT INTO absensi (" . implode(', ', $cf) . ") VALUES (" . implode(', ', $vf) . ")");
    }
}

// Proses Import File Excel Digital Office Kemenhub (.xlsx)
if (isset($_POST['import_digital_office']) and isset($_FILES['file_digital_office'])) {
    wajibSuperAdminAksi($koneksi, "rekap_absensi.php");
    $tmpFile  = $_FILES['file_digital_office']['tmp_name'] ?? '';
    $origName = $_FILES['file_digital_office']['name'] ?? '';
    $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $ret_bln  = $_POST['ret_bulan'] ?? date('Y-m');
    $ret_peg  = $_POST['ret_pegawai'] ?? '';

    if ($tmpFile !== '' and $ext === 'xlsx') {
        $grid = bacaSheetPertamaXlsx($tmpFile);
        if ($grid !== false and isset($grid[2])) {
            $map_nip_peg = [];
            $qp_all = mysqli_query($koneksi, "SELECT id_pegawai, nip FROM pegawai");
            if ($qp_all) {
                while ($rp = mysqli_fetch_assoc($qp_all)) {
                    $nip_clean = preg_replace('/[^0-9A-Za-z]/', '', $rp['nip']);
                    if ($nip_clean !== '') {
                        $map_nip_peg[$nip_clean] = (int)$rp['id_pegawai'];
                    }
                }
            }

            $list_jam_shift = [];
            $qj_all = mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift'");
            if ($qj_all) {
                while ($rj = mysqli_fetch_assoc($qj_all)) {
                    $list_jam_shift[] = $rj;
                }
            }

            $kolom_tanggal = [];
            foreach ($grid[2] as $cIdx => $headerVal) {
                $tglIso = parseTanggalHeaderIndo($headerVal);
                if ($tglIso !== '') {
                    $kolom_tanggal[$cIdx] = $tglIso;
                }
            }

            $jml_peg_sukses = 0;
            $jml_record     = 0;
            $bulan_impor    = '';

            foreach ($grid as $rIdx => $rowCells) {
                if ($rIdx < 5) continue;
                $nip_raw = $rowCells[2] ?? '';
                $nip_key = preg_replace('/[^0-9A-Za-z]/', '', $nip_raw);
                if ($nip_key === '' || !isset($map_nip_peg[$nip_key])) continue;

                $id_peg_imp = $map_nip_peg[$nip_key];
                $jml_peg_sukses++;

                foreach ($kolom_tanggal as $startCol => $tgl_iso) {
                    if ($bulan_impor === '') $bulan_impor = substr($tgl_iso, 0, 7);

                    $jenis  = trim($rowCells[$startCol] ?? '-');
                    $masuk  = trim($rowCells[$startCol + 1] ?? '-');
                    $pulang = trim($rowCells[$startCol + 2] ?? '-');
                    $telat_str = trim($rowCells[$startCol + 4] ?? '0 Menit');
                    $pc_str    = trim($rowCells[$startCol + 5] ?? '0 Menit');

                    $menit_telat_do = (int) preg_replace('/[^0-9]/', '', $telat_str);
                    $menit_pc_do    = (int) preg_replace('/[^0-9]/', '', $pc_str);

                    if ($jenis === '' || $jenis === '-' || stripos($jenis, 'Libur - Akhir Pekan') !== false) {
                        continue;
                    }

                    if (strcasecmp($jenis, 'OFF') === 0) {
                        mysqli_query($koneksi, "DELETE FROM absensi WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso'");
                        mysqli_query($koneksi, "REPLACE INTO jadwal_libur_shift (id_pegawai, tanggal, keterangan) VALUES ('$id_peg_imp', '$tgl_iso', 'OFF (Digital Office)')");
                        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg_imp', '$tgl_iso', NULL, 1)");
                        $jml_record++;
                        continue;
                    }

                    if (strcasecmp($jenis, 'Alpa') === 0) {
                        mysqli_query($koneksi, "DELETE FROM absensi WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso'");
                        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso'");
                        mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso' AND is_libur=1");
                        $jml_record++;
                        continue;
                    }

                    mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso'");
                    mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$id_peg_imp' AND tanggal='$tgl_iso' AND is_libur=1");

                    $st_utama = 'Hadir';
                    $st_kerja = 'WFO';
                    $ket_imp  = mysqli_real_escape_string($koneksi, 'Digital Office: ' . $jenis);

                    if (stripos($jenis, 'Sanggah') !== false || stripos($jenis, 'Ajukan') !== false) {
                        // Data final waktu absensi saja (tidak dibawa ke antrean sanggah/verifikasi berkas)
                        $st_utama = 'Hadir';
                        $st_kerja = 'WFO';
                    } elseif (stripos($jenis, 'WFA') !== false || stripos($jenis, 'Work From Anywhere') !== false) {
                        $st_kerja = 'WFA';
                    } elseif (stripos($jenis, 'Work From Home') !== false || stripos($jenis, 'WFH') !== false) {
                        $st_kerja = 'WFH';
                    } elseif (stripos($jenis, 'Dinas Luar') !== false) {
                        $st_utama = 'Dinas Luar';
                        $st_kerja = 'Dinas Luar';
                    } elseif (stripos($jenis, 'Dinas Dalam') !== false) {
                        $st_utama = 'Dinas Dalam';
                        $st_kerja = 'Dinas Dalam';
                    } elseif (stripos($jenis, 'Sakit') !== false) {
                        $st_utama = 'Sakit';
                        $st_kerja = 'Sakit';
                    } elseif (stripos($jenis, 'Cuti') !== false) {
                        $st_utama = 'Cuti';
                        $st_kerja = 'Cuti';
                    } elseif (stripos($jenis, 'Izin') !== false) {
                        $st_utama = 'Izin';
                        $st_kerja = 'Izin';
                    } elseif (strcasecmp($jenis, 'Work From Office') === 0) {
                        $st_kerja = 'WFO';
                        $jenis_norm = preg_replace('/\s+/', ' ', strtoupper($jenis));
                        foreach ($list_jam_shift as $js_item) {
                            $nj_norm = preg_replace('/\s+/', ' ', strtoupper($js_item['nama_jadwal']));
                            if ($nj_norm === $jenis_norm || strpos($jenis_norm, $nj_norm) !== false || strpos($nj_norm, $jenis_norm) !== false) {
                                $id_j_match = (int)$js_item['id_jam'];
                                mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg_imp', '$tgl_iso', '$id_j_match', 0)");
                                break;
                            }
                        }
                    }

                    $jm_sql = ($masuk !== '' && $masuk !== '-' && preg_match('/^\d{1,2}:\d{2}/', $masuk))
                        ? "'" . date('H:i:s', strtotime($masuk)) . "'"
                        : "NULL";
                    $jp_sql = ($pulang !== '' && $pulang !== '-' && preg_match('/^\d{1,2}:\d{2}/', $pulang))
                        ? "'" . date('H:i:s', strtotime($pulang)) . "'"
                        : "NULL";

                    $st_waktu = 'Tepat Waktu';
                    if ($menit_telat_do > 0 && $menit_pc_do > 0) $st_waktu = 'Terlambat & Pulang Cepat';
                    elseif ($menit_telat_do > 0) $st_waktu = 'Terlambat';
                    elseif ($menit_pc_do > 0) $st_waktu = 'Pulang Cepat';

                    simpanBarisAbsensiDinamis($koneksi, $id_peg_imp, $tgl_iso, $jm_sql, $jp_sql, $st_utama, $st_kerja, $st_waktu, $ket_imp);
                    $jml_record++;
                }
            }

            if ($bulan_impor !== '') $ret_bln = $bulan_impor;
            header("Location: rekap_absensi.php?bulan=" . urlencode($ret_bln) . "&pegawai=" . urlencode($ret_peg) . "&import_do_ok=1&peg_cnt={$jml_peg_sukses}&rec_cnt={$jml_record}");
            exit;
        }
    }
    header("Location: rekap_absensi.php?bulan=" . urlencode($ret_bln) . "&pegawai=" . urlencode($ret_peg) . "&import_do_err=1");
    exit;
}

// Proses Simpan Edit Rekapitulasi Harian (dari Modal Pop-up)
if (isset($_POST['simpan_edit_rekap'])) {
    wajibSuperAdminAksi($koneksi, "rekap_absensi.php");
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_audit_absensi` (
        `id_audit` INT AUTO_INCREMENT PRIMARY KEY,
        `id_pegawai` INT NOT NULL,
        `tanggal` DATE NOT NULL,
        `status_lama` VARCHAR(60) DEFAULT '-',
        `status_baru` VARCHAR(60) DEFAULT '-',
        `jam_masuk_lama` VARCHAR(10) DEFAULT '-',
        `jam_masuk_baru` VARCHAR(10) DEFAULT '-',
        `jam_keluar_lama` VARCHAR(10) DEFAULT '-',
        `jam_keluar_baru` VARCHAR(10) DEFAULT '-',
        `diubah_oleh` VARCHAR(100) NOT NULL,
        `catatan` VARCHAR(255) DEFAULT NULL,
        `waktu_ubah` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $ed_id_pegawai = (int) ($_POST['edit_id_pegawai'] ?? 0);
    $ed_tanggal    = mysqli_real_escape_string($koneksi, $_POST['edit_tanggal'] ?? '');
    $ed_status_k   = mysqli_real_escape_string($koneksi, $_POST['edit_status_kerja'] ?? 'WFO');
    $ed_jam_masuk  = mysqli_real_escape_string($koneksi, $_POST['edit_jam_masuk'] ?? '');
    $ed_jam_pulang = mysqli_real_escape_string($koneksi, $_POST['edit_jam_pulang'] ?? '');
    $ed_status_w   = mysqli_real_escape_string($koneksi, $_POST['edit_status_waktu'] ?? 'Tepat Waktu');
    $ed_ket        = mysqli_real_escape_string($koneksi, $_POST['edit_keterangan'] ?? '');
    $ret_bulan     = $_POST['ret_bulan'] ?? substr($ed_tanggal, 0, 7);
    $ret_pegawai   = $_POST['ret_pegawai'] ?? '';

    if ($ed_id_pegawai > 0 and !empty($ed_tanggal)) {
        // Rekam nilai lama sebelum perubahan untuk jejak audit
        $st_lama = 'TK';
        $jm_lama = '-';
        $jp_lama = '-';
        $q_old_au = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal' LIMIT 1");
        if ($q_old_au && $r_old = mysqli_fetch_assoc($q_old_au)) {
            $st_lama = getStatusKehadiranTerpadu($r_old) ?: ($r_old['status'] ?? '-');
            $jm_lama = !empty($r_old['jam_masuk']) ? substr($r_old['jam_masuk'], 0, 5) : '-';
            $jk_old  = !empty($r_old['jam_keluar']) ? $r_old['jam_keluar'] : ($r_old['jam_pulang'] ?? '');
            $jp_lama = !empty($jk_old) ? substr($jk_old, 0, 5) : '-';
        }
        $adm_audit = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? 'Admin');
        $st_l_esc  = mysqli_real_escape_string($koneksi, $st_lama);
        $jm_l_esc  = mysqli_real_escape_string($koneksi, $jm_lama);
        $jp_l_esc  = mysqli_real_escape_string($koneksi, $jp_lama);
        $jm_b_esc  = mysqli_real_escape_string($koneksi, !empty($ed_jam_masuk) ? substr($ed_jam_masuk, 0, 5) : '-');
        $jp_b_esc  = mysqli_real_escape_string($koneksi, !empty($ed_jam_pulang) ? substr($ed_jam_pulang, 0, 5) : '-');

        mysqli_query($koneksi, "INSERT INTO log_audit_absensi
            (id_pegawai, tanggal, status_lama, status_baru, jam_masuk_lama, jam_masuk_baru, jam_keluar_lama, jam_keluar_baru, diubah_oleh, catatan)
            VALUES
            ('$ed_id_pegawai', '$ed_tanggal', '$st_l_esc', '$ed_status_k', '$jm_l_esc', '$jm_b_esc', '$jp_l_esc', '$jp_b_esc', '$adm_audit', '$ed_ket')");

        if ($ed_status_k === 'TK') {
            mysqli_query($koneksi, "DELETE FROM absensi WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal'");
            mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal'");
            mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal' AND is_libur=1");
        } elseif ($ed_status_k === 'Libur') {
            mysqli_query($koneksi, "DELETE FROM absensi WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal'");
            $ket_lib = !empty($ed_ket) ? $ed_ket : 'Libur Shift';
            mysqli_query($koneksi, "REPLACE INTO jadwal_libur_shift (id_pegawai, tanggal, keterangan) VALUES ('$ed_id_pegawai', '$ed_tanggal', '$ket_lib')");
            mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$ed_id_pegawai', '$ed_tanggal', NULL, 1)");
        } else {
            mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal'");
            mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$ed_id_pegawai' AND tanggal='$ed_tanggal' AND is_libur=1");

            $st_utama = in_array($ed_status_k, ['WFO', 'WFH', 'WFA']) ? 'Hadir' : $ed_status_k;
            $jm_sql   = !empty($ed_jam_masuk) ? "'" . $ed_jam_masuk . (strlen($ed_jam_masuk) == 5 ? ":00" : "") . "'" : "NULL";
            $jp_sql   = !empty($ed_jam_pulang) ? "'" . $ed_jam_pulang . (strlen($ed_jam_pulang) == 5 ? ":00" : "") . "'" : "NULL";

            simpanBarisAbsensiDinamis($koneksi, $ed_id_pegawai, $ed_tanggal, $jm_sql, $jp_sql, $st_utama, $ed_status_k, $ed_status_w, $ed_ket);
        }
        header("Location: rekap_absensi.php?bulan=" . urlencode($ret_bulan) . "&pegawai=" . urlencode($ret_pegawai) . "&edit_ok=1");
        exit;
    }
}

// Proses Toggle Libur Shift per Tanggal
if (isset($_GET['toggle_libur']) and isset($_GET['pegawai']) and $_GET['pegawai'] != '') {
    wajibSuperAdminAksi($koneksi, "rekap_absensi.php");
    $tgl_lib = mysqli_real_escape_string($koneksi, $_GET['toggle_libur']);
    $pid_lib = mysqli_real_escape_string($koneksi, $_GET['pegawai']);
    $bln_ret = $_GET['bulan'] ?? substr($tgl_lib, 0, 7);

    $cek_ada = mysqli_query($koneksi, "SELECT id FROM jadwal_libur_shift WHERE id_pegawai='$pid_lib' AND tanggal='$tgl_lib'");
    $cek_jsp = mysqli_query($koneksi, "SELECT id FROM jadwal_shift_pegawai WHERE id_pegawai='$pid_lib' AND tanggal='$tgl_lib' AND is_libur=1");

    if (($cek_ada and mysqli_num_rows($cek_ada) > 0) or ($cek_jsp and mysqli_num_rows($cek_jsp) > 0)) {
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$pid_lib' AND tanggal='$tgl_lib'");
        mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$pid_lib' AND tanggal='$tgl_lib' AND is_libur=1");
    } else {
        mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal, keterangan) VALUES ('$pid_lib', '$tgl_lib', 'Libur Shift')");
        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$pid_lib', '$tgl_lib', NULL, 1)");
    }
    header("Location: rekap_absensi.php?bulan=" . urlencode($bln_ret) . "&pegawai=" . urlencode($pid_lib));
    exit;
}

function formatJamMenit($detik) {
    $detik = max(0, (int) round($detik));
    $jam   = floor($detik / 3600);
    $menit = floor(($detik % 3600) / 60);
    return sprintf("%02d:%02d", $jam, $menit);
}

function formatDurasiDetik($detik) {
    $detik = max(0, (int) round($detik));
    $jam   = floor($detik / 3600);
    $menit = floor(($detik % 3600) / 60);
    $sisa  = $detik % 60;
    return sprintf("%d:%02d:%02d", $jam, $menit, $sisa);
}

function hitungDetikKerjaHarian($row) {
    $st = getStatusKehadiranTerpadu($row);
    // Cuti, Izin, & Sakit tidak dihitung sebagai jam kerja hadir (0 jam, tetap bebas potongan TK)
    if (in_array($st, ['Cuti', 'Izin', 'Sakit'], true)) {
        return 0;
    }
    $jk_val = !empty($row['jam_keluar']) ? $row['jam_keluar'] : ($row['jam_pulang'] ?? '');
    if (!empty($row['jam_masuk']) and !empty($jk_val)) {
        $t_in  = strtotime('2000-01-01 ' . $row['jam_masuk']);
        $t_out = strtotime('2000-01-01 ' . $jk_val);
        if ($t_out < $t_in) {
            $t_out += 86400;
        }
        if ($t_out > $t_in) {
            return ($t_out - $t_in);
        }
    }
    if (in_array($st, ['Dinas Luar', 'Dinas Dalam'])) {
        return 8 * 3600;
    }
    return 0;
}

$bulan      = $_GET['bulan'] ?? date('Y-m');
$bulan_safe = mysqli_real_escape_string($koneksi, $bulan);
$id_peg     = $_GET['pegawai'] ?? '';

$tahun_num   = (int) substr($bulan, 0, 4);
$bulan_num   = (int) substr($bulan, 5, 2);
$jumlah_hari = cal_days_in_month(CAL_GREGORIAN, $bulan_num, $tahun_num);

// Sinkronisasi Otomatis Pengajuan WFA / Tugas Luar dari Portal Pegawai yang sudah Disetujui
$cek_tbl_pengajuan = mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_izin'");
if ($cek_tbl_pengajuan && mysqli_num_rows($cek_tbl_pengajuan) > 0) {
    $q_sync_wfa = mysqli_query($koneksi, "SELECT * FROM pengajuan_izin 
                                          WHERE LOWER(status) IN ('disetujui', 'approved', 'acc') 
                                            AND UPPER(jenis_izin) IN ('WFA', 'WFH', 'DINAS LUAR', 'DINAS DALAM')
                                            AND (tanggal_mulai LIKE '$bulan_safe%' OR tanggal_selesai LIKE '$bulan_safe%')");
    if ($q_sync_wfa) {
        while ($pw = mysqli_fetch_assoc($q_sync_wfa)) {
            $pid_wfa = (int)($pw['id_pegawai'] ?? 0);
            $jns_wfa = strtoupper(trim($pw['jenis_izin'] ?? ''));
            $tgl_m   = $pw['tanggal_mulai'] ?? '';
            $tgl_s   = !empty($pw['tanggal_selesai']) ? $pw['tanggal_selesai'] : $tgl_m;
            if ($pid_wfa > 0 && $tgl_m !== '') {
                $cur_t = strtotime($tgl_m);
                $end_t = strtotime($tgl_s);
                while ($cur_t <= $end_t) {
                    $d_iso = date('Y-m-d', $cur_t);
                    if (strpos($d_iso, $bulan) === 0) {
                        $cek_abs_wfa = mysqli_query($koneksi, "SELECT 1 FROM absensi WHERE id_pegawai='$pid_wfa' AND tanggal='$d_iso' LIMIT 1");
                        if ($cek_abs_wfa && mysqli_num_rows($cek_abs_wfa) == 0) {
                            $st_k_map = ($jns_wfa === 'DINAS LUAR') ? 'Dinas Luar' : (($jns_wfa === 'DINAS DALAM') ? 'Dinas Dalam' : $jns_wfa);
                            $st_u_map = in_array($st_k_map, ['WFA', 'WFH']) ? 'Hadir' : $st_k_map;
                            $ket_wfa  = mysqli_real_escape_string($koneksi, 'Sinkron Pengajuan Portal: ' . ($pw['keterangan'] ?? $st_k_map));
                            simpanBarisAbsensiDinamis($koneksi, $pid_wfa, $d_iso, "NULL", "NULL", $st_u_map, $st_k_map, 'Tepat Waktu', $ket_wfa);
                        }
                    }
                    $cur_t = strtotime('+1 day', $cur_t);
                }
            }
        }
    }
}

// Standar jam kerja & toleransi_telat langsung dari Master Absensi (jam_kerja)
$jam_masuk_std     = '07:30:00';
$jam_pulang_std    = '16:00:00';
$jam_masuk_jum     = '07:30:00';
$jam_pulang_jum    = '16:30:00';
$toleransi_telat_m = 0;

$kat_rk_std = 'Normal';
$q_rm_rk = @mysqli_query($koneksi, "SELECT mode_ramadhan FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_rm_rk and $rm_rk = mysqli_fetch_assoc($q_rm_rk)) {
    if ((int)($rm_rk['mode_ramadhan'] ?? 0) === 1) $kat_rk_std = 'Ramadhan';
}

$q_jk_std = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_rk_std' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jk_std or mysqli_num_rows($q_jk_std) == 0) {
    $q_jk_std = mysqli_query($koneksi, "SELECT * FROM jam_kerja ORDER BY id_jam ASC LIMIT 1");
}
if ($q_jk_std and mysqli_num_rows($q_jk_std) > 0) {
    $jk_s = mysqli_fetch_assoc($q_jk_std);
    $jam_masuk_std     = $jk_s['jam_masuk_sen_kam'] ?? ($jk_s['jam_masuk_senin_kamis'] ?? ($jk_s['jam_masuk'] ?? '07:30:00'));
    $jam_pulang_std    = $jk_s['jam_pulang_sen_kam'] ?? ($jk_s['jam_pulang_senin_kamis'] ?? ($jk_s['jam_pulang'] ?? '16:00:00'));
    $jam_masuk_jum     = !empty($jk_s['jam_masuk_jumat']) ? $jk_s['jam_masuk_jumat'] : $jam_masuk_std;
    $jam_pulang_jum    = !empty($jk_s['jam_pulang_jumat']) ? $jk_s['jam_pulang_jumat'] : $jam_pulang_std;
    $toleransi_telat_m = (int)($jk_s['toleransi_telat'] ?? 0);
}

$jk_wfa = null;
$q_jk_wfa = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_jk_wfa and mysqli_num_rows($q_jk_wfa) > 0) {
    $jk_wfa = mysqli_fetch_assoc($q_jk_wfa);
}

$detik_tol_masuk_std = max(0, $toleransi_telat_m * 60);

$map_hari_libur = [];
$q_hl_rk = @mysqli_query($koneksi, "SELECT tanggal, keterangan FROM hari_libur WHERE tanggal LIKE '$bulan_safe%'");
if ($q_hl_rk) {
    while ($rhl = mysqli_fetch_assoc($q_hl_rk)) {
        $map_hari_libur[$rhl['tanggal']] = $rhl['keterangan'];
    }
}

$batas_tgl_hitung_rk = ($bulan === date('Y-m')) ? date('Y-m-d') : sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $jumlah_hari);
$hari_kerja_standar = 0;
for ($d_std = 1; $d_std <= $jumlah_hari; $d_std++) {
    $tgl_std = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d_std);
    if ($tgl_std > $batas_tgl_hitung_rk) break;
    if ((int)date('N', strtotime($tgl_std)) <= 5 and !isset($map_hari_libur[$tgl_std])) {
        $hari_kerja_standar++;
    }
}
$detik_per_hari_std  = ($kat_rk_std === 'Ramadhan') ? 23400 : 27000;
$total_detik_standar = $hari_kerja_standar * $detik_per_hari_std;

$nama_bulan_id = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];
$nama_hari_id = [
    'Mon' => 'Senin', 'Tue' => 'Selasa', 'Wed' => 'Rabu',
    'Thu' => 'Kamis', 'Fri' => 'Jumat', 'Sat' => 'Sabtu', 'Sun' => 'Minggu'
];
$periode_teks = ($nama_bulan_id[$bulan_num] ?? date('F', strtotime($bulan . '-01'))) . ' ' . $tahun_num;

$where = "WHERE a.tanggal LIKE '$bulan_safe%'";
$nama_pegawai_terpilih = 'Semua Pegawai';
$tipe_pegawai_terpilih = 'Reguler';
$dp_sel = [];
$sql_scope_rekap = sqlFilterUnitPegawai($koneksi, 'p');

if ($id_peg != '') {
    $id_peg_safe = mysqli_real_escape_string($koneksi, $id_peg);
    $qp_sel = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan=j.id_jabatan WHERE p.id_pegawai='$id_peg_safe' $sql_scope_rekap");
    if ($qp_sel and mysqli_num_rows($qp_sel) > 0) {
        $where .= " AND a.id_pegawai='$id_peg_safe'";
        $dp_sel = mysqli_fetch_assoc($qp_sel);
        $tipe_pegawai_terpilih = $dp_sel['tipe_kerja'] ?? 'Reguler';
        $nama_pegawai_terpilih = $dp_sel['nama'] . ' (' . $dp_sel['nip'] . ') [' . $tipe_pegawai_terpilih . ']';
    } else {
        $id_peg = '';
    }
}

include_once '../config/jadwal_shift_helper.php';
$map_libur_shift  = [];
$map_nama_shift   = [];
$map_jadwal_shift = [];

$q_lib_shift = mysqli_query($koneksi, "SELECT id_pegawai, tanggal FROM jadwal_libur_shift WHERE tanggal LIKE '$bulan_safe%'");
if ($q_lib_shift) {
    while ($rl = mysqli_fetch_assoc($q_lib_shift)) {
        $map_libur_shift[$rl['id_pegawai']][$rl['tanggal']] = true;
    }
}
$q_jsp_bulan = mysqli_query($koneksi, "SELECT jsp.id_pegawai, jsp.tanggal, jsp.is_libur, jk.* 
                                       FROM jadwal_shift_pegawai jsp 
                                       LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam 
                                       WHERE jsp.tanggal LIKE '$bulan_safe%'");
if ($q_jsp_bulan) {
    while ($rjsp = mysqli_fetch_assoc($q_jsp_bulan)) {
        if ((int)$rjsp['is_libur'] == 1) {
            $map_libur_shift[$rjsp['id_pegawai']][$rjsp['tanggal']] = true;
        } else {
            if (!empty($rjsp['nama_jadwal'])) {
                $map_nama_shift[$rjsp['id_pegawai']][$rjsp['tanggal']] = $rjsp['nama_jadwal'];
            }
            $jm_sh = $rjsp['jam_masuk_sen_kam'] ?? ($rjsp['jam_masuk_senin_kamis'] ?? ($rjsp['jam_masuk'] ?? ''));
            $jp_sh = $rjsp['jam_pulang_sen_kam'] ?? ($rjsp['jam_pulang_senin_kamis'] ?? ($rjsp['jam_pulang'] ?? ''));
            if (!empty($jm_sh) and !empty($jp_sh)) {
                $map_jadwal_shift[$rjsp['id_pegawai']][$rjsp['tanggal']] = [
                    'jam_masuk_sk'  => $jm_sh,
                    'jam_pulang_sk' => $jp_sh,
                    'jam_masuk_jm'  => !empty($rjsp['jam_masuk_jumat']) ? $rjsp['jam_masuk_jumat'] : $jm_sh,
                    'jam_pulang_jm' => !empty($rjsp['jam_pulang_jumat']) ? $rjsp['jam_pulang_jumat'] : $jp_sh,
                    'tol_masuk'     => ((int)($rjsp['toleransi_telat'] ?? $toleransi_telat_m)) * 60,
                    'lintas_hari'   => ((int)($rjsp['lintas_hari'] ?? 0) === 1 || strtotime($jp_sh) < strtotime($jm_sh)) ? 1 : 0
                ];
            }
        }
    }
}

$filter_sudah_acc_a = " AND NOT (COALESCE(a.status_kerja, a.status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND a.status_verif IN ('Menunggu','Ditolak'))";
$filter_sudah_acc   = " AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))";

$q_data_bulan = mysqli_query($koneksi, "SELECT a.* FROM absensi a $where $filter_sudah_acc_a");
$tot_hadir = 0; $tot_dinas_luar = 0; $tot_dinas_dalam = 0; $tot_tidak_hadir = 0; $tot_hari_kerja = 0; $tot_detik_bulan = 0; $tot_wfh_wfa = 0;

if ($q_data_bulan) {
    while ($rb = mysqli_fetch_assoc($q_data_bulan)) {
        $st_b = getStatusKehadiranTerpadu($rb);
        if ($st_b === 'WFO' || $st_b === 'Hadir') {
            $tot_hadir++;
            $tot_hari_kerja++;
        } elseif (in_array($st_b, ['WFH', 'WFA'], true)) {
            if (!empty($rb['jam_masuk'])) {
                $tot_hadir++;
                $tot_hari_kerja++;
            }
            $tot_wfh_wfa++;
        } elseif ($st_b == 'Dinas Luar') {
            $tot_dinas_luar++;
            $tot_hari_kerja++;
        } elseif ($st_b == 'Dinas Dalam') {
            $tot_dinas_dalam++;
            $tot_hari_kerja++;
        } elseif (in_array($st_b, ['Izin', 'Sakit', 'Cuti'])) {
            $tot_tidak_hadir++;
        }
        $tot_detik_bulan += hitungDetikKerjaHarian($rb);
    }
}

// Rekap Rincian Pegawai Dinas Luar, Dinas Dalam, WFH, WFA, Cuti, Izin & Sakit (Per Bulan / Per Hari)
$mode_khusus = (($_GET['mode_khusus'] ?? 'bulan') === 'hari') ? 'hari' : 'bulan';
$tgl_khusus  = $_GET['tgl_khusus'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_khusus)) $tgl_khusus = date('Y-m-d');
$tgl_khusus_safe = mysqli_real_escape_string($koneksi, $tgl_khusus);
$jenis_khusus_list = ['Dinas Luar', 'Dinas Dalam', 'WFH', 'WFA', 'Cuti', 'Izin', 'Sakit'];
$where_khusus_per = ($mode_khusus === 'hari') ? "a.tanggal = '$tgl_khusus_safe'" : "a.tanggal LIKE '$bulan_safe%'";
$where_khusus_peg = ($id_peg !== '') ? " AND a.id_pegawai = '$id_peg_safe'" : "";
$label_periode_khusus = ($mode_khusus === 'hari') ? ("Tanggal " . date('d/m/Y', strtotime($tgl_khusus))) : ("Bulan " . $periode_teks);

$rekap_khusus_peg = [];
$cnt_khusus_kat   = array_fill_keys($jenis_khusus_list, 0);
$q_khusus = mysqli_query($koneksi, "SELECT a.*, p.nama, p.nip, p.status_kepegawaian, j.nama_jabatan, u.nama_unit
    FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    LEFT JOIN unit_kerja u ON p.id_unit = u.id_unit
    WHERE $where_khusus_per $where_khusus_peg $sql_scope_rekap $filter_sudah_acc_a
    ORDER BY p.nama ASC, a.tanggal ASC");
if ($q_khusus) {
    while ($rk = mysqli_fetch_assoc($q_khusus)) {
        $st_k = getStatusKehadiranTerpadu($rk);
        if (!in_array($st_k, $jenis_khusus_list, true)) continue;
        $idp_k = (int)$rk['id_pegawai'];
        if (!isset($rekap_khusus_peg[$idp_k])) {
            $rekap_khusus_peg[$idp_k] = [
                'id_pegawai' => $idp_k,
                'nama'       => $rk['nama'] ?? '-',
                'nip'        => $rk['nip'] ?? '-',
                'jabatan'    => $rk['nama_jabatan'] ?? '-',
                'unit'       => $rk['nama_unit'] ?? '-',
                'status_peg' => $rk['status_kepegawaian'] ?? 'PNS',
                'counts'     => array_fill_keys($jenis_khusus_list, 0),
                'items'      => [],
            ];
        }
        $rekap_khusus_peg[$idp_k]['counts'][$st_k]++;
        $cnt_khusus_kat[$st_k]++;
        $rekap_khusus_peg[$idp_k]['items'][] = [
            'tanggal'      => $rk['tanggal'],
            'tgl_short'    => date('d/m', strtotime($rk['tanggal'])),
            'jenis'        => $st_k,
            'keterangan'   => trim((string)($rk['keterangan'] ?? '')),
            'status_verif' => trim((string)($rk['status_verif'] ?? 'Disetujui')) ?: 'Disetujui',
        ];
    }
}

// Export Excel Khusus Rekap Pegawai Dinas, WFH/WFA, Cuti, Izin & Sakit
if (isset($_GET['export']) && $_GET['export'] === 'excel_khusus') {
    $jns_f_exp = trim((string)($_GET['jenis_khusus'] ?? 'ALL'));
    $lbl_file_k = ($mode_khusus === 'hari') ? $tgl_khusus : $bulan;
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Rekap_Dinas_Cuti_WFH_WFA_{$lbl_file_k}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF<html><head><meta charset='UTF-8'></head><body>";
    echo "<h3>REKAP PEGAWAI DINAS LUAR, DINAS DALAM, WFH/WFA, CUTI, IZIN &amp; SAKIT — SIAP PKTJ</h3>";
    echo "<p>Periode: {$label_periode_khusus} | Dicetak: " . date('d/m/Y H:i') . " WIB</p>";
    echo "<table border='1' cellpadding='5' cellspacing='0'>";
    echo "<tr style='background:#0f4c81;color:#fff;font-weight:bold;'>
            <th>No</th><th>NIP</th><th>Nama Pegawai</th><th>Jabatan</th><th>Unit Kerja</th>
            <th>Dinas Luar</th><th>Dinas Dalam</th><th>WFH</th><th>WFA</th><th>Cuti</th><th>Izin</th><th>Sakit</th>
            <th>Rincian Tanggal, Jenis &amp; Keterangan</th>
          </tr>";
    $no_ek = 1;
    foreach ($rekap_khusus_peg as $rp) {
        if ($jns_f_exp !== 'ALL' && ($rp['counts'][$jns_f_exp] ?? 0) <= 0) continue;
        $det_list = [];
        foreach ($rp['items'] as $it) {
            if ($jns_f_exp !== 'ALL' && $it['jenis'] !== $jns_f_exp) continue;
            $ket_t = ($it['keterangan'] !== '') ? " ({$it['keterangan']})" : '';
            $det_list[] = date('d/m/Y', strtotime($it['tanggal'])) . " [{$it['jenis']} - {$it['status_verif']}]{$ket_t}";
        }
        echo "<tr>
                <td align='center'>{$no_ek}</td>
                <td style='mso-number-format:\"\\@\";'>" . htmlspecialchars($rp['nip']) . "</td>
                <td>" . htmlspecialchars($rp['nama']) . "</td>
                <td>" . htmlspecialchars($rp['jabatan']) . "</td>
                <td>" . htmlspecialchars($rp['unit']) . "</td>
                <td align='center'>" . (int)$rp['counts']['Dinas Luar'] . "</td>
                <td align='center'>" . (int)$rp['counts']['Dinas Dalam'] . "</td>
                <td align='center'>" . (int)$rp['counts']['WFH'] . "</td>
                <td align='center'>" . (int)$rp['counts']['WFA'] . "</td>
                <td align='center'>" . (int)$rp['counts']['Cuti'] . "</td>
                <td align='center'>" . (int)$rp['counts']['Izin'] . "</td>
                <td align='center'>" . (int)$rp['counts']['Sakit'] . "</td>
                <td>" . htmlspecialchars(implode('; ', $det_list)) . "</td>
              </tr>";
        $no_ek++;
    }
    echo "</table></body></html>";
    exit;
}

$is_excel = (isset($_GET['export']) and $_GET['export'] == 'excel');
if ($is_excel) {
    $file_label = ($id_peg != '') ? preg_replace('/[^A-Za-z0-9_]/', '_', $dp_sel['nama'] ?? 'Pegawai') : 'Semua_Pegawai';
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Rekap_Absensi_{$file_label}_{$bulan}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}

$daftar_pegawai = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nama, p.nip, p.tipe_kerja FROM pegawai p WHERE 1=1 $sql_scope_rekap ORDER BY p.nama ASC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap Presensi Pegawai - SIAP PKTJ</title>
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
        body { background-color: #f4f6f9; font-family: Arial, sans-serif; }

        /* Gaya Matrix Wrapper & Sticky Columns seperti Master Jadwal */
        .matrix-wrapper {
            overflow-x: auto;
            overflow-y: auto;
            max-height: 72vh;
            position: relative;
        }
        .table-rekap {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 12px;
            background: #fff;
        }
        .table-rekap th, .table-rekap td {
            border-right: 1px solid #dee2e6;
            border-bottom: 1px solid #dee2e6;
            padding: 6px 8px;
            vertical-align: middle;
        }
        .table-rekap thead th {
            background-color: #f8f9fa;
            font-weight: bold;
            text-align: center;
            position: sticky;
            top: 0;
            z-index: 3;
            border-top: 1px solid #dee2e6;
        }
        .table-rekap thead tr:nth-child(2) th { top: 31px; }
        .table-rekap thead tr:nth-child(3) th { top: 61px; }

        .table-rekap tfoot td {
            background-color: #e2e8f0;
            font-weight: bold;
            position: sticky;
            bottom: 0;
            z-index: 3;
        }

        /* Kolom No & Nama Pegawai Terkunci (Freeze Column) saat geser ke samping */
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
            min-width: 215px;
            border-right: 2px solid #cbd5e1 !important;
        }
        .table-rekap thead th.sticky-col-no,
        .table-rekap thead th.sticky-col-nama {
            background: #f8f9fa;
            z-index: 5;
        }
        .table-rekap tfoot td.sticky-freeze-foot {
            position: sticky;
            left: 0;
            background: #e2e8f0;
            z-index: 4;
        }

        .weekend-row { background-color: #fff5f5 !important; color: #b91c1c; }
        .kode-cell { text-align: center; font-size: 11px; min-width: 58px; line-height: 1.25; white-space: nowrap; }
        .sel-editable { cursor: pointer; transition: all 0.12s ease; }
        .sel-editable:hover { outline: 2px solid #2563eb; background-color: #eff6ff !important; }
        .bg-hijau-p2 { background-color: #b7e1cd !important; }
        .bg-kuning-persen { background-color: #ffff00 !important; font-weight: bold; }

        @media print {
            @page { size: landscape; margin: 8mm; }
            .no-print { display: none !important; }
            .col-md-10 { width: 100% !important; padding: 0 !important; }
            .matrix-wrapper { max-height: none !important; overflow: visible !important; }
            .sticky-col-no, .sticky-col-nama, .table-rekap thead th, .table-rekap tfoot td { position: static !important; }
            body { background: #fff; }
            .table-rekap th, .table-rekap td { border: 1px solid #333 !important; }
        }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php if (!$is_excel) { include 'sidebar.php'; } ?>

        <div class="<?= $is_excel ? 'col-12' : 'col-md-10 p-4'; ?>" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0">Rekapitulasi Presensi Pegawai</h4>
                    <small class="text-muted">
                        Periode: <strong><?= $periode_teks; ?></strong> |
                        Pegawai: <strong><?= htmlspecialchars($nama_pegawai_terpilih); ?></strong> |
                        Toleransi Master Absensi (<?= $kat_rk_std; ?>): <strong><?= $toleransi_telat_m; ?> Menit</strong>
                    </small>
                </div>
                <?php if (!$is_excel) { ?>
                <div class="no-print d-flex gap-2 flex-wrap">
                    <?php if ($is_super_admin) { ?>
                    <button type="button" class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#modalImportDO">Import Digital Office (.xlsx)</button>
                    <?php } else { ?>
                    <span class="badge bg-info text-dark align-self-center px-3 py-2">Mode Pantau (Pimpinan — Hanya Baca)</span>
                    <?php } ?>
                    <a href="rekap_absensi.php?bulan=<?= urlencode($bulan); ?>&pegawai=<?= urlencode($id_peg); ?>&export=excel" class="btn btn-success btn-sm fw-semibold">Download Excel</a>
                    <button onclick="window.print()" class="btn btn-dark btn-sm fw-semibold">Cetak Laporan</button>
                    <a href="dashboard.php" class="btn btn-outline-secondary btn-sm fw-semibold">Kembali ke Dashboard</a>
                </div>
                <?php } ?>
            </div>

            <?php if (!$is_excel and isset($_GET['edit_ok'])) { ?>
                <div class="alert alert-success alert-dismissible fade show py-2 no-print" role="alert">
                    ✓ Perubahan data rekapitulasi absensi pegawai berhasil disimpan!
                    <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                </div>
            <?php } ?>

            <?php if (!$is_excel and isset($_GET['import_do_ok'])) { ?>
                <div class="alert alert-success alert-dismissible fade show py-2 no-print" role="alert">
                    ✓ Sinkronisasi Excel <b>Digital Office Kemenhub</b> berhasil! Terbaca <b><?= (int)($_GET['peg_cnt'] ?? 0); ?> pegawai</b> (<?= (int)($_GET['rec_cnt'] ?? 0); ?> data kehadiran harian diperbarui).
                    <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                </div>
            <?php } ?>

            <?php if (!$is_excel and isset($_GET['import_do_err'])) { ?>
                <div class="alert alert-danger alert-dismissible fade show py-2 no-print" role="alert">
                    ✗ Gagal memproses file Digital Office. Pastikan Anda mengunggah file asli berformat <b>.xlsx</b> hasil ekspor dari portal Digital Office Kemenhub.
                    <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                </div>
            <?php } ?>

            <?php if (!$is_excel) { ?>
            <div class="card border-0 shadow-sm mb-4 no-print">
                <div class="card-body">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Pilih Bulan</label>
                            <input type="month" name="bulan" class="form-control" value="<?= htmlspecialchars($bulan); ?>">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-semibold">Filter Pegawai</label>
                            <select name="pegawai" class="form-select">
                                <option value="">-- Semua Pegawai (Rekap & Rincian Harian) --</option>
                                <?php if ($daftar_pegawai) {
                                    while ($p = mysqli_fetch_assoc($daftar_pegawai)) {
                                        $sel = ($id_peg == $p['id_pegawai']) ? 'selected' : '';
                                        $tk_opt = $p['tipe_kerja'] ?? 'Reguler';
                                        echo "<option value='{$p['id_pegawai']}' $sel>" . htmlspecialchars($p['nama']) . " ({$p['nip']}) - {$tk_opt}</option>";
                                    }
                                } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-primary w-100 fw-bold">Tampilkan</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-md-3 col-6">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted fw-semibold" style="font-size: 11.5px;">Total Hari &amp; Jam Kerja</div>
                            <div class="d-flex align-items-baseline gap-1 mt-1">
                                <span class="fs-4 fw-bold text-primary"><?= $tot_hari_kerja; ?></span>
                                <span class="small text-muted">Hari</span>
                            </div>
                            <div class="text-muted" style="font-size: 11px;">Durasi: <b><?= formatJamMenit($tot_detik_bulan); ?></b> Jam</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-info" style="cursor:pointer;" onclick="lompatKeRekapKhusus('Dinas Luar')" title="Klik untuk melihat daftar nama pegawai Dinas Luar">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted fw-semibold" style="font-size: 11.5px;">Total Dinas Luar</div>
                            <div class="d-flex align-items-baseline gap-1 mt-1">
                                <span class="fs-4 fw-bold text-info"><?= $tot_dinas_luar; ?></span>
                                <span class="small text-muted">Hari</span>
                            </div>
                            <div class="text-muted" style="font-size: 11px;">Klik untuk lihat nama &rarr;</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning" style="cursor:pointer;" onclick="lompatKeRekapKhusus('Dinas Dalam')" title="Klik untuk melihat daftar nama pegawai Dinas Dalam">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted fw-semibold" style="font-size: 11.5px;">Total Dinas Dalam</div>
                            <div class="d-flex align-items-baseline gap-1 mt-1">
                                <span class="fs-4 fw-bold text-warning"><?= $tot_dinas_dalam; ?></span>
                                <span class="small text-muted">Hari</span>
                            </div>
                            <div class="text-muted" style="font-size: 11px;">Klik untuk lihat nama &rarr;</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-success" style="cursor:pointer;" onclick="lompatKeRekapKhusus('ALL')" title="Klik untuk melihat rincian pegawai WFH/WFA, Cuti, Izin &amp; Sakit">
                        <div class="card-body py-2 px-3">
                            <div class="text-muted fw-semibold" style="font-size: 11.5px;">Hadir (WFO / WFH / WFA)</div>
                            <div class="d-flex align-items-baseline gap-1 mt-1">
                                <span class="fs-4 fw-bold text-success"><?= $tot_hadir; ?></span>
                                <span class="small text-muted">Hari</span>
                            </div>
                            <div class="text-muted" style="font-size: 11px;">WFH/WFA: <b><?= $tot_wfh_wfa; ?></b> &bull; Cuti/Izin/Sakit: <b><?= $tot_tidak_hadir; ?></b> &rarr;</div>
                        </div>
                    </div>
                </div>
            </div>

            <?php
            $tab_rekap_aktif = (($_GET['tab'] ?? '') === 'khusus' || isset($_GET['mode_khusus'])) ? 'khusus' : 'harian';
            ?>
            <!-- Navigasi Tab Bersih & Fokus -->
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <button type="button" id="btnTabHarian" onclick="pindahTabRekap('harian')" class="btn <?= $tab_rekap_aktif === 'harian' ? 'btn-primary shadow-sm' : 'btn-white bg-white border text-dark'; ?> fw-semibold px-3 py-2">
                    <i class="bi bi-calendar3 me-1"></i>Rekapitulasi Harian Masuk &amp; Pulang
                </button>
                <button type="button" id="btnTabKhusus" onclick="pindahTabRekap('khusus')" class="btn <?= $tab_rekap_aktif === 'khusus' ? 'btn-primary shadow-sm' : 'btn-white bg-white border text-dark'; ?> fw-semibold px-3 py-2">
                    <i class="bi bi-people me-1"></i>Rekap Dinas, WFH/WFA, Cuti, Izin &amp; Sakit
                    <span class="badge <?= $tab_rekap_aktif === 'khusus' ? 'bg-light text-primary' : 'bg-primary-subtle text-primary'; ?> rounded-pill ms-1"><?= count($rekap_khusus_peg); ?></span>
                </button>
            </div>

            <!-- TAB 2: Rekap Rincian Nama Pegawai (Dinas Luar, Dinas Dalam, WFH/WFA, Cuti, Izin & Sakit) -->
            <div id="panelRekapKhusus" class="card border-0 shadow-sm mb-4 <?= $tab_rekap_aktif === 'khusus' ? '' : 'd-none'; ?>">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark">
                            Rincian Pegawai Dinas, WFH/WFA, Cuti, Izin &amp; Sakit
                        </h6>
                        <small class="text-muted">Periode: <b><?= htmlspecialchars($label_periode_khusus); ?></b> &bull; Total <?= count($rekap_khusus_peg); ?> pegawai terdata</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="btn-group btn-group-sm" role="group">
                            <a href="rekap_absensi.php?bulan=<?= urlencode($bulan); ?>&pegawai=<?= urlencode($id_peg); ?>&tab=khusus&mode_khusus=bulan" class="btn <?= $mode_khusus === 'bulan' ? 'btn-primary fw-semibold' : 'btn-outline-primary'; ?>">Per Bulan</a>
                            <a href="rekap_absensi.php?bulan=<?= urlencode($bulan); ?>&pegawai=<?= urlencode($id_peg); ?>&tab=khusus&mode_khusus=hari&tgl_khusus=<?= urlencode($tgl_khusus); ?>" class="btn <?= $mode_khusus === 'hari' ? 'btn-primary fw-semibold' : 'btn-outline-primary'; ?>">Per Hari</a>
                        </div>
                        <?php if ($mode_khusus === 'hari'): ?>
                            <form method="GET" action="rekap_absensi.php" class="d-inline-flex align-items-center gap-1">
                                <input type="hidden" name="bulan" value="<?= htmlspecialchars($bulan); ?>">
                                <input type="hidden" name="pegawai" value="<?= htmlspecialchars($id_peg); ?>">
                                <input type="hidden" name="tab" value="khusus">
                                <input type="hidden" name="mode_khusus" value="hari">
                                <input type="date" name="tgl_khusus" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl_khusus); ?>" onchange="this.form.submit()">
                            </form>
                        <?php endif; ?>
                        <select id="selectFilterKhusus" class="form-select form-select-sm" style="width: 195px;" onchange="filterRekapKhusus(this.value)">
                            <option value="ALL">Semua Kategori (<?= count($rekap_khusus_peg); ?> org)</option>
                            <option value="Dinas Luar">Dinas Luar (<?= $cnt_khusus_kat['Dinas Luar']; ?> hr)</option>
                            <option value="Dinas Dalam">Dinas Dalam (<?= $cnt_khusus_kat['Dinas Dalam']; ?> hr)</option>
                            <option value="WFH">WFH (<?= $cnt_khusus_kat['WFH']; ?> hr)</option>
                            <option value="WFA">WFA (<?= $cnt_khusus_kat['WFA']; ?> hr)</option>
                            <option value="Cuti">Cuti (<?= $cnt_khusus_kat['Cuti']; ?> hr)</option>
                            <option value="Izin">Izin (<?= $cnt_khusus_kat['Izin']; ?> hr)</option>
                            <option value="Sakit">Sakit (<?= $cnt_khusus_kat['Sakit']; ?> hr)</option>
                        </select>
                        <input type="text" id="cariRekapKhususInput" class="form-control form-control-sm" style="width: 200px;" placeholder="Cari Nama / NIP..." oninput="filterRekapKhusus()">
                        <a id="btnExportKhusus" href="rekap_absensi.php?bulan=<?= urlencode($bulan); ?>&pegawai=<?= urlencode($id_peg); ?>&mode_khusus=<?= urlencode($mode_khusus); ?>&tgl_khusus=<?= urlencode($tgl_khusus); ?>&export=excel_khusus&jenis_khusus=ALL" class="btn btn-outline-success btn-sm fw-semibold">
                            <i class="bi bi-file-earmark-excel me-1"></i>Excel
                        </a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 520px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0 small" id="tabelRekapKhusus">
                            <thead class="table-light" style="position: sticky; top: 0; z-index: 2;">
                                <tr>
                                    <th class="text-center ps-3" width="48">No</th>
                                    <th style="min-width: 210px;">Nama Pegawai &amp; NIP</th>
                                    <th style="min-width: 180px;">Jabatan / Unit</th>
                                    <th style="min-width: 150px;">Kategori &amp; Total</th>
                                    <th class="pe-3">Rincian Tanggal &amp; Keterangan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($rekap_khusus_peg)):
                                    $no_kh = 1;
                                    foreach ($rekap_khusus_peg as $rk_p):
                                        $c_k = $rk_p['counts'];
                                        $jenis_dimiliki = [];
                                        foreach ($c_k as $jk_nm => $jk_jml) {
                                            if ($jk_jml > 0) $jenis_dimiliki[] = $jk_nm;
                                        }
                                ?>
                                    <tr class="baris-khusus" data-jenis="<?= htmlspecialchars(implode('|', $jenis_dimiliki)); ?>">
                                        <td class="text-center ps-3 text-muted"><?= $no_kh++; ?></td>
                                        <td>
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($rk_p['nama']); ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($rk_p['nip']); ?></small>
                                        </td>
                                        <td>
                                            <div><?= htmlspecialchars($rk_p['jabatan']); ?></div>
                                            <?php if ($rk_p['unit'] !== '-' && $rk_p['unit'] !== ''): ?>
                                                <small class="text-muted" style="font-size: 11px;"><?= htmlspecialchars($rk_p['unit']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php foreach ($c_k as $jk_nm => $jk_jml):
                                                    if ($jk_jml <= 0) continue;
                                                    $b_cls = ($jk_nm === 'Dinas Luar') ? 'bg-info-subtle text-info-emphasis border-info-subtle'
                                                           : (($jk_nm === 'Dinas Dalam') ? 'bg-warning-subtle text-warning-emphasis border-warning-subtle'
                                                           : (in_array($jk_nm, ['WFH', 'WFA'], true) ? 'bg-primary-subtle text-primary border-primary-subtle'
                                                           : (($jk_nm === 'Sakit') ? 'bg-danger-subtle text-danger border-danger-subtle' : 'bg-secondary-subtle text-dark border-secondary-subtle')));
                                                ?>
                                                    <span class="badge border <?= $b_cls; ?> fw-semibold"><?= htmlspecialchars($jk_nm); ?>: <?= $jk_jml; ?> hr</span>
                                                <?php endforeach; ?>
                                            </div>
                                        </td>
                                        <td class="pe-3">
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php foreach ($rk_p['items'] as $it_k):
                                                    $title_it = $it_k['jenis'] . ' (' . $it_k['status_verif'] . ')' . ($it_k['keterangan'] !== '' ? ' — ' . $it_k['keterangan'] : '');
                                                ?>
                                                    <span class="badge bg-light text-dark border" style="font-size: 11px; font-weight: 500;" title="<?= htmlspecialchars($title_it); ?>">
                                                        <b><?= htmlspecialchars($it_k['tgl_short']); ?></b> &middot; <?= htmlspecialchars($it_k['jenis']); ?><?= ($it_k['status_verif'] === 'Menunggu') ? ' ⏳' : ''; ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                            <?php
                                            $ket_unik = array_unique(array_filter(array_map(fn($x) => $x['keterangan'], $rk_p['items'])));
                                            if (!empty($ket_unik)): ?>
                                                <div class="text-muted mt-1" style="font-size: 11.5px;"><?= htmlspecialchars(implode(' | ', array_slice($ket_unik, 0, 2))); ?></div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; else: ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-5">
                                            Belum ada pegawai Dinas Luar, Dinas Dalam, WFH/WFA, Cuti, Izin, atau Sakit pada <?= htmlspecialchars($label_periode_khusus); ?>.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 1: Rekapitulasi Harian Masuk & Pulang -->
            <div id="panelRekapHarian" class="<?= $tab_rekap_aktif === 'harian' ? '' : 'd-none'; ?>">
            <?php } ?>

            <?php if ($id_peg != '') {
                // =========================================================================
                // MODE 1: RINCIAN HARIAN 1 BULAN PENUH PER PEGAWAI (DILENGKAPI TOMBOL EDIT)
                // =========================================================================
                $is_tubel_sel = ((int)($dp_sel['is_tugas_belajar'] ?? 0) === 1);
                $map_absen = [];
                $q_det = mysqli_query($koneksi, "SELECT a.*, l.nama_lokasi FROM absensi a LEFT JOIN lokasi_absen l ON a.id_lokasi=l.id_lokasi WHERE a.id_pegawai='$id_peg_safe' AND a.tanggal LIKE '$bulan_safe%' $filter_sudah_acc_a");
                if ($q_det) {
                    while ($row = mysqli_fetch_assoc($q_det)) {
                        $map_absen[$row['tanggal']] = $row;
                    }
                }
            ?>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span>Rincian Kehadiran &amp; Jam Kerja Harian Bulan <?= $periode_teks; ?> — <?= htmlspecialchars($nama_pegawai_terpilih); ?></span>
                    <?php if ($tipe_pegawai_terpilih == 'Shift') { ?>
                        <span class="badge bg-warning text-dark">Mode Pegawai Shift: Sabtu/Minggu bukan libur otomatis</span>
                    <?php } ?>
                </div>
                <div class="card-body p-0">
                    <div class="matrix-wrapper">
                        <table class="table table-hover align-middle mb-0 table-rekap">
                            <thead>
                                <tr>
                                    <th style="width:45px;">No</th>
                                    <th style="width:105px;">Tanggal</th>
                                    <th style="width:90px;">Hari</th>
                                    <th>Status</th>
                                    <th>Masuk<br>(waktu)</th>
                                    <th>Pulang<br>(waktu)</th>
                                    <th>Total Jam Kerja</th>
                                    <th>Terlambat<br>(Menit)</th>
                                    <th>Pulang Cepat<br>(Menit)</th>
                                    <th>Ket. Waktu</th>
                                    <th>Lokasi / Jarak</th>
                                    <th>Keterangan</th>
                                    <?php if (!$is_excel && $is_super_admin) { ?><th class="no-print" style="width:85px;">Aksi</th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            $sum_detik_peg = 0;
                            $sum_menit_telat_peg = 0;
                            $sum_menit_pc_peg = 0;
                            $c_wfo = 0; $c_wfh = 0; $c_dl = 0; $c_dd = 0; $c_cuti = 0; $c_sakit = 0; $c_izin = 0; $detik_telat_pc_peg = 0;

                            for ($d = 1; $d <= $jumlah_hari; $d++) {
                                $tgl_str  = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
                                $hari_eng = date('D', strtotime($tgl_str));
                                $hari_ind = $nama_hari_id[$hari_eng] ?? $hari_eng;

                                $is_libur_hari = apakahHariLiburPegawai($tgl_str, $tipe_pegawai_terpilih, (int)$id_peg, $map_hari_libur, $map_libur_shift, $map_jadwal_shift);
                                $tr_cls = $is_libur_hari ? 'weekend-row' : '';
                                $jadwal_shift_lbl = $map_nama_shift[$id_peg][$tgl_str] ?? '';

                                if (isset($map_absen[$tgl_str])) {
                                    $r = $map_absen[$tgl_str];
                                    $st = getStatusKehadiranTerpadu($r);
                                    $detik_hari = hitungDetikKerjaHarian($r);
                                    $sum_detik_peg += $detik_hari;
                                    $jk_r = !empty($r['jam_keluar']) ? $r['jam_keluar'] : ($r['jam_pulang'] ?? '');

                                    $is_tgl_berjalan_p = ($tgl_str <= $batas_tgl_hitung_rk);
                                    if ($is_tgl_berjalan_p) {
                                        if (!isset($tgl_valid_peg_single)) $tgl_valid_peg_single = [];
                                        if ($st == 'WFO') { $c_wfo++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif (($st == 'WFH' or $st == 'WFA') && !empty($r['jam_masuk'])) { $c_wfh++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif ($st == 'Dinas Luar') { $c_dl++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif ($st == 'Dinas Dalam') { $c_dd++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif ($st == 'Cuti') { $c_cuti++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif ($st == 'Sakit') { $c_sakit++; $tgl_valid_peg_single[$tgl_str] = true; }
                                        elseif ($st == 'Izin') { $c_izin++; $tgl_valid_peg_single[$tgl_str] = true; }
                                    }

                                    $detik_telat_hari = 0;
                                    $detik_pc_hari    = 0;
                                    if ($st === 'WFO' || (in_array($st, ['WFH', 'WFA']) && !empty($r['jam_masuk']))) {
                                        $hari_abs_p = date('N', strtotime($tgl_str));
                                        $is_lh_p = false;
                                        if (isset($map_jadwal_shift[$id_peg][$tgl_str])) {
                                            $sh_p        = $map_jadwal_shift[$id_peg][$tgl_str];
                                            $jm_target_p = ($hari_abs_p == 5) ? $sh_p['jam_masuk_jm'] : $sh_p['jam_masuk_sk'];
                                            $jp_target_p = ($hari_abs_p == 5) ? $sh_p['jam_pulang_jm'] : $sh_p['jam_pulang_sk'];
                                            $tol_m_p     = $sh_p['tol_masuk'];
                                            $is_lh_p     = (!empty($sh_p['lintas_hari']) || strtotime($jp_target_p) < strtotime($jm_target_p));
                                        } elseif (in_array($st, ['WFH', 'WFA']) and $jk_wfa !== null) {
                                            $jm_target_p = ($hari_abs_p == 5 && !empty($jk_wfa['jam_masuk_jumat'])) ? $jk_wfa['jam_masuk_jumat'] : $jk_wfa['jam_masuk_sen_kam'];
                                            $jp_target_p = ($hari_abs_p == 5 && !empty($jk_wfa['jam_pulang_jumat'])) ? $jk_wfa['jam_pulang_jumat'] : $jk_wfa['jam_pulang_sen_kam'];
                                            $tol_m_p     = ((int)($jk_wfa['toleransi_telat'] ?? $toleransi_telat_m)) * 60;
                                        } else {
                                            $jm_target_p = ($hari_abs_p == 5) ? $jam_masuk_jum : $jam_masuk_std;
                                            $jp_target_p = ($hari_abs_p == 5) ? $jam_pulang_jum : $jam_pulang_std;
                                            $tol_m_p     = $detik_tol_masuk_std;
                                        }

                                        if (!empty($r['jam_masuk'])) {
                                            $batas_m_p = strtotime($jm_target_p) + $tol_m_p;
                                            if (strtotime($r['jam_masuk']) > $batas_m_p) {
                                                $detik_telat_hari = strtotime($r['jam_masuk']) - $batas_m_p;
                                                if ($is_tgl_berjalan_p) $detik_telat_pc_peg += $detik_telat_hari;
                                            }
                                        }
                                        if (!empty($jk_r) && !$is_lh_p) {
                                            if (strtotime($jk_r) < strtotime($jp_target_p)) {
                                                $detik_pc_hari = strtotime($jp_target_p) - strtotime($jk_r);
                                                if ($is_tgl_berjalan_p) $detik_telat_pc_peg += $detik_pc_hari;
                                            }
                                        }
                                    }
                                    $menit_telat_hari = ($detik_telat_hari > 0) ? (int)floor($detik_telat_hari / 60) : 0;
                                    $menit_pc_hari    = ($detik_pc_hari > 0) ? (int)floor($detik_pc_hari / 60) : 0;
                                    $sum_menit_telat_peg += $menit_telat_hari;
                                    $sum_menit_pc_peg    += $menit_pc_hari;

                                    $badge_cls = 'bg-primary';
                                    $st_tampil_adm = $st;
                                    $st_wkt   = $r['status_waktu'] ?? 'Tepat Waktu';
                                    if (in_array($st, ['WFH', 'WFA'], true) && empty($r['jam_masuk'])) {
                                        $st_wkt = '-';
                                        if ($tgl_str > date('Y-m-d')) {
                                            $badge_cls = 'bg-info-subtle text-primary border';
                                            $st_tampil_adm = $st . ' (Terjadwal)';
                                        } elseif ($tgl_str === date('Y-m-d')) {
                                            $badge_cls = 'bg-primary';
                                            $st_tampil_adm = $st . ' (Belum Presensi)';
                                        } else {
                                            $badge_cls = 'bg-danger';
                                            $st_tampil_adm = $st . ' (Alpa / TK)';
                                        }
                                    } else {
                                        if ($st == 'WFA' || $st == 'WFH') $badge_cls = 'bg-success';
                                        elseif ($st == 'Dinas Luar') $badge_cls = 'bg-info text-dark';
                                        elseif ($st == 'Dinas Dalam') $badge_cls = 'bg-warning text-dark';
                                        elseif (in_array($st, ['Izin', 'Sakit', 'Cuti'])) $badge_cls = 'bg-secondary';
                                    }

                                    $lat_rk = (float)($r['lat_absen'] ?? 0);
                                    $lng_rk = (float)($r['lng_absen'] ?? 0);
                                    if (!empty($r['nama_lokasi'])) {
                                        $lok_info = htmlspecialchars($r['nama_lokasi']) . " (" . (int)($r['jarak_meter'] ?? 0) . "m)";
                                        if (!$is_excel && $lat_rk != 0 && $lng_rk != 0) {
                                            $url_map_rk = "https://www.google.com/maps?q=" . rawurlencode($lat_rk . "," . $lng_rk);
                                            $lok_info .= " <a href='" . htmlspecialchars($url_map_rk) . "' target='_blank' class='text-decoration-none small no-print'>[Peta]</a>";
                                        }
                                    } elseif ($lat_rk != 0 && $lng_rk != 0) {
                                        $koord_txt = number_format($lat_rk, 5) . ", " . number_format($lng_rk, 5);
                                        $url_map_rk = "https://www.google.com/maps?q=" . rawurlencode($lat_rk . "," . $lng_rk);
                                        $lok_info = $is_excel
                                            ? $koord_txt
                                            : "<a href='" . htmlspecialchars($url_map_rk) . "' target='_blank' class='badge bg-info-subtle text-info-emphasis border border-info-subtle text-decoration-none'>📍 Cek Peta ({$koord_txt})</a>";
                                        if (!$is_excel && !empty($r['ip_absen'])) {
                                            $lok_info .= "<br><small class='text-muted'>IP: " . htmlspecialchars($r['ip_absen']) . "</small>";
                                        }
                                    } else {
                                        $lok_info = '-';
                                    }
                                    $durasi_str = ($detik_hari > 0) ? formatJamMenit($detik_hari) . ' Jam' : '-';

                                    $is_overnight = (!empty($r['jam_masuk']) and !empty($jk_r) and strtotime($jk_r) < strtotime($r['jam_masuk']));
                                    $pulang_tampil = !empty($jk_r)
                                        ? $jk_r . ($is_overnight ? ' <span class="badge bg-dark" style="font-size:10px;">+1h</span>' : '')
                                        : '-';

                                    $ket_tampil = htmlspecialchars($r['keterangan'] ?? '');
                                    if ($jadwal_shift_lbl != '') {
                                        $ket_tampil = "<span class='badge bg-warning text-dark me-1'>" . htmlspecialchars($jadwal_shift_lbl) . "</span>" . ($ket_tampil != '' ? $ket_tampil : '');
                                    } elseif ($ket_tampil == '') {
                                        $ket_tampil = '-';
                                    }
                                    if (!empty($r['link_laporan_wfa'])) {
                                        $url_drv_r = htmlspecialchars($r['link_laporan_wfa']);
                                        $st_drv_r  = $r['status_laporan_wfa'] ?? 'Draft';
                                        $lbl_drv_r = ($st_drv_r === 'Terkirim') ? 'Laporan Drive' : 'Draft Drive';
                                        $cls_drv_r = ($st_drv_r === 'Terkirim') ? 'bg-success' : 'bg-secondary';
                                        $ket_tampil .= $is_excel
                                            ? " [{$lbl_drv_r}: {$url_drv_r}]"
                                            : " <a href='{$url_drv_r}' target='_blank' rel='noopener noreferrer' class='badge {$cls_drv_r} text-decoration-none ms-1'>{$lbl_drv_r}</a>";
                                    }
                                    if (!$is_excel && (!empty($r['foto_masuk']) || !empty($r['foto_pulang']))) {
                                        $jf_r = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                        $js_foto_r = sprintf(
                                            "%s, %s, %s, %s",
                                            json_encode(($dp_sel['nama'] ?? 'Pegawai') . ' (' . date('d/m/Y', strtotime($tgl_str)) . ')', $jf_r),
                                            json_encode($dp_sel['foto_wajah_master'] ?? '', $jf_r),
                                            json_encode($r['foto_masuk'] ?? '', $jf_r),
                                            json_encode($r['foto_pulang'] ?? '', $jf_r)
                                        );
                                        $ket_tampil .= " <button type='button' class='badge bg-primary border-0 ms-1 no-print' onclick='bukaModalFotoRekap(" . htmlspecialchars($js_foto_r, ENT_QUOTES, 'UTF-8') . ")'>Foto</button>";
                                    }

                                    $js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                    $js_args = sprintf(
                                        "%d, %s, %s, %s, %s, %s, %s, %s",
                                        (int)$id_peg,
                                        json_encode($dp_sel['nama'] ?? 'Pegawai', $js_flags),
                                        json_encode($tgl_str, $js_flags),
                                        json_encode($st, $js_flags),
                                        json_encode(!empty($r['jam_masuk']) ? substr($r['jam_masuk'], 0, 5) : '', $js_flags),
                                        json_encode(!empty($jk_r) ? substr($jk_r, 0, 5) : '', $js_flags),
                                        json_encode($st_wkt, $js_flags),
                                        json_encode($r['keterangan'] ?? '', $js_flags)
                                    );

                                    $telat_tampil = ($menit_telat_hari > 0)
                                        ? "<span class='badge bg-danger'>{$menit_telat_hari} mnt</span>"
                                        : "<span class='text-muted'>0</span>";
                                    $pc_tampil = ($menit_pc_hari > 0)
                                        ? "<span class='badge bg-warning text-dark'>{$menit_pc_hari} mnt</span>"
                                        : "<span class='text-muted'>0</span>";

                                    echo "<tr class='{$tr_cls}'>
                                        <td class='text-center'>{$d}</td>
                                        <td class='text-center'>" . date('d/m/Y', strtotime($tgl_str)) . "</td>
                                        <td class='text-center'>{$hari_ind}</td>
                                        <td class='text-center'><span class='badge {$badge_cls}'>" . htmlspecialchars($st_tampil_adm) . "</span></td>
                                        <td class='text-center'>" . (!empty($r['jam_masuk']) ? $r['jam_masuk'] : '-') . "</td>
                                        <td class='text-center'>{$pulang_tampil}</td>
                                        <td class='text-center fw-bold text-primary'>{$durasi_str}</td>
                                        <td class='text-center'>{$telat_tampil}</td>
                                        <td class='text-center'>{$pc_tampil}</td>
                                        <td class='text-center'>" . htmlspecialchars($st_wkt) . "</td>
                                        <td>{$lok_info}</td>
                                        <td>{$ket_tampil}</td>";
                                    if (!$is_excel && $is_super_admin) {
                                        echo "<td class='text-center no-print'><button type='button' class='btn btn-outline-primary btn-sm py-0 px-2' style='font-size:11px;' onclick='bukaModalEditRekap({$js_args})'>Edit</button></td>";
                                    }
                                    echo "</tr>";
                                } else {
                                    $jm_sh_belum_p = ($tgl_str === date('Y-m-d')) ? ambilJamMasukShiftTanggal($map_jadwal_shift, (int)$id_peg, $tgl_str) : null;
                                    $is_mendatang_p = ($tgl_str > date('Y-m-d') || ($jm_sh_belum_p !== null && date('H:i:s') < $jm_sh_belum_p));
                                    $ket_kosong = $is_libur_hari
                                        ? ($tipe_pegawai_terpilih == 'Shift' ? 'Libur Shift Terjadwal' : 'Libur Akhir Pekan')
                                        : (($jadwal_shift_lbl != '' ? '[' . htmlspecialchars($jadwal_shift_lbl) . '] ' : '') . ($is_mendatang_p ? 'Belum Berjalan' : 'Tidak Ada Data / Tanpa Keterangan'));
                                    $badge_ksg  = $is_libur_hari ? 'bg-light text-danger border' : ($is_mendatang_p ? 'bg-light text-muted border' : 'bg-danger-subtle text-danger');
                                    $lbl_ksg_p  = $is_libur_hari ? 'Libur' : ($is_mendatang_p ? 'Terjadwal' : 'TK');

                                    $tombol_shift = '';
                                    if (!$is_excel and $is_super_admin and $tipe_pegawai_terpilih == 'Shift') {
                                        $lbl_btn = $is_libur_hari ? 'Batal Libur' : 'Set Libur';
                                        $cls_btn = $is_libur_hari ? 'btn-outline-secondary' : 'btn-outline-danger';
                                        $tombol_shift = " <a href='rekap_absensi.php?bulan=" . urlencode($bulan) . "&pegawai=" . urlencode($id_peg) . "&toggle_libur={$tgl_str}' class='btn {$cls_btn} btn-sm py-0 px-2 no-print' style='font-size:11px;'>{$lbl_btn}</a>";
                                    }

                                    $js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                    $js_args_k = sprintf(
                                        "%d, %s, %s, %s, %s, %s, %s, %s",
                                        (int)$id_peg,
                                        json_encode($dp_sel['nama'] ?? 'Pegawai', $js_flags),
                                        json_encode($tgl_str, $js_flags),
                                        json_encode($is_libur_hari ? 'Libur' : 'TK', $js_flags),
                                        json_encode('', $js_flags),
                                        json_encode('', $js_flags),
                                        json_encode('Tepat Waktu', $js_flags),
                                        json_encode('', $js_flags)
                                    );

                                    echo "<tr class='{$tr_cls}'>
                                        <td class='text-center'>{$d}</td>
                                        <td class='text-center'>" . date('d/m/Y', strtotime($tgl_str)) . "</td>
                                        <td class='text-center'>{$hari_ind}</td>
                                        <td class='text-center'><span class='badge {$badge_ksg}'>{$lbl_ksg_p}</span></td>
                                        <td class='text-center'>-</td>
                                        <td class='text-center'>-</td>
                                        <td class='text-center'>-</td>
                                        <td class='text-center'>-</td>
                                        <td class='text-center'>-</td>
                                        <td class='text-center'>-</td>
                                        <td>-</td>
                                        <td class='small'>{$ket_kosong}{$tombol_shift}</td>";
                                    if (!$is_excel && $is_super_admin) {
                                        echo "<td class='text-center no-print'><button type='button' class='btn btn-outline-primary btn-sm py-0 px-2' style='font-size:11px;' onclick='bukaModalEditRekap({$js_args_k})'>Edit</button></td>";
                                    }
                                    echo "</tr>";
                                }
                            }
                            $res_hk_single  = hitungHariWajibDanTkPegawai($tahun_num, $bulan_num, $batas_tgl_hitung_rk, $tipe_pegawai_terpilih, (int)$id_peg, $map_hari_libur, $map_libur_shift, $map_jadwal_shift, $tgl_valid_peg_single ?? []);
                            $hk_std_single  = $res_hk_single['hari_wajib'];
                            $dtk_std_single = $hk_std_single * $detik_per_hari_std;
                            $h_total_p      = $c_wfo + $c_wfh + $c_dl + $c_dd;
                            $tk_blu_p       = $is_tubel_sel ? 0 : $res_hk_single['tk'];
                            $tot_kurang_p   = $is_tubel_sel ? 0 : ($detik_telat_pc_peg + ($tk_blu_p * $detik_per_hari_std));
                            $detik_hadir_p  = max(0, $dtk_std_single - $tot_kurang_p);
                            $persen_hadir_p = ($dtk_std_single > 0) ? ($detik_hadir_p / $dtk_std_single) * 100 : 100;

                            $jam_telat_p1 = ($detik_telat_pc_peg >= 3600) ? (int)floor($detik_telat_pc_peg / 3600) : 0;
                            $pot_jam_p1   = $is_tubel_sel ? 0.0 : ($jam_telat_p1 * $trf_telat_rk);
                            $pot_tk_p1    = $is_tubel_sel ? 0.0 : ($tk_blu_p * $trf_tk_rk);
                            $persen_p2_p  = $pot_jam_p1 + $pot_tk_p1;
                            ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="4" class="text-end">REKAPITULASI AKHIR BULAN (FORMAT BLU - <?= strtoupper($periode_teks); ?>) :</td>
                                    <td colspan="2" class="text-center">
                                        Hadir (H): <b><?= $h_total_p; ?></b> / <?= $hk_std_single; ?> Hari Std<br>
                                        <small class="text-muted">Jam Std: <?= formatDurasiDetik($dtk_std_single); ?> (Tol: <?= $toleransi_telat_m; ?>m)</small>
                                    </td>
                                    <td class="text-center text-primary">
                                        <b><?= formatDurasiDetik($detik_hadir_p); ?></b><br>
                                        <small>(<?= number_format($persen_hadir_p, 2, ',', '.'); ?>%)</small>
                                    </td>
                                    <td class="text-center text-danger fw-bold"><?= $sum_menit_telat_peg; ?> mnt</td>
                                    <td class="text-center text-warning-emphasis fw-bold"><?= $sum_menit_pc_peg; ?> mnt</td>
                                    <td colspan="<?= !$is_excel ? 4 : 3; ?>" class="small">
                                        Telat+PC (Stlh Tol): <b><?= formatDurasiDetik($detik_telat_pc_peg); ?></b> (<?= $jam_telat_p1; ?>j = -<?= number_format($pot_jam_p1, 2, ',', '.'); ?>%) |
                                        TK: <b class="text-danger"><?= $tk_blu_p; ?></b> (-<?= number_format($pot_tk_p1, 2, ',', '.'); ?>%) |
                                        Pengurang P2: <b class="text-danger"><?= number_format($persen_p2_p, 2, ',', '.'); ?>%</b><br>
                                        WFO: <?= $c_wfo; ?> | WFH/WFA: <?= $c_wfh; ?> | DD: <?= $c_dd; ?> | DL: <?= $c_dl; ?> | C: <?= $c_cuti; ?> | S: <?= $c_sakit; ?> | I: <?= $c_izin; ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <?php } else {
                // =========================================================================
                // MODE 2: REKAPITULASI SELURUH PEGAWAI (MATRIX SCROLL & FREEZE KOLOM NAMA)
                // =========================================================================
                $semua_absen = [];
                $q_all = mysqli_query($koneksi, "SELECT * FROM absensi WHERE tanggal LIKE '$bulan_safe%' $filter_sudah_acc");
                if ($q_all) {
                    while ($ra = mysqli_fetch_assoc($q_all)) {
                        $semua_absen[$ra['id_pegawai']][$ra['tanggal']] = $ra;
                    }
                }
                $q_all_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan=j.id_jabatan WHERE 1=1 $sql_scope_rekap ORDER BY p.nama ASC");
            ?>
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span>Rekapitulasi Harian Masuk &amp; Pulang Seluruh Pegawai — <?= $periode_teks; ?></span>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <?php if (!$is_excel) { ?>
                            <select id="filterStatusRekapAll" class="form-select form-select-sm no-print" style="width: 155px;" onchange="filterRekapAll()">
                                <option value="ALL">Semua Status</option>
                                <option value="PNS">PNS</option>
                                <option value="CPNS">CPNS</option>
                                <option value="PPPK">PPPK</option>
                                <option value="BLU">BLU / Non-ASN</option>
                                <option value="TUBEL">Tugas Belajar</option>
                            </select>
                            <input type="text" id="cariRekapAllInput" class="form-control form-control-sm no-print" style="width: 200px;" placeholder="Cari Nama / NIP..." oninput="filterRekapAll()">
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle fw-normal no-print">
                                ✎ Klik pada kotak tanggal (Masuk / Pulang) untuk mengedit kehadiran
                            </span>
                        <?php } ?>
                        <small class="text-muted fw-normal">Toleransi: <b><?= $toleransi_telat_m; ?> mnt</b> | Rumus P2: <b><?= number_format($trf_telat_rk, 2, ',', '.'); ?>%/jam</b> telat/PC (genap per 60 menit) + <b><?= number_format($trf_tk_rk, 2, ',', '.'); ?>%/hari</b> TK</small>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="matrix-wrapper">
                        <table class="table-rekap" id="tabelRekapAll">
                            <thead>
                                <tr>
                                    <th rowspan="3" class="sticky-col-no">No</th>
                                    <th rowspan="3" class="sticky-col-nama">Nama Pegawai / NIP</th>
                                    <th colspan="<?= $jumlah_hari * 5; ?>">Rincian Harian Tanggal 1 s.d. <?= $jumlah_hari; ?> (<?= $periode_teks; ?>)</th>
                                    <th colspan="6" style="background:#dbeafe;">Rekap Jam Kerja (Format BLU)</th>
                                    <th colspan="11" style="background:#e0e7ff;">Rekap Hari Kehadiran</th>
                                </tr>
                                <tr>
                                    <?php
                                    for ($d = 1; $d <= $jumlah_hari; $d++) {
                                        $tgl_hdr = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
                                        $is_wk   = (in_array(date('D', strtotime($tgl_hdr)), ['Sat', 'Sun']) or isset($map_hari_libur[$tgl_hdr]));
                                        $bg_h    = $is_wk ? 'style="background:#fee2e2;color:#b91c1c;"' : '';
                                        echo "<th colspan='5' {$bg_h}>Tanggal {$d}</th>";
                                    }
                                    ?>
                                    <th rowspan="2" style="background:#dbeafe;">Total Jam<br>Kerja</th>
                                    <th rowspan="2" style="background:#dbeafe;">Total Jam<br>Standar</th>
                                    <th rowspan="2" style="background:#dbeafe;">Total Jam<br>Kurang</th>
                                    <th rowspan="2" style="background:#dbeafe;">% Pengurang<br>P2</th>
                                    <th rowspan="2" style="background:#dbeafe;">Total Jam<br>Kehadiran</th>
                                    <th rowspan="2" style="background:#dbeafe;">%<br>Kehadiran</th>
                                    <th rowspan="2">Hari<br>Kerja</th>
                                    <th rowspan="2">Hari<br>Std</th>
                                    <th rowspan="2">WFO</th>
                                    <th rowspan="2">WFH/WFA</th>
                                    <th rowspan="2">DD</th>
                                    <th rowspan="2">DL</th>
                                    <th rowspan="2">C</th>
                                    <th rowspan="2">S</th>
                                    <th rowspan="2" style="background:#fee2e2;">TK</th>
                                    <th rowspan="2" style="background:#dcfce7;">H</th>
                                    <th rowspan="2">Keterangan</th>
                                </tr>
                                <tr>
                                    <?php
                                    for ($d = 1; $d <= $jumlah_hari; $d++) {
                                        $tgl_hdr = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
                                        $is_wk   = (in_array(date('D', strtotime($tgl_hdr)), ['Sat', 'Sun']) or isset($map_hari_libur[$tgl_hdr]));
                                        $bg_h    = $is_wk ? 'style="background:#fee2e2;color:#b91c1c;"' : '';
                                        echo "<th {$bg_h}>Masuk<br>(waktu)</th><th {$bg_h}>Pulang<br>(waktu)</th><th {$bg_h}>Total Jam Kerja</th><th {$bg_h}>Terlambat<br>(Menit)</th><th {$bg_h}>Pulang Cepat<br>(Menit)</th>";
                                    }
                                    ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            $grand_detik_hadir_all = 0; $grand_detik_kurang_all = 0;
                            $grand_wfo_all = 0; $grand_wfh_all = 0; $grand_dd_all = 0; $grand_dl_all = 0;
                            $grand_cuti_all = 0; $grand_sakit_all = 0; $grand_tk_all = 0; $grand_h_all = 0;

                            if ($q_all_peg and mysqli_num_rows($q_all_peg) > 0) {
                                $no_p = 1;
                                while ($peg = mysqli_fetch_assoc($q_all_peg)) {
                                    $pid      = $peg['id_pegawai'];
                                    $is_tubel = ((int)($peg['is_tugas_belajar'] ?? 0) === 1);
                                    $tk_peg   = $peg['tipe_kerja'] ?? 'Reguler';
                                    $badge_tk = ($tk_peg == 'Shift') ? '<span class="badge bg-warning text-dark">Shift</span>' : '<span class="badge bg-light text-dark border">Reguler</span>';
                                    $c_wfo = 0; $c_wfh = 0; $c_dd = 0; $c_dl = 0; $c_cuti = 0; $c_sakit = 0; $c_izin = 0;
                                    $detik_telat_pc = 0;
                                    $tgl_valid_row_m = [];

                                    $st_kep_r = strtoupper(trim($peg['status_kepegawaian'] ?? 'PNS'));
                                    echo "<tr data-status='" . htmlspecialchars($st_kep_r) . "' data-tubel='" . ($is_tubel ? '1' : '0') . "'>";
                                    echo "<td class='sticky-col-no'>{$no_p}</td>";
                                    echo "<td class='sticky-col-nama'><a href='rekap_absensi.php?bulan=" . urlencode($bulan) . "&pegawai={$pid}' class='text-decoration-none text-dark'><strong>" . htmlspecialchars($peg['nama']) . "</strong></a> {$badge_tk}<br><small class='text-muted'>" . htmlspecialchars($peg['nip']) . "</small></td>";

                                    for ($d = 1; $d <= $jumlah_hari; $d++) {
                                        $tgl_c   = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
                                        $data_h  = $semua_absen[$pid][$tgl_c] ?? null;

                                        $is_libur_p = apakahHariLiburPegawai($tgl_c, $tk_peg, (int)$pid, $map_hari_libur, $map_libur_shift, $map_jadwal_shift);

                                        $sel_masuk     = '-';
                                        $sel_pulang    = '-';
                                        $sel_jam_kerja = '-';
                                        $sel_telat_mnt = '-';
                                        $sel_pc_mnt    = '-';
                                        $bg_td         = $is_libur_p ? 'background:#fff5f5;color:#dc2626;' : '';

                                        $ed_st = $is_libur_p ? 'Libur' : 'TK';
                                        $ed_jm = '';
                                        $ed_jp = '';
                                        $ed_sw = 'Tepat Waktu';
                                        $ed_kt = '';

                                        if ($data_h) {
                                            $is_tgl_berjalan_c = ($tgl_c <= $batas_tgl_hitung_rk);
                                            $st_hari = getStatusKehadiranTerpadu($data_h);
                                            $jk_dh   = !empty($data_h['jam_keluar']) ? $data_h['jam_keluar'] : ($data_h['jam_pulang'] ?? '');

                                            $hari_abs_c = date('N', strtotime($tgl_c));
                                            $is_lh_c = false;
                                            if (isset($map_jadwal_shift[$pid][$tgl_c])) {
                                                $sh_c        = $map_jadwal_shift[$pid][$tgl_c];
                                                $jm_target_c = ($hari_abs_c == 5) ? $sh_c['jam_masuk_jm'] : $sh_c['jam_masuk_sk'];
                                                $jp_target_c = ($hari_abs_c == 5) ? $sh_c['jam_pulang_jm'] : $sh_c['jam_pulang_sk'];
                                                $tol_m_c     = $sh_c['tol_masuk'];
                                                $is_lh_c     = (!empty($sh_c['lintas_hari']) || strtotime($jp_target_c) < strtotime($jm_target_c));
                                            } elseif (in_array($st_hari, ['WFH', 'WFA']) and $jk_wfa !== null) {
                                                $jm_target_c = ($hari_abs_c == 5 && !empty($jk_wfa['jam_masuk_jumat'])) ? $jk_wfa['jam_masuk_jumat'] : $jk_wfa['jam_masuk_sen_kam'];
                                                $jp_target_c = ($hari_abs_c == 5 && !empty($jk_wfa['jam_pulang_jumat'])) ? $jk_wfa['jam_pulang_jumat'] : $jk_wfa['jam_pulang_sen_kam'];
                                                $tol_m_c     = ((int)($jk_wfa['toleransi_telat'] ?? $toleransi_telat_m)) * 60;
                                            } else {
                                                $jm_target_c = ($hari_abs_c == 5) ? $jam_masuk_jum : $jam_masuk_std;
                                                $jp_target_c = ($hari_abs_c == 5) ? $jam_pulang_jum : $jam_pulang_std;
                                                $tol_m_c     = $detik_tol_masuk_std;
                                            }

                                            $is_ov = (!empty($data_h['jam_masuk']) and !empty($jk_dh) and strtotime($jk_dh) < strtotime($data_h['jam_masuk']));
                                            $jm_s = !empty($data_h['jam_masuk']) ? substr($data_h['jam_masuk'], 0, 5) : '-';
                                            $jp_s = !empty($jk_dh) ? substr($jk_dh, 0, 5) . ($is_ov ? ' <small>(+1h)</small>' : '') : '-';

                                            $ed_st = $st_hari;
                                            $ed_jm = !empty($data_h['jam_masuk']) ? substr($data_h['jam_masuk'], 0, 5) : '';
                                            $ed_jp = !empty($jk_dh) ? substr($jk_dh, 0, 5) : '';
                                            $ed_sw = $data_h['status_waktu'] ?? 'Tepat Waktu';
                                            $ed_kt = $data_h['keterangan'] ?? '';

                                            if ($st_hari == 'WFO') {
                                                if ($is_tgl_berjalan_c) { $c_wfo++; $tgl_valid_row_m[$tgl_c] = true; }
                                                $bg_td = 'background:#dcfce7;color:#166534;';
                                                $sel_masuk  = "<b>{$jm_s}</b><br><small>(WFO)</small>";
                                                $sel_pulang = "<b>{$jp_s}</b>";
                                            } elseif ($st_hari == 'WFH' or $st_hari == 'WFA') {
                                                if (!empty($data_h['jam_masuk'])) {
                                                    if ($is_tgl_berjalan_c) { $c_wfh++; $tgl_valid_row_m[$tgl_c] = true; }
                                                    $bg_td = 'background:#d1fae5;color:#065f46;';
                                                    $sel_masuk  = "<b>{$jm_s}</b><br><small>(" . htmlspecialchars($st_hari) . ")</small>";
                                                    $sel_pulang = "<b>{$jp_s}</b>";
                                                } elseif ($tgl_c > date('Y-m-d')) {
                                                    $bg_td = 'background:#e0f2fe;color:#0369a1;';
                                                    $sel_masuk  = "<b>" . htmlspecialchars($st_hari) . "</b><br><small>(Terjadwal)</small>";
                                                    $sel_pulang = "-";
                                                } elseif ($tgl_c === date('Y-m-d')) {
                                                    $bg_td = 'background:#fef9c3;color:#854d0e;';
                                                    $sel_masuk  = "<b>" . htmlspecialchars($st_hari) . "</b><br><small>(Belum)</small>";
                                                    $sel_pulang = "-";
                                                } else {
                                                    $bg_td = 'background:#fee2e2;color:#b91c1c;';
                                                    $sel_masuk  = "<b style='color:#dc2626;'>TK</b><br><small>(" . htmlspecialchars($st_hari) . ")</small>";
                                                    $sel_pulang = "-";
                                                }
                                            } elseif ($st_hari == 'Dinas Luar') {
                                                if ($is_tgl_berjalan_c) { $c_dl++; $tgl_valid_row_m[$tgl_c] = true; }
                                                $bg_td = 'background:#e0f2fe;color:#0369a1;';
                                                $sel_masuk  = "<b>DL</b>" . ($jm_s != '-' ? "<br><small>{$jm_s}</small>" : "");
                                                $sel_pulang = ($jp_s != '-') ? "<b>{$jp_s}</b>" : "<small>DL</small>";
                                            } elseif ($st_hari == 'Dinas Dalam') {
                                                if ($is_tgl_berjalan_c) { $c_dd++; $tgl_valid_row_m[$tgl_c] = true; }
                                                $bg_td = 'background:#fef3c7;color:#b45309;';
                                                $sel_masuk  = "<b>DD</b>" . ($jm_s != '-' ? "<br><small>{$jm_s}</small>" : "");
                                                $sel_pulang = ($jp_s != '-') ? "<b>{$jp_s}</b>" : "<small>DD</small>";
                                            } elseif (in_array($st_hari, ['Izin', 'Sakit', 'Cuti'])) {
                                                if ($is_tgl_berjalan_c) {
                                                    $tgl_valid_row_m[$tgl_c] = true;
                                                    if ($st_hari == 'Cuti') $c_cuti++;
                                                    elseif ($st_hari == 'Sakit') $c_sakit++;
                                                    else $c_izin++;
                                                }
                                                $bg_td = 'background:#f1f5f9;color:#475569;';
                                                $kode_isc = ($st_hari == 'Izin') ? 'I' : (($st_hari == 'Sakit') ? 'S' : 'C');
                                                $sel_masuk  = "<b>{$kode_isc}</b><br><small>({$st_hari})</small>";
                                                $sel_pulang = "-";
                                            }
                                            if (!$is_excel && (!empty($data_h['foto_masuk']) || !empty($data_h['foto_pulang']))) {
                                                $jf_c = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                                $js_foto_c = sprintf(
                                                    "%s, %s, %s, %s",
                                                    json_encode($peg['nama'] . ' (' . date('d/m/Y', strtotime($tgl_c)) . ')', $jf_c),
                                                    json_encode($peg['foto_wajah_master'] ?? '', $jf_c),
                                                    json_encode($data_h['foto_masuk'] ?? '', $jf_c),
                                                    json_encode($data_h['foto_pulang'] ?? '', $jf_c)
                                                );
                                                $sel_masuk .= "<br><button type='button' class='badge bg-primary border-0 mt-1 no-print' style='font-size:9px;cursor:pointer;' onclick='event.stopPropagation(); bukaModalFotoRekap(" . htmlspecialchars($js_foto_c, ENT_QUOTES, 'UTF-8') . ")'>Foto</button>";
                                            }
                                            if (!$is_excel && !empty($data_h['link_laporan_wfa'])) {
                                                $st_drv_c  = $data_h['status_laporan_wfa'] ?? 'Draft';
                                                $cls_drv_c = ($st_drv_c === 'Terkirim') ? 'bg-success' : 'bg-secondary';
                                                $lbl_drv_c = ($st_drv_c === 'Terkirim') ? 'Drive' : 'Draft';
                                                $sel_masuk .= "<br><a href='" . htmlspecialchars($data_h['link_laporan_wfa']) . "' target='_blank' rel='noopener noreferrer' onclick='event.stopPropagation();' class='badge {$cls_drv_c} text-decoration-none mt-1 no-print' style='font-size:9px;'>{$lbl_drv_c}</a>";
                                            }

                                            $detik_telat_c = 0;
                                            $detik_pc_c    = 0;
                                            if ($st_hari === 'WFO' || (in_array($st_hari, ['WFH', 'WFA']) && !empty($data_h['jam_masuk']))) {
                                                if (!empty($data_h['jam_masuk'])) {
                                                    $batas_m_c = strtotime($jm_target_c) + $tol_m_c;
                                                    if (strtotime($data_h['jam_masuk']) > $batas_m_c) {
                                                        $detik_telat_c = strtotime($data_h['jam_masuk']) - $batas_m_c;
                                                        if ($is_tgl_berjalan_c) $detik_telat_pc += $detik_telat_c;
                                                    }
                                                }
                                                if (!empty($jk_dh) && !$is_lh_c) {
                                                    if (strtotime($jk_dh) < strtotime($jp_target_c)) {
                                                        $detik_pc_c = strtotime($jp_target_c) - strtotime($jk_dh);
                                                        if ($is_tgl_berjalan_c) $detik_telat_pc += $detik_pc_c;
                                                    }
                                                }
                                            }
                                            $detik_kerja_c = hitungDetikKerjaHarian($data_h);
                                            $mnt_t_c  = ($detik_telat_c > 0) ? (int)floor($detik_telat_c / 60) : 0;
                                            $mnt_pc_c = ($detik_pc_c > 0) ? (int)floor($detik_pc_c / 60) : 0;
                                            $sel_jam_kerja = ($detik_kerja_c > 0) ? "<b>" . formatJamMenit($detik_kerja_c) . "</b>" : "-";
                                            $sel_telat_mnt = ($mnt_t_c > 0) ? "<b style='color:#dc2626;'>{$mnt_t_c}</b>" : "0";
                                            $sel_pc_mnt    = ($mnt_pc_c > 0) ? "<b style='color:#b45309;'>{$mnt_pc_c}</b>" : "0";
                                        } else {
                                            $jm_sh_belum_c = ($tgl_c === date('Y-m-d')) ? ambilJamMasukShiftTanggal($map_jadwal_shift, (int)$pid, $tgl_c) : null;
                                            if ($is_libur_p) {
                                                $sel_masuk = "<small>Libur</small>";
                                            } elseif ($tgl_c > date('Y-m-d') || ($jm_sh_belum_c !== null && date('H:i:s') < $jm_sh_belum_c)) {
                                                $sel_masuk = "<span class='text-muted'>-</span>";
                                            } else {
                                                $sel_masuk = "<b style='color:#dc2626;'>TK</b>";
                                            }
                                        }

                                        $attr_klik = '';
                                        if (!$is_excel && $is_super_admin) {
                                            $js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                            $js_cell = sprintf(
                                                "%d, %s, %s, %s, %s, %s, %s, %s",
                                                (int)$pid,
                                                json_encode($peg['nama'], $js_flags),
                                                json_encode($tgl_c, $js_flags),
                                                json_encode($ed_st, $js_flags),
                                                json_encode($ed_jm, $js_flags),
                                                json_encode($ed_jp, $js_flags),
                                                json_encode($ed_sw, $js_flags),
                                                json_encode($ed_kt, $js_flags)
                                            );
                                            $attr_klik = " class='kode-cell sel-editable' title='Klik untuk edit absensi " . htmlspecialchars($peg['nama'], ENT_QUOTES, 'UTF-8') . " ({$tgl_c})' onclick='bukaModalEditRekap({$js_cell})'";
                                        } else {
                                            $attr_klik = " class='kode-cell'";
                                        }

                                        echo "<td{$attr_klik} style='{$bg_td}'>{$sel_masuk}</td>";
                                        echo "<td{$attr_klik} style='{$bg_td}'>{$sel_pulang}</td>";
                                        echo "<td{$attr_klik} style='{$bg_td}'>{$sel_jam_kerja}</td>";
                                        echo "<td{$attr_klik} style='{$bg_td}'>{$sel_telat_mnt}</td>";
                                        echo "<td{$attr_klik} style='{$bg_td}'>{$sel_pc_mnt}</td>";
                                    }

                                    $res_hk_m           = hitungHariWajibDanTkPegawai($tahun_num, $bulan_num, $batas_tgl_hitung_rk, $tk_peg, (int)$pid, $map_hari_libur, $map_libur_shift, $map_jadwal_shift, $tgl_valid_row_m);
                                    $hk_std_row         = $res_hk_m['hari_wajib'];
                                    $dtk_std_row        = $hk_std_row * $detik_per_hari_std;
                                    $h_total            = $c_wfo + $c_wfh + $c_dd + $c_dl;
                                    $tk_blu             = $is_tubel ? 0 : $res_hk_m['tk'];
                                    $total_detik_kurang = $is_tubel ? 0 : ($detik_telat_pc + ($tk_blu * $detik_per_hari_std));
                                    $detik_kehadiran    = max(0, $dtk_std_row - $total_detik_kurang);
                                    $persen_kehadiran   = ($dtk_std_row > 0) ? ($detik_kehadiran / $dtk_std_row) * 100 : 100;

                                    $jam_telat_bulat = ($detik_telat_pc >= 3600) ? (int)floor($detik_telat_pc / 3600) : 0;
                                    $pot_jam         = $is_tubel ? 0.0 : ($jam_telat_bulat * $trf_telat_rk);
                                    $pot_tk          = $is_tubel ? 0.0 : ($tk_blu * $trf_tk_rk);
                                    $persen_p2       = $pot_jam + $pot_tk;

                                    $cls_p2     = ($persen_p2 >= 5) ? 'bg-hijau-p2' : '';
                                    $cls_persen = ($persen_kehadiran < 85) ? 'bg-kuning-persen' : '';

                                    $ket_list = [];
                                    if ($is_tubel) $ket_list[] = "Tugas Belajar";
                                    if ($c_dl > 0) $ket_list[] = "DL: {$c_dl}h";
                                    if ($c_dd > 0) $ket_list[] = "DD: {$c_dd}h";
                                    if ($c_izin > 0) $ket_list[] = "Izin: {$c_izin}h";
                                    if ($c_cuti > 0) $ket_list[] = "Cuti: {$c_cuti}h";
                                    if ($c_sakit > 0) $ket_list[] = "Sakit: {$c_sakit}h";
                                    if ($tk_blu > 0) $ket_list[] = "TK: {$tk_blu}h (-" . number_format($pot_tk, 1, ',', '.') . "%)";
                                    if ($jam_telat_bulat > 0) $ket_list[] = "Telat/PC: {$jam_telat_bulat}j (-" . number_format($pot_jam, 1, ',', '.') . "%)";
                                    $ket_str = !empty($ket_list) ? implode(', ', $ket_list) : '-';

                                    $grand_detik_kurang_all += $detik_telat_pc;
                                    $grand_detik_hadir_all  += $detik_kehadiran;
                                    $grand_wfo_all   += $c_wfo;
                                    $grand_wfh_all   += $c_wfh;
                                    $grand_dd_all    += $c_dd;
                                    $grand_dl_all    += $c_dl;
                                    $grand_cuti_all  += $c_cuti;
                                    $grand_sakit_all += $c_sakit;
                                    $grand_tk_all    += $tk_blu;
                                    $grand_h_all     += $h_total;

                                    echo "<td class='text-center' style='background:#eff6ff;white-space:nowrap;'>" . formatDurasiDetik($dtk_std_row) . "</td>";
                                    echo "<td class='text-center' style='background:#eff6ff;white-space:nowrap;'>" . formatDurasiDetik($dtk_std_row) . "</td>";
                                    echo "<td class='text-center' style='white-space:nowrap;'>" . formatDurasiDetik($detik_telat_pc) . " ({$jam_telat_bulat}j)</td>";
                                    echo "<td class='text-center {$cls_p2}' style='white-space:nowrap;'>" . number_format($persen_p2, 2, ',', '.') . "%</td>";
                                    echo "<td class='text-center fw-bold text-primary' style='background:#eff6ff;white-space:nowrap;'>" . formatDurasiDetik($detik_kehadiran) . "</td>";
                                    echo "<td class='text-center {$cls_persen}' style='white-space:nowrap;'>" . number_format($persen_kehadiran, 2, ',', '.') . "%</td>";
                                    echo "<td class='text-center'>{$hk_std_row}</td>";
                                    echo "<td class='text-center'>{$hk_std_row}</td>";
                                    echo "<td class='text-center'>{$c_wfo}</td>";
                                    echo "<td class='text-center'>{$c_wfh}</td>";
                                    echo "<td class='text-center'>{$c_dd}</td>";
                                    echo "<td class='text-center'>{$c_dl}</td>";
                                    echo "<td class='text-center'>{$c_cuti}</td>";
                                    echo "<td class='text-center'>{$c_sakit}</td>";
                                    echo "<td class='text-center text-danger fw-bold' style='background:#fff5f5;'>{$tk_blu}</td>";
                                    echo "<td class='text-center fw-bold' style='background:#f0fdf4;'>{$h_total}</td>";
                                    echo "<td class='small' style='min-width:130px;'>{$ket_str}</td>";
                                    echo "</tr>";
                                    $no_p++;
                                }
                            } else {
                                echo "<tr><td colspan='" . (($jumlah_hari * 5) + 19) . "' class='text-center py-4 text-muted'>Belum ada data pegawai.</td></tr>";
                            }
                            ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="2" class="sticky-freeze-foot text-end">GRAND TOTAL :</td>
                                    <td colspan="<?= ($jumlah_hari * 5); ?>" class="text-end">REKAPITULASI BULAN <?= strtoupper($periode_teks); ?> :</td>
                                    <td class="text-center">-</td>
                                    <td class="text-center">-</td>
                                    <td class="text-center"><?= formatDurasiDetik($grand_detik_kurang_all); ?></td>
                                    <td class="text-center">-</td>
                                    <td class="text-center text-primary"><?= formatDurasiDetik($grand_detik_hadir_all); ?></td>
                                    <td class="text-center">-</td>
                                    <td class="text-center"><?= $hari_kerja_standar; ?></td>
                                    <td class="text-center"><?= $hari_kerja_standar; ?></td>
                                    <td class="text-center"><?= $grand_wfo_all; ?></td>
                                    <td class="text-center"><?= $grand_wfh_all; ?></td>
                                    <td class="text-center"><?= $grand_dd_all; ?></td>
                                    <td class="text-center"><?= $grand_dl_all; ?></td>
                                    <td class="text-center"><?= $grand_cuti_all; ?></td>
                                    <td class="text-center"><?= $grand_sakit_all; ?></td>
                                    <td class="text-center text-danger"><?= $grand_tk_all; ?></td>
                                    <td class="text-center fw-bold"><?= $grand_h_all; ?></td>
                                    <td class="text-center">-</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
            <?php } ?>
            <?php if (!$is_excel) { ?></div><?php } ?>
        </div>
    </div>
</div>

<?php if (!$is_excel) { ?>
<!-- Modal Import Excel Digital Office Kemenhub -->
<div class="modal fade" id="modalImportDO" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold">Import Daftar Hadir Digital Office Kemenhub (.xlsx)</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="ret_bulan" value="<?= htmlspecialchars($bulan); ?>">
                    <input type="hidden" name="ret_pegawai" value="<?= htmlspecialchars($id_peg); ?>">

                    <div class="alert alert-info py-2 small mb-3">
                        Unggah file asli berformat <b>.xlsx</b> hasil ekspor menu Presensi <b>Digital Office Kemenhub</b> (contoh: <code>Daftar Hadir - November 2026 - Politeknik Keselamatan Transportasi Jalan.xlsx</code>).
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Pilih File Excel (.xlsx)</label>
                        <input type="file" name="file_digital_office" class="form-control form-control-sm" accept=".xlsx" required>
                    </div>
                    <ul class="small text-muted mb-0 ps-3">
                        <li>Otomatis mencocokkan <b>NIP</b> pegawai dengan database SIAP PKTJ.</li>
                        <li>Otomatis memetakan <b>WFO, WFA, WFH, Dinas Luar, Cuti, Shift (Poliklinik/Pusbangkar), OFF, dan Alpa (TK)</b>.</li>
                        <li>Perhitungan potongan keterlambatan tetap mengikuti <b>toleransi_telat</b> di Master Absensi.</li>
                    </ul>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="import_digital_office" class="btn btn-primary btn-sm fw-bold px-4">Upload &amp; Sinkronkan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Edit Rekapitulasi Kehadiran Pegawai -->
<div class="modal fade" id="modalEditRekap" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold">Edit Rekapitulasi Kehadiran Pegawai</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="edit_id_pegawai" id="edit_id_pegawai">
                    <input type="hidden" name="edit_tanggal" id="edit_tanggal">
                    <input type="hidden" name="ret_bulan" value="<?= htmlspecialchars($bulan); ?>">
                    <input type="hidden" name="ret_pegawai" value="<?= htmlspecialchars($id_peg); ?>">

                    <div class="mb-2">
                        <label class="form-label small fw-bold">Pegawai &amp; Tanggal</label>
                        <input type="text" id="edit_info_pegawai" class="form-control form-control-sm bg-light" readonly>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Status Kehadiran</label>
                        <select name="edit_status_kerja" id="edit_status_kerja" class="form-select form-select-sm">
                            <option value="WFO">WFO (Hadir Kantor)</option>
                            <option value="WFA">WFA (Work From Anywhere)</option>
                            <option value="WFH">WFH (Work From Home)</option>
                            <option value="Dinas Luar">Dinas Luar</option>
                            <option value="Dinas Dalam">Dinas Dalam</option>
                            <option value="Cuti">Cuti</option>
                            <option value="Sakit">Sakit</option>
                            <option value="Izin">Izin</option>
                            <option value="Libur">Libur Shift / Libur Khusus</option>
                            <option value="TK">TK (Tanpa Keterangan - Potongan <?= number_format($tarif_p2_rk['tk_hari'], 2, ',', '.'); ?>%)</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Jam Masuk</label>
                            <input type="time" name="edit_jam_masuk" id="edit_jam_masuk" class="form-control form-control-sm">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Jam Pulang</label>
                            <input type="time" name="edit_jam_pulang" id="edit_jam_pulang" class="form-control form-control-sm">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Keterangan Waktu</label>
                        <select name="edit_status_waktu" id="edit_status_waktu" class="form-select form-select-sm">
                            <option value="Tepat Waktu">Tepat Waktu</option>
                            <option value="Terlambat">Terlambat</option>
                            <option value="Pulang Cepat">Pulang Cepat</option>
                            <option value="Terlambat & Pulang Cepat">Terlambat &amp; Pulang Cepat</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Catatan / Keterangan</label>
                        <input type="text" name="edit_keterangan" id="edit_keterangan" class="form-control form-control-sm" placeholder="Opsional...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="simpan_edit_rekap" class="btn btn-primary btn-sm fw-bold px-4">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="modalFotoRekap" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title fw-bold mb-0" id="judulModalFotoRekap">Foto Selfie Kehadiran</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 text-center" id="isiModalFotoRekap"></div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function bukaModalFotoRekap(judul, fMaster, fMasuk, fPulang) {
    document.getElementById('judulModalFotoRekap').textContent = 'Foto Kehadiran — ' + judul;
    const item = (label, dir, file) => {
        if (!file) return `<div class="col-md-4"><div class="border rounded p-3 bg-light h-100 d-flex flex-column justify-content-center"><div class="small fw-bold text-muted mb-1">${label}</div><span class="text-muted small fst-italic">Tidak ada foto</span></div></div>`;
        const src = '../assets/uploads/' + dir + '/' + encodeURIComponent(file);
        return `<div class="col-md-4"><div class="border rounded p-2 bg-light h-100"><div class="small fw-bold mb-2">${label}</div><a href="${src}" target="_blank"><img src="${src}" class="img-fluid rounded" style="max-height:240px;object-fit:cover;"></a></div></div>`;
    };
    document.getElementById('isiModalFotoRekap').innerHTML =
        item('Wajah Master', 'wajah_master', fMaster) +
        item('Selfie Masuk', 'absensi', fMasuk) +
        item('Selfie Pulang', 'absensi', fPulang);
    new bootstrap.Modal(document.getElementById('modalFotoRekap')).show();
}
function bukaModalEditRekap(idPeg, namaPeg, tgl, statusK, jamMasuk, jamPulang, statusW, ket) {
    document.getElementById('edit_id_pegawai').value = idPeg;
    document.getElementById('edit_tanggal').value = tgl;
    document.getElementById('edit_info_pegawai').value = namaPeg + ' — ' + tgl;
    document.getElementById('edit_status_kerja').value = statusK;
    document.getElementById('edit_jam_masuk').value = jamMasuk;
    document.getElementById('edit_jam_pulang').value = jamPulang;
    document.getElementById('edit_status_waktu').value = statusW || 'Tepat Waktu';
    document.getElementById('edit_keterangan').value = ket || '';
    new bootstrap.Modal(document.getElementById('modalEditRekap')).show();
}
let jenisKhususAktif = 'ALL';
function pindahTabRekap(tab) {
    var pH = document.getElementById('panelRekapHarian');
    var pK = document.getElementById('panelRekapKhusus');
    var bH = document.getElementById('btnTabHarian');
    var bK = document.getElementById('btnTabKhusus');
    if (pH) pH.classList.toggle('d-none', tab !== 'harian');
    if (pK) pK.classList.toggle('d-none', tab !== 'khusus');
    if (bH) {
        bH.className = (tab === 'harian')
            ? 'btn btn-primary shadow-sm fw-semibold px-3 py-2'
            : 'btn btn-white bg-white border text-dark fw-semibold px-3 py-2';
    }
    if (bK) {
        bK.className = (tab === 'khusus')
            ? 'btn btn-primary shadow-sm fw-semibold px-3 py-2'
            : 'btn btn-white bg-white border text-dark fw-semibold px-3 py-2';
    }
}
function lompatKeRekapKhusus(jenisVal) {
    pindahTabRekap('khusus');
    var sel = document.getElementById('selectFilterKhusus');
    if (sel) sel.value = jenisVal;
    filterRekapKhusus(jenisVal);
    var p = document.getElementById('panelRekapKhusus');
    if (p) p.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
function filterRekapKhusus(jenisVal) {
    if (typeof jenisVal === 'string') {
        jenisKhususAktif = jenisVal;
        var btnExp = document.getElementById('btnExportKhusus');
        if (btnExp) {
            var u = new URL(btnExp.href, window.location.href);
            u.searchParams.set('jenis_khusus', jenisKhususAktif);
            btnExp.href = u.toString();
        }
    }
    var q = (document.getElementById('cariRekapKhususInput')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#tabelRekapKhusus tbody tr.baris-khusus').forEach(function(tr) {
        var jenisList = (tr.getAttribute('data-jenis') || '').split('|');
        var okJenis = (jenisKhususAktif === 'ALL') || jenisList.includes(jenisKhususAktif);
        var okTeks = (q === '') || (tr.textContent || '').toLowerCase().includes(q);
        tr.style.display = (okJenis && okTeks) ? '' : 'none';
    });
}
function filterRekapAll() {
    var q = (document.getElementById('cariRekapAllInput')?.value || '').toLowerCase().trim();
    var stF = document.getElementById('filterStatusRekapAll')?.value || 'ALL';
    var tbl = document.getElementById('tabelRekapAll');
    if (!tbl) return;
    tbl.querySelectorAll('tbody tr').forEach(function(tr) {
        var txt = (tr.textContent || '').toLowerCase();
        var stB = (tr.getAttribute('data-status') || 'PNS').toUpperCase();
        var isTubel = tr.getAttribute('data-tubel') === '1';
        var okSt = true;
        if (stF === 'TUBEL') okSt = isTubel;
        else if (stF === 'BLU') okSt = (stB === 'BLU' || stB === 'NON-ASN' || stB === 'KONTRAK');
        else if (stF !== 'ALL') okSt = (stB === stF);
        tr.style.display = ((q === '' || txt.indexOf(q) !== -1) && okSt) ? '' : 'none';
    });
}
</script>
<?php } ?>
</body>
</html>