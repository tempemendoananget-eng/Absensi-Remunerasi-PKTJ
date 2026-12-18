<?php
/**
 * Script Cron Backup Otomatis Harian SIAP PKTJ
 * Jalankan via CLI/Cron: php /path/to/Absensi-Remunerasi/config/cron_backup.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Akses ditolak: Skrip cron hanya dapat dijalankan melalui CLI/Task Scheduler server.');
}

date_default_timezone_set('Asia/Jakarta');
include_once __DIR__ . '/koneksi.php';
include_once __DIR__ . '/backup_helper.php';

$hasil = jalankanBackupOtomatis($koneksi, 14, true);
echo date('Y-m-d H:i:s') . ' | Backup otomatis: '
    . ($hasil['ok'] ? 'BERHASIL' : 'GAGAL')
    . ' | SQL=' . ($hasil['file_sql'] ?? '-')
    . ' | ZIP=' . ($hasil['file_zip'] ?? '-') . PHP_EOL;
?>
