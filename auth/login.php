<?php
ob_start();
$is_https_login = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
@ini_set('session.cookie_httponly', '1');
@ini_set('session.use_strict_mode', '1');
@ini_set('session.cookie_samesite', 'Lax');
if ($is_https_login) {
    @ini_set('session.cookie_secure', '1');
}
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

// Pastikan tabel pembatasan percobaan login berbasis IP tersedia (tahan hapus cookie)
@mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `login_attempts` (
    `attempt_key` VARCHAR(64) PRIMARY KEY,
    `fail_count` INT NOT NULL DEFAULT 0,
    `lock_until` INT NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

// Ambil pengaturan logo & background login dari database
$bg_file   = "";
$logo_file = "";
$q_set = @mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1");
if ($q_set and mysqli_num_rows($q_set) > 0) {
    $d_set = mysqli_fetch_assoc($q_set);
    if (!empty($d_set['bg_login']) and file_exists("../assets/img/" . $d_set['bg_login'])) {
        $bg_file = "../assets/img/" . $d_set['bg_login'];
    }
    if (!empty($d_set['logo_login']) and file_exists("../assets/img/" . $d_set['logo_login'])) {
        $logo_file = "../assets/img/" . $d_set['logo_login'];
    }
}

if (isset($_POST['login'])) {
    $now_ts       = time();
    $username_raw = trim((string)($_POST['username'] ?? ''));
    $password     = trim((string)($_POST['password'] ?? ''));
    $client_ip    = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $attempt_key  = hash('sha256', $client_ip . '|' . strtolower($username_raw));

    // Cek kunci rate-limit dari DB (IP + Username) dan dari sesi
    $db_lock_until = 0;
    $db_fail_count = 0;
    if ($st_rl = @mysqli_prepare($koneksi, "SELECT fail_count, lock_until FROM login_attempts WHERE attempt_key = ? LIMIT 1")) {
        mysqli_stmt_bind_param($st_rl, 's', $attempt_key);
        mysqli_stmt_execute($st_rl);
        $res_rl = mysqli_stmt_get_result($st_rl);
        if ($res_rl && $row_rl = mysqli_fetch_assoc($res_rl)) {
            $db_fail_count = (int)$row_rl['fail_count'];
            $db_lock_until = (int)$row_rl['lock_until'];
        }
        mysqli_stmt_close($st_rl);
    }

    $lock_until = max((int)($_SESSION['login_lock_until'] ?? 0), $db_lock_until);
    if ($lock_until > $now_ts) {
        $sisa_detik = $lock_until - $now_ts;
        $sisa_menit = (int)ceil($sisa_detik / 60);
        $error = "Terlalu banyak percobaan login gagal. Silakan coba lagi dalam $sisa_menit menit.";
    } else {
    // 1. Cek ke tabel ADMIN terlebih dahulu (Prepared Statement — aman dari SQL Injection)
    $adm = null;
    if ($st_adm = @mysqli_prepare($koneksi, "SELECT * FROM admin WHERE username = ? LIMIT 1")) {
        mysqli_stmt_bind_param($st_adm, 's', $username_raw);
        mysqli_stmt_execute($st_adm);
        $res_adm = mysqli_stmt_get_result($st_adm);
        if ($res_adm && mysqli_num_rows($res_adm) > 0) {
            $adm = mysqli_fetch_assoc($res_adm);
        }
        mysqli_stmt_close($st_adm);
    }

    if ($adm !== null) {
        $db_pass = trim($adm['password']);

        if (password_verify($password, $db_pass) or md5($password) === $db_pass or $password === $db_pass) {
            if (!password_verify($password, $db_pass)) {
                $new_hash_adm = password_hash($password, PASSWORD_DEFAULT);
                $id_adm_int   = (int)$adm['id_admin'];
                if ($st_up = @mysqli_prepare($koneksi, "UPDATE admin SET password = ? WHERE id_admin = ?")) {
                    mysqli_stmt_bind_param($st_up, 'si', $new_hash_adm, $id_adm_int);
                    mysqli_stmt_execute($st_up);
                    mysqli_stmt_close($st_up);
                }
            }
            unset($_SESSION['login_fail_count'], $_SESSION['login_lock_until']);
            if ($st_cl = @mysqli_prepare($koneksi, "DELETE FROM login_attempts WHERE attempt_key = ?")) {
                mysqli_stmt_bind_param($st_cl, 's', $attempt_key);
                mysqli_stmt_execute($st_cl);
                mysqli_stmt_close($st_cl);
            }
            @session_regenerate_id(true);
            $_SESSION['id_admin']  = $adm['id_admin'];
            $_SESSION['nip']       = $adm['username'];
            $_SESSION['nama']      = $adm['nama'];
            $_SESSION['role']      = 'admin';
            $_SESSION['kode_role'] = !empty($adm['kode_role']) ? $adm['kode_role'] : 'super_admin';
            $_SESSION['status']    = 'login';
            unset($_SESSION['id_pegawai']);

            session_write_close();
            header("Location: ../admin/dashboard.php");
            exit;
        } else {
            $error = "Password salah!";
        }
    } else {
        // 2. Cek ke tabel PEGAWAI (Prepared Statement — aman dari SQL Injection)
        $data = null;
        if ($st_peg = @mysqli_prepare($koneksi, "SELECT * FROM pegawai WHERE nip = ? LIMIT 1")) {
            mysqli_stmt_bind_param($st_peg, 's', $username_raw);
            mysqli_stmt_execute($st_peg);
            $res_peg = mysqli_stmt_get_result($st_peg);
            if ($res_peg && mysqli_num_rows($res_peg) > 0) {
                $data = mysqli_fetch_assoc($res_peg);
            }
            mysqli_stmt_close($st_peg);
        }

        if ($data !== null) {
            $db_pass = trim($data['password']);

            if (password_verify($password, $db_pass) or md5($password) === $db_pass or $password === $db_pass) {
                $st_akun = $data['status_akun'] ?? 'Disetujui';
                if ($st_akun === 'Menunggu') {
                    $error = "Akun Anda masih menunggu verifikasi & persetujuan Admin. Silakan hubungi Bagian Kepegawaian.";
                } elseif ($st_akun === 'Ditolak') {
                    $cat_tolak = !empty($data['catatan_verif_akun']) ? " (" . htmlspecialchars($data['catatan_verif_akun']) . ")" : "";
                    $error = "Pendaftaran akun Anda ditolak Admin" . $cat_tolak . ".";
                } else {
                    $id_peg_login = (int)$data['id_pegawai'];
                    if (!password_verify($password, $db_pass)) {
                        $new_hash_peg = password_hash($password, PASSWORD_DEFAULT);
                        if ($st_upp = @mysqli_prepare($koneksi, "UPDATE pegawai SET password = ? WHERE id_pegawai = ?")) {
                            mysqli_stmt_bind_param($st_upp, 'si', $new_hash_peg, $id_peg_login);
                            mysqli_stmt_execute($st_upp);
                            mysqli_stmt_close($st_upp);
                        }
                    }
                    unset($_SESSION['login_fail_count'], $_SESSION['login_lock_until']);
                    if ($st_cl = @mysqli_prepare($koneksi, "DELETE FROM login_attempts WHERE attempt_key = ?")) {
                        mysqli_stmt_bind_param($st_cl, 's', $attempt_key);
                        mysqli_stmt_execute($st_cl);
                        mysqli_stmt_close($st_cl);
                    }
                    @session_regenerate_id(true);
                    $kode_role_peg = 'pegawai';
                    $q_ur = @mysqli_query($koneksi, "SELECT kode_role FROM user_roles WHERE id_pegawai='$id_peg_login' LIMIT 1");
                    if ($q_ur && $r_ur = mysqli_fetch_assoc($q_ur)) {
                        if (!empty($r_ur['kode_role'])) {
                            $kode_role_peg = $r_ur['kode_role'];
                        }
                    }

                    $_SESSION['id_pegawai'] = $id_peg_login;
                    $_SESSION['nip']        = $data['nip'];
                    $_SESSION['nama']       = $data['nama'];
                    $_SESSION['kode_role']  = $kode_role_peg;
                    $_SESSION['role']       = 'pegawai';
                    $_SESSION['status']     = 'login';
                    unset($_SESSION['id_admin']);

                    $tujuan_peg = '../Pegawai/dashboard.php';
                    if (!empty($_SESSION['redirect_apel_qr']) && strpos((string)$_SESSION['redirect_apel_qr'], '../Pegawai/apel_upacara.php?') === 0) {
                        $tujuan_peg = (string)$_SESSION['redirect_apel_qr'];
                        unset($_SESSION['redirect_apel_qr']);
                    }

                    session_write_close();
                    header("Location: " . $tujuan_peg);
                    exit;
                }
            } else {
                $error = "Password salah!";
            }
        } else {
            $error = "Username / NIP tidak ditemukan!";
        }
    }
    if (isset($error) && $error !== '') {
        $fails = max((int)($_SESSION['login_fail_count'] ?? 0), $db_fail_count) + 1;
        $new_lock = 0;
        if ($fails >= 5) {
            $new_lock = time() + 300;
            $_SESSION['login_lock_until'] = $new_lock;
            $_SESSION['login_fail_count'] = 0;
            $fails_db = 0;
            $error .= " Akun dikunci sementara selama 5 menit.";
        } else {
            $_SESSION['login_fail_count'] = $fails;
            $fails_db = $fails;
        }
        if ($st_sv = @mysqli_prepare($koneksi, "INSERT INTO login_attempts (attempt_key, fail_count, lock_until) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE fail_count = VALUES(fail_count), lock_until = VALUES(lock_until)")) {
            mysqli_stmt_bind_param($st_sv, 'sii', $attempt_key, $fails_db, $new_lock);
            mysqli_stmt_execute($st_sv);
            mysqli_stmt_close($st_sv);
        }
    }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <meta name="theme-color" content="#0f294a">
    <link rel="manifest" href="../manifest.json">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="SIAP PKTJ">
    <meta name="description" content="Portal Login SIAP (Sistem Informasi Administrasi Presensi) Pegawai Politeknik Keselamatan Transportasi Jalan (PKTJ) Tegal.">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="https://siap.pktj.ac.id/auth/login.php">
    <link rel="icon" type="image/png" href="https://siap.pktj.ac.id/favicon.png">
    <link rel="shortcut icon" type="image/png" href="https://siap.pktj.ac.id/favicon.png">
    <link rel="apple-touch-icon" href="https://siap.pktj.ac.id/favicon.png">
    <meta property="og:type" content="website">
    <meta property="og:title" content="Login - SIAP (Sistem Informasi Administrasi Presensi) Pegawai PKTJ">
    <meta property="og:description" content="Portal Login SIAP (Sistem Informasi Administrasi Presensi) Pegawai Politeknik Keselamatan Transportasi Jalan Tegal.">
    <meta property="og:image" content="https://siap.pktj.ac.id/favicon.png">
    <meta property="og:url" content="https://siap.pktj.ac.id/auth/login.php">
    <title>Login - SIAP (Sistem Informasi Administrasi Presensi) Pegawai PKTJ</title>
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "WebSite",
      "name": "SIAP (Sistem Informasi Administrasi Presensi) Pegawai PKTJ",
      "alternateName": "SIAP PKTJ",
      "url": "https://siap.pktj.ac.id/",
      "publisher": {
        "@type": "Organization",
        "name": "Politeknik Keselamatan Transportasi Jalan (PKTJ) Tegal",
        "logo": {
          "@type": "ImageObject",
          "url": "https://siap.pktj.ac.id/favicon.png"
        }
      }
    }
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        *, *::before, *::after {
            box-sizing: border-box;
        }
        html, body {
            min-height: 100%;
            margin: 0;
            padding: 0;
        }
        body {
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px 16px;
            overflow-y: auto;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
            -webkit-tap-highlight-color: transparent;
            <?php if ($bg_file != ""): ?>
            background-image: linear-gradient(rgba(15, 23, 42, 0.38), rgba(15, 23, 42, 0.48)), url('<?= $bg_file; ?>?v=<?= time(); ?>');
            background-position: center center;
            background-repeat: no-repeat;
            background-attachment: fixed;
            background-size: cover;
            <?php else: ?>
            background-color: #f1f5f9;
            <?php endif; ?>
        }

        /* Kartu Login Bersih, Tegas & Responsif */
        .login-card {
            position: relative;
            overflow: hidden;
            width: 100%;
            max-width: 375px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.9);
            border-radius: 18px;
            padding: 26px 28px 20px;
            margin-top: 55px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.28);
        }

        /* Garis Aksen 3 Warna Kemenhub di Puncak Kartu */
        .kemenhub-bar {
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4.5px;
            display: flex;
        }
        .kemenhub-bar span:nth-child(1) { flex: 1; background: #0f294a; }
        .kemenhub-bar span:nth-child(2) { flex: 1; background: #0284c7; }
        .kemenhub-bar span:nth-child(3) { flex: 1; background: #eab308; }

        .login-logo {
            max-height: 58px;
            width: auto;
        }
        .login-title {
            font-size: 20px;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: -0.2px;
            line-height: 1.2;
        }
        .login-subtitle {
            font-size: 12.5px;
            font-weight: 700;
            color: #0056b3;
            line-height: 1.42;
            margin-top: 4px;
        }
        .login-subtitle-sub {
            display: inline-block;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            letter-spacing: 0.25px;
        }

        .form-label-bold {
            font-size: 13.5px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 5px;
        }
        .input-pass-wrap {
            position: relative;
        }
        .form-control-bold {
            font-size: 15px;
            font-weight: 700;
            color: #0f172a;
            padding: 10px 13px;
            border-radius: 10px;
            border: 1.5px solid #94a3b8;
            background-color: #f8fafc;
            transition: all 0.15s ease;
        }
        .form-control-bold::placeholder {
            font-weight: 500;
            color: #64748b;
        }
        .form-control-bold:focus {
            background-color: #ffffff;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3.5px rgba(13, 110, 253, 0.18);
        }
        .btn-toggle-eye {
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #334155;
            width: 36px;
            height: 36px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
        }
        .btn-toggle-eye:hover, .btn-toggle-eye:active {
            color: #0056b3;
            background: rgba(13, 110, 253, 0.08);
        }

        .link-lupa-sandi {
            display: inline-block;
            padding: 4px 2px;
            font-size: 13px;
            font-weight: 700;
            color: #0056b3;
            text-decoration: none;
            transition: color 0.15s ease;
        }
        .link-lupa-sandi:hover {
            color: #003d82;
            text-decoration: underline;
        }
        .btn-login-bold {
            font-size: 15px;
            font-weight: 700;
            padding: 11px 14px;
            border-radius: 10px;
            letter-spacing: 0.3px;
            box-shadow: 0 5px 14px rgba(13, 110, 253, 0.30);
        }
        .login-footer {
            margin-top: 16px;
            padding-top: 12px;
            border-top: 1.5px solid #e2e8f0;
            text-align: center;
        }
        .login-copyright {
            font-size: 12px;
            font-weight: 700;
            color: #334155;
            letter-spacing: 0.15px;
        }

        /* Penyesuaian Khusus Layar HP (Smartphone) */
        @media (max-width: 576px) {
            body {
                padding: 16px 14px;
                background-attachment: scroll; /* Lebih ringan & mulus di browser HP */
            }
            .login-card {
                margin-top: 0;
                max-width: 100%;
                padding: 24px 20px 18px;
                border-radius: 16px;
            }
            .login-logo {
                max-height: 52px;
            }
            .login-title {
                font-size: 19px;
            }
            .login-subtitle {
                font-size: 12.5px;
            }
            /* Font 16px mencegah auto-zoom di iPhone/Android saat mengetik */
            .form-control-bold {
                font-size: 16px;
                padding: 10px 12px;
            }
            .btn-login-bold {
                padding: 12px 14px;
                font-size: 15.5px;
            }
        }

        /* Pop-up Modal Lupa Kata Sandi */
        .lupa-sandi-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            backdrop-filter: blur(2px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 16px;
            animation: fadeInOverlay 0.18s ease-out;
        }
        .lupa-sandi-overlay.show {
            display: flex;
        }
        .lupa-sandi-card {
            background: #ffffff;
            width: 100%;
            max-width: 400px;
            border-radius: 20px;
            padding: 28px 22px 24px;
            text-align: center;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
            animation: popInCard 0.2s ease-out;
        }
        .lupa-sandi-icon {
            width: 66px;
            height: 66px;
            margin: 0 auto 16px;
            border: 4px solid #0284c7;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #0284c7;
            font-size: 34px;
            font-weight: 700;
            line-height: 1;
        }
        .lupa-sandi-title {
            font-size: 20px;
            font-weight: 800;
            color: #0f172a;
            margin: 0 0 10px;
        }
        .lupa-sandi-desc {
            font-size: 14px;
            font-weight: 600;
            line-height: 1.55;
            color: #334155;
            margin: 0 0 20px;
        }
        .lupa-sandi-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background-color: #0d6efd;
            color: #ffffff;
            border: none;
            border-radius: 12px;
            padding: 11px 28px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(13, 110, 253, 0.30);
            transition: background-color 0.15s ease, transform 0.1s ease;
        }
        .lupa-sandi-btn:hover {
            background-color: #0b5ed7;
        }
        .lupa-sandi-btn:active {
            transform: scale(0.98);
        }
        @keyframes fadeInOverlay {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @keyframes popInCard {
            from { opacity: 0; transform: scale(0.93); }
            to { opacity: 1; transform: scale(1); }
        }
        @keyframes siapFloat {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-4px); }
        }
        .siap-ikon-anim {
            width: 78px;
            height: 78px;
            object-fit: cover;
            border-radius: 18px;
            box-shadow: 0 8px 22px rgba(15, 76, 129, 0.28);
            border: 2px solid rgba(255, 255, 255, 0.9);
            animation: siapFloat 3.4s ease-in-out infinite;
        }
    </style>
</head>
<body>

<div class="login-card">
    <div class="kemenhub-bar"><span></span><span></span><span></span></div>

    <?php if ($logo_file != ""): ?>
    <div class="text-center mb-2">
        <img src="<?= $logo_file; ?>?v=<?= time(); ?>" alt="Logo PKTJ" class="login-logo">
    </div>
    <?php endif; ?>
    
    <div class="text-center mb-3">
        <div class="login-title">Login <span style="color: #0056b3;">SIAP</span></div>
        <div class="login-subtitle">(Sistem Informasi Administrasi Presensi)<br><span class="login-subtitle-sub">Pegawai PKTJ</span></div>
    </div>

    <?php if (isset($_GET['akses_ditolak'])): ?>
        <div class="alert alert-warning fw-bold py-2 px-3 mb-3 text-center" style="font-size: 12px;">
            Anda tidak memiliki wewenang mengakses halaman tersebut. Silakan login kembali.
        </div>
    <?php endif; ?>

    <?php if (isset($error)): ?>
        <div class="alert alert-danger fw-bold py-2 px-3 mb-3 text-center" style="font-size: 12px;">
            <?= $error; ?>
        </div>
    <?php endif; ?>

    <form method="POST">
        <div class="mb-3">
            <label class="form-label form-label-bold">Username / NIP</label>
            <input type="text" name="username" class="form-control form-control-bold" placeholder="Masukkan NIP / Username" autocomplete="username" required autofocus>
        </div>
        <div class="mb-2">
            <label class="form-label form-label-bold">Password</label>
            <div class="input-pass-wrap">
                <input type="password" name="password" id="inputPass" class="form-control form-control-bold" style="padding-right: 44px;" placeholder="Masukkan Password" autocomplete="current-password" required>
                <button type="button" class="btn-toggle-eye" onclick="togglePassword()" title="Lihat/Sembunyikan Sandi" aria-label="Lihat atau sembunyikan kata sandi">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
            </div>
        </div>
        <div class="text-end mb-3">
            <a href="javascript:void(0)" onclick="bukaModalLupaSandi()" class="link-lupa-sandi">Lupa Kata Sandi?</a>
        </div>
        <button type="submit" name="login" class="btn btn-primary btn-login-bold w-100">Masuk</button>
    </form>

    <div class="login-footer">
        <div class="login-copyright">&copy; <?= date('Y'); ?> SIAP &middot; PKTJ Tegal</div>
    </div>
</div>

<!-- Modal Informasi Lupa Kata Sandi -->
<div id="modalLupaSandi" class="lupa-sandi-overlay" onclick="tutupModalLupaSandiLuar(event)">
    <div class="lupa-sandi-card" role="dialog" aria-modal="true" aria-labelledby="judulLupaSandi">
        <div class="lupa-sandi-icon">i</div>
        <h3 id="judulLupaSandi" class="lupa-sandi-title">Lupa Kata Sandi?</h3>
        <p class="lupa-sandi-desc">
            Hubungi Administrator atau Bagian Kepegawaian untuk mengatur ulang kata sandi akun Anda.
        </p>
        <button type="button" class="lupa-sandi-btn" onclick="tutupModalLupaSandi()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
            </svg>
            Mengerti
        </button>
    </div>
</div>

<script>
function togglePassword() {
    const inp = document.getElementById('inputPass');
    inp.type = inp.type === 'password' ? 'text' : 'password';
}
function bukaModalLupaSandi() {
    document.getElementById('modalLupaSandi').classList.add('show');
}
function tutupModalLupaSandi() {
    document.getElementById('modalLupaSandi').classList.remove('show');
}
function tutupModalLupaSandiLuar(e) {
    if (e.target && e.target.id === 'modalLupaSandi') {
        tutupModalLupaSandi();
    }
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        tutupModalLupaSandi();
    }
});
</script>

</body>
</html>