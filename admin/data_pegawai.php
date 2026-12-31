<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'data_pegawai');
date_default_timezone_set('Asia/Jakarta');

function tambahKolomJikaBelumAdaPegawai($koneksi, string $tabel, string $kolom, string $definisi): void {
    $cek = mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

// Pastikan kolom parameter SKPK & tipe_kerja tersedia pada tabel pegawai
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'id_jabatan', "INT DEFAULT NULL");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'status_kepegawaian', "VARCHAR(20) NOT NULL DEFAULT 'PNS'");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'kategori_pegawai', "ENUM('Tendik','Dosen') NOT NULL DEFAULT 'Tendik'");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'tipe_kerja', "VARCHAR(20) NOT NULL DEFAULT 'Reguler'");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'bobot_pedoman', "DECIMAL(5,2) NOT NULL DEFAULT 100.00");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'is_tugas_belajar', "TINYINT(1) NOT NULL DEFAULT 0");
tambahKolomJikaBelumAdaPegawai($koneksi, 'pegawai', 'is_ketua_tim', "TINYINT(1) NOT NULL DEFAULT 0");

// Helper status verifikasi wajah pegawai secara konsisten
function statusWajahPegawai(array $rp): string {
    $foto = trim($rp['foto_wajah_master'] ?? '');
    $ada_foto = ($foto !== '' && file_exists("../assets/uploads/wajah_master/" . $foto));
    $sv = trim($rp['status_verif_wajah'] ?? '');
    if ($sv === '') {
        $sv = $ada_foto ? 'Disetujui' : 'Belum';
    }
    if (in_array($sv, ['Disetujui', 'Menunggu', 'Ditolak'], true)) {
        return $sv;
    }
    return 'Belum';
}

// Export Excel Rekap Status Verifikasi Wajah Pegawai
if (isset($_GET['export_rekap_wajah']) && $_GET['export_rekap_wajah'] == '1') {
    $fw = $_GET['filter_wajah'] ?? 'ALL';
    $q_exp = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, u.nama_unit
                                     FROM pegawai p
                                     LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
                                     LEFT JOIN unit_kerja u ON p.id_unit = u.id_unit
                                     ORDER BY FIELD(COALESCE(NULLIF(p.status_verif_wajah,''), 'Belum'), 'Belum', 'Ditolak', 'Menunggu', 'Disetujui'), p.nama ASC");
    $rows_exp = [];
    $cnt_e = ['total' => 0, 'sudah' => 0, 'Disetujui' => 0, 'Menunggu' => 0, 'Ditolak' => 0, 'Belum' => 0];
    if ($q_exp) {
        while ($re = mysqli_fetch_assoc($q_exp)) {
            $sw = statusWajahPegawai($re);
            $cnt_e['total']++;
            $cnt_e[$sw]++;
            if ($sw !== 'Belum') $cnt_e['sudah']++;

            $match = ($fw === 'ALL')
                || ($fw === 'SUDAH' && $sw !== 'Belum')
                || ($fw === $sw);
            if ($match) {
                $re['_sw'] = $sw;
                $rows_exp[] = $re;
            }
        }
    }
    $label_fw = ($fw === 'ALL') ? 'Semua' : (($fw === 'SUDAH') ? 'Sudah_Mengajukan' : $fw);
    $fname = "Rekap_Verifikasi_Wajah_Pegawai_{$label_fw}_" . date('Ymd_His') . ".xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$fname\"");
    echo "<html><head><meta charset='UTF-8'></head><body>";
    echo "<h3>REKAP STATUS VERIFIKASI WAJAH PEGAWAI — SIAP PKTJ</h3>";
    echo "<p>Dicetak: " . date('d/m/Y H:i') . " WIB | Total Pegawai: {$cnt_e['total']} | Sudah Mengajukan: {$cnt_e['sudah']} (Disetujui: {$cnt_e['Disetujui']}, Menunggu: {$cnt_e['Menunggu']}, Ditolak: {$cnt_e['Ditolak']}) | Belum Mengajukan: {$cnt_e['Belum']}</p>";
    echo "<table border='1' cellpadding='5' cellspacing='0'>";
    echo "<tr style='background:#0f4c81;color:#fff;font-weight:bold;'>
            <th>No</th><th>NIP</th><th>Nama Pegawai</th><th>Jabatan</th><th>Unit Kerja</th>
            <th>Status Kepegawaian</th><th>Pola Kerja</th><th>Status Pengajuan Wajah</th><th>Status Verifikasi</th><th>Catatan Admin</th>
          </tr>";
    $no_e = 1;
    foreach ($rows_exp as $re) {
        $sw = $re['_sw'];
        $pengajuan_txt = ($sw === 'Belum') ? 'Belum Mengajukan' : 'Sudah Mengajukan';
        $verif_txt = ($sw === 'Disetujui') ? 'Disetujui (Aktif)' : (($sw === 'Menunggu') ? 'Menunggu ACC Admin' : (($sw === 'Ditolak') ? 'Ditolak (Scan Ulang)' : 'Belum Daftar Wajah'));
        $bg_row = ($sw === 'Belum') ? '#fff1f2' : (($sw === 'Menunggu') ? '#fef9c3' : (($sw === 'Ditolak') ? '#ffedd5' : '#f0fdf4'));
        echo "<tr style='background:{$bg_row};'>
                <td align='center'>{$no_e}</td>
                <td style='mso-number-format:\"\\@\";'>" . htmlspecialchars($re['nip'] ?? '') . "</td>
                <td>" . htmlspecialchars($re['nama'] ?? '') . "</td>
                <td>" . htmlspecialchars($re['nama_jabatan'] ?? '-') . "</td>
                <td>" . htmlspecialchars($re['nama_unit'] ?? '-') . "</td>
                <td align='center'>" . htmlspecialchars($re['status_kepegawaian'] ?? 'PNS') . "</td>
                <td align='center'>" . htmlspecialchars($re['tipe_kerja'] ?? 'Reguler') . "</td>
                <td align='center'><b>{$pengajuan_txt}</b></td>
                <td align='center'>{$verif_txt}</td>
                <td>" . htmlspecialchars($re['catatan_verif_akun'] ?? '') . "</td>
              </tr>";
        $no_e++;
    }
    echo "</table></body></html>";
    exit;
}

// Helper membaca file Excel (.xlsx, .xls SpreadsheetML XML 2 sheet, maupun .xls HTML Table)
function bacaExcelDataPegawai(string $filePath, string $ext): array {
    $rows = [];
    $ext = strtolower($ext);

    // 1. Jika format .xlsx (ZIP + XML)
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

    // 2. Jika file .xls berupa SpreadsheetML XML (2 sheet dari template) atau HTML Table
    $content = file_get_contents($filePath);
    if ($content !== false) {
        if (stripos($content, '<Workbook') !== false || stripos($content, '<Worksheet') !== false) {
            $xml = @simplexml_load_string($content);
            if ($xml) {
                $namespaces = $xml->getNamespaces(true);
                $ssNs = $namespaces['ss'] ?? 'urn:schemas-microsoft-com:office:spreadsheet';
                $worksheets = $xml->children($ssNs)->Worksheet;
                if ($worksheets && count($worksheets) > 0) {
                    $table = $worksheets[0]->children($ssNs)->Table; // Ambil Sheet 1 (DATA_PEGAWAI)
                    if ($table) {
                        foreach ($table->children($ssNs)->Row as $row) {
                            $rowArr = [];
                            $cIdx = 0;
                            foreach ($row->children($ssNs)->Cell as $cell) {
                                $attrs = $cell->attributes($ssNs);
                                if (isset($attrs['Index'])) {
                                    $cIdx = (int)$attrs['Index'] - 1;
                                }
                                $dataEl = $cell->children($ssNs)->Data;
                                $rowArr[$cIdx] = $dataEl ? trim((string)$dataEl) : '';
                                $cIdx++;
                            }
                            if (!empty($rowArr)) {
                                $maxC = max(array_keys($rowArr));
                                $fullRow = [];
                                for ($k = 0; $k <= $maxC; $k++) {
                                    $fullRow[] = $rowArr[$k] ?? '';
                                }
                                $rows[] = $fullRow;
                            }
                        }
                    }
                }
            }
            return $rows;
        }

        if (stripos($content, '<table') !== false || stripos($content, '<tr') !== false) {
            $dom = new DOMDocument();
            @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $content);
            $tables = $dom->getElementsByTagName('table');
            if ($tables->length > 0) {
                foreach ($tables->item(0)->getElementsByTagName('tr') as $tr) {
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
        }
    }
    return $rows;
}

// Kamus Kode Status Kepegawaian, Kategori Pegawai, dan Tipe Jam Kerja
$map_kode_status = [
    '1' => 'PNS',
    '2' => 'CPNS',
    '3' => 'PPPK',
    '4' => 'BLU'
];
$map_status_ke_kode = array_flip($map_kode_status);

$map_kode_kategori = [
    '1' => 'Tendik',
    '2' => 'Dosen'
];
$map_kategori_ke_kode = array_flip($map_kode_kategori);

$map_kode_jadwal = [
    '1' => 'Reguler',
    '2' => 'Shift'
];
$map_jadwal_ke_kode = array_flip($map_kode_jadwal);

// Ambil Daftar Jabatan untuk Dropdown & Referensi Kode
$jabatan_list = [];
$map_jabatan_valid = [];
$map_jabatan_nama  = [];
$q_jab = mysqli_query($koneksi, "SELECT * FROM jabatan ORDER BY id_jabatan ASC");
if ($q_jab) {
    while ($rj = mysqli_fetch_assoc($q_jab)) {
        $jabatan_list[] = $rj;
        $map_jabatan_valid[(int)$rj['id_jabatan']] = (int)$rj['id_jabatan'];
        $map_jabatan_nama[strtoupper(trim($rj['nama_jabatan']))] = (int)$rj['id_jabatan'];
    }
}

$q_set = mysqli_query($koneksi, "SELECT * FROM pengaturan LIMIT 1");
$set_tema = ($q_set && mysqli_num_rows($q_set) > 0) ? mysqli_fetch_assoc($q_set) : [];
$warna_bg = !empty($set_tema['warna_latar']) ? $set_tema['warna_latar'] : (!empty($set_tema['warna_bg']) ? $set_tema['warna_bg'] : '#f8f9fa');

// 1. Unduh Template Excel (.xls) 2 Sheet: Sheet 1 = DATA_PEGAWAI, Sheet 2 = REFERENSI_KODE
if (isset($_GET['download_template_pegawai'])) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $xmlEsc = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="Template_Import_Pegawai_SKPK.xls"');
    header('Pragma: public');
    header('Cache-Control: max-age=0');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
        xmlns:o="urn:schemas-microsoft-com:office:office"
        xmlns:x="urn:schemas-microsoft-com:office:excel"
        xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";

    echo '<Styles>
        <Style ss:ID="Default" ss:Name="Normal">
            <Font ss:FontName="Calibri" ss:Size="11"/>
        </Style>
        <Style ss:ID="HeaderBiru">
            <Font ss:FontName="Calibri" ss:Size="11" ss:Bold="1" ss:Color="#FFFFFF"/>
            <Interior ss:Color="#0D6EFD" ss:Pattern="Solid"/>
            <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/>
            </Borders>
        </Style>
        <Style ss:ID="HeaderAbu">
            <Font ss:FontName="Calibri" ss:Size="11" ss:Bold="1" ss:Color="#000000"/>
            <Interior ss:Color="#E9ECEF" ss:Pattern="Solid"/>
            <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/>
            </Borders>
        </Style>
        <Style ss:ID="SelTeks">
            <NumberFormat ss:Format="@"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/>
            </Borders>
        </Style>
        <Style ss:ID="SelTengah">
            <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/>
            </Borders>
        </Style>
        <Style ss:ID="SelKiri">
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/>
                <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/>
            </Borders>
        </Style>
    </Styles>' . "\n";

    // ================= SHEET 1: DATA_PEGAWAI =================
    echo '<Worksheet ss:Name="DATA_PEGAWAI"><Table>';
    echo '<Column ss:Width="40"/><Column ss:Width="140"/><Column ss:Width="210"/><Column ss:Width="105"/><Column ss:Width="100"/><Column ss:Width="110"/><Column ss:Width="115"/><Column ss:Width="110"/><Column ss:Width="90"/><Column ss:Width="105"/>';

    $headers_s1 = ['NO', 'NIP', 'NAMA_PEGAWAI', 'KODE_JABATAN', 'KODE_STATUS', 'KODE_KATEGORI', 'BOBOT_PEDOMAN', 'TUGAS_BELAJAR', 'KETUA_TIM', 'KODE_JADWAL'];
    echo '<Row ss:Height="24">';
    foreach ($headers_s1 as $h1) {
        echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">' . $xmlEsc($h1) . '</Data></Cell>';
    }
    echo '</Row>';

    $q_ex = mysqli_query($koneksi, "SELECT * FROM pegawai ORDER BY nama ASC");
    if ($q_ex && mysqli_num_rows($q_ex) > 0) {
        $no_e = 1;
        while ($re = mysqli_fetch_assoc($q_ex)) {
            $kd_jab = (int)($re['id_jabatan'] ?? ($jabatan_list[0]['id_jabatan'] ?? 1));
            $st_str = strtoupper(trim($re['status_kepegawaian'] ?? 'PNS'));
            $kd_st  = (int)($map_status_ke_kode[$st_str] ?? 1);
            $kt_str = trim($re['kategori_pegawai'] ?? 'Tendik');
            $kd_kt  = (int)($map_kategori_ke_kode[$kt_str] ?? 1);
            $bobot  = (int)round((float)($re['bobot_pedoman'] ?? 100));
            $tubel  = (int)($re['is_tugas_belajar'] ?? 0);
            $katim  = (int)($re['is_ketua_tim'] ?? 0);
            $tp_str = (strcasecmp(trim($re['tipe_kerja'] ?? 'Reguler'), 'Shift') === 0) ? 'Shift' : 'Reguler';
            $kd_jdw = (int)($map_jadwal_ke_kode[$tp_str] ?? 1);

            echo '<Row>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $no_e++ . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTeks"><Data ss:Type="String">' . $xmlEsc($re['nip']) . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelKiri"><Data ss:Type="String">' . $xmlEsc($re['nama']) . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $kd_jab . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $kd_st . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $kd_kt . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $bobot . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $tubel . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $katim . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $kd_jdw . '</Data></Cell>';
            echo '</Row>';
        }
    } else {
        $contoh_jab = (int)($jabatan_list[0]['id_jabatan'] ?? 1);
        echo '<Row>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">1</Data></Cell>';
        echo '<Cell ss:StyleID="SelTeks"><Data ss:Type="String">199001012020121001</Data></Cell>';
        echo '<Cell ss:StyleID="SelKiri"><Data ss:Type="String">CONTOH NAMA PEGAWAI</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . $contoh_jab . '</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">1</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">1</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">100</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">0</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">0</Data></Cell>';
        echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">1</Data></Cell>';
        echo '</Row>';
    }
    echo '</Table></Worksheet>' . "\n";

    // ================= SHEET 2: REFERENSI_KODE =================
    echo '<Worksheet ss:Name="REFERENSI_KODE"><Table>';
    echo '<Column ss:Width="105"/><Column ss:Width="200"/><Column ss:Width="105"/><Column ss:Width="25"/><Column ss:Width="100"/><Column ss:Width="140"/><Column ss:Width="25"/><Column ss:Width="110"/><Column ss:Width="330"/>';

    echo '<Row ss:Height="22">';
    echo '<Cell ss:MergeAcross="2" ss:StyleID="HeaderAbu"><Data ss:Type="String">REFERENSI KODE JABATAN</Data></Cell>';
    echo '<Cell ss:Index="5" ss:MergeAcross="1" ss:StyleID="HeaderAbu"><Data ss:Type="String">KODE STATUS KEPEGAWAIAN</Data></Cell>';
    echo '<Cell ss:Index="8" ss:MergeAcross="1" ss:StyleID="HeaderAbu"><Data ss:Type="String">KODE KATEGORI, JADWAL &amp; OPSI SKPK</Data></Cell>';
    echo '</Row>';

    echo '<Row ss:Height="22">';
    echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">KODE_JABATAN</Data></Cell>';
    echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">NAMA_JABATAN</Data></Cell>';
    echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">KELAS_JABATAN</Data></Cell>';
    echo '<Cell ss:Index="5" ss:StyleID="HeaderBiru"><Data ss:Type="String">KODE_STATUS</Data></Cell>';
    echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">KETERANGAN</Data></Cell>';
    echo '<Cell ss:Index="8" ss:StyleID="HeaderBiru"><Data ss:Type="String">KODE</Data></Cell>';
    echo '<Cell ss:StyleID="HeaderBiru"><Data ss:Type="String">KETERANGAN</Data></Cell>';
    echo '</Row>';

    $status_rows = [
        ['1', 'PNS (100%)'],
        ['2', 'CPNS (80%)'],
        ['3', 'PPPK (100%)'],
        ['4', 'BLU (100%)']
    ];
    $kat_rows = [
        ['1', 'KODE_KATEGORI: Tendik (Maks. Kinerja 150%)'],
        ['2', 'KODE_KATEGORI: Dosen (Maks. Kinerja 200%)'],
        ['1 / 2', 'KODE_JADWAL: 1 = Jam Normal (Reguler), 2 = Shift'],
        ['0 / 1', 'TUGAS_BELAJAR: 0 = Tidak, 1 = Tubel S-2/S-3 (Kelas 7)'],
        ['0 / 1', 'KETUA_TIM: 0 = Tidak, 1 = Ketua Tim Kerja (Kelas 12)']
    ];

    $max_ref = max(count($jabatan_list), count($status_rows), count($kat_rows));
    for ($idx = 0; $idx < $max_ref; $idx++) {
        $j_item = $jabatan_list[$idx] ?? null;
        $s_item = $status_rows[$idx] ?? null;
        $k_item = $kat_rows[$idx] ?? null;

        echo '<Row>';
        if ($j_item) {
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="Number">' . (int)$j_item['id_jabatan'] . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelKiri"><Data ss:Type="String">' . $xmlEsc($j_item['nama_jabatan']) . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelTengah"><Data ss:Type="String">' . $xmlEsc($j_item['kelas_jabatan'] ?? '-') . '</Data></Cell>';
        }
        if ($s_item) {
            echo '<Cell ss:Index="5" ss:StyleID="SelTengah"><Data ss:Type="String">' . $xmlEsc($s_item[0]) . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelKiri"><Data ss:Type="String">' . $xmlEsc($s_item[1]) . '</Data></Cell>';
        }
        if ($k_item) {
            echo '<Cell ss:Index="8" ss:StyleID="SelTengah"><Data ss:Type="String">' . $xmlEsc($k_item[0]) . '</Data></Cell>';
            echo '<Cell ss:StyleID="SelKiri"><Data ss:Type="String">' . $xmlEsc($k_item[1]) . '</Data></Cell>';
        }
        echo '</Row>';
    }
    echo '</Table></Worksheet>' . "\n";
    echo '</Workbook>';
    exit;
}

// 2. Proses Upload Excel (.xlsx / .xls) Data Pegawai Menggunakan Kode
if (isset($_POST['import_excel_pegawai'])) {
    if (!empty($_FILES['file_pegawai']['tmp_name'])) {
        $tmp_file  = $_FILES['file_pegawai']['tmp_name'];
        $orig_name = $_FILES['file_pegawai']['name'] ?? '';
        $ext       = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

        if (!in_array($ext, ['xlsx', 'xls'])) {
            $_SESSION['flash_error'] = "Format file harus Excel (<b>.xlsx</b> atau <b>.xls</b>).";
            header("Location: data_pegawai.php");
            exit;
        }

        $rows = bacaExcelDataPegawai($tmp_file, $ext);
        if (count($rows) < 2) {
            $_SESSION['flash_error'] = "File Excel kosong atau tidak terbaca. Silakan gunakan <b>Template Excel</b> yang disediakan.";
            header("Location: data_pegawai.php");
            exit;
        }

        $hdr = array_map(fn($v) => strtoupper(trim($v)), $rows[0]);
        $c_nip   = array_search('NIP', $hdr);
        $c_nama  = array_search('NAMA_PEGAWAI', $hdr);
        if ($c_nama === false) $c_nama = array_search('NAMA', $hdr);
        $c_jab   = array_search('KODE_JABATAN', $hdr);
        $c_stat  = array_search('KODE_STATUS', $hdr);
        $c_kat   = array_search('KODE_KATEGORI', $hdr);
        $c_bobot = array_search('BOBOT_PEDOMAN', $hdr);
        $c_tubel = array_search('TUGAS_BELAJAR', $hdr);
        $c_katim = array_search('KETUA_TIM', $hdr);
        $c_jdw   = array_search('KODE_JADWAL', $hdr);
        if ($c_jdw === false) $c_jdw = array_search('TIPE_KERJA', $hdr);

        if ($c_nip === false)   $c_nip = 1;
        if ($c_nama === false)  $c_nama = 2;
        if ($c_jab === false)   $c_jab = 3;
        if ($c_stat === false)  $c_stat = 4;
        if ($c_kat === false)   $c_kat = 5;
        if ($c_bobot === false) $c_bobot = 6;
        if ($c_tubel === false) $c_tubel = 7;
        if ($c_katim === false) $c_katim = 8;
        if ($c_jdw === false)   $c_jdw = 9;

        $kolom_peg_ada = [];
        $q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai");
        if ($q_cols) {
            while ($rc = mysqli_fetch_assoc($q_cols)) {
                $kolom_peg_ada[] = $rc['Field'];
            }
        }

        $jml_insert = 0;
        $jml_update = 0;
        $default_id_jabatan = !empty($jabatan_list) ? (int)$jabatan_list[0]['id_jabatan'] : 1;

        for ($i = 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $nip_raw  = trim($r[$c_nip] ?? '');
            $nama_raw = trim($r[$c_nama] ?? '');
            if ($nip_raw === '' || $nama_raw === '') continue;

            // Terjemahkan Kode Jabatan
            $jab_in = trim($r[$c_jab] ?? '');
            if (is_numeric($jab_in) && isset($map_jabatan_valid[(int)$jab_in])) {
                $id_jab_final = (int)$jab_in;
            } elseif (isset($map_jabatan_nama[strtoupper($jab_in)])) {
                $id_jab_final = $map_jabatan_nama[strtoupper($jab_in)];
            } else {
                $id_jab_final = $default_id_jabatan;
            }

            // Terjemahkan Kode Status Kepegawaian (1=PNS, 2=CPNS, 3=PPPK, 4=BLU)
            $stat_in = strtoupper(trim($r[$c_stat] ?? '1'));
            if (isset($map_kode_status[$stat_in])) {
                $status_final = $map_kode_status[$stat_in];
            } elseif (in_array($stat_in, ['PNS', 'CPNS', 'PPPK', 'BLU'], true)) {
                $status_final = $stat_in;
            } else {
                $status_final = 'PNS';
            }

            // Terjemahkan Kode Kategori Pegawai (1=Tendik, 2=Dosen)
            $kat_in = strtoupper(trim($r[$c_kat] ?? '1'));
            if (isset($map_kode_kategori[$kat_in])) {
                $kategori_final = $map_kode_kategori[$kat_in];
            } elseif ($kat_in === 'DOSEN' || $kat_in === 'D') {
                $kategori_final = 'Dosen';
            } else {
                $kategori_final = 'Tendik';
            }

            // Terjemahkan Kode Jadwal / Tipe Kerja (1=Reguler, 2=Shift)
            $jdw_in = strtoupper(trim($r[$c_jdw] ?? '1'));
            if (isset($map_kode_jadwal[$jdw_in])) {
                $tipe_kerja_final = $map_kode_jadwal[$jdw_in];
            } elseif (in_array($jdw_in, ['SHIFT', 'S'], true)) {
                $tipe_kerja_final = 'Shift';
            } else {
                $tipe_kerja_final = 'Reguler';
            }

            $bobot_final = min(100, max(0, (float)str_replace(',', '.', $r[$c_bobot] ?? 100)));
            if ($bobot_final <= 0 && trim($r[$c_bobot] ?? '') === '') $bobot_final = 100;

            $tubel_in = strtoupper(trim($r[$c_tubel] ?? '0'));
            $tubel_final = in_array($tubel_in, ['1', 'YA', 'Y', 'TRUE'], true) ? 1 : 0;

            $katim_in = strtoupper(trim($r[$c_katim] ?? '0'));
            $katim_final = in_array($katim_in, ['1', 'YA', 'Y', 'TRUE'], true) ? 1 : 0;

            $nip_esc  = mysqli_real_escape_string($koneksi, $nip_raw);
            $nama_esc = mysqli_real_escape_string($koneksi, $nama_raw);

            $cek_p = mysqli_query($koneksi, "SELECT id_pegawai FROM pegawai WHERE nip='$nip_esc' LIMIT 1");
            if ($cek_p && $existing = mysqli_fetch_assoc($cek_p)) {
                $id_upd = (int)$existing['id_pegawai'];
                mysqli_query($koneksi, "UPDATE pegawai SET
                                        nama='$nama_esc',
                                        id_jabatan='$id_jab_final',
                                        status_kepegawaian='$status_final',
                                        kategori_pegawai='$kategori_final',
                                        tipe_kerja='$tipe_kerja_final',
                                        bobot_pedoman='$bobot_final',
                                        is_tugas_belajar='$tubel_final',
                                        is_ketua_tim='$katim_final'
                                        WHERE id_pegawai='$id_upd'");
                $jml_update++;
            } else {
                $fields = ['nip', 'nama', 'id_jabatan', 'status_kepegawaian', 'kategori_pegawai', 'tipe_kerja', 'bobot_pedoman', 'is_tugas_belajar', 'is_ketua_tim'];
                $values = ["'$nip_esc'", "'$nama_esc'", "'$id_jab_final'", "'$status_final'", "'$kategori_final'", "'$tipe_kerja_final'", "'$bobot_final'", "'$tubel_final'", "'$katim_final'"];

                if (in_array('username', $kolom_peg_ada)) {
                    $fields[] = 'username';
                    $values[] = "'$nip_esc'";
                }
                if (in_array('password', $kolom_peg_ada)) {
                    $fields[] = 'password';
                    $values[] = "'" . mysqli_real_escape_string($koneksi, password_hash($nip_raw, PASSWORD_DEFAULT)) . "'";
                }
                if (in_array('role', $kolom_peg_ada)) {
                    $fields[] = 'role';
                    $values[] = "'pegawai'";
                }

                mysqli_query($koneksi, "INSERT INTO pegawai (" . implode(',', $fields) . ") VALUES (" . implode(',', $values) . ")");
                $jml_insert++;
            }
        }

        $_SESSION['flash_sukses'] = "Import Excel selesai: <b>$jml_insert pegawai baru</b> ditambahkan dan <b>$jml_update data pegawai</b> diperbarui.";
    } else {
        $_SESSION['flash_error'] = "Silakan pilih file Excel (.xlsx / .xls) terlebih dahulu.";
    }
    header("Location: data_pegawai.php");
    exit;
}

// 3. Simpan Tambah / Edit Pegawai Manual
if (isset($_POST['simpan_pegawai'])) {
    $id_edit      = (int)($_POST['id_pegawai'] ?? 0);
    $nip_raw      = trim($_POST['nip'] ?? '');
    $nama_raw     = trim($_POST['nama'] ?? '');
    $nip_p        = mysqli_real_escape_string($koneksi, $nip_raw);
    $nama_p       = mysqli_real_escape_string($koneksi, $nama_raw);
    $id_jab       = (int)($_POST['id_jabatan'] ?? 0);
    $st_peg       = in_array($_POST['status_kepegawaian'] ?? '', ['PNS', 'CPNS', 'PPPK', 'BLU']) ? $_POST['status_kepegawaian'] : 'PNS';
    $kat_peg      = ($_POST['kategori_pegawai'] ?? '') === 'Dosen' ? 'Dosen' : 'Tendik';
    $tipe_kerja_p = (($_POST['tipe_kerja'] ?? '') === 'Shift') ? 'Shift' : 'Reguler';
    $bobot_p      = min(100, max(0, (float)($_POST['bobot_pedoman'] ?? 100)));
    $tubel_p      = isset($_POST['is_tugas_belajar']) ? 1 : 0;
    $katim_p      = isset($_POST['is_ketua_tim']) ? 1 : 0;
    $id_unit_p    = (int)($_POST['id_unit'] ?? 0);
    $unit_sql_p   = ($id_unit_p > 0) ? "'$id_unit_p'" : "NULL";

    if ($nip_raw !== '' && $nama_raw !== '') {
        if ($id_edit > 0) {
            mysqli_query($koneksi, "UPDATE pegawai SET
                                    nip='$nip_p',
                                    nama='$nama_p',
                                    id_jabatan='$id_jab',
                                    id_unit=$unit_sql_p,
                                    status_kepegawaian='$st_peg',
                                    kategori_pegawai='$kat_peg',
                                    tipe_kerja='$tipe_kerja_p',
                                    bobot_pedoman='$bobot_p',
                                    is_tugas_belajar='$tubel_p',
                                    is_ketua_tim='$katim_p'
                                    WHERE id_pegawai='$id_edit'");
            $_SESSION['flash_sukses'] = "Data pegawai <b>" . htmlspecialchars($nama_raw) . "</b> berhasil diperbarui.";
        } else {
            $pass_default = mysqli_real_escape_string($koneksi, password_hash($nip_raw, PASSWORD_DEFAULT));
            $kolom_peg_ada = [];
            $q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai");
            while ($rc = mysqli_fetch_assoc($q_cols)) $kolom_peg_ada[] = $rc['Field'];

            $fields = ['nip', 'nama', 'id_jabatan', 'id_unit', 'status_kepegawaian', 'kategori_pegawai', 'tipe_kerja', 'bobot_pedoman', 'is_tugas_belajar', 'is_ketua_tim'];
            $values = ["'$nip_p'", "'$nama_p'", "'$id_jab'", $unit_sql_p, "'$st_peg'", "'$kat_peg'", "'$tipe_kerja_p'", "'$bobot_p'", "'$tubel_p'", "'$katim_p'"];
            if (in_array('username', $kolom_peg_ada)) { $fields[] = 'username'; $values[] = "'$nip_p'"; }
            if (in_array('password', $kolom_peg_ada)) { $fields[] = 'password'; $values[] = "'$pass_default'"; }
            if (in_array('role', $kolom_peg_ada))     { $fields[] = 'role';     $values[] = "'pegawai'"; }

            mysqli_query($koneksi, "INSERT INTO pegawai (" . implode(',', $fields) . ") VALUES (" . implode(',', $values) . ")");
            $_SESSION['flash_sukses'] = "Pegawai baru <b>" . htmlspecialchars($nama_raw) . "</b> berhasil ditambahkan.";
        }
    }
    header("Location: data_pegawai.php");
    exit;
}

// 3B. Reset Password Pegawai (Ke Default NIP atau Password Baru dari Admin)
if (isset($_GET['reset_pw'])) {
    $id_reset = (int)$_GET['reset_pw'];
    $q_rp = mysqli_query($koneksi, "SELECT id_pegawai, nama, nip FROM pegawai WHERE id_pegawai='$id_reset' LIMIT 1");
    if ($q_rp && $d_rp = mysqli_fetch_assoc($q_rp)) {
        $nip_clean = preg_replace('/[^0-9A-Za-z]/', '', $d_rp['nip']);
        $pw_hash   = mysqli_real_escape_string($koneksi, password_hash($nip_clean, PASSWORD_DEFAULT));
        $nip_esc   = mysqli_real_escape_string($koneksi, $nip_clean);

        $kolom_peg_ada = [];
        $q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai");
        while ($rc = mysqli_fetch_assoc($q_cols)) $kolom_peg_ada[] = $rc['Field'];

        $upd_pw = [];
        if (in_array('password', $kolom_peg_ada)) $upd_pw[] = "password='$pw_hash'";
        if (in_array('username', $kolom_peg_ada)) $upd_pw[] = "username='$nip_esc'";

        if (!empty($upd_pw)) {
            mysqli_query($koneksi, "UPDATE pegawai SET " . implode(', ', $upd_pw) . " WHERE id_pegawai='$id_reset'");
            $_SESSION['flash_sukses'] = "Password <b>" . htmlspecialchars($d_rp['nama']) . "</b> berhasil direset kembali ke NIP (<code>{$nip_clean}</code>).";
        }
    }
    header("Location: data_pegawai.php");
    exit;
}

if (isset($_POST['simpan_reset_pw_custom'])) {
    $id_reset = (int)($_POST['reset_id_pegawai'] ?? 0);
    $pw_baru  = trim($_POST['reset_password_baru'] ?? '');
    if ($id_reset > 0 && $pw_baru !== '') {
        $q_rp = mysqli_query($koneksi, "SELECT nama, nip FROM pegawai WHERE id_pegawai='$id_reset' LIMIT 1");
        if ($q_rp && $d_rp = mysqli_fetch_assoc($q_rp)) {
            $pw_hash   = mysqli_real_escape_string($koneksi, password_hash($pw_baru, PASSWORD_DEFAULT));
            $nip_clean = preg_replace('/[^0-9A-Za-z]/', '', $d_rp['nip']);
            $nip_esc   = mysqli_real_escape_string($koneksi, $nip_clean);

            $kolom_peg_ada = [];
            $q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai");
            while ($rc = mysqli_fetch_assoc($q_cols)) $kolom_peg_ada[] = $rc['Field'];

            $upd_pw = [];
            if (in_array('password', $kolom_peg_ada)) $upd_pw[] = "password='$pw_hash'";
            if (in_array('username', $kolom_peg_ada)) $upd_pw[] = "username='$nip_esc'";

            if (!empty($upd_pw)) {
                mysqli_query($koneksi, "UPDATE pegawai SET " . implode(', ', $upd_pw) . " WHERE id_pegawai='$id_reset'");
                $_SESSION['flash_sukses'] = "Password baru untuk <b>" . htmlspecialchars($d_rp['nama']) . "</b> berhasil disimpan.";
            }
        }
    }
    header("Location: data_pegawai.php");
    exit;
}

// 4. Hapus Pegawai
if (isset($_GET['hapus'])) {
    $id_del = (int)$_GET['hapus'];
    mysqli_query($koneksi, "DELETE FROM pegawai WHERE id_pegawai='$id_del'");
    $_SESSION['flash_sukses'] = "Data pegawai berhasil dihapus.";
    header("Location: data_pegawai.php");
    exit;
}

// 3C. Reset Wajah Master Pegawai agar bisa melakukan Setting Wajah ulang
if (isset($_POST['reset_wajah_pegawai'])) {
    $id_rw = (int)($_POST['id_pegawai_reset_wajah'] ?? 0);
    if ($id_rw > 0) {
        $q_rw = mysqli_query($koneksi, "SELECT nama, foto_wajah_master FROM pegawai WHERE id_pegawai='$id_rw' LIMIT 1");
        if ($q_rw && $d_rw = mysqli_fetch_assoc($q_rw)) {
            $foto_lama = trim($d_rw['foto_wajah_master'] ?? '');
            if ($foto_lama !== '' && file_exists("../assets/uploads/wajah_master/" . $foto_lama)) {
                @unlink("../assets/uploads/wajah_master/" . $foto_lama);
            }
            mysqli_query($koneksi, "UPDATE pegawai SET foto_wajah_master=NULL, status_verif_wajah='Belum', catatan_verif_akun=NULL WHERE id_pegawai='$id_rw'");
            include_once '../config/notifikasi_pegawai.php';
            siapkanTabelNotifikasiPegawai($koneksi);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_rw,
                "reset_wajah_{$id_rw}_" . date('YmdHis'),
                "Data Wajah Direset Admin",
                "Admin telah mereset foto wajah master Anda. Silakan lakukan Setting Wajah ulang di Beranda agar dapat kembali absen.",
                'warning',
                'dashboard.php?atur_wajah=1'
            );
            $_SESSION['flash_sukses'] = "Data wajah <b>" . htmlspecialchars($d_rw['nama']) . "</b> berhasil direset. Pegawai kini dapat melakukan Setting Wajah ulang.";
        }
    }
    header("Location: data_pegawai.php");
    exit;
}

// 5. Proses Verifikasi Akun Baru & Registrasi Wajah Pegawai
if (isset($_POST['aksi_verif_pegawai'])) {
    $id_v   = (int)($_POST['id_pegawai_verif'] ?? 0);
    $aksi_v = $_POST['aksi_verif_pegawai'];
    $cat_raw = trim($_POST['catatan_verif'] ?? '');
    $cat_v  = mysqli_real_escape_string($koneksi, $cat_raw);

    if ($id_v > 0) {
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);
        if ($aksi_v === 'acc_akun') {
            mysqli_query($koneksi, "UPDATE pegawai SET status_akun='Disetujui', catatan_verif_akun=NULL WHERE id_pegawai='$id_v'");
            $_SESSION['flash_sukses'] = "Pendaftaran akun pegawai berhasil disetujui. Pegawai kini dapat login dan mendaftarkan wajah.";
        } elseif ($aksi_v === 'tolak_akun') {
            mysqli_query($koneksi, "UPDATE pegawai SET status_akun='Ditolak', catatan_verif_akun='$cat_v' WHERE id_pegawai='$id_v'");
            $_SESSION['flash_sukses'] = "Pendaftaran akun pegawai ditolak.";
        } elseif ($aksi_v === 'acc_wajah') {
            mysqli_query($koneksi, "UPDATE pegawai SET status_verif_wajah='Disetujui', catatan_verif_akun=NULL WHERE id_pegawai='$id_v'");
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_v,
                "acc_wajah_{$id_v}_" . date('YmdHis'),
                "Verifikasi Wajah Disetujui ✓",
                "Foto wajah master Anda telah disetujui oleh Admin. Anda kini sudah dapat melakukan Absensi Harian & Apel di Portal Pegawai.",
                'success',
                'dashboard.php'
            );
            $_SESSION['flash_sukses'] = "Registrasi wajah pegawai berhasil diverifikasi dan disetujui.";
        } elseif ($aksi_v === 'tolak_wajah') {
            mysqli_query($koneksi, "UPDATE pegawai SET status_verif_wajah='Ditolak', catatan_verif_akun='$cat_v' WHERE id_pegawai='$id_v'");
            $alasan_w = ($cat_raw !== '') ? " Catatan Admin: {$cat_raw}." : "";
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_v,
                "tolak_wajah_{$id_v}_" . date('YmdHis'),
                "Verifikasi Wajah Ditolak",
                "Registrasi foto wajah Anda ditolak Admin.{$alasan_w} Silakan lakukan pemindaian wajah ulang di Beranda.",
                'danger',
                'dashboard.php?atur_wajah=1'
            );
            $_SESSION['flash_sukses'] = "Registrasi wajah pegawai ditolak. Pegawai diminta melakukan pemindaian ulang.";
        }
    }
    header("Location: data_pegawai.php");
    exit;
}

// Ambil Daftar Pegawai & Hitung Ringkasan Reguler vs Shift serta Status Kepegawaian
$pegawai_rows   = [];
$antrean_verif  = [];
$jml_reguler    = 0;
$jml_shift      = 0;
$jml_status     = ['PNS' => 0, 'CPNS' => 0, 'PPPK' => 0, 'BLU' => 0];
$jml_tubel      = 0;
$rekap_wajah    = ['sudah' => 0, 'Disetujui' => 0, 'Menunggu' => 0, 'Ditolak' => 0, 'Belum' => 0];
$q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, j.kelas_jabatan, u.nama_unit
                                 FROM pegawai p
                                 LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
                                 LEFT JOIN unit_kerja u ON p.id_unit = u.id_unit
                                 ORDER BY p.nama ASC");
if ($q_peg) {
    while ($rp = mysqli_fetch_assoc($q_peg)) {
        $sw_rp = statusWajahPegawai($rp);
        $rp['_status_wajah'] = $sw_rp;
        $rekap_wajah[$sw_rp]++;
        if ($sw_rp !== 'Belum') {
            $rekap_wajah['sudah']++;
        }
        $pegawai_rows[] = $rp;
        if (($rp['status_akun'] ?? 'Disetujui') === 'Menunggu' || ($rp['status_verif_wajah'] ?? 'Belum') === 'Menunggu') {
            $antrean_verif[] = $rp;
        }
        if (strcasecmp(trim($rp['tipe_kerja'] ?? 'Reguler'), 'Shift') === 0) {
            $jml_shift++;
        } else {
            $jml_reguler++;
        }
        $st_key = strtoupper(trim($rp['status_kepegawaian'] ?? 'PNS'));
        if ($st_key === '' || $st_key === 'PNS') {
            $jml_status['PNS']++;
        } elseif (in_array($st_key, ['BLU', 'NON-ASN', 'KONTRAK'], true)) {
            $jml_status['BLU']++;
        } else {
            if (!isset($jml_status[$st_key])) {
                $jml_status[$st_key] = 0;
            }
            $jml_status[$st_key]++;
        }
        if ((int)($rp['is_tugas_belajar'] ?? 0) === 1) {
            $jml_tubel++;
        }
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
    <title>Data Pegawai & Parameter SKPK - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .tabel-pegawai th, .tabel-pegawai td { vertical-align: middle; font-size: 13px; padding: 0.55rem 0.65rem; }
        .badge-kelas { background-color: #dbeafe; color: #1d4ed8; font-weight: 700; padding: 5px 11px; border-radius: 8px; white-space: nowrap; }
        .table-pegawai-scroll {
            max-height: 70vh;
            overflow: auto;
            position: relative;
            scrollbar-width: thin;
        }
        .tabel-pegawai thead th {
            position: sticky;
            top: 0;
            z-index: 3;
            background-color: #f8fafc !important;
            box-shadow: inset 0 -1px 0 #e2e8f0;
            white-space: nowrap;
        }
        @media (min-width: 768px) {
            .tabel-pegawai th:nth-child(2),
            .tabel-pegawai td:nth-child(2) {
                position: sticky;
                left: 0;
                z-index: 2;
                background-color: #ffffff;
                min-width: 210px;
                max-width: 245px;
                box-shadow: 2px 0 6px -2px rgba(15, 23, 42, 0.12);
            }
            .tabel-pegawai thead th:nth-child(2) {
                z-index: 4;
                background-color: #f8fafc !important;
            }
            .tabel-pegawai th:last-child,
            .tabel-pegawai td:last-child {
                position: sticky;
                right: 0;
                z-index: 2;
                background-color: #ffffff;
                box-shadow: -2px 0 6px -2px rgba(15, 23, 42, 0.12);
            }
            .tabel-pegawai thead th:last-child {
                z-index: 4;
                background-color: #f8fafc !important;
            }
            .tabel-pegawai tbody tr:hover td:nth-child(2),
            .tabel-pegawai tbody tr:hover td:last-child {
                background-color: #f8fafc;
            }
            .tabel-pegawai td:last-child:has(.dropdown-menu.show),
            .tabel-pegawai td:last-child.dropdown-open {
                z-index: 30 !important;
            }
        }
        .aksi-pegawai-wrap {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            justify-content: flex-end;
            min-width: 128px;
        }
        .aksi-pegawai-wrap .btn {
            padding: 0.22rem 0.52rem;
            font-size: 12px;
            line-height: 1.25;
        }
    </style>
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h3 class="fw-bold mb-1">Data Pegawai &amp; Parameter SKPK</h3>
                    <small class="text-muted">Pengaturan Kelas Jabatan, Status Kepegawaian, Pola Jam Kerja (Jam Normal / Shift), % Bobot Pedoman, Tugas Belajar, dan Ketua Tim</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-success fw-bold px-3" data-bs-toggle="modal" data-bs-target="#modalUploadExcelPegawai">
                        <i class="bi bi-file-earmark-excel me-1"></i> Upload Excel
                    </button>
                    <button type="button" class="btn btn-primary fw-bold px-3" onclick="bukaModalTambahPegawai()">
                        + Tambah Pegawai
                    </button>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <?php if (!empty($antrean_verif)) { ?>
            <!-- Antrean Verifikasi Akun Baru & Registrasi Wajah Pegawai -->
            <div class="card border-0 shadow-sm mb-4 border-start border-warning border-4">
                <div class="card-header bg-warning-subtle py-2 d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-dark">
                        <i class="bi bi-shield-check me-1 text-warning-emphasis"></i>
                        Antrean Verifikasi Akun &amp; Registrasi Wajah Pegawai (<?= count($antrean_verif); ?> Menunggu)
                    </span>
                    <small class="text-muted">Periksa kesesuaian identitas sebelum menyetujui</small>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                            <thead>
                                <tr>
                                    <th width="80" class="text-center">Foto Wajah</th>
                                    <th>Nama &amp; NIP</th>
                                    <th>Jabatan &amp; Status</th>
                                    <th class="text-center">Jenis Verifikasi</th>
                                    <th width="290" class="text-end pe-3">Aksi Verifikasi</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($antrean_verif as $av) {
                                $is_wait_akun  = (($av['status_akun'] ?? 'Disetujui') === 'Menunggu');
                                $is_wait_wajah = (($av['status_verif_wajah'] ?? 'Belum') === 'Menunggu');
                                $foto_m        = $av['foto_wajah_master'] ?? '';
                                $ada_foto_m    = (!empty($foto_m) && file_exists("../assets/uploads/wajah_master/" . $foto_m));
                            ?>
                                <tr>
                                    <td class="text-center">
                                        <?php if ($ada_foto_m) { ?>
                                            <a href="../assets/uploads/wajah_master/<?= htmlspecialchars($foto_m); ?>" target="_blank" title="Klik untuk perbesar foto">
                                                <img src="../assets/uploads/wajah_master/<?= htmlspecialchars($foto_m); ?>" alt="Wajah" class="rounded-3 border" style="width: 52px; height: 52px; object-fit: cover;">
                                            </a>
                                        <?php } else { ?>
                                            <span class="badge bg-secondary-subtle text-secondary">Belum ada</span>
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($av['nama']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($av['nip']); ?></small>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($av['nama_jabatan'] ?? '-'); ?></div>
                                        <span class="badge bg-dark-subtle text-dark"><?= htmlspecialchars($av['status_kepegawaian'] ?? 'PNS'); ?></span>
                                        <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($av['tipe_kerja'] ?? 'Reguler'); ?></span>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($is_wait_akun) { ?>
                                            <span class="badge bg-primary">Registrasi Akun Baru</span>
                                        <?php } ?>
                                        <?php if ($is_wait_wajah) { ?>
                                            <span class="badge bg-warning text-dark">Verifikasi Wajah Master</span>
                                        <?php } ?>
                                    </td>
                                    <td class="text-end pe-3">
                                        <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                            <?php if ($is_wait_akun) { ?>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="id_pegawai_verif" value="<?= (int)$av['id_pegawai']; ?>">
                                                    <button type="submit" name="aksi_verif_pegawai" value="acc_akun" class="btn btn-success btn-sm fw-bold">ACC Akun</button>
                                                </form>
                                                <form method="POST" class="d-inline" onsubmit="var c = prompt('Alasan penolakan akun (opsional):'); if (c === null) return false; this.catatan_verif.value = c; return true;">
                                                    <input type="hidden" name="id_pegawai_verif" value="<?= (int)$av['id_pegawai']; ?>">
                                                    <input type="hidden" name="catatan_verif" value="">
                                                    <button type="submit" name="aksi_verif_pegawai" value="tolak_akun" class="btn btn-outline-danger btn-sm">Tolak Akun</button>
                                                </form>
                                            <?php } ?>
                                            <?php if ($is_wait_wajah) { ?>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="id_pegawai_verif" value="<?= (int)$av['id_pegawai']; ?>">
                                                    <button type="submit" name="aksi_verif_pegawai" value="acc_wajah" class="btn btn-success btn-sm fw-bold">ACC Wajah</button>
                                                </form>
                                                <form method="POST" class="d-inline" onsubmit="var c = prompt('Alasan penolakan foto wajah (opsional):'); if (c === null) return false; this.catatan_verif.value = c; return true;">
                                                    <input type="hidden" name="id_pegawai_verif" value="<?= (int)$av['id_pegawai']; ?>">
                                                    <input type="hidden" name="catatan_verif" value="">
                                                    <button type="submit" name="aksi_verif_pegawai" value="tolak_wajah" class="btn btn-outline-danger btn-sm">Tolak Wajah</button>
                                                </form>
                                            <?php } ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php } ?>

            <!-- Rekap Status Pengajuan & Verifikasi Wajah Pegawai -->
            <?php
            $total_peg_w = count($pegawai_rows);
            $pct_sudah_w = ($total_peg_w > 0) ? round(($rekap_wajah['sudah'] / $total_peg_w) * 100, 1) : 0;
            $pct_acc_w   = ($total_peg_w > 0) ? round(($rekap_wajah['Disetujui'] / $total_peg_w) * 100, 1) : 0;
            ?>
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">
                                <i class="bi bi-person-bounding-box text-primary me-1"></i>
                                Rekap Pengajuan &amp; Verifikasi Wajah Pegawai
                            </h6>
                            <small class="text-muted">Klik kotak di bawah untuk langsung menyaring daftar pegawai sesuai status wajahnya</small>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" id="btnResetSemuaPegawai" onclick="resetSemuaFilterPegawai()" class="btn btn-outline-primary btn-sm fw-semibold">
                                <i class="bi bi-people-fill me-1"></i>Tampilkan Semua Pegawai (<?= $total_peg_w; ?>)
                            </button>
                            <a href="data_pegawai.php?export_rekap_wajah=1&filter_wajah=Belum" class="btn btn-outline-danger btn-sm fw-semibold">
                                <i class="bi bi-file-earmark-excel me-1"></i>Excel Belum Mengajukan (<?= $rekap_wajah['Belum']; ?>)
                            </a>
                            <a href="data_pegawai.php?export_rekap_wajah=1&filter_wajah=ALL" class="btn btn-outline-success btn-sm fw-semibold">
                                <i class="bi bi-download me-1"></i>Excel Semua Rekap Wajah
                            </a>
                        </div>
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-6 col-lg-3">
                            <button type="button" data-wajah-card="SUDAH" onclick="pilihFilterWajah('SUDAH')" class="w-100 text-start border rounded-3 p-2 px-3 bg-primary-subtle border-primary-subtle" style="cursor:pointer;">
                                <div class="small text-primary-emphasis fw-semibold">Sudah Mengajukan</div>
                                <div class="d-flex align-items-baseline justify-content-between">
                                    <span class="fs-4 fw-bold text-primary"><?= $rekap_wajah['sudah']; ?></span>
                                    <span class="badge bg-primary"><?= $pct_sudah_w; ?>%</span>
                                </div>
                                <div class="text-muted" style="font-size: 11px;">Dari <?= $total_peg_w; ?> total pegawai</div>
                            </button>
                        </div>
                        <div class="col-6 col-lg-3">
                            <button type="button" data-wajah-card="Disetujui" onclick="pilihFilterWajah('Disetujui')" class="w-100 text-start border rounded-3 p-2 px-3 bg-success-subtle border-success-subtle" style="cursor:pointer;">
                                <div class="small text-success-emphasis fw-semibold">Sudah Disetujui (ACC)</div>
                                <div class="d-flex align-items-baseline justify-content-between">
                                    <span class="fs-4 fw-bold text-success"><?= $rekap_wajah['Disetujui']; ?></span>
                                    <span class="badge bg-success"><?= $pct_acc_w; ?>%</span>
                                </div>
                                <div class="text-muted" style="font-size: 11px;">Aktif &amp; siap absen wajah</div>
                            </button>
                        </div>
                        <div class="col-6 col-lg-3">
                            <button type="button" data-wajah-card="MENUNGGU_DITOLAK" onclick="pilihFilterWajah('MENUNGGU_DITOLAK')" class="w-100 text-start border rounded-3 p-2 px-3 bg-warning-subtle border-warning-subtle" style="cursor:pointer;">
                                <div class="small text-warning-emphasis fw-semibold">Menunggu ACC / Ditolak</div>
                                <div class="d-flex align-items-baseline justify-content-between">
                                    <span class="fs-4 fw-bold text-warning-emphasis"><?= $rekap_wajah['Menunggu']; ?></span>
                                    <?php if ($rekap_wajah['Ditolak'] > 0): ?>
                                        <span class="badge bg-danger">Ditolak: <?= $rekap_wajah['Ditolak']; ?></span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Antrean</span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-muted" style="font-size: 11px;">Perlu verifikasi Admin</div>
                            </button>
                        </div>
                        <div class="col-6 col-lg-3">
                            <button type="button" data-wajah-card="Belum" onclick="pilihFilterWajah('Belum')" class="w-100 text-start border rounded-3 p-2 px-3 bg-danger-subtle border-danger-subtle" style="cursor:pointer;">
                                <div class="small text-danger-emphasis fw-semibold">Belum Mengajukan</div>
                                <div class="d-flex align-items-baseline justify-content-between">
                                    <span class="fs-4 fw-bold text-danger"><?= $rekap_wajah['Belum']; ?></span>
                                    <span class="badge bg-danger"><?= ($total_peg_w > 0) ? round(($rekap_wajah['Belum'] / $total_peg_w) * 100, 1) : 0; ?>%</span>
                                </div>
                                <div class="text-muted" style="font-size: 11px;">Belum daftar foto wajah</div>
                            </button>
                        </div>
                    </div>

                    <div class="progress" style="height: 8px;" title="Progres Pengajuan Wajah: <?= $pct_sudah_w; ?>% (Disetujui: <?= $pct_acc_w; ?>%)">
                        <div class="progress-bar bg-success" role="progressbar" style="width: <?= $pct_acc_w; ?>%"></div>
                        <div class="progress-bar bg-warning" role="progressbar" style="width: <?= ($total_peg_w > 0) ? round(($rekap_wajah['Menunggu'] / $total_peg_w) * 100, 1) : 0; ?>%"></div>
                        <div class="progress-bar bg-danger opacity-50" role="progressbar" style="width: <?= ($total_peg_w > 0) ? round(($rekap_wajah['Ditolak'] / $total_peg_w) * 100, 1) : 0; ?>%"></div>
                    </div>
                </div>
            </div>

            <!-- Tabel Data Pegawai -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex flex-column gap-2">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-bold">Daftar Pegawai (<?= count($pegawai_rows); ?> Orang)</span>
                            <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Jam Normal: <?= $jml_reguler; ?></span>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Shift: <?= $jml_shift; ?></span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <select id="filterStatusPegInput" class="form-select form-select-sm" style="width: 165px;" onchange="filterTabelPegawai()">
                                <option value="ALL">Semua Status</option>
                                <option value="PNS">PNS (<?= $jml_status['PNS']; ?>)</option>
                                <option value="CPNS">CPNS (<?= $jml_status['CPNS']; ?>)</option>
                                <option value="PPPK">PPPK (<?= $jml_status['PPPK']; ?>)</option>
                                <option value="BLU">BLU / Non-ASN (<?= $jml_status['BLU']; ?>)</option>
                                <option value="TUBEL">Tugas Belajar (<?= $jml_tubel; ?>)</option>
                            </select>
                            <select id="filterWajahPegInput" class="form-select form-select-sm" style="width: 215px;" onchange="filterTabelPegawai()">
                                <option value="ALL">Semua Status Wajah</option>
                                <option value="SUDAH">Sudah Mengajukan (<?= $rekap_wajah['sudah']; ?>)</option>
                                <option value="Disetujui">✓ Sudah Disetujui (<?= $rekap_wajah['Disetujui']; ?>)</option>
                                <option value="MENUNGGU_DITOLAK">⏳ Menunggu / Ditolak (<?= $rekap_wajah['Menunggu'] + $rekap_wajah['Ditolak']; ?>)</option>
                                <option value="Menunggu">⏳ Menunggu Verifikasi (<?= $rekap_wajah['Menunggu']; ?>)</option>
                                <option value="Ditolak">✕ Ditolak / Scan Ulang (<?= $rekap_wajah['Ditolak']; ?>)</option>
                                <option value="Belum">Belum Mengajukan (<?= $rekap_wajah['Belum']; ?>)</option>
                            </select>
                            <select id="filterTipeKerjaInput" class="form-select form-select-sm" style="width: 170px;" onchange="filterTabelPegawai()">
                                <option value="ALL">Semua Pola Kerja</option>
                                <option value="Reguler">Jam Normal (Reguler)</option>
                                <option value="Shift">Pegawai Shift</option>
                            </select>
                            <input type="text" id="cariPegawaiInput" class="form-control form-control-sm" style="width: 210px;" placeholder="Cari Nama / NIP / Jabatan..." oninput="filterTabelPegawai()">
                            <button type="button" id="btnResetFilterTabel" class="btn btn-outline-secondary btn-sm fw-semibold d-none" onclick="resetSemuaFilterPegawai()" title="Tampilkan semua pegawai">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Tampilkan Semua
                            </button>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-1 pt-1 border-top" style="font-size: 12px;">
                        <span class="text-muted fw-semibold me-1">Rincian Status:</span>
                        <button type="button" class="badge rounded-pill bg-dark-subtle text-dark border border-dark-subtle" style="cursor:pointer;" onclick="resetSemuaFilterPegawai()">Semua: <?= count($pegawai_rows); ?></button>
                        <button type="button" class="badge rounded-pill bg-dark text-white border-0" style="cursor:pointer;" onclick="pilihFilterStatusBadge('PNS')">PNS: <?= $jml_status['PNS']; ?></button>
                        <button type="button" class="badge rounded-pill bg-info-subtle text-info-emphasis border border-info-subtle" style="cursor:pointer;" onclick="pilihFilterStatusBadge('CPNS')">CPNS: <?= $jml_status['CPNS']; ?></button>
                        <button type="button" class="badge rounded-pill bg-success-subtle text-success border border-success-subtle" style="cursor:pointer;" onclick="pilihFilterStatusBadge('PPPK')">PPPK: <?= $jml_status['PPPK']; ?></button>
                        <button type="button" class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="cursor:pointer;" onclick="pilihFilterStatusBadge('BLU')">BLU / Non-ASN: <?= $jml_status['BLU']; ?></button>
                        <?php foreach ($jml_status as $st_extra => $cnt_extra) {
                            if (!in_array($st_extra, ['PNS', 'CPNS', 'PPPK', 'BLU'], true) && $cnt_extra > 0) { ?>
                                <span class="badge rounded-pill bg-secondary-subtle text-secondary border border-secondary-subtle"><?= htmlspecialchars($st_extra); ?>: <?= $cnt_extra; ?></span>
                        <?php } } ?>
                        <button type="button" class="badge rounded-pill bg-danger-subtle text-danger border border-danger-subtle" style="cursor:pointer;" onclick="pilihFilterStatusBadge('TUBEL')">Tugas Belajar: <?= $jml_tubel; ?></button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive table-pegawai-scroll">
                        <table class="table table-hover align-middle mb-0 tabel-pegawai">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" width="48">No</th>
                                    <th>Nama &amp; NIP</th>
                                    <th>Jabatan</th>
                                    <th class="text-center">Kelas Efektif</th>
                                    <th class="text-center">Status &amp; Kategori</th>
                                    <th class="text-center">Pola Kerja</th>
                                    <th class="text-center">Verifikasi Wajah</th>
                                    <th class="text-center">% Bobot</th>
                                    <th>Ket. Khusus SKPK</th>
                                    <th class="text-end pe-3" width="145">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($pegawai_rows)) { ?>
                                    <?php $no = 1; foreach ($pegawai_rows as $p) {
                                        $is_tubel = ((int)($p['is_tugas_belajar'] ?? 0) === 1);
                                        $is_katim = ((int)($p['is_ketua_tim'] ?? 0) === 1);
                                        $kelas_tampil = $is_tubel ? '7' : ($is_katim ? '12' : ($p['kelas_jabatan'] ?? '–'));
                                        $st_peg = $p['status_kepegawaian'] ?? 'PNS';
                                        $kat_peg = $p['kategori_pegawai'] ?? 'Tendik';
                                        $tipe_krj = (strcasecmp(trim($p['tipe_kerja'] ?? 'Reguler'), 'Shift') === 0) ? 'Shift' : 'Reguler';
                                        $plafon_txt = ($kat_peg === 'Dosen') ? 'Dosen (Max 200%)' : 'Tendik (Max 150%)';
                                        $ket_khusus = [];
                                        if ($is_tubel) $ket_khusus[] = 'Tugas Belajar S-2/S-3 (Kelas 7)';
                                        if ($is_katim) $ket_khusus[] = 'Ketua Tim (Kelas 12)';
                                        $sw_row = $p['_status_wajah'] ?? 'Belum';
                                    ?>
                                        <tr class="baris-pegawai" data-tipe="<?= htmlspecialchars($tipe_krj); ?>" data-status="<?= htmlspecialchars(strtoupper(trim($st_peg))); ?>" data-tubel="<?= $is_tubel ? '1' : '0'; ?>" data-wajah="<?= htmlspecialchars($sw_row); ?>">
                                            <td class="text-center"><?= $no++; ?></td>
                                            <td>
                                                <div class="fw-bold"><?= htmlspecialchars($p['nama']); ?></div>
                                                <small class="text-muted"><?= htmlspecialchars($p['nip']); ?></small>
                                            </td>
                                            <td>
                                                <div><?= htmlspecialchars($p['nama_jabatan'] ?? '-'); ?></div>
                                                <?php if (!empty($p['nama_unit'])): ?>
                                                    <small class="text-primary d-block" style="font-size:11px;"><i class="bi bi-diagram-3 me-1"></i><?= htmlspecialchars($p['nama_unit']); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge-kelas d-inline-block">Kelas <?= htmlspecialchars($kelas_tampil); ?></span>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-dark"><?= htmlspecialchars($st_peg); ?></span>
                                                <span class="badge <?= ($kat_peg === 'Dosen') ? 'bg-warning text-dark' : 'bg-info text-dark'; ?>">
                                                    <?= htmlspecialchars($plafon_txt); ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($tipe_krj === 'Shift') { ?>
                                                    <a href="master_jadwal.php" class="badge bg-primary text-decoration-none" title="Atur plotting jadwal di Master Jadwal">
                                                        <i class="bi bi-arrow-repeat me-1"></i>Shift
                                                    </a>
                                                <?php } else { ?>
                                                    <span class="badge bg-secondary">Jam Normal</span>
                                                <?php } ?>
                                            </td>
                                            <td class="text-center text-nowrap">
                                                <?php if ($sw_row === 'Disetujui'): ?>
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-circle-fill me-1"></i>Disetujui</span>
                                                <?php elseif ($sw_row === 'Menunggu'): ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-hourglass-split me-1"></i>Menunggu ACC</span>
                                                <?php elseif ($sw_row === 'Ditolak'): ?>
                                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-x-circle-fill me-1"></i>Ditolak</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle"><i class="bi bi-dash-circle me-1"></i>Belum Mengajukan</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center fw-bold"><?= number_format((float)($p['bobot_pedoman'] ?? 100), 0); ?>%</td>
                                            <td><?= !empty($ket_khusus) ? htmlspecialchars(implode(', ', $ket_khusus)) : '-'; ?></td>
                                            <td class="text-end pe-3 text-nowrap">
                                                <div class="aksi-pegawai-wrap">
                                                    <button type="button" class="btn btn-outline-primary"
                                                        onclick='bukaModalEditPegawai(<?= json_encode([
                                                            "id_pegawai" => (int)$p["id_pegawai"],
                                                            "nip" => $p["nip"],
                                                            "nama" => $p["nama"],
                                                            "id_jabatan" => (int)($p["id_jabatan"] ?? 0),
                                                            "id_unit" => (int)($p["id_unit"] ?? 0),
                                                            "status_kepegawaian" => $st_peg,
                                                            "kategori_pegawai" => $kat_peg,
                                                            "tipe_kerja" => $tipe_krj,
                                                            "bobot_pedoman" => (float)($p["bobot_pedoman"] ?? 100),
                                                            "is_tugas_belajar" => $is_tubel ? 1 : 0,
                                                            "is_ketua_tim" => $is_katim ? 1 : 0
                                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'>Edit</button>
                                                    <div class="dropdown d-inline-block">
                                                        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">Lainnya</button>
                                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="font-size: 12.5px;">
                                                            <li>
                                                                <a href="data_pegawai.php?reset_pw=<?= (int)$p['id_pegawai']; ?>"
                                                                   class="dropdown-item"
                                                                   onclick="return confirm('Reset password <?= htmlspecialchars(addslashes($p['nama'])); ?> kembali ke NIP (<?= htmlspecialchars($p['nip']); ?>)?');">
                                                                    <i class="bi bi-arrow-counterclockwise text-warning me-2"></i>Reset PW ke NIP
                                                                </a>
                                                            </li>
                                                            <li>
                                                                <button type="button" class="dropdown-item"
                                                                        onclick='bukaModalResetPw(<?= (int)$p["id_pegawai"]; ?>, <?= json_encode($p["nama"], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, <?= json_encode($p["nip"], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'>
                                                                    <i class="bi bi-key text-secondary me-2"></i>Set PW Manual
                                                                </button>
                                                            </li>
                                                            <?php if (!empty($p['foto_wajah_master']) || ($p['status_verif_wajah'] ?? 'Belum') !== 'Belum'): ?>
                                                            <li>
                                                                <button type="button" class="dropdown-item"
                                                                        onclick='konfirmasiResetWajah(<?= (int)$p["id_pegawai"]; ?>, <?= json_encode($p["nama"], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'>
                                                                    <i class="bi bi-person-bounding-box text-info me-2"></i>Reset Wajah
                                                                </button>
                                                            </li>
                                                            <?php endif; ?>
                                                            <li><hr class="dropdown-divider my-1"></li>
                                                            <li>
                                                                <a href="data_pegawai.php?hapus=<?= (int)$p['id_pegawai']; ?>"
                                                                   class="dropdown-item text-danger"
                                                                   onclick="return confirm('Hapus pegawai <?= htmlspecialchars(addslashes($p['nama'])); ?>?');">
                                                                    <i class="bi bi-trash me-2"></i>Hapus Pegawai
                                                                </a>
                                                            </li>
                                                        </ul>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php } ?>
                                <?php } else { ?>
                                    <tr><td colspan="10" class="text-center py-4 text-muted">Belum ada data pegawai.</td></tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Upload Excel Pegawai Menggunakan Kode -->
<div class="modal fade" id="modalUploadExcelPegawai" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-excel me-2"></i>Import Data Pegawai via Excel (Sistem Kode)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center bg-light p-3 rounded border mb-3 gap-2">
                        <div>
                            <div class="fw-bold">Langkah 1: Unduh Template Excel (.xls)</div>
                            <small class="text-muted"><strong>Sheet 1 (DATA_PEGAWAI)</strong> untuk input data pegawai &bull; <strong>Sheet 2 (REFERENSI_KODE)</strong> berisi daftar kode.</small>
                        </div>
                        <a href="data_pegawai.php?download_template_pegawai=1" class="btn btn-outline-success btn-sm fw-bold">
                            <i class="bi bi-download me-1"></i> Unduh Template Excel
                        </a>
                    </div>

                    <!-- Panduan Referensi Kode Langsung di Modal -->
                    <div class="row g-2 mb-3">
                        <div class="col-md-5">
                            <div class="border rounded p-2 h-100 bg-white">
                                <div class="fw-bold small border-bottom pb-1 mb-1 text-primary">Referensi KODE_JABATAN (Sheet 2)</div>
                                <div style="max-height: 155px; overflow-y: auto; font-size: 12px;">
                                    <table class="table table-sm table-borderless mb-0">
                                        <tbody>
                                            <?php foreach ($jabatan_list as $jb) { ?>
                                                <tr>
                                                    <td width="45"><span class="badge bg-primary"><?= (int)$jb['id_jabatan']; ?></span></td>
                                                    <td><?= htmlspecialchars($jb['nama_jabatan']); ?> <small class="text-muted">(Kls <?= htmlspecialchars($jb['kelas_jabatan'] ?? '-'); ?>)</small></td>
                                                </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="border rounded p-2 h-100 bg-white">
                                <div class="fw-bold small border-bottom pb-1 mb-1 text-dark">KODE_STATUS</div>
                                <table class="table table-sm table-borderless mb-0" style="font-size: 12px;">
                                    <tr><td><span class="badge bg-dark">1</span></td><td>PNS (100%)</td></tr>
                                    <tr><td><span class="badge bg-dark">2</span></td><td>CPNS (80%)</td></tr>
                                    <tr><td><span class="badge bg-dark">3</span></td><td>PPPK (100%)</td></tr>
                                    <tr><td><span class="badge bg-dark">4</span></td><td>BLU (100%)</td></tr>
                                </table>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="border rounded p-2 h-100 bg-white">
                                <div class="fw-bold small border-bottom pb-1 mb-1 text-info">KODE_KATEGORI, JADWAL &amp; OPSI</div>
                                <table class="table table-sm table-borderless mb-0" style="font-size: 12px;">
                                    <tr><td><span class="badge bg-info text-dark">1</span></td><td>Tendik (Max 150%)</td></tr>
                                    <tr><td><span class="badge bg-warning text-dark">2</span></td><td>Dosen (Max 200%)</td></tr>
                                    <tr><td colspan="2" class="pt-1 text-muted"><strong>KODE_JADWAL:</strong> <code>1</code> = Jam Normal, <code>2</code> = Shift</td></tr>
                                    <tr><td colspan="2" class="pt-1 text-muted"><strong>TUBEL / KETUA_TIM:</strong> <code>1</code> = Ya, <code>0</code> = Tidak</td></tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label fw-bold">Langkah 2: Pilih File Excel (.xlsx / .xls)</label>
                        <input type="file" name="file_pegawai" accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel" class="form-control" required>
                        <small class="text-muted">Sistem otomatis membaca <strong>Sheet 1 (DATA_PEGAWAI)</strong>. Jika NIP sudah ada, data akan diperbarui.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="import_excel_pegawai" class="btn btn-success btn-sm fw-bold px-4">Upload &amp; Proses Data</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Tambah / Edit Pegawai Manual -->
<div class="modal fade" id="modalFormPegawai" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="judulModalPegawai">Tambah Pegawai</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="id_pegawai" id="inp_id_pegawai" value="0">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">NIP / Nomor Induk</label>
                        <input type="text" name="nip" id="inp_nip" class="form-control form-control-sm" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Nama Lengkap</label>
                        <input type="text" name="nama" id="inp_nama" class="form-control form-control-sm" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Jabatan</label>
                        <select name="id_jabatan" id="inp_id_jabatan" class="form-select form-select-sm" required>
                            <?php foreach ($jabatan_list as $jb) { ?>
                                <option value="<?= (int)$jb['id_jabatan']; ?>">
                                    [Kode <?= (int)$jb['id_jabatan']; ?>] <?= htmlspecialchars($jb['nama_jabatan']); ?> (Kelas <?= htmlspecialchars($jb['kelas_jabatan'] ?? '-'); ?>)
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Unit / Tim Kerja</label>
                        <select name="id_unit" id="inp_id_unit" class="form-select form-select-sm">
                            <option value="0">-- Belum Diatur --</option>
                            <?php foreach (getDaftarUnitTree($koneksi) as $ut_opt) { ?>
                                <option value="<?= (int)$ut_opt['id_unit']; ?>">
                                    <?= str_repeat('— ', (int)$ut_opt['depth']); ?><?= htmlspecialchars($ut_opt['nama_unit']); ?>
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Status Kepegawaian</label>
                            <select name="status_kepegawaian" id="inp_status" class="form-select form-select-sm">
                                <option value="PNS">PNS (100%)</option>
                                <option value="CPNS">CPNS (80%)</option>
                                <option value="PPPK">PPPK (100%)</option>
                                <option value="BLU">BLU (100%)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Kategori Pegawai</label>
                            <select name="kategori_pegawai" id="inp_kategori" class="form-select form-select-sm">
                                <option value="Tendik">Tendik (Max 150%)</option>
                                <option value="Dosen">Dosen (Max 200%)</option>
                            </select>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold">Pola Jam Kerja</label>
                            <select name="tipe_kerja" id="inp_tipe_kerja" class="form-select form-select-sm">
                                <option value="Reguler">Jam Normal (Reguler Sen–Jum)</option>
                                <option value="Shift">Shift (Jadwal Regu / Master Jadwal)</option>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">% Bobot Pedoman</label>
                            <input type="number" name="bobot_pedoman" id="inp_bobot" class="form-control form-control-sm" min="0" max="100" value="100" required>
                        </div>
                    </div>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" name="is_tugas_belajar" id="inp_tubel" value="1">
                        <label class="form-check-label small" for="inp_tubel">Tugas Belajar S-2/S-3 (Otomatis Kelas Jabatan 7 &amp; Kinerja 100%)</label>
                    </div>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" name="is_ketua_tim" id="inp_katim" value="1">
                        <label class="form-check-label small" for="inp_katim">Ketua Tim Kerja (Otomatis Kelas Jabatan 12)</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="simpan_pegawai" class="btn btn-primary btn-sm fw-bold px-4">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Set Password Manual -->
<div class="modal fade" id="modalResetPwCustom" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST">
                <div class="modal-header bg-warning">
                    <h6 class="modal-title fw-bold text-dark">Atur Ulang Password Pegawai</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="reset_id_pegawai" id="reset_id_pegawai">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Nama Pegawai</label>
                        <input type="text" id="reset_nama_pegawai" class="form-control form-control-sm bg-light" readonly>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Username (NIP)</label>
                        <input type="text" id="reset_nip_pegawai" class="form-control form-control-sm bg-light" readonly>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Password Baru</label>
                        <input type="text" name="reset_password_baru" id="reset_password_baru" class="form-control form-control-sm" placeholder="Masukkan password baru..." required>
                        <small class="text-muted">Otomatis terisi NIP sebagai default, silakan ubah jika ingin sandi khusus.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="simpan_reset_pw_custom" class="btn btn-warning btn-sm fw-bold">Simpan Password</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function pilihFilterStatusBadge(statusVal) {
    const sel = document.getElementById('filterStatusPegInput');
    if (sel) {
        sel.value = statusVal;
        filterTabelPegawai();
    }
}

function resetSemuaFilterPegawai() {
    const selStatus = document.getElementById('filterStatusPegInput');
    const selWajah  = document.getElementById('filterWajahPegInput');
    const selTipe   = document.getElementById('filterTipeKerjaInput');
    const inpCari   = document.getElementById('cariPegawaiInput');
    if (selStatus) selStatus.value = 'ALL';
    if (selWajah)  selWajah.value  = 'ALL';
    if (selTipe)   selTipe.value   = 'ALL';
    if (inpCari)   inpCari.value   = '';
    filterTabelPegawai();
}

function pilihFilterWajah(wajahVal) {
    const sel = document.getElementById('filterWajahPegInput');
    if (sel) {
        sel.value = (sel.value === wajahVal) ? 'ALL' : wajahVal;
        filterTabelPegawai();
        sel.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}

function filterTabelPegawai() {
    const q = (document.getElementById('cariPegawaiInput')?.value || '').toLowerCase();
    const tipeFilter = document.getElementById('filterTipeKerjaInput')?.value || 'ALL';
    const statusFilter = document.getElementById('filterStatusPegInput')?.value || 'ALL';
    const wajahFilter = document.getElementById('filterWajahPegInput')?.value || 'ALL';

    const adaFilterAktif = (q !== '' || tipeFilter !== 'ALL' || statusFilter !== 'ALL' || wajahFilter !== 'ALL');
    const btnResetTabel = document.getElementById('btnResetFilterTabel');
    if (btnResetTabel) btnResetTabel.classList.toggle('d-none', !adaFilterAktif);
    const btnResetAtas = document.getElementById('btnResetSemuaPegawai');
    if (btnResetAtas) {
        btnResetAtas.classList.toggle('btn-primary', adaFilterAktif);
        btnResetAtas.classList.toggle('btn-outline-primary', !adaFilterAktif);
    }
    document.querySelectorAll('[data-wajah-card]').forEach(btn => {
        const aktif = (btn.getAttribute('data-wajah-card') === wajahFilter);
        btn.style.boxShadow = aktif ? '0 0 0 2.5px #0f4c81' : '';
    });

    document.querySelectorAll('.baris-pegawai').forEach(tr => {
        const cocokTeks = tr.textContent.toLowerCase().includes(q);
        const tipeBaris = tr.getAttribute('data-tipe') || 'Reguler';
        const statusBaris = (tr.getAttribute('data-status') || 'PNS').toUpperCase();
        const isTubel = tr.getAttribute('data-tubel') === '1';
        const wajahBaris = tr.getAttribute('data-wajah') || 'Belum';

        const cocokTipe = (tipeFilter === 'ALL') || (tipeBaris === tipeFilter);
        let cocokStatus = true;
        if (statusFilter === 'TUBEL') {
            cocokStatus = isTubel;
        } else if (statusFilter === 'BLU') {
            cocokStatus = (statusBaris === 'BLU' || statusBaris === 'NON-ASN' || statusBaris === 'KONTRAK');
        } else if (statusFilter !== 'ALL') {
            cocokStatus = (statusBaris === statusFilter);
        }

        let cocokWajah = true;
        if (wajahFilter === 'SUDAH') {
            cocokWajah = (wajahBaris !== 'Belum');
        } else if (wajahFilter === 'MENUNGGU_DITOLAK') {
            cocokWajah = (wajahBaris === 'Menunggu' || wajahBaris === 'Ditolak');
        } else if (wajahFilter !== 'ALL') {
            cocokWajah = (wajahBaris === wajahFilter);
        }

        tr.style.display = (cocokTeks && cocokTipe && cocokStatus && cocokWajah) ? '' : 'none';
    });
}

function bukaModalTambahPegawai() {
    document.getElementById('judulModalPegawai').textContent = 'Tambah Pegawai Baru';
    document.getElementById('inp_id_pegawai').value = '0';
    document.getElementById('inp_nip').value = '';
    document.getElementById('inp_nama').value = '';
    document.getElementById('inp_id_unit').value = '0';
    document.getElementById('inp_status').value = 'PNS';
    document.getElementById('inp_kategori').value = 'Tendik';
    document.getElementById('inp_tipe_kerja').value = 'Reguler';
    document.getElementById('inp_bobot').value = '100';
    document.getElementById('inp_tubel').checked = false;
    document.getElementById('inp_katim').checked = false;
    new bootstrap.Modal(document.getElementById('modalFormPegawai')).show();
}

function bukaModalEditPegawai(data) {
    document.getElementById('judulModalPegawai').textContent = 'Edit Data Pegawai & Parameter SKPK';
    document.getElementById('inp_id_pegawai').value = data.id_pegawai;
    document.getElementById('inp_nip').value = data.nip;
    document.getElementById('inp_nama').value = data.nama;
    document.getElementById('inp_id_jabatan').value = data.id_jabatan;
    document.getElementById('inp_id_unit').value = data.id_unit || 0;
    document.getElementById('inp_status').value = data.status_kepegawaian;
    document.getElementById('inp_kategori').value = data.kategori_pegawai;
    document.getElementById('inp_tipe_kerja').value = data.tipe_kerja || 'Reguler';
    document.getElementById('inp_bobot').value = data.bobot_pedoman;
    document.getElementById('inp_tubel').checked = (data.is_tugas_belajar == 1);
    document.getElementById('inp_katim').checked = (data.is_ketua_tim == 1);
    new bootstrap.Modal(document.getElementById('modalFormPegawai')).show();
}

function bukaModalResetPw(idPeg, namaPeg, nipPeg) {
    document.getElementById('reset_id_pegawai').value = idPeg;
    document.getElementById('reset_nama_pegawai').value = namaPeg;
    document.getElementById('reset_nip_pegawai').value = nipPeg;
    document.getElementById('reset_password_baru').value = nipPeg;
    new bootstrap.Modal(document.getElementById('modalResetPwCustom')).show();
}

function konfirmasiResetWajah(idPeg, namaPeg) {
    if (!confirm('Reset foto wajah master ' + namaPeg + '? Pegawai akan diminta melakukan scan wajah ulang dan menunggu persetujuan Admin kembali.')) {
        return;
    }
    document.getElementById('id_pegawai_reset_wajah').value = idPeg;
    document.getElementById('formResetWajah').submit();
}

document.addEventListener('show.bs.dropdown', function(e) {
    var td = e.target && e.target.closest ? e.target.closest('td') : null;
    if (td) td.classList.add('dropdown-open');
});
document.addEventListener('hidden.bs.dropdown', function(e) {
    var td = e.target && e.target.closest ? e.target.closest('td') : null;
    if (td) td.classList.remove('dropdown-open');
});
</script>
<form id="formResetWajah" method="POST" class="d-none">
    <input type="hidden" name="id_pegawai_reset_wajah" id="id_pegawai_reset_wajah">
    <input type="hidden" name="reset_wajah_pegawai" value="1">
</form>
</body>
</html>