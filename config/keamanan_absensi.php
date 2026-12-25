<?php
// config/keamanan_absensi.php
// Helper terpadu Anti-Fake GPS, Whitelist IP WiFi Kantor, & Deteksi Anomali Perangkat

function pastikanKolomKeamananAbsen($koneksi, $tabel, $kolom, $definisi) {
    $cek = @mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

function siapkanSkemaKeamananAbsen($koneksi) {
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengaturan_keamanan_absen` (
        `id` INT PRIMARY KEY,
        `wajib_wifi_wfo` TINYINT(1) NOT NULL DEFAULT 0,
        `daftar_ip_kantor` TEXT DEFAULT NULL,
        `deteksi_anomali_gps` TINYINT(1) NOT NULL DEFAULT 1,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    mysqli_query($koneksi, "INSERT IGNORE INTO `pengaturan_keamanan_absen` (`id`, `wajib_wifi_wfo`, `daftar_ip_kantor`, `deteksi_anomali_gps`) VALUES (1, 0, '', 1)");

    pastikanKolomKeamananAbsen($koneksi, 'pengaturan_keamanan_absen', 'maks_akun_per_perangkat', "TINYINT(2) NOT NULL DEFAULT 2");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'ip_absen', "VARCHAR(60) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'user_agent', "VARCHAR(255) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'akurasi_gps', "DECIMAL(8,2) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'lat_absen', "VARCHAR(30) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'lng_absen', "VARCHAR(30) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'flag_anomali', "TINYINT(1) NOT NULL DEFAULT 0");
    pastikanKolomKeamananAbsen($koneksi, 'absensi', 'catatan_anomali', "VARCHAR(255) DEFAULT NULL");
    pastikanKolomKeamananAbsen($koneksi, 'lokasi_absen', 'ip_wifi', "TEXT DEFAULT NULL");
}

function getPengaturanKeamananAbsen($koneksi) {
    siapkanSkemaKeamananAbsen($koneksi);
    $q = @mysqli_query($koneksi, "SELECT * FROM pengaturan_keamanan_absen WHERE id=1 LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        return [
            'wajib_wifi_wfo'          => (int)($r['wajib_wifi_wfo'] ?? 0),
            'daftar_ip_kantor'        => trim($r['daftar_ip_kantor'] ?? ''),
            'deteksi_anomali_gps'     => (int)($r['deteksi_anomali_gps'] ?? 1),
            'maks_akun_per_perangkat' => (int)($r['maks_akun_per_perangkat'] ?? 2)
        ];
    }
    return ['wajib_wifi_wfo' => 0, 'daftar_ip_kantor' => '', 'deteksi_anomali_gps' => 1, 'maks_akun_per_perangkat' => 2];
}

function getClientIPAbsen() {
    return trim($_SERVER['REMOTE_ADDR'] ?? '');
}

function ipCocokPola($ip, $pola) {
    $ip   = trim($ip);
    $pola = trim($pola);
    if ($ip === '' || $pola === '') return false;
    if ($ip === $pola) return true;

    // Mendukung wildcard seperti 192.168.1.* atau 10.10.*
    if (strpos($pola, '*') !== false) {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pola, '/')) . '$/';
        return (bool)preg_match($regex, $ip);
    }

    // Mendukung CIDR IPv4 seperti 192.168.1.0/24
    if (strpos($pola, '/') !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        [$subnet, $bits] = array_pad(explode('/', $pola, 2), 2, 32);
        $bits = (int)$bits;
        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $bits >= 0 && $bits <= 32) {
            $ip_long     = ip2long($ip);
            $subnet_long = ip2long($subnet);
            $mask        = $bits === 0 ? 0 : (-1 << (32 - $bits));
            return (($ip_long & $mask) === ($subnet_long & $mask));
        }
    }
    return false;
}

function cekIpSesuaiKantor($ip, $daftar_ip_str) {
    $daftar_ip_str = trim((string)$daftar_ip_str);
    if ($daftar_ip_str === '') return true;
    $item_list = preg_split('/[\r\n,;]+/', $daftar_ip_str);
    foreach ($item_list as $pola) {
        $pola = trim($pola);
        if ($pola !== '' && ipCocokPola($ip, $pola)) {
            return true;
        }
    }
    return false;
}

function cekIpUntukLokasi($ip, $ip_wifi_lokasi, $daftar_ip_global = '') {
    $lok_ip = trim((string)$ip_wifi_lokasi);
    if ($lok_ip !== '') {
        return cekIpSesuaiKantor($ip, $lok_ip);
    }
    return cekIpSesuaiKantor($ip, $daftar_ip_global);
}

function hitungJarakKmKeamanan($lat1, $lon1, $lat2, $lon2) {
    $earth = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
    return $earth * (2 * atan2(sqrt($a), sqrt(1 - $a)));
}

/**
 * Evaluasi indikasi Fake GPS / Mock Location / Titip Absen tanpa memblokir pegawai normal.
 */
function evaluasiAnomaliGpsDanPerangkat($koneksi, int $id_pegawai, string $tanggal, ?float $lat, ?float $lng, ?float $akurasi, string $ip, string $ua, bool $is_ip_kantor = false): array {
    $indikasi = [];

    // 1. Akurasi GPS tidak wajar (Fake GPS sering mengembalikan 0m atau tepat 1m, atau > 500m)
    if ($akurasi !== null && $lat !== null && $lng !== null && ($lat != 0 || $lng != 0)) {
        if ($akurasi <= 1.0) {
            $indikasi[] = "Akurasi GPS janggal ({$akurasi} m)";
        } elseif ($akurasi > 500.0) {
            $indikasi[] = "Akurasi GPS terlalu lebar (" . round($akurasi) . " m)";
        }
    }

    // 2. Koordinat statis persis (zero jitter) atau Impossible Travel dibanding absen sebelumnya (7 hari terakhir)
    if ($lat !== null && $lng !== null && ($lat != 0 || $lng != 0)) {
        $q_prev = @mysqli_query($koneksi, "SELECT tanggal, jam_masuk, lat_absen, lng_absen
            FROM absensi
            WHERE id_pegawai='$id_pegawai' AND lat_absen IS NOT NULL AND lng_absen IS NOT NULL AND lat_absen != '' AND lng_absen != ''
            AND tanggal >= DATE_SUB('$tanggal', INTERVAL 7 DAY)
            ORDER BY tanggal DESC, id_absensi DESC LIMIT 1");
        if ($q_prev && $rp = mysqli_fetch_assoc($q_prev)) {
            $plat = (float)$rp['lat_absen'];
            $plng = (float)$rp['lng_absen'];
            if (abs($lat - $plat) < 0.0000001 && abs($lng - $plng) < 0.0000001) {
                $indikasi[] = "Koordinat identik persis (zero jitter) dgn tgl " . date('d/m', strtotime($rp['tanggal']));
            } elseif ($rp['tanggal'] === $tanggal && !empty($rp['jam_masuk'])) {
                $jarak_km = hitungJarakKmKeamanan($plat, $plng, $lat, $lng);
                $jam_selisih = max(0.05, (time() - strtotime($tanggal . ' ' . $rp['jam_masuk'])) / 3600);
                if ($jarak_km > 30 && ($jarak_km / $jam_selisih) > 150) {
                    $indikasi[] = "Impossible travel (" . round($jarak_km, 1) . " km)";
                }
            }
        }
    }

    // 3. Indikasi titip absen: jumlah akun lain di IP non-kantor & User-Agent sama mencapai/melebihi batas kelonggaran
    if (!$is_ip_kantor && $ip !== '' && $ip !== '127.0.0.1' && $ip !== '::1' && $ua !== '') {
        $set_k_now = getPengaturanKeamananAbsen($koneksi);
        $maks_dev  = (int)($set_k_now['maks_akun_per_perangkat'] ?? 2);
        $batas_flag = ($maks_dev > 0) ? $maks_dev : 2;
        $ip_esc = mysqli_real_escape_string($koneksi, $ip);
        $ua_esc = mysqli_real_escape_string($koneksi, substr($ua, 0, 255));
        $q_dup = @mysqli_query($koneksi, "SELECT COUNT(DISTINCT id_pegawai) AS jml
            FROM absensi
            WHERE tanggal='$tanggal' AND id_pegawai != '$id_pegawai'
            AND ip_absen='$ip_esc' AND user_agent='$ua_esc'");
        if ($q_dup && $rd = mysqli_fetch_assoc($q_dup)) {
            if ((int)$rd['jml'] >= $batas_flag) {
                $indikasi[] = "Perangkat & IP identik dgn " . (int)$rd['jml'] . " akun lain";
            }
        }
    }

    return [
        'flag'    => empty($indikasi) ? 0 : 1,
        'catatan' => implode(' | ', $indikasi)
    ];
}
