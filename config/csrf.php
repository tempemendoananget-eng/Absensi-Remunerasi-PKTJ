<?php
/**
 * Proteksi CSRF (Cross-Site Request Forgery) Global Berbasis Sesi
 * Otomatis melindungi seluruh form POST dan request AJAX (fetch / XHR)
 * pada modul Admin, Portal Pegawai, dan Autentikasi.
 */

if (php_sapi_name() === 'cli') {
    return;
}

// Sinkronisasi kolom tambahan otomatis di server produksi (karena config/koneksi.php di-exclude saat deploy Git cPanel)
if (isset($koneksi) && $koneksi) {
    $cek_col_l_wfa = @mysqli_query($koneksi, "SHOW COLUMNS FROM `absensi` LIKE 'link_laporan_wfa'");
    if ($cek_col_l_wfa && mysqli_num_rows($cek_col_l_wfa) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `absensi` ADD COLUMN `link_laporan_wfa` VARCHAR(500) DEFAULT NULL");
    }
    $cek_col_s_wfa = @mysqli_query($koneksi, "SHOW COLUMNS FROM `absensi` LIKE 'status_laporan_wfa'");
    if ($cek_col_s_wfa && mysqli_num_rows($cek_col_s_wfa) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `absensi` ADD COLUMN `status_laporan_wfa` VARCHAR(20) NOT NULL DEFAULT 'Draft'");
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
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
