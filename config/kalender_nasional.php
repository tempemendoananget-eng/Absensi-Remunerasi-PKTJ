<?php
/**
 * Daftar Hari Libur Nasional & Cuti Bersama Indonesia (SKB 3 Menteri)
 * Digunakan untuk sinkronisasi otomatis tabel `hari_libur`.
 */
function getDaftarLiburNasional($tahun) {
    $tahun = (int)$tahun;
    $data = [];

    if ($tahun === 2025) {
        $data = [
            '2025-01-01' => 'Tahun Baru 2025 Masehi',
            '2025-01-27' => 'Isra Mikraj Nabi Muhammad SAW',
            '2025-01-28' => 'Cuti Bersama Tahun Baru Imlek 2576',
            '2025-01-29' => 'Tahun Baru Imlek 2576 Kongzili',
            '2025-03-28' => 'Cuti Bersama Hari Suci Nyepi 1947',
            '2025-03-29' => 'Hari Suci Nyepi (Tahun Baru Saka 1947)',
            '2025-03-31' => 'Hari Raya Idulfitri 1446 H',
            '2025-04-01' => 'Hari Raya Idulfitri 1446 H',
            '2025-04-02' => 'Cuti Bersama Idulfitri 1446 H',
            '2025-04-03' => 'Cuti Bersama Idulfitri 1446 H',
            '2025-04-04' => 'Cuti Bersama Idulfitri 1446 H',
            '2025-04-07' => 'Cuti Bersama Idulfitri 1446 H',
            '2025-04-18' => 'Wafat Yesus Kristus',
            '2025-04-20' => 'Kebangkitan Yesus Kristus (Paskah)',
            '2025-05-01' => 'Hari Buruh Internasional',
            '2025-05-12' => 'Hari Raya Waisak 2569 BE',
            '2025-05-13' => 'Cuti Bersama Hari Raya Waisak 2569 BE',
            '2025-05-29' => 'Kenaikan Yesus Kristus',
            '2025-05-30' => 'Cuti Bersama Kenaikan Yesus Kristus',
            '2025-06-01' => 'Hari Lahir Pancasila',
            '2025-06-06' => 'Hari Raya Iduladha 1446 H',
            '2025-06-09' => 'Cuti Bersama Iduladha 1446 H',
            '2025-06-27' => 'Tahun Baru Islam 1447 H',
            '2025-08-17' => 'Hari Kemerdekaan RI',
            '2025-09-05' => 'Maulid Nabi Muhammad SAW',
            '2025-12-25' => 'Kelahiran Yesus Kristus (Natal)',
            '2025-12-26' => 'Cuti Bersama Natal',
        ];
    } elseif ($tahun === 2026) {
        $data = [
            '2026-01-01' => 'Tahun Baru 2026 Masehi',
            '2026-01-16' => 'Isra Mikraj Nabi Muhammad SAW',
            '2026-02-16' => 'Cuti Bersama Tahun Baru Imlek 2577',
            '2026-02-17' => 'Tahun Baru Imlek 2577 Kongzili',
            '2026-03-18' => 'Cuti Bersama Hari Suci Nyepi 1948',
            '2026-03-19' => 'Hari Suci Nyepi (Tahun Baru Saka 1948)',
            '2026-03-20' => 'Cuti Bersama Idulfitri 1447 H',
            '2026-03-21' => 'Hari Raya Idulfitri 1447 H',
            '2026-03-22' => 'Hari Raya Idulfitri 1447 H',
            '2026-03-23' => 'Cuti Bersama Idulfitri 1447 H',
            '2026-03-24' => 'Cuti Bersama Idulfitri 1447 H',
            '2026-04-03' => 'Wafat Yesus Kristus',
            '2026-04-05' => 'Kebangkitan Yesus Kristus (Paskah)',
            '2026-05-01' => 'Hari Buruh Internasional',
            '2026-05-14' => 'Kenaikan Yesus Kristus',
            '2026-05-15' => 'Cuti Bersama Kenaikan Yesus Kristus',
            '2026-05-27' => 'Hari Raya Iduladha 1447 H',
            '2026-05-28' => 'Cuti Bersama Iduladha 1447 H',
            '2026-05-31' => 'Hari Raya Waisak 2570 BE',
            '2026-06-01' => 'Hari Lahir Pancasila',
            '2026-06-16' => 'Tahun Baru Islam 1448 H',
            '2026-08-17' => 'Hari Kemerdekaan RI',
            '2026-08-25' => 'Maulid Nabi Muhammad SAW',
            '2026-12-24' => 'Cuti Bersama Natal',
            '2026-12-25' => 'Kelahiran Yesus Kristus (Natal)',
        ];
    } elseif ($tahun === 2027) {
        $data = [
            '2027-01-01' => 'Tahun Baru 2027 Masehi',
            '2027-01-05' => 'Isra Mikraj Nabi Muhammad SAW',
            '2027-02-06' => 'Tahun Baru Imlek 2578 Kongzili',
            '2027-03-09' => 'Hari Suci Nyepi (Tahun Baru Saka 1949)',
            '2027-03-10' => 'Hari Raya Idulfitri 1448 H',
            '2027-03-11' => 'Hari Raya Idulfitri 1448 H',
            '2027-03-26' => 'Wafat Yesus Kristus',
            '2027-05-01' => 'Hari Buruh Internasional',
            '2027-05-06' => 'Kenaikan Yesus Kristus',
            '2027-05-17' => 'Hari Raya Iduladha 1448 H',
            '2027-05-20' => 'Hari Raya Waisak 2571 BE',
            '2027-06-01' => 'Hari Lahir Pancasila',
            '2027-06-06' => 'Tahun Baru Islam 1449 H',
            '2027-08-15' => 'Maulid Nabi Muhammad SAW',
            '2027-08-17' => 'Hari Kemerdekaan RI',
            '2027-12-25' => 'Kelahiran Yesus Kristus (Natal)',
        ];
    } else {
        // Fallback hari libur nasional tetap untuk tahun lainnya
        $data = [
            "{$tahun}-01-01" => "Tahun Baru {$tahun} Masehi",
            "{$tahun}-05-01" => "Hari Buruh Internasional",
            "{$tahun}-06-01" => "Hari Lahir Pancasila",
            "{$tahun}-08-17" => "Hari Kemerdekaan RI",
            "{$tahun}-12-25" => "Kelahiran Yesus Kristus (Natal)",
        ];
    }

    return $data;
}

function sinkronKalenderNasional($koneksi, $tahun) {
    $tahun = (int)$tahun;
    $daftar = getDaftarLiburNasional($tahun);
    $jumlah = 0;
    foreach ($daftar as $tgl => $ket) {
        $tgl_esc = mysqli_real_escape_string($koneksi, $tgl);
        $ket_esc = mysqli_real_escape_string($koneksi, $ket);
        $ok = mysqli_query($koneksi, "INSERT IGNORE INTO hari_libur (tanggal, keterangan) VALUES ('$tgl_esc', '$ket_esc')");
        if ($ok && mysqli_affected_rows($koneksi) > 0) {
            $jumlah++;
        }
    }
    return $jumlah;
}

function pastikanLiburTahunTersinkron($koneksi, $tahun) {
    $tahun = (int)$tahun;
    if ($tahun < 2020 || $tahun > 2100) return;
    $cek = @mysqli_query($koneksi, "SELECT 1 FROM hari_libur WHERE YEAR(tanggal)='$tahun' LIMIT 1");
    if ($cek and mysqli_num_rows($cek) == 0) {
        sinkronKalenderNasional($koneksi, $tahun);
    }
}
