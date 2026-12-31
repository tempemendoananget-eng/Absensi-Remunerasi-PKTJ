<?php
/**
 * Helper Terpusat Pengaturan Tarif Potongan P2 (%) — SIAP PKTJ
 * Menyimpan & membaca tarif potongan dari tabel `pengaturan` agar Admin
 * dapat mengubah aturan potongan tanpa menyentuh kode program.
 */

if (!function_exists('getTarifPotonganP2')) {
    function getTarifPotonganP2($koneksi): array {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $defaults = [
            'telat_jam' => 0.50,
            'tk_hari'   => 4.50,
            'apel'      => 0.50,
            'upacara'   => 1.00,
        ];

        if (!$koneksi) {
            return $defaults;
        }

        $kolom_tarif = [
            'tarif_pot_telat_jam' => "DECIMAL(5,2) NOT NULL DEFAULT 0.50",
            'tarif_pot_tk_hari'   => "DECIMAL(5,2) NOT NULL DEFAULT 4.50",
            'tarif_pot_apel'      => "DECIMAL(5,2) NOT NULL DEFAULT 0.50",
            'tarif_pot_upacara'   => "DECIMAL(5,2) NOT NULL DEFAULT 1.00",
        ];

        foreach ($kolom_tarif as $col => $def) {
            $cek = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pengaturan` LIKE '$col'");
            if ($cek && mysqli_num_rows($cek) === 0) {
                @mysqli_query($koneksi, "ALTER TABLE `pengaturan` ADD COLUMN `$col` $def");
            }
        }

        $q = @mysqli_query($koneksi, "SELECT tarif_pot_telat_jam, tarif_pot_tk_hari, tarif_pot_apel, tarif_pot_upacara FROM `pengaturan` WHERE id=1 LIMIT 1");
        if ($q && $r = mysqli_fetch_assoc($q)) {
            $defaults['telat_jam'] = max(0.00, (float)($r['tarif_pot_telat_jam'] ?? 0.50));
            $defaults['tk_hari']   = max(0.00, (float)($r['tarif_pot_tk_hari'] ?? 4.50));
            $defaults['apel']      = max(0.00, (float)($r['tarif_pot_apel'] ?? 0.50));
            $defaults['upacara']   = max(0.00, (float)($r['tarif_pot_upacara'] ?? 1.00));
        }

        $cache = $defaults;
        return $cache;
    }
}

if (!function_exists('resetCacheTarifPotonganP2')) {
    function resetCacheTarifPotonganP2($koneksi): array {
        $q = @mysqli_query($koneksi, "SELECT tarif_pot_telat_jam, tarif_pot_tk_hari, tarif_pot_apel, tarif_pot_upacara FROM `pengaturan` WHERE id=1 LIMIT 1");
        if ($q && $r = mysqli_fetch_assoc($q)) {
            return [
                'telat_jam' => max(0.00, (float)($r['tarif_pot_telat_jam'] ?? 0.50)),
                'tk_hari'   => max(0.00, (float)($r['tarif_pot_tk_hari'] ?? 4.50)),
                'apel'      => max(0.00, (float)($r['tarif_pot_apel'] ?? 0.50)),
                'upacara'   => max(0.00, (float)($r['tarif_pot_upacara'] ?? 1.00)),
            ];
        }
        return ['telat_jam' => 0.50, 'tk_hari' => 4.50, 'apel' => 0.50, 'upacara' => 1.00];
    }
}
