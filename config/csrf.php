<?php
/**
 * Proteksi CSRF (Cross-Site Request Forgery) Global Berbasis Sesi
 * Otomatis melindungi seluruh form POST dan request AJAX (fetch / XHR)
 * pada modul Admin, Portal Pegawai, dan Autentikasi.
 */

// Sinkronisasi & Penjaga Skema Otomatis Global (cPanel Strict SQL Mode & pembersihan data yatim)
// Berjalan 1x per versi skema (disimpan di pengaturan.schema_version & sesi) sehingga 0ms overhead di request berikutnya.
if (isset($koneksi) && $koneksi) {
    $target_schema_ver = '2027_01_01_v5';
    $sess_ver_ok = (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['siap_schema_v'] ?? '') === $target_schema_ver);
    if (!$sess_ver_ok) {
        $db_ver_now = '';
        $q_sv_chk = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pengaturan` LIKE 'schema_version'");
        if ($q_sv_chk && mysqli_num_rows($q_sv_chk) > 0) {
            $q_sv_val = @mysqli_query($koneksi, "SELECT `schema_version` FROM `pengaturan` WHERE `id`=1 LIMIT 1");
            if ($q_sv_val && $r_sv = mysqli_fetch_assoc($q_sv_val)) {
                $db_ver_now = (string)($r_sv['schema_version'] ?? '');
            }
        } else {
            @mysqli_query($koneksi, "ALTER TABLE `pengaturan` ADD COLUMN `schema_version` VARCHAR(30) DEFAULT NULL");
        }

        if ($db_ver_now !== $target_schema_ver) {
            $ensureCol = function (string $tbl, string $col, string $def) use ($koneksi): void {
                $qt = @mysqli_query($koneksi, "SHOW TABLES LIKE '$tbl'");
                if (!$qt || mysqli_num_rows($qt) === 0) return;
                $qc = @mysqli_query($koneksi, "SHOW COLUMNS FROM `$tbl` LIKE '$col'");
                if ($qc && mysqli_num_rows($qc) === 0) {
                    @mysqli_query($koneksi, "ALTER TABLE `$tbl` ADD COLUMN `$col` $def");
                }
            };
            $modifyIfMatch = function (string $tbl, string $col, string $condTypeOrNoDef, string $newDef) use ($koneksi): void {
                $qt = @mysqli_query($koneksi, "SHOW TABLES LIKE '$tbl'");
                if (!$qt || mysqli_num_rows($qt) === 0) return;
                $qc = @mysqli_query($koneksi, "SHOW COLUMNS FROM `$tbl` LIKE '$col'");
                if (!$qc || mysqli_num_rows($qc) === 0) return;
                $rc = mysqli_fetch_assoc($qc);
                $tp = strtolower((string)($rc['Type'] ?? ''));
                $noDef = (($rc['Null'] ?? '') === 'NO' && ($rc['Default'] ?? null) === null);
                if (($condTypeOrNoDef === 'enum' && strpos($tp, 'enum(') !== false)
                    || ($condTypeOrNoDef === 'nodef' && $noDef)
                    || ($condTypeOrNoDef === 'any' && (strpos($tp, 'enum(') !== false || $noDef))) {
                    @mysqli_query($koneksi, "ALTER TABLE `$tbl` MODIFY COLUMN `$col` $newDef");
                }
            };

            // 1. Ubah kolom ENUM yang membatasi nilai baru (Terjadwal, Dinas Dalam, WFA, Ramadhan, Role Khusus, Non-ASN) menjadi VARCHAR aman
            $modifyIfMatch('absensi', 'status', 'any', "VARCHAR(40) NOT NULL DEFAULT 'Hadir'");
            $modifyIfMatch('jam_kerja', 'kategori', 'any', "VARCHAR(30) NOT NULL DEFAULT 'Normal'");
            $modifyIfMatch('pegawai', 'role', 'enum', "VARCHAR(40) NOT NULL DEFAULT 'pegawai'");
            $modifyIfMatch('pegawai', 'status_kepegawaian', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'PNS'");
            $modifyIfMatch('pegawai', 'kategori_pegawai', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Tendik'");
            $modifyIfMatch('pegawai', 'id_jabatan', 'nodef', "INT(11) DEFAULT NULL");
            $modifyIfMatch('jadwal_apel_upacara', 'jenis', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Apel'");
            $modifyIfMatch('jadwal_apel_upacara', 'metode_absen', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Ikuti Pengaturan'");
            $modifyIfMatch('pengaturan_apel_upacara', 'metode_absen', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Web & Finger'");
            $modifyIfMatch('log_apel_upacara_pegawai', 'status_kehadiran', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Otomatis'");
            $modifyIfMatch('log_apel_upacara_pegawai', 'status_verif', 'enum', "VARCHAR(20) NOT NULL DEFAULT 'Disetujui'");
            $modifyIfMatch('sanggah_absensi', 'status', 'enum', "VARCHAR(20) NOT NULL DEFAULT 'Menunggu'");
            $modifyIfMatch('sanggah_apel_upacara', 'status', 'enum', "VARCHAR(20) NOT NULL DEFAULT 'Menunggu'");
            $modifyIfMatch('sanggah_apel_upacara', 'status_usulan', 'enum', "VARCHAR(30) NOT NULL DEFAULT 'Hadir'");

            // 2. Pastikan kolom NOT NULL warisan memiliki DEFAULT aman di MySQL Strict Mode (cPanel)
            $modifyIfMatch('jabatan', 'gaji_pokok', 'nodef', "DECIMAL(15,2) NOT NULL DEFAULT 0.00");
            $modifyIfMatch('jabatan', 'tunjangan_kinerja_maks', 'nodef', "DECIMAL(15,2) NOT NULL DEFAULT 0.00");

            // 3. Lengkapi kolom lintas modul agar tidak pernah terjadi Unknown Column di urutan buka halaman mana pun
            $ensureCol('absensi', 'status_kerja', "VARCHAR(50) DEFAULT NULL");
            $ensureCol('absensi', 'status_waktu', "VARCHAR(50) DEFAULT NULL");
            $ensureCol('absensi', 'status_verif', "VARCHAR(20) NOT NULL DEFAULT 'Disetujui'");
            $ensureCol('absensi', 'file_dukung', "VARCHAR(255) DEFAULT NULL");
            $ensureCol('absensi', 'link_laporan_wfa', "VARCHAR(500) DEFAULT NULL");
            $ensureCol('absensi', 'status_laporan_wfa', "VARCHAR(20) NOT NULL DEFAULT 'Draft'");
            $ensureCol('absensi', 'flag_anomali', "TINYINT(1) NOT NULL DEFAULT 0");
            $ensureCol('absensi', 'catatan_anomali', "VARCHAR(255) DEFAULT NULL");
            $ensureCol('absensi', 'akurasi_gps', "DECIMAL(10,2) DEFAULT NULL");
            $ensureCol('absensi', 'device_hash', "VARCHAR(64) DEFAULT NULL");
            $ensureCol('absensi', 'ip_absen', "VARCHAR(64) DEFAULT NULL");
            $ensureCol('absensi', 'user_agent', "VARCHAR(255) DEFAULT NULL");

            $ensureCol('pegawai', 'unit_shift', "VARCHAR(30) NOT NULL DEFAULT 'Pusbangkar'");
            $ensureCol('jam_kerja', 'unit_shift', "VARCHAR(30) NOT NULL DEFAULT 'Semua'");
            $ensureCol('jam_kerja', 'lintas_hari', "TINYINT(1) NOT NULL DEFAULT 0");
            $ensureCol('jadwal_libur_shift', 'keterangan', "VARCHAR(100) DEFAULT 'Libur Shift'");

            $ensureCol('pengaturan', 'tarif_pot_telat_jam', "DECIMAL(5,2) NOT NULL DEFAULT 0.50");
            $ensureCol('pengaturan', 'tarif_pot_tk_hari', "DECIMAL(5,2) NOT NULL DEFAULT 4.50");
            $ensureCol('pengaturan', 'tarif_pot_apel', "DECIMAL(5,2) NOT NULL DEFAULT 0.50");
            $ensureCol('pengaturan', 'tarif_pot_upacara', "DECIMAL(5,2) NOT NULL DEFAULT 1.00");

            $ensureCol('pengajuan_tukar_shift', 'id_pengganti', "INT NOT NULL DEFAULT 0 AFTER `id_pengaju`");
            $ensureCol('pengajuan_tukar_shift', 'id_rekan', "INT NOT NULL DEFAULT 0 AFTER `id_pengganti`");
            $ensureCol('pengajuan_tukar_shift', 'id_jam_pengaju_baru', "INT DEFAULT NULL");
            $ensureCol('pengajuan_tukar_shift', 'id_jam_pengganti_baru', "INT DEFAULT NULL");
            $ensureCol('pengajuan_tukar_shift', 'catatan_admin', "VARCHAR(255) DEFAULT NULL");
            $ensureCol('pengajuan_tukar_shift', 'created_at', "DATETIME DEFAULT CURRENT_TIMESTAMP");
            $modifyIfMatch('pengajuan_tukar_shift', 'id_pengganti', 'nodef', "INT NOT NULL DEFAULT 0");
            $modifyIfMatch('pengajuan_tukar_shift', 'id_rekan', 'nodef', "INT NOT NULL DEFAULT 0");
            @mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_pengganti`=`id_rekan` WHERE (`id_pengganti` IS NULL OR `id_pengganti`=0) AND `id_rekan`>0");
            @mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_rekan`=`id_pengganti` WHERE (`id_rekan` IS NULL OR `id_rekan`=0) AND `id_pengganti`>0");
            @mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `status`='Menunggu' WHERE `status`='Pending' OR `status` IS NULL OR TRIM(`status`)=''");

            $ensureCol('jadwal_apel_upacara', 'metode_absen', "VARCHAR(30) NOT NULL DEFAULT 'Ikuti Pengaturan'");
            $ensureCol('jadwal_apel_upacara', 'is_online', "TINYINT(1) NOT NULL DEFAULT 0");
            $ensureCol('jadwal_apel_upacara', 'qr_token', "VARCHAR(64) DEFAULT NULL");
            $ensureCol('jadwal_apel_upacara', 'qr_updated_at', "DATETIME DEFAULT NULL");

            // Pastikan default nilai_kinerja pada penilaian_remunerasi_pegawai adalah 0.00 (bukan 100.00)
            $q_nk_col = @mysqli_query($koneksi, "SHOW COLUMNS FROM `penilaian_remunerasi_pegawai` LIKE 'nilai_kinerja'");
            if ($q_nk_col && mysqli_num_rows($q_nk_col) > 0) {
                @mysqli_query($koneksi, "ALTER TABLE `penilaian_remunerasi_pegawai` MODIFY COLUMN `nilai_kinerja` DECIMAL(6,2) NOT NULL DEFAULT 0.00");
                @mysqli_query($koneksi, "UPDATE `penilaian_remunerasi_pegawai` prp
                    LEFT JOIN `pengaturan_remunerasi_periode` pr ON prp.periode = pr.periode
                    SET prp.nilai_kinerja = 0.00
                    WHERE prp.periode >= '2027-01'
                      AND COALESCE(pr.status_arsip, 'Draft') != 'Diarsipkan'
                      AND prp.nilai_kinerja = 100.00
                      AND (prp.catatan IS NULL OR TRIM(prp.catatan) = '')");
            }
            $ensureCol('log_apel_upacara_pegawai', 'metode_absen', "VARCHAR(20) DEFAULT NULL");
            $ensureCol('log_apel_upacara_pegawai', 'jam_absen_web', "DATETIME DEFAULT NULL");
            $ensureCol('log_apel_upacara_pegawai', 'file_dukung', "VARCHAR(255) DEFAULT NULL");
            $ensureCol('log_apel_upacara_pegawai', 'status_verif', "VARCHAR(20) NOT NULL DEFAULT 'Disetujui'");
            $ensureCol('log_apel_upacara_pegawai', 'device_hash', "VARCHAR(64) DEFAULT NULL");

            // 4. Bersihkan baris yatim (sisa akun dummy lama yang id_pegawai / id_jadwal-nya sudah dihapus)
            $orphan_tables = [
                'jadwal_shift_pegawai',
                'jadwal_libur_shift',
                'sanggah_absensi',
                'sanggah_apel_upacara',
                'log_apel_upacara_pegawai',
                'notifikasi_pegawai',
                'absensi'
            ];
            foreach ($orphan_tables as $ot) {
                $qot = @mysqli_query($koneksi, "SHOW TABLES LIKE '$ot'");
                if ($qot && mysqli_num_rows($qot) > 0) {
                    @mysqli_query($koneksi, "DELETE x FROM `$ot` x LEFT JOIN `pegawai` p ON x.id_pegawai = p.id_pegawai WHERE p.id_pegawai IS NULL");
                }
            }
            $q_pts_o = @mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_tukar_shift'");
            if ($q_pts_o && mysqli_num_rows($q_pts_o) > 0) {
                @mysqli_query($koneksi, "DELETE t FROM `pengajuan_tukar_shift` t LEFT JOIN `pegawai` p1 ON t.id_pengaju = p1.id_pegawai LEFT JOIN `pegawai` p2 ON COALESCE(NULLIF(t.id_pengganti,0), t.id_rekan) = p2.id_pegawai WHERE p1.id_pegawai IS NULL OR p2.id_pegawai IS NULL");
            }
            $q_sau_o = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_apel_upacara'");
            $q_jau_o = @mysqli_query($koneksi, "SHOW TABLES LIKE 'jadwal_apel_upacara'");
            if ($q_sau_o && mysqli_num_rows($q_sau_o) > 0 && $q_jau_o && mysqli_num_rows($q_jau_o) > 0) {
                @mysqli_query($koneksi, "DELETE s FROM `sanggah_apel_upacara` s LEFT JOIN `jadwal_apel_upacara` j ON s.id_jadwal = j.id_jadwal WHERE j.id_jadwal IS NULL");
            }

            @mysqli_query($koneksi, "INSERT IGNORE INTO `pengaturan` (`id`) VALUES (1)");
            @mysqli_query($koneksi, "UPDATE `pengaturan` SET `schema_version`='$target_schema_ver' WHERE `id`=1");
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['siap_schema_v'] = $target_schema_ver;
        }
    }
}

if (php_sapi_name() === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
    return;
}

if (empty($_SESSION['csrf_token'])) {
    try {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $_SESSION['csrf_token'] = hash('sha256', uniqid((string)mt_rand(), true));
    }
}

if (!function_exists('csrfToken')) {
    function csrfToken(): string {
        return (string)($_SESSION['csrf_token'] ?? '');
    }
}

if (!function_exists('csrfField')) {
    function csrfField(): string {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('verifikasiCsrfToken')) {
    function verifikasiCsrfToken(): bool {
        $sess_tok = (string)($_SESSION['csrf_token'] ?? '');
        if ($sess_tok === '') return false;
        $req_tok = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if ($req_tok === '') return false;
        return hash_equals($sess_tok, $req_tok);
    }
}

// Validasi otomatis pada setiap request POST yang memiliki sesi aktif
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $sesi_terautentikasi = !empty($_SESSION['id_pegawai']) || !empty($_SESSION['role']) || !empty($_SESSION['csrf_token_issued']);
    if ($sesi_terautentikasi && !verifikasiCsrfToken()) {
        $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (!empty($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
            || isset($_SERVER['HTTP_X_CSRF_TOKEN']);

        http_response_code(403);
        if ($is_ajax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'ok'     => false,
                'status' => 'error',
                'msg'    => 'Token keamanan (CSRF) tidak valid atau sesi kedaluwarsa. Silakan muat ulang halaman.'
            ]);
        } else {
            echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Akses Ditolak - Keamanan CSRF</title></head>'
               . '<body style="font-family:Arial,sans-serif;background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;">'
               . '<div style="max-width:460px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px;box-shadow:0 10px 25px rgba(0,0,0,.06);text-align:center;">'
               . '<h3 style="margin:0 0 8px;color:#dc2626;">Permintaan Ditolak (403)</h3>'
               . '<p style="margin:0 0 18px;color:#475569;font-size:14px;">Token keamanan (CSRF) tidak valid atau sesi halaman telah kedaluwarsa. Silakan muat ulang halaman lalu coba kembali.</p>'
               . '<a href="javascript:history.back()" style="display:inline-block;background:#0f172a;color:#fff;text-decoration:none;padding:9px 18px;border-radius:8px;font-size:14px;font-weight:bold;">Kembali &amp; Muat Ulang</a>'
               . '</div></body></html>';
        }
        exit;
    }
}

$_SESSION['csrf_token_issued'] = true;

// Sisipkan otomatis input hidden csrf_token ke seluruh <form method="POST"> & hook fetch/XHR pada output HTML
if (!defined('SIAP_CSRF_OB_STARTED')) {
    define('SIAP_CSRF_OB_STARTED', true);
    ob_start(function (string $buffer): string {
        if ($buffer === '') return $buffer;

        foreach (headers_list() as $hdr) {
            if (stripos($hdr, 'Content-Type:') === 0) {
                $ct = strtolower($hdr);
                if (strpos($ct, 'text/html') === false) {
                    return $buffer;
                }
            }
        }

        if (stripos($buffer, '<form') === false && stripos($buffer, '</body>') === false) {
            return $buffer;
        }

        $tok = csrfToken();
        $tok_attr = htmlspecialchars($tok, ENT_QUOTES, 'UTF-8');
        $tok_js   = json_encode($tok);

        // Sisipkan hidden input csrf_token pada setiap <form ... method="POST">
        $buffer = preg_replace_callback(
            '/<form\b([^>]*)>/i',
            function ($m) use ($tok_attr) {
                $attrs = $m[1];
                if (preg_match('/\bmethod\s*=\s*["\']?post["\']?/i', $attrs)) {
                    return $m[0] . '<input type="hidden" name="csrf_token" value="' . $tok_attr . '">';
                }
                return $m[0];
            },
            $buffer
        );

        // Sisipkan script hook fetch, XHR, dan submit form dinamis sebelum </body>
        $csrf_script = '<script>'
            . '(function(){'
            . 'var t=' . $tok_js . ';'
            . 'window.CSRF_TOKEN=t;'
            . 'if(window.fetch){'
            . 'var origFetch=window.fetch;'
            . 'window.fetch=function(input,init){'
            . 'init=init||{};'
            . 'var m=(init.method||(input&&input.method)||"GET").toUpperCase();'
            . 'if(m==="POST"){'
            . 'if(init.headers instanceof Headers){if(!init.headers.has("X-CSRF-Token"))init.headers.set("X-CSRF-Token",t);}'
            . 'else{init.headers=Object.assign({},init.headers||{},{"X-CSRF-Token":t});}'
            . 'if(init.body instanceof FormData&&!init.body.has("csrf_token")){init.body.append("csrf_token",t);}'
            . '}'
            . 'return origFetch.call(this,input,init);'
            . '};'
            . '}'
            . 'if(window.XMLHttpRequest){'
            . 'var origOpen=XMLHttpRequest.prototype.open;'
            . 'var origSend=XMLHttpRequest.prototype.send;'
            . 'XMLHttpRequest.prototype.open=function(method){this._csrfMethod=(method||"GET").toUpperCase();return origOpen.apply(this,arguments);};'
            . 'XMLHttpRequest.prototype.send=function(body){'
            . 'if(this._csrfMethod==="POST"){try{this.setRequestHeader("X-CSRF-Token",t);}catch(e){}}'
            . 'return origSend.apply(this,arguments);'
            . '};'
            . '}'
            . 'if(window.navigator&&navigator.sendBeacon){'
            . 'var origBeacon=navigator.sendBeacon.bind(navigator);'
            . 'navigator.sendBeacon=function(url,data){'
            . 'if(data instanceof FormData&&!data.has("csrf_token")){data.append("csrf_token",t);}'
            . 'return origBeacon(url,data);'
            . '};'
            . '}'
            . 'document.addEventListener("submit",function(e){'
            . 'var f=e.target;'
            . 'if(f&&f.tagName==="FORM"&&(f.method||"").toUpperCase()==="POST"&&!f.querySelector("input[name=csrf_token]")){'
            . 'var inp=document.createElement("input");inp.type="hidden";inp.name="csrf_token";inp.value=t;f.appendChild(inp);'
            . '}'
            . '},true);'
            . '})();'
            . '</script>';

        if (stripos($buffer, '</body>') !== false) {
            $buffer = preg_replace('/<\/body>/i', $csrf_script . '</body>', $buffer, 1);
        } elseif (stripos($buffer, '</html>') !== false) {
            $buffer = preg_replace('/<\/html>/i', $csrf_script . '</html>', $buffer, 1);
        }

        return $buffer;
    });
}
?>
