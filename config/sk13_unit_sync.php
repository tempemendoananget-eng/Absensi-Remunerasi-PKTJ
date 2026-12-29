<?php
// config/sk13_unit_sync.php
// Sinkronisasi Struktur Unit Kerja, Penempatan 155 Pegawai, & Lingkup Pimpinan sesuai SK-PKTJ 13 Tahun 2026

if (!function_exists('terapkanStrukturSK13')) {
    function terapkanStrukturSK13($koneksi, bool $paksa_timpa = false): array {
        $units = [
            1  => ['Politeknik Keselamatan Transportasi Jalan (Seluruh Unit)', null, 1, 1],
            2  => ['Bagian Administrasi Akademik dan Ketarunaan', 1, 2, 2],
            3  => ['Bagian Keuangan, Umum, dan Kerjasama', 1, 2, 3],
            4  => ['Satuan Pemeriksaan Intern', 1, 2, 4],
            5  => ['Satuan Penjaminan Mutu', 1, 2, 5],
            6  => ['Tim Substansi Bidang Administrasi Akademik', 2, 3, 6],
            7  => ['Tim Substansi Bidang Administrasi Ketarunaan dan Alumni', 2, 3, 7],
            8  => ['Tim Substansi Bidang Keuangan', 3, 3, 8],
            9  => ['Tim Substansi Bidang Umum', 3, 3, 9],
            10 => ['Tim Substansi Bidang Kerjasama dan Pengembangan Usaha', 3, 3, 10],
            11 => ['Program Studi Rekayasa Sistem Transportasi Jalan', 1, 2, 11],
            12 => ['Program Studi Teknologi Rekayasa Otomotif', 1, 2, 12],
            13 => ['Program Studi Teknologi Otomotif', 1, 2, 13],
            14 => ['Pusat Penelitian dan Pengabdian kepada Masyarakat', 1, 2, 14],
            15 => ['Pusat Pembangunan Karakter', 1, 2, 15],
            16 => ['Unit Bahasa', 1, 2, 16],
            17 => ['Unit Teknik Informatika', 1, 2, 17],
            18 => ['Unit Perpustakaan', 1, 2, 18],
            19 => ['Unit Laboratorium', 1, 2, 19],
            20 => ['Unit Kesehatan', 1, 2, 20],
            21 => ['Unit Asrama', 1, 2, 21],
            22 => ['Lembaga Sertifikasi Profesi', 1, 2, 22],
            23 => ['Unit Pengembangan Usaha', 1, 2, 23],
        ];

        foreach ($units as $uid => $u) {
            $nm  = mysqli_real_escape_string($koneksi, $u[0]);
            $pid = $u[1] !== null ? "'" . (int)$u[1] . "'" : "NULL";
            $tkt = (int)$u[2];
            $urt = (int)$u[3];
            mysqli_query($koneksi, "INSERT INTO `unit_kerja` (`id_unit`, `nama_unit`, `parent_id`, `tingkat`, `urutan`)
                VALUES ('$uid', '$nm', $pid, '$tkt', '$urt')
                ON DUPLICATE KEY UPDATE `nama_unit`='$nm', `parent_id`=$pid, `tingkat`='$tkt', `urutan`='$urt'");
        }

        // Pemetaan 155 NIP -> id_unit (SK-PKTJ 13 Tahun 2026)
        $nip_unit_map = [
            // Direktorat (1)
            '197307011996021002' => 1, '198105222008121002' => 1, '197411292006041001' => 1,
            // SPI (4)
            '198408162008121002' => 4, '198505162009031006' => 4, '199308022019022003' => 4,
            // SPM (5)
            '196802071990031012' => 5, '198208132003121003' => 5, '198806052019021004' => 5,
            '198805282019021002' => 5, '199010232023211024' => 5,
            // Kabag AAK (2)
            '197402041997032005' => 2,
            // Tim Substansi Bidang Administrasi Akademik (6)
            '198507012008121002' => 6, '198402292019021001' => 6, '199403102022031011' => 6,
            '199205152015031003' => 6, '198110072025212021' => 6, '199502132019022003' => 6,
            '198512122010121005' => 6, '199702182020121008' => 6, '199807242022101001' => 6,
            // Tim Substansi Bidang Administrasi Ketarunaan dan Alumni (7)
            '198401262008121001' => 7, '197601041998031001' => 7, '200011102023102001' => 7,
            '199108122025211022' => 7,
            // Kabag KUK (3)
            '198008012008121001' => 3,
            // Tim Substansi Bidang Keuangan (8)
            '198401302009121002' => 8, '198409282009121004' => 8, '199303252019021001' => 8,
            '199310072020122009' => 8, '199710162020122005' => 8, '199704202018122003' => 8,
            '197708312007121001' => 8, '199901062024121001' => 8, '198402142025212016' => 8,
            '198805022025212029' => 8,
            // Tim Substansi Bidang Umum (9)
            '197411261998031001' => 9, '197702192003121001' => 9, '198312282008122001' => 9,
            '198204012009121001' => 9, '198907182011011003' => 9, '198302152006041003' => 9,
            '200009172022101001' => 9, '198307032006041001' => 9, '200001282022102001' => 9,
            '200007292022102001' => 9, '199505222022032017' => 9, '199707152023211002' => 9,
            '199505312023212038' => 9, '199206152023212050' => 9, '198808042023211017' => 9,
            '199905292025211006' => 9, '198208022010121004' => 9, '196910152012121002' => 9,
            '198710292025211026' => 9, '198305052025211027' => 9, '198506052008122002' => 9,
            '199104152019021005' => 9, '199309072019021001' => 9, '198707052019021003' => 9,
            '199105132010121003' => 9,
            // Tim Substansi Bidang Kerjasama dan Pengembangan Usaha (10)
            '198705282008121001' => 10, '197311092005022001' => 10, '198503112008121004' => 10,
            '198301312009121004' => 10, '197808242012121004' => 10, '199211102023212045' => 10,
            // Prodi RSTJ (11)
            '198409232008121002' => 11, '198912272010122002' => 11, '196603261986031007' => 11,
            '199112052019021002' => 11, '198507162019021001' => 11, '199306172019022002' => 11,
            '198012012025212019' => 11,
            // Prodi TRO (12)
            '198307042009121004' => 12, '199301042019021002' => 12, '196606011991031004' => 12,
            '197202171995011001' => 12, '196212181989031006' => 12, '198504152019021003' => 12,
            '199011102019021002' => 12, '198508122019021001' => 12, '198307052025212025' => 12,
            // Prodi TO (13)
            '199210092019021002' => 13, '199006212019021001' => 13, '196502201988031007' => 13,
            '198006022009121001' => 13, '197510282008121002' => 13, '198909192019022001' => 13,
            '197905162025211020' => 13,
            // P3M (14)
            '198002022008122001' => 14, '198305042008121001' => 14, '198511282019021001' => 14,
            '199110242019021002' => 14, '198710042019021001' => 14,
            // Pusat Pembangunan Karakter (15)
            '198501072008121003' => 15, '197609062009121001' => 15, '199506052022031019' => 15,
            '199704212022032017' => 15, '199907122023102001' => 15, '200010252023101001' => 15,
            '199505182022031013' => 15, '199401122023212029' => 15, '198909082025211028' => 15,
            '199212172023211017' => 15, '199811252023211001' => 15, '199403222024212016' => 15,
            '197906162025211021' => 15,
            // Unit Bahasa (16)
            '198806272019021001' => 16, '198504072009122003' => 16, '198806092023212028' => 16,
            // Unit Teknik Informatika (17)
            '198712092019021001' => 17, '198908222019021001' => 17, '198804192010121003' => 17,
            '199806112023211004' => 17,
            // Unit Perpustakaan (18)
            '198311072008122002' => 18, '199104162019022002' => 18, '197102191991031001' => 18,
            '199711102020121004' => 18, '198312292025212014' => 18,
            // Unit Laboratorium (19)
            '197302052005021001' => 19, '198907142009121003' => 19, '198106182009121001' => 19,
            '198707212010121005' => 19, '199807172020121005' => 19, '198601272023211016' => 19,
            // Unit Kesehatan (20)
            '197006041996031002' => 20, '198111182008122002' => 20, '198110132005021001' => 20,
            '199406302019022007' => 20, '199009102019021005' => 20, '199309152024212017' => 20,
            '197911242010122002' => 20, '199006082024212019' => 20, '199201142024212015' => 20,
            '198905262023212002' => 20, '198104072023212005' => 20, '200003022024212008' => 20,
            '198608082025211042' => 20, '199604272024211006' => 20, '199606152024212024' => 20,
            '200002232024212014' => 20, '198408152023212004' => 20, '199302082025211021' => 20,
            '198403032025212024' => 20,
            // Unit Asrama (21)
            '198901282010121007' => 21, '197707292012121002' => 21, '199807172025211009' => 21,
            // LSP (22)
            '198309252008121001' => 22,
            // Unit Pengembangan Usaha (23)
            '198909242010121002' => 23, '199501172019021002' => 23, '199910162022102001' => 23,
            '200001312021121001' => 23,
        ];

        $jml_peg_updated = 0;
        foreach ($nip_unit_map as $nip_clean => $uid) {
            $cond_extra = $paksa_timpa ? "" : " AND (`id_unit` IS NULL OR `id_unit` = 0)";
            mysqli_query($koneksi, "UPDATE `pegawai` SET `id_unit`='" . (int)$uid . "' WHERE REPLACE(`nip`, ' ', '')='$nip_clean' $cond_extra");
            $jml_peg_updated += mysqli_affected_rows($koneksi);
        }
        // Fallback nama untuk No. 139 (Muhammad Mahfud Setiawan Yusuf - Unit Kesehatan)
        $cond_extra_139 = $paksa_timpa ? "" : " AND (`id_unit` IS NULL OR `id_unit` = 0)";
        mysqli_query($koneksi, "UPDATE `pegawai` SET `id_unit`=20 WHERE UPPER(`nama`) LIKE '%MUHAMMAD MAHFUD SETIAWAN YUSUF%' $cond_extra_139");
        $jml_peg_updated += mysqli_affected_rows($koneksi);

        // Pemetaan Pimpinan (Direktur, Wadir, Kabag, Ketua Tim, Kepala Satuan/Prodi/Pusat/Unit/LSP)
        $pimpinan_map = [
            '197307011996021002' => 1,  // Direktur
            '198105222008121002' => 1,  // Wakil Direktur I
            '197411292006041001' => 1,  // Wakil Direktur II
            '198408162008121002' => 4,  // Kepala SPI
            '196802071990031012' => 5,  // Kepala SPM
            '197402041997032005' => 2,  // Kabag AAK
            '198507012008121002' => 6,  // Ketua Tim Adm. Akademik
            '198401262008121001' => 7,  // Ketua Tim Adm. Ketarunaan & Alumni
            '198008012008121001' => 3,  // Kabag KUK
            '198401302009121002' => 8,  // Ketua Tim Keuangan
            '197411261998031001' => 9,  // Ketua Tim Umum
            '198705282008121001' => 10, // Ketua Tim Kerjasama & Peng. Usaha
            '198409232008121002' => 11, // Kaprodi RSTJ
            '198307042009121004' => 12, // Kaprodi TRO
            '199210092019021002' => 13, // Kaprodi TO
            '198002022008122001' => 14, // Kepala P3M
            '198501072008121003' => 15, // Kepala PPK
            '198806272019021001' => 16, // Kepala Unit Bahasa
            '198712092019021001' => 17, // Kepala Unit TI
            '198311072008122002' => 18, // Kepala Unit Perpustakaan
            '197302052005021001' => 19, // Kepala Unit Laboratorium
            '197006041996031002' => 20, // Kepala Unit Kesehatan
            '198901282010121007' => 21, // Kepala Unit Asrama
            '198309252008121001' => 22, // Kepala LSP
            '198909242010121002' => 23, // Kepala Unit Pengembangan Usaha
        ];

        $jml_pimpinan_set = 0;
        foreach ($pimpinan_map as $nip_p => $uid_kelola) {
            $qp = mysqli_query($koneksi, "SELECT id_pegawai FROM `pegawai` WHERE REPLACE(`nip`, ' ', '')='$nip_p' LIMIT 1");
            if ($qp && $rp = mysqli_fetch_assoc($qp)) {
                $idp = (int)$rp['id_pegawai'];
                $qcek = mysqli_query($koneksi, "SELECT kode_role FROM `user_roles` WHERE `id_pegawai`='$idp' LIMIT 1");
                if ($qcek && $rcek = mysqli_fetch_assoc($qcek)) {
                    // Jangan timpa super_admin atau admin_unit yang sudah ada
                    if ($rcek['kode_role'] === 'pimpinan' && $paksa_timpa) {
                        mysqli_query($koneksi, "UPDATE `user_roles` SET `id_unit_kelola`='$uid_kelola' WHERE `id_pegawai`='$idp'");
                        $jml_pimpinan_set++;
                    }
                } else {
                    mysqli_query($koneksi, "INSERT INTO `user_roles` (`id_pegawai`, `kode_role`, `id_unit_kelola`) VALUES ('$idp', 'pimpinan', '$uid_kelola')");
                    $jml_pimpinan_set++;
                }
            }
        }

        return ['pegawai' => $jml_peg_updated, 'pimpinan' => $jml_pimpinan_set];
    }
}
