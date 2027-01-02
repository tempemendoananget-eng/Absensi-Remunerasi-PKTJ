<?php
/**
 * Helper Terpadu Jadwal Shift, Hari Kerja Wajib, & Perhitungan TK (Tanpa Keterangan)
 * Digunakan seragam di Portal Pegawai (Beranda, Daftar Presensi/P2) dan Admin
 * (Rekap Presensi, Rekap BLU, Remunerasi SKPK, Statistik & Audit).
 */

if (!function_exists('muatPetaJadwalShift')) {
    /**
     * Memuat peta libur shift & jadwal jam kerja shift untuk kondisi tanggal SQL tertentu.
     * Contoh $cond_tanggal_sql: "tanggal LIKE '2027-01%'" atau "YEAR(tanggal) = '2027'"
     */
    function muatPetaJadwalShift($koneksi, string $cond_tanggal_sql, ?int $only_id_pegawai = null): array {
        $libur = [];
        $kerja = [];
        $and_peg_l = ($only_id_pegawai !== null && $only_id_pegawai > 0) ? " AND id_pegawai='" . (int)$only_id_pegawai . "'" : "";
        $and_peg_j = ($only_id_pegawai !== null && $only_id_pegawai > 0) ? " AND jsp.id_pegawai='" . (int)$only_id_pegawai . "'" : "";
        $cond_jsp  = str_replace('tanggal', 'jsp.tanggal', $cond_tanggal_sql);

        $q_ls = @mysqli_query($koneksi, "SELECT id_pegawai, tanggal FROM jadwal_libur_shift WHERE ($cond_tanggal_sql){$and_peg_l}");
        if ($q_ls) {
            while ($rl = mysqli_fetch_assoc($q_ls)) {
                $libur[(int)$rl['id_pegawai']][$rl['tanggal']] = true;
            }
        }

        $q_jsp = @mysqli_query($koneksi, "SELECT jsp.id_pegawai, jsp.tanggal, jsp.id_jam, jsp.is_libur, jk.*
                                          FROM jadwal_shift_pegawai jsp
                                          LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam
                                          WHERE ($cond_jsp){$and_peg_j}");
        if ($q_jsp) {
            while ($rj = mysqli_fetch_assoc($q_jsp)) {
                $pid = (int)$rj['id_pegawai'];
                $tgl = $rj['tanggal'];
                if ((int)$rj['is_libur'] === 1) {
                    $libur[$pid][$tgl] = true;
                    unset($kerja[$pid][$tgl]);
                } else {
                    $jm_sk = $rj['jam_masuk_sen_kam'] ?? ($rj['jam_masuk_senin_kamis'] ?? ($rj['jam_masuk'] ?? ''));
                    if (!empty($jm_sk) || (int)($rj['id_jam'] ?? 0) > 0) {
                        $kerja[$pid][$tgl] = $rj;
                        unset($libur[$pid][$tgl]);
                    }
                }
            }
        }

        return ['libur' => $libur, 'kerja' => $kerja];
    }
}

if (!function_exists('ambilJamMasukShiftTanggal')) {
    function ambilJamMasukShiftTanggal(array $map_kerja_shift, int $id_pegawai, string $tgl): ?string {
        if (!isset($map_kerja_shift[$id_pegawai][$tgl])) {
            return null;
        }
        $sh = $map_kerja_shift[$id_pegawai][$tgl];
        $jm_sk = $sh['jam_masuk_sen_kam'] ?? ($sh['jam_masuk_senin_kamis'] ?? ($sh['jam_masuk'] ?? ($sh['jam_masuk_sk'] ?? '')));
        $jm_jm = $sh['jam_masuk_jumat'] ?? ($sh['jam_masuk_jm'] ?? '');
        $is_jum = ((int)date('N', strtotime($tgl)) === 5);
        $jm = ($is_jum && !empty($jm_jm)) ? $jm_jm : $jm_sk;
        return !empty($jm) ? $jm : null;
    }
}

if (!function_exists('apakahHariLiburPegawai')) {
    /**
     * Aturan 3-Status Seragam:
     * 1. Jika tanggal ditandai Libur Shift / Libur Khusus -> LIBUR (true), baik Shift maupun Reguler.
     * 2. Jika pegawai Shift memiliki plot jam kerja shift aktif pada tanggal tsb -> WAJIB MASUK (false), termasuk Sabtu/Minggu/Tanggal Merah.
     * 3. Selain itu (Reguler, atau Shift yang selnya masih '- Default -') -> Libur jika Sabtu/Minggu atau Tanggal Merah Nasional.
     */
    function apakahHariLiburPegawai(
        string $tgl,
        string $tipe_kerja,
        int $id_pegawai,
        array $map_hl_nasional,
        array $map_libur_shift,
        array $map_kerja_shift
    ): bool {
        if (isset($map_libur_shift[$id_pegawai][$tgl])) {
            return true;
        }
        $is_shift = (strtolower(trim($tipe_kerja)) === 'shift');
        if ($is_shift && isset($map_kerja_shift[$id_pegawai][$tgl])) {
            return false;
        }
        $hari_n = (int)date('N', strtotime($tgl));
        return ($hari_n >= 6 || isset($map_hl_nasional[$tgl]));
    }
}

if (!function_exists('hitungHariWajibDanTkPegawai')) {
    /**
     * Menghitung Hari Kerja Wajib & jumlah TK (Tanpa Keterangan) per tanggal secara presisi.
     * $tanggal_valid_map: array [$tgl => true] untuk tanggal di mana pegawai memiliki kehadiran sah
     *                     (WFO, Hadir, WFH+jam_masuk, WFA+jam_masuk, Dinas Luar, Dinas Dalam, Cuti, Sakit, Izin).
     */
    function hitungHariWajibDanTkPegawai(
        int $tahun,
        int $bulan,
        string $batas_tgl,
        string $tipe_kerja,
        int $id_pegawai,
        array $map_hl_nasional,
        array $map_libur_shift,
        array $map_kerja_shift,
        array $tanggal_valid_map
    ): array {
        $jml_hari   = cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun);
        $hari_ini   = date('Y-m-d');
        $jam_skrg   = date('H:i:s');
        $hari_wajib = 0;
        $tk         = 0;

        for ($d = 1; $d <= $jml_hari; $d++) {
            $tgl = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
            if ($tgl > $batas_tgl) {
                break;
            }
            if (apakahHariLiburPegawai($tgl, $tipe_kerja, $id_pegawai, $map_hl_nasional, $map_libur_shift, $map_kerja_shift)) {
                continue;
            }

            $punya_catatan_sah = !empty($tanggal_valid_map[$tgl]);

            // Jika hari ini dan pegawai belum absen, tetapi jadwal shift siang/malamnya memang belum mulai, jangan hitung TK dulu
            if ($tgl === $hari_ini && !$punya_catatan_sah) {
                $jm_shift_ini = ambilJamMasukShiftTanggal($map_kerja_shift, $id_pegawai, $tgl);
                if ($jm_shift_ini !== null && $jam_skrg < $jm_shift_ini) {
                    continue;
                }
            }

            $hari_wajib++;
            if (!$punya_catatan_sah) {
                $tk++;
            }
        }

        return [
            'hari_wajib' => $hari_wajib,
            'tk'         => $tk
        ];
    }
}
