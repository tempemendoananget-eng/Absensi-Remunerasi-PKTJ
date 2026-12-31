<?php
include '../config/koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// 1. Pastikan tabel pemetaan mesin, log mentah, & antrean perintah server->mesin tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `mesin_fingerspot` (
    `id_mesin` INT AUTO_INCREMENT PRIMARY KEY,
    `sn_mesin` VARCHAR(100) NOT NULL UNIQUE,
    `nama_mesin` VARCHAR(100) NOT NULL,
    `id_lokasi` INT DEFAULT NULL,
    `last_sync` DATETIME DEFAULT NULL
)");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_fingerspot` (
    `id_log` INT AUTO_INCREMENT PRIMARY KEY,
    `sn_mesin` VARCHAR(100) DEFAULT NULL,
    `pin` VARCHAR(50) NOT NULL,
    `waktu_scan` DATETIME NOT NULL,
    `status_verifikasi` VARCHAR(50) DEFAULT NULL,
    `keterangan_sync` VARCHAR(150) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `antrean_perintah_fingerspot` (
    `id_cmd` INT AUTO_INCREMENT PRIMARY KEY,
    `sn_mesin` VARCHAR(100) NOT NULL,
    `perintah` TEXT NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'Pending',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `sent_at` DATETIME DEFAULT NULL
)");

$cek_pin = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai LIKE 'pin_fingerspot'");
if ($cek_pin and mysqli_num_rows($cek_pin) == 0) {
    mysqli_query($koneksi, "ALTER TABLE pegawai ADD COLUMN `pin_fingerspot` VARCHAR(50) DEFAULT NULL");
}

$cek_lh = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja LIKE 'lintas_hari'");
if ($cek_lh and mysqli_num_rows($cek_lh) == 0) {
    mysqli_query($koneksi, "ALTER TABLE jam_kerja ADD COLUMN `lintas_hari` TINYINT(1) NOT NULL DEFAULT 0");
    mysqli_query($koneksi, "UPDATE jam_kerja SET lintas_hari = 1 WHERE jam_pulang_sen_kam < jam_masuk_sen_kam OR jam_pulang_jumat < jam_masuk_jumat");
}

// Helper: Bersihkan nama pegawai agar aman dari batasan firmware Fingerspot (maks 24 karakter alfanumerik + spasi)
function formatNamaFingerspot($nama_pegawai) {
    $bersih = preg_replace('/[^a-zA-Z0-9 ]/', '', (string)$nama_pegawai);
    $bersih = trim(preg_replace('/\s+/', ' ', $bersih));
    return substr($bersih, 0, 24);
}

// Helper: Masukkan perintah push User (PIN + Nama) ke antrean semua mesin terdaftar tanpa duplikasi Pending
function antrekanUserKeSemuaMesin($koneksi, $pin_atau_nip, $nama_pegawai) {
    $pin_clean  = substr(preg_replace('/[^0-9]/', '', trim((string)$pin_atau_nip)), 0, 9);
    $nama_clean = formatNamaFingerspot($nama_pegawai);
    if ($pin_clean === '' or $nama_clean === '') return 0;

    // Format perintah baku ADMS untuk menambah / memperbarui user di mesin (tanpa menghapus sidik jari)
    $cmd_str = "DATA UPDATE USERINFO PIN={$pin_clean}\tName={$nama_clean}\tPri=0\tPasswd=\tCard=\tGrp=1\tTZ=0000000100000000";
    $cmd_esc = mysqli_real_escape_string($koneksi, $cmd_str);

    $q_mesin = mysqli_query($koneksi, "SELECT sn_mesin FROM mesin_fingerspot");
    $count = 0;
    if ($q_mesin) {
        while ($m = mysqli_fetch_assoc($q_mesin)) {
            $sn_esc = mysqli_real_escape_string($koneksi, $m['sn_mesin']);
            // Hapus antrean Pending lama untuk PIN yang sama agar tidak menumpuk
            mysqli_query($koneksi, "DELETE FROM antrean_perintah_fingerspot 
                                    WHERE sn_mesin='$sn_esc' AND status='Pending' 
                                    AND perintah LIKE 'DATA UPDATE USERINFO PIN={$pin_clean}\t%'");
            mysqli_query($koneksi, "INSERT INTO antrean_perintah_fingerspot (sn_mesin, perintah, status) 
                                    VALUES ('$sn_esc', '$cmd_esc', 'Pending')");
            $count++;
        }
    }
    return $count;
}

// 2. Fungsi evaluasi aturan jam kerja (Reguler & Shift termasuk Lintas Hari)
function getAturanAbsenMesin($koneksi, $id_pegawai, $tanggal) {
    $hari_eng = date('D', strtotime($tanggal));
    $is_jumat = ($hari_eng == 'Fri');

    $qp = mysqli_query($koneksi, "SELECT tipe_kerja FROM pegawai WHERE id_pegawai='$id_pegawai'");
    $dp = $qp ? mysqli_fetch_assoc($qp) : [];
    $tipe_kerja = $dp['tipe_kerja'] ?? 'Reguler';

    if ($tipe_kerja == 'Shift') {
        $q_shift = mysqli_query($koneksi, "SELECT jsp.is_libur, jsp.id_jam AS plot_id_jam, jk.* 
                                           FROM jadwal_shift_pegawai jsp 
                                           LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam 
                                           WHERE jsp.id_pegawai='$id_pegawai' AND jsp.tanggal='$tanggal'");
        if ($q_shift and mysqli_num_rows($q_shift) > 0) {
            $ds = mysqli_fetch_assoc($q_shift);
            if ((int)$ds['is_libur'] == 1) {
                return ['status_hari' => 'Libur', 'id_jam' => 0, 'jam_masuk' => null, 'jam_pulang' => null, 'toleransi' => 0, 'lintas_hari' => 0];
            }
            $jm_sk  = $ds['jam_masuk_sen_kam'] ?? ($ds['jam_masuk_senin_kamis'] ?? ($ds['jam_masuk'] ?? '08:00:00'));
            $jp_sk  = $ds['jam_pulang_sen_kam'] ?? ($ds['jam_pulang_senin_kamis'] ?? ($ds['jam_pulang'] ?? '16:00:00'));
            $jm_act = ($is_jumat and !empty($ds['jam_masuk_jumat'])) ? $ds['jam_masuk_jumat'] : $jm_sk;
            $jp_act = ($is_jumat and !empty($ds['jam_pulang_jumat'])) ? $ds['jam_pulang_jumat'] : $jp_sk;
            $is_lh  = ((int)($ds['lintas_hari'] ?? 0) === 1 or strtotime($jp_act) < strtotime($jm_act)) ? 1 : 0;

            return [
                'status_hari' => 'Kerja',
                'id_jam'      => (int)($ds['plot_id_jam'] ?? ($ds['id_jam'] ?? 0)),
                'jam_masuk'   => $jm_act,
                'jam_pulang'  => $jp_act,
                'toleransi'   => (int)($ds['toleransi_telat'] ?? ($ds['toleransi'] ?? 0)),
                'lintas_hari' => $is_lh
            ];
        }
    }

    $q_norm = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Normal' ORDER BY id_jam ASC LIMIT 1");
    $dn = ($q_norm and mysqli_num_rows($q_norm) > 0) ? mysqli_fetch_assoc($q_norm) : [];
    $jm_sk  = $dn['jam_masuk_sen_kam'] ?? ($dn['jam_masuk_senin_kamis'] ?? ($dn['jam_masuk'] ?? '08:00:00'));
    $jp_sk  = $dn['jam_pulang_sen_kam'] ?? ($dn['jam_pulang_senin_kamis'] ?? ($dn['jam_pulang'] ?? '16:00:00'));
    $jm_act = ($is_jumat and !empty($dn['jam_masuk_jumat'])) ? $dn['jam_masuk_jumat'] : $jm_sk;
    $jp_act = ($is_jumat and !empty($dn['jam_pulang_jumat'])) ? $dn['jam_pulang_jumat'] : $jp_sk;
    $is_lh  = ((int)($dn['lintas_hari'] ?? 0) === 1 or strtotime($jp_act) < strtotime($jm_act)) ? 1 : 0;

    return [
        'status_hari' => 'Kerja',
        'id_jam'      => (int)($dn['id_jam'] ?? 0),
        'jam_masuk'   => $jm_act,
        'jam_pulang'  => $jp_act,
        'toleransi'   => (int)($dn['toleransi_telat'] ?? ($dn['toleransi'] ?? 0)),
        'lintas_hari' => $is_lh
    ];
}

// 3. Fungsi pemroses satu log scan ke tabel absensi (Mendukung Shift Lintas Hari)
function prosesLogScan($koneksi, $sn, $pin, $waktu_scan, $verif_info = 'Mesin Fingerspot') {
    $sn_esc  = mysqli_real_escape_string($koneksi, trim((string)$sn));
    $pin_raw = trim((string)$pin);
    $pin_esc = mysqli_real_escape_string($koneksi, $pin_raw);
    $pin_num = mysqli_real_escape_string($koneksi, ltrim($pin_raw, '0'));
    $ts      = strtotime($waktu_scan);
    if (!$ts or $pin_esc === '') return false;

    $dt_full = date('Y-m-d H:i:s', $ts);
    $tanggal = date('Y-m-d', $ts);
    $jam     = date('H:i:s', $ts);

    $id_lokasi = null;
    $nama_mesin = $sn_esc;
    if ($sn_esc !== '') {
        mysqli_query($koneksi, "UPDATE mesin_fingerspot SET last_sync='$dt_full' WHERE sn_mesin='$sn_esc'");
        $qm = mysqli_query($koneksi, "SELECT id_lokasi, nama_mesin FROM mesin_fingerspot WHERE sn_mesin='$sn_esc' LIMIT 1");
        if ($qm and $rm = mysqli_fetch_assoc($qm)) {
            $id_lokasi  = !empty($rm['id_lokasi']) ? (int)$rm['id_lokasi'] : null;
            $nama_mesin = $rm['nama_mesin'];
        }
    }

    // Cocokkan berdasarkan pin_fingerspot (persis atau tanpa leading zero) maupun NIP
    $where_pin = "pin_fingerspot='$pin_esc' OR nip='$pin_esc'";
    if ($pin_num !== '' and $pin_num !== $pin_esc) {
        $where_pin .= " OR pin_fingerspot='$pin_num'";
    }

    $qp = mysqli_query($koneksi, "SELECT id_pegawai FROM pegawai WHERE ($where_pin) LIMIT 1");
    if (!$qp or mysqli_num_rows($qp) == 0) {
        mysqli_query($koneksi, "INSERT INTO log_fingerspot (sn_mesin, pin, waktu_scan, status_verifikasi, keterangan_sync) 
                                VALUES ('$sn_esc', '$pin_esc', '$dt_full', '$verif_info', 'PIN/NIP tidak ditemukan di data pegawai')");
        return false;
    }

    $peg = mysqli_fetch_assoc($qp);
    $id_pegawai = (int)$peg['id_pegawai'];

    $col_pulang = 'jam_keluar';
    $cek_jp = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'jam_pulang'");
    if ($cek_jp and mysqli_num_rows($cek_jp) > 0) $col_pulang = 'jam_pulang';

    // Cek apakah scan pagi (sebelum pukul 12:00) merupakan absen pulang dari Shift Lintas Hari kemarin
    if ($jam < '12:00:00') {
        $kemarin = date('Y-m-d', strtotime($tanggal . ' -1 day'));
        $aturan_kemarin = getAturanAbsenMesin($koneksi, $id_pegawai, $kemarin);
        if ((int)$aturan_kemarin['lintas_hari'] === 1) {
            $qa_kmrn = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$kemarin' LIMIT 1");
            if ($qa_kmrn and mysqli_num_rows($qa_kmrn) > 0) {
                $da_kmrn = mysqli_fetch_assoc($qa_kmrn);
                $cur_out_kmrn = $da_kmrn[$col_pulang] ?? '';
                if (empty($cur_out_kmrn) or $jam > $cur_out_kmrn) {
                    mysqli_query($koneksi, "UPDATE absensi SET `$col_pulang`='$jam' WHERE id_pegawai='$id_pegawai' AND tanggal='$kemarin'");
                    $ket_log = "Absen pulang shift lintas hari tgl $kemarin ($jam)";
                } else {
                    $ket_log = "Log duplikat pulang lintas hari diabaikan";
                }
                mysqli_query($koneksi, "INSERT INTO log_fingerspot (sn_mesin, pin, waktu_scan, status_verifikasi, keterangan_sync) 
                                        VALUES ('$sn_esc', '$pin_esc', '$dt_full', '$verif_info', '$ket_log')");
                return true;
            }
        }
    }

    $qa = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
    if ($qa and mysqli_num_rows($qa) > 0) {
        $da = mysqli_fetch_assoc($qa);
        if (!empty($da['jam_masuk']) and $jam < $da['jam_masuk']) {
            mysqli_query($koneksi, "UPDATE absensi SET jam_masuk='$jam' WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'");
            $ket_log = "Update jam masuk lebih awal ($jam)";
        } elseif ($jam > ($da['jam_masuk'] ?? '00:00:00')) {
            $cur_out = $da[$col_pulang] ?? '';
            if (empty($cur_out) or $jam > $cur_out) {
                mysqli_query($koneksi, "UPDATE absensi SET `$col_pulang`='$jam' WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'");
                $ket_log = "Tercatat absen pulang ($jam)";
            } else {
                $ket_log = "Log duplikat diabaikan";
            }
        } else {
            $ket_log = "Log scan duplikat";
        }
    } else {
        $aturan = getAturanAbsenMesin($koneksi, $id_pegawai, $tanggal);
        $st_wkt = 'Tepat Waktu';
        if (!empty($aturan['jam_masuk'])) {
            $batas = date('H:i:s', strtotime($aturan['jam_masuk'] . " +{$aturan['toleransi']} minutes"));
            if ($jam > $batas) $st_wkt = 'Terlambat';
        }

        $lok_sql = ($id_lokasi !== null) ? "'$id_lokasi'" : "NULL";
        $ket_abs = mysqli_real_escape_string($koneksi, "Mesin: $nama_mesin");

        $cols = ['id_pegawai', 'tanggal', 'jam_masuk', 'status', 'status_kerja', 'status_waktu', 'id_lokasi', 'keterangan'];
        $vals = ["'$id_pegawai'", "'$tanggal'", "'$jam'", "'Hadir'", "'WFO'", "'$st_wkt'", $lok_sql, "'$ket_abs'"];

        $q_ca = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
        $avail = [];
        while ($ca = mysqli_fetch_assoc($q_ca)) $avail[] = $ca['Field'];

        if (in_array('id_jam', $avail) and $aturan['id_jam'] > 0) {
            $cols[] = 'id_jam';
            $vals[] = "'" . $aturan['id_jam'] . "'";
        } elseif (in_array('id_jam_kerja', $avail) and $aturan['id_jam'] > 0) {
            $cols[] = 'id_jam_kerja';
            $vals[] = "'" . $aturan['id_jam'] . "'";
        }

        mysqli_query($koneksi, "INSERT INTO absensi (`" . implode('`, `', $cols) . "`) VALUES (" . implode(', ', $vals) . ")");
        $ket_log = "Tercatat absen masuk ($jam - $st_wkt)";
    }

    mysqli_query($koneksi, "INSERT INTO log_fingerspot (sn_mesin, pin, waktu_scan, status_verifikasi, keterangan_sync) 
                            VALUES ('$sn_esc', '$pin_esc', '$dt_full', '$verif_info', '$ket_log')");
    return true;
}

// Hentikan eksekusi endpoint HTTP jika file ini di-include dari halaman Admin
if (defined('FINGERSPOT_LIB_ONLY')) {
    return;
}

// =========================================================================
// HANDLER PROTOKOL ADMS (REVO WFV-208BNC)
// Wajib menggunakan Serial Number (SN) mesin yang sudah terdaftar resmi di Master Mesin Fingerspot
// untuk mencegah pemalsuan/injeksi log kehadiran dari luar (spoofing HTTP Push).
// =========================================================================
$raw_body  = file_get_contents('php://input');
$json_data = ($raw_body !== '') ? json_decode($raw_body, true) : null;

$sn_raw    = $_GET['SN'] ?? ($_POST['SN'] ?? ($_SERVER['HTTP_X_SERIAL_NUMBER'] ?? ''));
if ($sn_raw === '' && is_array($json_data)) {
    $sn_raw = $json_data['cloud_id'] ?? ($json_data['sn'] ?? '');
}
$sn_mesin  = preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper(trim((string)$sn_raw)));
$sn_esc    = mysqli_real_escape_string($koneksi, $sn_mesin);
$table_req = strtoupper(trim((string)($_GET['table'] ?? '')));
$req_uri   = $_SERVER['REQUEST_URI'] ?? '';

// Tolak semua request push / polling / command jika SN kosong atau belum terdaftar di tabel mesin_fingerspot
$mesin_valid = false;
if ($sn_esc !== '') {
    $q_cek_sn = mysqli_query($koneksi, "SELECT id_mesin FROM mesin_fingerspot WHERE UPPER(sn_mesin)='$sn_esc' LIMIT 1");
    if ($q_cek_sn && mysqli_num_rows($q_cek_sn) > 0) {
        $mesin_valid = true;
        mysqli_query($koneksi, "UPDATE mesin_fingerspot SET last_sync='" . date('Y-m-d H:i:s') . "' WHERE UPPER(sn_mesin)='$sn_esc'");
    }
}

if (!$mesin_valid) {
    // Jika hanya pengecekan status halaman tanpa parameter aksi apa pun, tampilkan status endpoint aktif tanpa memproses data
    $ada_payload_aksi = ($sn_raw !== '' || $raw_body !== '' || isset($_GET['pin']) || isset($_POST['pin']) || $table_req !== '' || strpos($req_uri, 'getrequest') !== false || strpos($req_uri, 'devicecmd') !== false);
    if ($ada_payload_aksi) {
        http_response_code(403);
        header("Content-Type: text/plain; charset=UTF-8");
        echo "403 Unauthorized Device SN";
        exit;
    }
    header("Content-Type: text/plain; charset=UTF-8");
    echo "SIAP PKTJ Fingerspot Endpoint Ready (SN Auth Required)";
    exit;
}

// A. Endpoint Polling Perintah dari Mesin (/iclock/getrequest) -> Kirim Antrean User ke Mesin
if (strpos($req_uri, 'getrequest') !== false or isset($_GET['INFO'])) {
    header("Content-Type: text/plain");
    $q_cmd = mysqli_query($koneksi, "SELECT * FROM antrean_perintah_fingerspot 
                                     WHERE UPPER(sn_mesin)='$sn_esc' AND status='Pending' 
                                     ORDER BY id_cmd ASC LIMIT 10");
    if ($q_cmd and mysqli_num_rows($q_cmd) > 0) {
        while ($rc = mysqli_fetch_assoc($q_cmd)) {
            $id_cmd = (int)$rc['id_cmd'];
            // Format baku ADMS: C:<ID_PERINTAH>:<PERINTAH>
            echo "C:{$id_cmd}:{$rc['perintah']}\r\n";
            mysqli_query($koneksi, "UPDATE antrean_perintah_fingerspot SET status='Sent', sent_at='" . date('Y-m-d H:i:s') . "' WHERE id_cmd='$id_cmd' AND UPPER(sn_mesin)='$sn_esc'");
        }
        exit;
    }
    echo "OK";
    exit;
}

// B. Endpoint Konfirmasi Eksekusi Perintah dari Mesin (/iclock/devicecmd)
if (strpos($req_uri, 'devicecmd') !== false) {
    if (preg_match_all('/ID=(\d+)/i', $raw_body, $matches)) {
        foreach ($matches[1] as $id_str) {
            $id_done = (int)$id_str;
            if ($id_done > 0) {
                mysqli_query($koneksi, "UPDATE antrean_perintah_fingerspot SET status='Done' WHERE id_cmd='$id_done' AND UPPER(sn_mesin)='$sn_esc'");
            }
        }
    }
    header("Content-Type: text/plain");
    echo "OK";
    exit;
}

// C. Handshake Awal Mesin ADMS (/iclock/cdata?SN=xxx&options=all)
if ($_SERVER['REQUEST_METHOD'] === 'GET' and isset($_GET['SN']) and !isset($_GET['pin']) and $table_req === '') {
    header("Content-Type: text/plain");
    echo "GET OPTION FROM: {$sn_mesin}\r\n";
    echo "ATTLOGStamp=None\r\n";
    echo "OPERLOGStamp=9999\r\n";
    echo "ATTPHOTOStamp=None\r\n";
    echo "ErrorDelay=30\r\n";
    echo "Delay=10\r\n";
    echo "TransTimes=00:00;14:05\r\n";
    echo "TransInterval=1\r\n";
    echo "TransFlag=TransData AttLog\tOpLog\r\n";
    echo "TimeZone=7\r\n";
    echo "Realtime=1\r\n";
    echo "Encrypt=None\r\n";
    exit;
}

$jumlah_sukses = 0;

// D. Format JSON Payload (Fingerspot.io / EasyLink HTTP Push)
if (is_array($json_data)) {
    $records = isset($json_data['data']) ? (isset($json_data['data'][0]) ? $json_data['data'] : [$json_data['data']]) : [$json_data];
    foreach ($records as $rec) {
        $pin = $rec['pin'] ?? ($rec['user_id'] ?? '');
        $scan = $rec['scan'] ?? ($rec['att_time'] ?? ($rec['waktu'] ?? ''));
        if ($pin !== '' and $scan !== '') {
            if (prosesLogScan($koneksi, $sn_mesin, $pin, $scan, 'JSON Push')) $jumlah_sukses++;
        }
    }
    header("Content-Type: application/json");
    echo json_encode(['status' => 'ok', 'processed' => $jumlah_sukses]);
    exit;
}

// E1. Format ADMS OPERLOG / USERINFO (Balasan daftar user yang tersimpan di mesin)
if ($table_req === 'OPERLOG' or (!empty($raw_body) and stripos($raw_body, 'USER PIN=') !== false)) {
    $lines = preg_split('/\r\n|\r|\n/', trim($raw_body));
    $jml_user_log = 0;
    foreach ($lines as $line) {
        if (stripos($line, 'USER PIN=') !== false) {
            preg_match('/PIN=([^\t\r\n]+)/i', $line, $m_pin);
            preg_match('/Name=([^\t\r\n]*)/i', $line, $m_name);
            $u_pin  = mysqli_real_escape_string($koneksi, trim($m_pin[1] ?? ''));
            $u_name = mysqli_real_escape_string($koneksi, trim($m_name[1] ?? '-'));
            if ($u_pin !== '') {
                $now_dt = date('Y-m-d H:i:s');
                mysqli_query($koneksi, "INSERT INTO log_fingerspot (sn_mesin, pin, waktu_scan, status_verifikasi, keterangan_sync) 
                                        VALUES ('$sn_esc', '$u_pin', '$now_dt', 'Info User Mesin', 'Terdaftar di mesin: $u_name')");
                $jml_user_log++;
            }
        }
    }
    header("Content-Type: text/plain");
    echo "OK: " . $jml_user_log;
    exit;
}

// E2. Format ADMS Raw Text Lines (ATTLOG)
if ($table_req === 'ATTLOG' or (!empty($raw_body) and strpos($raw_body, "\t") !== false)) {
    $lines = preg_split('/\r\n|\r|\n/', trim($raw_body));
    foreach ($lines as $line) {
        $parts = explode("\t", trim($line));
        if (count($parts) >= 2) {
            $pin = $parts[0];
            $scan = $parts[1];
            if (prosesLogScan($koneksi, $sn_mesin, $pin, $scan, 'ADMS Push')) $jumlah_sukses++;
        }
    }
    header("Content-Type: text/plain");
    echo "OK: " . $jumlah_sukses;
    exit;
}

// F. Format POST / GET Parameter standar
$pin_param = $_POST['pin'] ?? ($_GET['pin'] ?? '');
$wkt_param = $_POST['waktu'] ?? ($_GET['waktu'] ?? ($_POST['scan'] ?? ''));
if ($pin_param !== '' and $wkt_param !== '') {
    prosesLogScan($koneksi, $sn_mesin, $pin_param, $wkt_param, 'HTTP Param');
    echo "OK";
    exit;
}

echo "SIAP PKTJ Fingerspot Endpoint Ready";